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
use App\Infrastructure\Http\LimiteurDebit;
use App\Infrastructure\Http\LimiteurDebitEnMemoire;
use App\Infrastructure\Http\LimiteurIndisponible;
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
        $this->app = $this->nouvelleApplication();
        $this->requetes = new ServerRequestFactory();
    }

    private function nouvelleApplication(
        int $limite = 1000,
        ?LimiteurDebit $limiteur = null,
    ): App {
        $repository = new CoursRepositoryEnMemoire();
        $generateur = new GenerateurIdentifiantPrevisible();
        $this->publieurPlaceLiberee = new PublieurPlaceLibereeEnMemoire();
        $this->publieurCoursAnnule = new PublieurCoursAnnuleEnMemoire();

        return CreerApplicationHttp::creer(
            new CreerCours($repository, $generateur),
            new ListerCours($repository),
            new ConsulterCours($repository),
            new InscrireParticipant($repository),
            new ConsulterInscription($repository),
            new VerificateurJetonFactice(),
            new DesinscrireParticipant($repository, $generateur, $this->publieurPlaceLiberee),
            new AnnulerCours($repository, $generateur, $this->publieurCoursAnnule),
            $limiteur ?? new LimiteurDebitEnMemoire(),
            $limite,
        );
    }

    private function appelerAvecIp(
        App $app,
        string $methode,
        string $chemin,
        string $ip,
        bool $avecJeton = true,
    ): ResponseInterface {
        $requete = $this->requetes->createServerRequest(
            $methode,
            $chemin,
            ['REMOTE_ADDR' => $ip],
        );
        if ($avecJeton) {
            $requete = $requete->withHeader('Authorization', 'Bearer jeton-test');
        }

        return $app->handle($requete);
    }

    public function test_get_sante_renvoie_200(): void
    {
        $reponse = $this->appeler('GET', '/sante');

        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame(['statut' => 'ok'], $this->json($reponse));
    }

    public function test_limite_api_renvoie_429_problem_details_et_isole_les_ips(): void
    {
        $app = $this->nouvelleApplication(1);

        $premiere = $this->appelerAvecIp($app, 'GET', '/cours', '192.0.2.10');
        $seconde = $this->appelerAvecIp($app, 'GET', '/cours', '192.0.2.10');
        $autreIp = $this->appelerAvecIp($app, 'GET', '/cours', '192.0.2.11');

        self::assertSame(200, $premiere->getStatusCode());
        self::assertSame('1', $premiere->getHeaderLine('RateLimit-Limit'));
        self::assertSame('0', $premiere->getHeaderLine('RateLimit-Remaining'));
        self::assertSame(429, $seconde->getStatusCode());
        self::assertSame('1', $seconde->getHeaderLine('RateLimit-Limit'));
        self::assertSame('0', $seconde->getHeaderLine('RateLimit-Remaining'));
        self::assertGreaterThanOrEqual(1, (int) $seconde->getHeaderLine('Retry-After'));
        self::assertSame('application/problem+json', $seconde->getHeaderLine('Content-Type'));
        self::assertSame(
            'https://exemple.fr/problemes/limite-debit-depassee',
            $this->json($seconde)['type'],
        );
        self::assertSame(200, $autreIp->getStatusCode());
    }

    public function test_erreurs_400_et_401_contiennent_les_entetes_de_quota(): void
    {
        $app = $this->nouvelleApplication(1);

        $nonAuthentifie = $this->appelerAvecIp($app, 'GET', '/cours', '192.0.2.12', false);
        $entreeInvalide = $this->appelerAvecIp($app, 'GET', '/cours?limit=abc', '192.0.2.13');

        self::assertSame(401, $nonAuthentifie->getStatusCode());
        self::assertSame('1', $nonAuthentifie->getHeaderLine('RateLimit-Limit'));
        self::assertSame('0', $nonAuthentifie->getHeaderLine('RateLimit-Remaining'));
        self::assertSame(400, $entreeInvalide->getStatusCode());
        self::assertSame('1', $entreeInvalide->getHeaderLine('RateLimit-Limit'));
        self::assertSame('0', $entreeInvalide->getHeaderLine('RateLimit-Remaining'));
    }

    public function test_routes_techniques_sont_exclues_du_quota(): void
    {
        $app = $this->nouvelleApplication(1);

        $sante = $this->appelerAvecIp($app, 'GET', '/sante', '192.0.2.14', false);
        $documentation = $this->appelerAvecIp($app, 'GET', '/docs', '192.0.2.14');
        $contrat = $this->appelerAvecIp($app, 'GET', '/openapi.yaml', '192.0.2.14');
        $cours = $this->appelerAvecIp($app, 'GET', '/cours', '192.0.2.14');

        foreach ([$sante, $documentation, $contrat] as $reponse) {
            self::assertSame(200, $reponse->getStatusCode());
            self::assertSame('', $reponse->getHeaderLine('RateLimit-Limit'));
        }
        self::assertSame(200, $cours->getStatusCode());
        self::assertSame('0', $cours->getHeaderLine('RateLimit-Remaining'));
    }

    public function test_redis_indisponible_renvoie_503_problem_details(): void
    {
        $limiteur = new class implements LimiteurDebit {
            public function verifier(string $cle, int $limite, int $fenetreSecondes): \App\Infrastructure\Http\DecisionLimiteur
            {
                throw new LimiteurIndisponible('Redis indisponible');
            }
        };
        $app = $this->nouvelleApplication(1, $limiteur);

        $reponse = $this->appelerAvecIp($app, 'GET', '/cours', '192.0.2.15');

        self::assertSame(503, $reponse->getStatusCode());
        self::assertSame('application/problem+json', $reponse->getHeaderLine('Content-Type'));
        self::assertSame(503, $this->json($reponse)['status']);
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

    public function test_get_cours_retourne_un_etag_calcule_sur_les_octets_json_et_no_cache(): void
    {
        $this->unCoursDe(10);

        $reponse = $this->appeler('GET', '/cours');
        $corps = (string) $reponse->getBody();
        $etagAttendu = '"' . hash('sha256', $corps) . '"';

        self::assertSame(200, $reponse->getStatusCode());
        self::assertSame($etagAttendu, $reponse->getHeaderLine('ETag'));
        self::assertSame('no-cache', $reponse->getHeaderLine('Cache-Control'));
    }

    public function test_get_cours_renvoie_304_sans_corps_pour_un_etag_correspondant(): void
    {
        $this->unCoursDe(10);
        $initiale = $this->appeler('GET', '/cours');
        $etag = $initiale->getHeaderLine('ETag');
        $requete = $this->requetes->createServerRequest('GET', '/cours')
            ->withHeader('Authorization', 'Bearer jeton-test')
            ->withHeader('If-None-Match', '"ancien", W/' . $etag);

        $reponse = $this->app->handle($requete);

        self::assertSame(304, $reponse->getStatusCode());
        self::assertSame('', (string) $reponse->getBody());
        self::assertSame($etag, $reponse->getHeaderLine('ETag'));
        self::assertSame('no-cache', $reponse->getHeaderLine('Cache-Control'));
    }

    public function test_get_cours_renvoie_la_nouvelle_representation_si_l_etag_est_perime(): void
    {
        $this->unCoursDe(10);
        $etagPerime = $this->appeler('GET', '/cours')->getHeaderLine('ETag');
        $this->appeler('POST', '/cours', [
            'intitule' => 'Pilates',
            'places' => 8,
            'debut' => '2026-12-02T10:00:00+01:00',
        ]);
        $requete = $this->requetes->createServerRequest('GET', '/cours')
            ->withHeader('Authorization', 'Bearer jeton-test')
            ->withHeader('If-None-Match', $etagPerime);

        $reponse = $this->app->handle($requete);

        self::assertSame(200, $reponse->getStatusCode());
        self::assertNotSame($etagPerime, $reponse->getHeaderLine('ETag'));
        self::assertSame(2, $this->json($reponse)['total']);
        self::assertSame('no-cache', $reponse->getHeaderLine('Cache-Control'));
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
