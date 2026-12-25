<?php
namespace Tests\Unit\Infrastructure\Postgres;

use App\Application\CoursRepository;
use App\Domain\Capacite;
use App\Domain\Cours;
use App\Infrastructure\Postgres\CoursRepositoryCacheAside;
use PHPUnit\Framework\TestCase;
use Predis\ClientInterface;
use Predis\Response\ServerException;

final class CoursRepositoryCacheAsideTest extends TestCase
{
    public function test_une_seconde_lecture_de_page_ne_rappelle_pas_le_repository(): void
    {
        $stockage = [];
        $generation = 0;
        $base = new CoursRepositoryCacheAsideSpy([$this->unCours('cours-1')]);
        $repository = new CoursRepositoryCacheAside(
            $base,
            $this->redisMemoire($stockage, $generation),
        );

        $premiereLecture = $repository->paginer(10, 0);
        $secondeLecture = $repository->paginer(10, 0);

        self::assertSame('cours-1', $premiereLecture[0]->id());
        self::assertSame($premiereLecture[0]->id(), $secondeLecture[0]->id());
        self::assertSame(1, $base->appelsPagination);
    }

    public function test_une_ecriture_invalide_pages_et_total_apres_son_succes(): void
    {
        $stockage = [];
        $generation = 0;
        $base = new CoursRepositoryCacheAsideSpy([$this->unCours('cours-1')]);
        $repository = new CoursRepositoryCacheAside(
            $base,
            $this->redisMemoire($stockage, $generation),
        );

        $repository->paginer(10, 0);
        self::assertSame(1, $repository->compter());
        $repository->enregistrer($this->unCours('cours-2'));

        self::assertCount(2, $repository->paginer(10, 0));
        self::assertSame(2, $repository->compter());
        self::assertSame(2, $base->appelsPagination);
        self::assertSame(2, $base->appelsComptage);
    }

    public function test_une_erreur_redis_pendant_la_lecture_ne_fait_pas_repli_silencieux_sur_la_base(): void
    {
        $redis = $this->createStub(ClientInterface::class);
        $redis->method('__call')->willReturnCallback(
            static function (string $commande, array $arguments): never {
                throw new ServerException('Panne Redis simulée.');
            }
        );
        $base = new CoursRepositoryCacheAsideSpy([$this->unCours('cours-1')]);
        $repository = new CoursRepositoryCacheAside($base, $redis);

        try {
            $repository->paginer(10, 0);
            self::fail('La panne Redis doit faire échouer la lecture.');
        } catch (\RuntimeException $erreur) {
            self::assertSame(0, $base->appelsPagination);
            self::assertInstanceOf(ServerException::class, $erreur->getPrevious());
        }
    }

    public function test_une_erreur_redis_a_la_mise_en_cache_ne_retourne_pas_la_page_comme_un_succes(): void
    {
        $redis = $this->createStub(ClientInterface::class);
        $redis->method('__call')->willReturnCallback(
            static function (string $commande, array $arguments): mixed {
                if ($commande === 'get') {
                    return null;
                }
                throw new ServerException('Panne Redis simulée.');
            }
        );
        $base = new CoursRepositoryCacheAsideSpy([$this->unCours('cours-1')]);
        $repository = new CoursRepositoryCacheAside($base, $redis);

        try {
            $repository->paginer(10, 0);
            self::fail('L’échec de mise en cache doit remonter.');
        } catch (\RuntimeException $erreur) {
            self::assertSame(1, $base->appelsPagination);
            self::assertInstanceOf(ServerException::class, $erreur->getPrevious());
        }
    }

    private function unCours(string $id): Cours
    {
        return new Cours(
            $id,
            'Yoga',
            new Capacite(10),
            new \DateTimeImmutable('2026-12-01T10:00:00+01:00'),
        );
    }

    /** @param array<string, string> $stockage */
    private function redisMemoire(array &$stockage, int &$generation): ClientInterface
    {
        $redis = $this->createStub(ClientInterface::class);
        $redis->method('__call')->willReturnCallback(
            static function (string $commande, array $arguments) use (&$stockage, &$generation): mixed {
                if ($commande === 'get') {
                    return $stockage[$arguments[0]] ?? null;
                }
                if ($commande === 'setex') {
                    $stockage[$arguments[0]] = $arguments[2];
                    return 'OK';
                }
                if ($commande === 'incr') {
                    $generation++;
                    $stockage[$arguments[0]] = (string) $generation;
                    return $generation;
                }

                throw new \LogicException("Commande Redis non simulée : $commande");
            }
        );

        return $redis;
    }
}

final class CoursRepositoryCacheAsideSpy implements CoursRepository
{
    /** @var array<string, Cours> */
    private array $cours = [];
    public int $appelsPagination = 0;
    public int $appelsComptage = 0;

    /** @param list<Cours> $cours */
    public function __construct(array $cours = [])
    {
        foreach ($cours as $item) {
            $this->cours[$item->id()] = clone $item;
        }
    }

    public function enregistrer(Cours $cours): void
    {
        $this->cours[$cours->id()] = clone $cours;
    }

    public function parIdentifiant(string $id): ?Cours
    {
        return isset($this->cours[$id]) ? clone $this->cours[$id] : null;
    }

    /** @return list<Cours> */
    public function paginer(int $limit, int $offset): array
    {
        $this->appelsPagination++;
        return array_map(
            static fn (Cours $item): Cours => clone $item,
            array_slice(array_values($this->cours), $offset, $limit),
        );
    }

    public function compter(): int
    {
        $this->appelsComptage++;
        return count($this->cours);
    }
}
