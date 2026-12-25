<?php
namespace App\Infrastructure\Postgres;

use App\Application\CoursRepository;
use App\Domain\Capacite;
use App\Domain\Cours;
use Predis\ClientInterface;
use Predis\PredisException;

final class CoursRepositoryCacheAside implements CoursRepository
{
    private const PREFIXE = 'sport:cours:cache:v1:';

    public function __construct(
        private CoursRepository $repository,
        private ClientInterface $redis,
        private int $ttlSecondes = 10,
    ) {
        if ($ttlSecondes < 1) {
            throw new \InvalidArgumentException('Le TTL du cache doit être positif.');
        }
    }

    public function enregistrer(Cours $cours): void
    {
        $this->repository->enregistrer($cours);
        $generation = $this->executerRedis(
            fn () => $this->redis->incr(self::PREFIXE . 'generation')
        );
        if (!is_int($generation) || $generation < 1) {
            throw new \UnexpectedValueException('Redis a renvoyé une génération de cache invalide.');
        }
    }

    public function parIdentifiant(string $id): ?Cours
    {
        return $this->repository->parIdentifiant($id);
    }

    /** @return list<Cours> */
    public function paginer(int $limit, int $offset): array
    {
        $cle = $this->cleVersionnee("page:$limit:$offset");
        $valeur = $this->obtenir($cle);
        if ($valeur !== null) {
            return $this->decoderCours($valeur);
        }

        $cours = $this->repository->paginer($limit, $offset);
        $this->stocker($cle, $this->encoderCours($cours));

        return $cours;
    }

    public function compter(): int
    {
        $cle = $this->cleVersionnee('total');
        $valeur = $this->obtenir($cle);
        if ($valeur !== null) {
            $total = filter_var($valeur, FILTER_VALIDATE_INT);
            if ($total === false || $total < 0) {
                throw new \UnexpectedValueException('Redis contient un total de cours invalide.');
            }
            return $total;
        }

        $total = $this->repository->compter();
        $this->stocker($cle, (string) $total);

        return $total;
    }

    private function cleVersionnee(string $suffixe): string
    {
        $generation = $this->obtenir(self::PREFIXE . 'generation') ?? '0';
        if (preg_match('/\A[0-9]+\z/', $generation) !== 1) {
            throw new \UnexpectedValueException('Redis contient une génération de cache invalide.');
        }

        return self::PREFIXE . $generation . ':' . $suffixe;
    }

    private function obtenir(string $cle): ?string
    {
        $valeur = $this->executerRedis(fn () => $this->redis->get($cle));
        if ($valeur === null) {
            return null;
        }
        if (!is_string($valeur)) {
            throw new \UnexpectedValueException('Redis a renvoyé une valeur de cache invalide.');
        }

        return $valeur;
    }

    private function stocker(string $cle, string $valeur): void
    {
        $this->executerRedis(
            fn () => $this->redis->setex($cle, $this->ttlSecondes, $valeur)
        );
    }

    private function executerRedis(callable $commande): mixed
    {
        try {
            return $commande();
        } catch (PredisException $erreur) {
            throw new \RuntimeException('Redis est indisponible pour le cache des cours.', 0, $erreur);
        }
    }

    /** @param list<Cours> $cours */
    private function encoderCours(array $cours): string
    {
        $representation = array_map(
            static fn (Cours $item): array => [
                'id' => $item->id(),
                'intitule' => $item->intitule(),
                'places' => $item->places(),
                'debut' => $item->debut()->format(\DateTimeInterface::ATOM),
                'inscrits' => $item->inscrits(),
                'listeAttente' => $item->listeAttente(),
                'annule' => $item->estAnnule(),
            ],
            $cours,
        );

        return json_encode($representation, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** @return list<Cours> */
    private function decoderCours(string $valeur): array
    {
        $representation = json_decode($valeur, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($representation) || !array_is_list($representation)) {
            throw new \UnexpectedValueException('Redis contient une page de cours invalide.');
        }

        $cours = [];
        foreach ($representation as $item) {
            if (
                !is_array($item)
                || !is_string($item['id'] ?? null)
                || !is_string($item['intitule'] ?? null)
                || !is_int($item['places'] ?? null)
                || !is_string($item['debut'] ?? null)
                || !is_bool($item['annule'] ?? null)
            ) {
                throw new \UnexpectedValueException('Redis contient un cours invalide.');
            }

            $cours[] = Cours::reconstituer(
                $item['id'],
                $item['intitule'],
                new Capacite($item['places']),
                new \DateTimeImmutable($item['debut']),
                $this->decoderListeChaine($item['inscrits'] ?? null),
                $this->decoderListeChaine($item['listeAttente'] ?? null),
                $item['annule'],
            );
        }

        return $cours;
    }

    /** @return list<string> */
    private function decoderListeChaine(mixed $valeur): array
    {
        if (!is_array($valeur) || !array_is_list($valeur)) {
            throw new \UnexpectedValueException('Redis contient une liste de participants invalide.');
        }
        foreach ($valeur as $element) {
            if (!is_string($element)) {
                throw new \UnexpectedValueException('Redis contient un participant invalide.');
            }
        }

        return $valeur;
    }
}
