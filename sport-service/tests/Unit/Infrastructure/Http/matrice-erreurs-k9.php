<?php
namespace Tests\Unit\Infrastructure\Http;

use App\Application\ConsulterCours;
use App\Application\ConsulterInscription;
use App\Application\CoursRepository;
use App\Application\CreerCours;
use App\Application\InscrireParticipant;
use App\Application\ListerCours;
use App\Domain\Cours;
use App\Infrastructure\Http\CreerApplicationHttp;
use App\Infrastructure\Memoire\CoursRepositoryEnMemoire;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Doublures\GenerateurIdentifiantPrevisible;

/** Tests de la matrice d'erreurs (fichier exigé par le TP). */
class MatriceErreursK9 extends TestCase
{
    private const ALICE = '11111111-1111-4111-8111-111111111111';
    private const TYPE_BASE = 'https://exemple.fr/problemes/';

    private App $app;
    private ServerRequestFactory $requetes;

    protected function setUp(): void
    {
        $repository = new CoursRepositoryEnMemoire();
        $this->app = $this->construireApp($repository);
        $this->requetes = new ServerRequestFactory();
    }

    public function test_400_places_en_chaine_avec_detail_par_champ(): void
    {
        $reponse = $this->appeler('POST', '/cours', [
            'intitule' => 'Yoga',
            'places' => 'dix',
            'debut' => '2026-12-01T10:00:00+01:00',
        ]);

        $this->assertSame(400, $reponse->getStatusCode());
        $this->assertSame('application/problem+json', $reponse->getHeaderLine('Content-Type'));
        $corps = $this->json($reponse);
        $this->assertSame(self::TYPE_BASE . 'entree-invalide', $corps['type']);
        $this->assertNotEmpty($corps['erreurs']);
    }

    public function test_404_cours_inconnu(): void
    {
        $reponse = $this->appeler('GET', '/cours/inconnu-999');

        $this->assertSame(404, $reponse->getStatusCode());
        $this->assertSame('application/problem+json', $reponse->getHeaderLine('Content-Type'));
        $corps = $this->json($reponse);
        $this->assertSame(self::TYPE_BASE . 'cours-introuvable', $corps['type']);
    }

    public function test_409_participant_deja_inscrit(): void
    {
        $this->appeler('POST', '/cours', [
            'intitule' => 'Yoga',
            'places' => 10,
            'debut' => '2026-12-01T10:00:00+01:00',
        ]);
        $this->appeler('POST', '/cours/cours-1/inscriptions', ['participantId' => self::ALICE]);

        $reponse = $this->appeler('POST', '/cours/cours-1/inscriptions', ['participantId' => self::ALICE]);

        $this->assertSame(409, $reponse->getStatusCode());
        $corps = $this->json($reponse);
        $this->assertSame(self::TYPE_BASE . 'participant-deja-inscrit', $corps['type']);
    }

    public function test_422_capacite_invalide(): void
    {
        $reponse = $this->appeler('POST', '/cours', [
            'intitule' => 'Yoga',
            'places' => 0,
            'debut' => '2026-12-01T10:00:00+01:00',
        ]);

        $this->assertSame(422, $reponse->getStatusCode());
        $corps = $this->json($reponse);
        $this->assertSame(self::TYPE_BASE . 'capacite-invalide', $corps['type']);
    }

    public function test_500_sans_detail_interne(): void
    {
        $app = $this->construireApp(new CoursRepositoryPlante());
        $requete = $this->requetes->createServerRequest('POST', '/cours')
            ->withHeader('Content-Type', 'application/json')
            ->withParsedBody([
                'intitule' => 'Yoga',
                'places' => 10,
                'debut' => '2026-12-01T10:00:00+01:00',
            ]);

        $reponse = $app->handle($requete);

        $this->assertSame(500, $reponse->getStatusCode());
        $corps = $this->json($reponse);
        $this->assertSame(self::TYPE_BASE . 'erreur-interne', $corps['type']);
        $this->assertSame('Erreur interne', $corps['title']);
        $this->assertStringNotContainsString('simul', json_encode($corps));
    }

    private function construireApp(CoursRepository $repository): App
    {
        $gen = new GenerateurIdentifiantPrevisible();
        return CreerApplicationHttp::creer(
            new CreerCours($repository, $gen),
            new ListerCours($repository),
            new ConsulterCours($repository),
            new InscrireParticipant($repository),
            new ConsulterInscription($repository),
        );
    }

    /** @param array<string, mixed>|null $corps */
    private function appeler(string $methode, string $chemin, ?array $corps = null): ResponseInterface
    {
        $requete = $this->requetes->createServerRequest($methode, $chemin);
        if ($corps !== null) {
            $requete = $requete
                ->withHeader('Content-Type', 'application/json')
                ->withParsedBody($corps);
        }

        return $this->app->handle($requete);
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $reponse): array
    {
        return json_decode((string) $reponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}

/** Repository de test : plante à l'enregistrement pour provoquer un 500. */
final class CoursRepositoryPlante implements CoursRepository
{
    public function enregistrer(Cours $cours): void
    {
        throw new \RuntimeException('erreur interne simulee');
    }

    public function parIdentifiant(string $id): ?Cours
    {
        return null;
    }

    public function paginer(int $limit, int $offset): array
    {
        return [];
    }

    public function compter(): int
    {
        return 0;
    }
}