<?php
namespace Tests\Unit\Infrastructure\Http;

use App\Application\ConsulterCours;
use App\Application\ConsulterInscription;
use App\Application\AnnulerCours;
use App\Application\CreerCours;
use App\Application\DesinscrireParticipant;
use App\Application\InscrireParticipant;
use App\Application\VerificateurJeton;
use App\Application\ListerCours;
use App\Infrastructure\Http\CreerApplicationHttp;
use App\Infrastructure\Memoire\CoursRepositoryEnMemoire;
use App\Infrastructure\Memoire\PublieurPlaceLibereeEnMemoire;
use App\Infrastructure\Memoire\PublieurCoursAnnuleEnMemoire;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Doublures\GenerateurIdentifiantPrevisible;
use Tests\Doublures\VerificateurJetonFactice;

final class RoutesCoursTest extends TestCase
{
    private App $app;
    private ServerRequestFactory $requetes;
    private PublieurPlaceLibereeEnMemoire $publieurPlaceLiberee;
    private PublieurCoursAnnuleEnMemoire $publieurCoursAnnule;

    protected function setUp(): void
    {
        $repository = new CoursRepositoryEnMemoire();
        $generateur = new GenerateurIdentifiantPrevisible();
        $this->publieurPlaceLiberee = new PublieurPlaceLibereeEnMemoire();
        $this->publieurCoursAnnule = new PublieurCoursAnnuleEnMemoire();
        $this->app = CreerApplicationHttp::creer(
            new CreerCours($repository, $generateur),
            new ListerCours($repository),
            new ConsulterCours($repository),
            new InscrireParticipant($repository),
            new ConsulterInscription($repository),
            new VerificateurJetonFactice(),
            new DesinscrireParticipant($repository, $generateur, $this->publieurPlaceLiberee),
            new AnnulerCours($repository, $generateur, $this->publieurCoursAnnule),
        );
        $this->requetes = new ServerRequestFactory();
    }

    public function test_get_sante_renvoie_200(): void
    {
        $reponse = $this->appeler('GET', '/sante');

        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame(['statut' => 'ok'], $this->json($reponse));
    }

    public function test_post_cours_cree_et_renvoie_201_avec_location(): void
    {
        $reponse = $this->appeler('POST', '/cours', [
            'intitule' => 'Yoga',
            'places' => 10,
            'debut' => '2026-12-01T10:00:00+01:00',
        ]);

        $this->assertSame(201, $reponse->getStatusCode());
        $this->assertSame('/cours/cours-1', $reponse->getHeaderLine('Location'));
        $corps = $this->json($reponse);
        $this->assertSame('cours-1', $corps['id']);
        $this->assertSame('Yoga', $corps['intitule']);
        $this->assertSame(10, $corps['places']);
        $this->assertSame(0, $corps['nombreInscrits']);
        $this->assertSame(10, $corps['placesRestantes']);
        $this->assertSame('actif', $corps['statut']);
    }

    public function test_get_cours_liste_paginee_renvoie_200(): void
    {
        $this->appeler('POST', '/cours', [
            'intitule' => 'Yoga',
            'places' => 10,
            'debut' => '2026-12-01T10:00:00+01:00',
        ]);

        $reponse = $this->appeler('GET', '/cours?limit=20&offset=0');

        $this->assertSame(200, $reponse->getStatusCode());
        $corps = $this->json($reponse);
        $this->assertSame(1, $corps['total']);
        $this->assertSame(20, $corps['limit']);
        $this->assertSame(0, $corps['offset']);
        $this->assertCount(1, $corps['items']);
        $this->assertSame('cours-1', $corps['items'][0]['id']);
    }

    public function test_get_cours_par_id_renvoie_200(): void
    {
        $this->appeler('POST', '/cours', [
            'intitule' => 'Yoga',
            'places' => 10,
            'debut' => '2026-12-01T10:00:00+01:00',
        ]);

        $reponse = $this->appeler('GET', '/cours/cours-1');

        $this->assertSame(200, $reponse->getStatusCode());
        $corps = $this->json($reponse);
        $this->assertSame('cours-1', $corps['id']);
        $this->assertSame('Yoga', $corps['intitule']);
    }

    public function test_admin_peut_annuler_un_cours_et_publier_levenement(): void
    {
        $this->unCoursDe(1);
        $this->appeler('POST', '/cours/cours-1/inscriptions', ['participantId' => self::ALICE]);

        $reponse = $this->appeler('DELETE', '/cours/cours-1');

        self::assertSame(204, $reponse->getStatusCode());
        self::assertCount(1, $this->publieurCoursAnnule->evenementsPublies());
        self::assertSame([self::ALICE], $this->publieurCoursAnnule->evenementsPublies()[0]->inscritsIds);
        $cours = $this->appeler('GET', '/cours/cours-1');
        self::assertSame('annule', $this->json($cours)['statut']);
    }

    public function test_un_cours_annule_refuse_une_nouvelle_inscription(): void
    {
        $this->unCoursDe(1);
        $this->appeler('DELETE', '/cours/cours-1');

        $reponse = $this->appeler(
            'POST',
            '/cours/cours-1/inscriptions',
            ['participantId' => self::ALICE],
        );

        self::assertSame(409, $reponse->getStatusCode());
        self::assertSame(
            'https://exemple.fr/problemes/cours-annule',
            $this->json($reponse)['type'],
        );
        self::assertCount(0, $this->publieurPlaceLiberee->evenementsPublies());
    }

    private const ALICE = '11111111-1111-4111-8111-111111111111';
    private const BOB = '22222222-2222-4222-8222-222222222222';

    private function unCoursDe(int $places): void
    {
        $this->appeler('POST', '/cours', [
            'intitule' => 'Yoga',
            'places' => $places,
            'debut' => '2026-12-01T10:00:00+01:00',
        ]);
    }

    public function test_post_inscription_cree_et_renvoie_201_avec_location(): void
    {
        $this->unCoursDe(10);

        $reponse = $this->appeler('POST', '/cours/cours-1/inscriptions', ['participantId' => self::ALICE]);

        $this->assertSame(201, $reponse->getStatusCode());
        $this->assertSame('/cours/cours-1/inscriptions/' . self::ALICE, $reponse->getHeaderLine('Location'));
        $this->assertSame(['participantId' => self::ALICE, 'statut' => 'inscrit'], $this->json($reponse));
    }

    public function test_post_inscription_au_dela_de_la_capacite_renvoie_201_en_liste_attente(): void
    {
        $this->unCoursDe(1);
        $this->appeler('POST', '/cours/cours-1/inscriptions', ['participantId' => self::ALICE]);

        $reponse = $this->appeler('POST', '/cours/cours-1/inscriptions', ['participantId' => self::BOB]);

        $this->assertSame(201, $reponse->getStatusCode());
        $this->assertSame(['participantId' => self::BOB, 'statut' => 'en_liste_attente'], $this->json($reponse));
    }

    public function test_get_inscription_en_liste_attente_donne_la_position(): void
    {
        $this->unCoursDe(1);
        $this->appeler('POST', '/cours/cours-1/inscriptions', ['participantId' => self::ALICE]);
        $this->appeler('POST', '/cours/cours-1/inscriptions', ['participantId' => self::BOB]);

        $reponse = $this->appeler('GET', '/cours/cours-1/inscriptions/' . self::BOB);

        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame(
            ['participantId' => self::BOB, 'statut' => 'en_liste_attente', 'position' => 1],
            $this->json($reponse)
        );
    }

    public function test_le_location_de_l_inscription_designe_une_ressource_consultable(): void
    {
        $this->unCoursDe(10);
        $creation = $this->appeler('POST', '/cours/cours-1/inscriptions', ['participantId' => self::ALICE]);

        $reponse = $this->appeler('GET', $creation->getHeaderLine('Location'));

        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame(
            ['participantId' => self::ALICE, 'statut' => 'inscrit', 'position' => null],
            $this->json($reponse)
        );
    }

    public function test_get_inscription_d_un_participant_absent_renvoie_404(): void
    {
        $this->unCoursDe(10);

        $reponse = $this->appeler('GET', '/cours/cours-1/inscriptions/' . self::ALICE);

        $this->assertSame(404, $reponse->getStatusCode());
        $this->assertSame('application/problem+json', $reponse->getHeaderLine('Content-Type'));
    }

    public function test_delete_inscription_libere_la_place_et_publie_le_premier_de_la_liste(): void
    {
        $this->unCoursDe(1);
        $this->appeler('POST', '/cours/cours-1/inscriptions', ['participantId' => self::ALICE]);
        $this->appeler('POST', '/cours/cours-1/inscriptions', ['participantId' => self::BOB]);

        $reponse = $this->appeler('DELETE', '/cours/cours-1/inscriptions/' . self::ALICE);

        self::assertSame(204, $reponse->getStatusCode());
        self::assertSame('', (string) $reponse->getBody());
        $evenements = $this->publieurPlaceLiberee->evenementsPublies();
        self::assertCount(1, $evenements);
        self::assertSame(self::ALICE, $evenements[0]->participantLibereId);
        self::assertSame(self::BOB, $evenements[0]->premierEnAttenteId);
    }

    public function test_un_membre_peut_annuler_sa_propre_inscription(): void
    {
        $repository = new CoursRepositoryEnMemoire();
        $generateur = new GenerateurIdentifiantPrevisible();
        $publieur = new PublieurPlaceLibereeEnMemoire();
        $cours = new \App\Domain\Cours(
            'cours-1',
            'Yoga',
            new \App\Domain\Capacite(1),
            new \DateTimeImmutable('2026-12-01T10:00:00+00:00'),
        );
        $cours->inscrire(self::ALICE);
        $repository->enregistrer($cours);
        $membre = new class(self::ALICE) implements VerificateurJeton {
            public function __construct(private string $id)
            {
            }

            public function verifier(string $jeton): object
            {
                return (object) ['sub' => $this->id, 'role' => 'membre'];
            }
        };
        $app = CreerApplicationHttp::creer(
            new CreerCours($repository, $generateur),
            new ListerCours($repository),
            new ConsulterCours($repository),
            new InscrireParticipant($repository),
            new ConsulterInscription($repository),
            $membre,
            new DesinscrireParticipant($repository, $generateur, $publieur),
        );
        $requete = $this->requetes->createServerRequest('DELETE', '/cours/cours-1/inscriptions/' . self::ALICE)
            ->withHeader('Authorization', 'Bearer jeton-test');

        $reponse = $app->handle($requete);

        self::assertSame(204, $reponse->getStatusCode());
        self::assertCount(1, $publieur->evenementsPublies());
    }

    public function test_un_membre_ne_peut_pas_annuler_l_inscription_d_un_autre(): void
    {
        $repository = new CoursRepositoryEnMemoire();
        $generateur = new GenerateurIdentifiantPrevisible();
        $publieur = new PublieurPlaceLibereeEnMemoire();
        $cours = new \App\Domain\Cours(
            'cours-1',
            'Yoga',
            new \App\Domain\Capacite(1),
            new \DateTimeImmutable('2026-12-01T10:00:00+00:00'),
        );
        $cours->inscrire(self::ALICE);
        $cours->inscrire(self::BOB);
        $repository->enregistrer($cours);
        $membre = new class(self::ALICE) implements VerificateurJeton {
            public function __construct(private string $id)
            {
            }

            public function verifier(string $jeton): object
            {
                return (object) ['sub' => $this->id, 'role' => 'membre'];
            }
        };
        $app = CreerApplicationHttp::creer(
            new CreerCours($repository, $generateur),
            new ListerCours($repository),
            new ConsulterCours($repository),
            new InscrireParticipant($repository),
            new ConsulterInscription($repository),
            $membre,
            new DesinscrireParticipant($repository, $generateur, $publieur),
        );
        $requete = $this->requetes->createServerRequest('DELETE', '/cours/cours-1/inscriptions/' . self::BOB)
            ->withHeader('Authorization', 'Bearer jeton-test');

        $reponse = $app->handle($requete);

        self::assertSame(403, $reponse->getStatusCode());
        self::assertCount(0, $publieur->evenementsPublies());
    }

    /** @param array<string, mixed>|null $corps */
    private function appeler(string $methode, string $chemin, ?array $corps = null): ResponseInterface
    {
        $requete = $this->requetes->createServerRequest($methode, $chemin)
            ->withHeader('Authorization', 'Bearer jeton-test');
        if ($corps !== null) {
            $requete = $requete
                ->withHeader('Content-Type', 'application/json')
                ->withParsedBody($corps);
        }

        return $this->app->handle($requete);
    }

    public function test_sans_jeton_renvoie_401(): void
    {
        $requete = $this->requetes->createServerRequest('GET', '/cours');
        $reponse = $this->app->handle($requete);

        $this->assertSame(401, $reponse->getStatusCode());
        $this->assertSame('Bearer', $reponse->getHeaderLine('WWW-Authenticate'));
        $this->assertSame('application/problem+json', $reponse->getHeaderLine('Content-Type'));
    }

    public function test_membre_ne_peut_pas_creer_un_cours_403(): void
    {
        $repository = new CoursRepositoryEnMemoire();
        $membre = new class implements \App\Application\VerificateurJeton {
            public function verifier(string $jeton): object
            {
                return (object) ['sub' => 'u1', 'role' => 'membre'];
            }
        };
        $generateur = new GenerateurIdentifiantPrevisible();
        $app = CreerApplicationHttp::creer(
            new CreerCours($repository, $generateur),
            new ListerCours($repository),
            new ConsulterCours($repository),
            new InscrireParticipant($repository),
            new ConsulterInscription($repository),
            $membre,
        );

        $requete = $this->requetes->createServerRequest('POST', '/cours')
            ->withHeader('Authorization', 'Bearer jeton-test')
            ->withHeader('Content-Type', 'application/json')
            ->withParsedBody([
                'intitule' => 'Yoga',
                'places' => 10,
                'debut' => '2026-12-01T10:00:00+01:00',
            ]);

        $reponse = $app->handle($requete);

        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame('application/problem+json', $reponse->getHeaderLine('Content-Type'));
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $reponse): array
    {
        return json_decode((string) $reponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
