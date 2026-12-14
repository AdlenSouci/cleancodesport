<?php
namespace Tests\Unit\Infrastructure\Http;

use App\Application\ConsulterCours;
use App\Application\ConsulterInscription;
use App\Application\CreerCours;
use App\Application\InscrireParticipant;
use App\Application\ListerCours;
use App\Infrastructure\Http\CreerApplicationHttp;
use App\Infrastructure\Http\VerificateurJetonJwks;
use App\Infrastructure\Memoire\CoursRepositoryEnMemoire;
use App\Infrastructure\Memoire\PublieurInscriptionEnregistreeEnMemoire;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Doublures\ClesJwtDeTest;
use Tests\Doublures\GenerateurIdentifiantPrevisible;

final class AuthentificationJwtSigneTest extends TestCase
{
    private ClesJwtDeTest $cles;
    private \Slim\App $app;
    private ServerRequestFactory $requetes;

    protected function setUp(): void
    {
        $this->cles = new ClesJwtDeTest();
        $repository = new CoursRepositoryEnMemoire();
        $generateur = new GenerateurIdentifiantPrevisible();
        $verificateur = new VerificateurJetonJwks(
            $this->cles->cheminJwks,
            $this->cles->issuer,
            $this->cles->audience,
        );
        $this->app = CreerApplicationHttp::creer(
            new CreerCours($repository, $generateur),
            new ListerCours($repository),
            new ConsulterCours($repository),
            new InscrireParticipant($repository, $generateur, new PublieurInscriptionEnregistreeEnMemoire()),
            new ConsulterInscription($repository),
            $verificateur,
        );
        $this->requetes = new ServerRequestFactory();
    }

    public function test_jeton_rs256_valide_autorise_la_lecture(): void
    {
        $jeton = $this->cles->jeton('user-1', 'membre');
        $requete = $this->requetes->createServerRequest('GET', '/cours')
            ->withHeader('Authorization', 'Bearer ' . $jeton);

        $reponse = $this->app->handle($requete);

        $this->assertSame(200, $reponse->getStatusCode());
    }

    public function test_jeton_invalide_renvoie_401_avec_www_authenticate(): void
    {
        $requete = $this->requetes->createServerRequest('GET', '/cours')
            ->withHeader('Authorization', 'Bearer pas-un-jwt');

        $reponse = $this->app->handle($requete);

        $this->assertSame(401, $reponse->getStatusCode());
        $this->assertSame('Bearer', $reponse->getHeaderLine('WWW-Authenticate'));
        $this->assertSame('application/problem+json', $reponse->getHeaderLine('Content-Type'));
    }

    public function test_jeton_expire_renvoie_401(): void
    {
        $jeton = $this->cles->jeton('user-1', 'membre', ['iat' => time() - 3600, 'exp' => time() - 60]);

        $reponse = $this->app->handle(
            $this->requetes->createServerRequest('GET', '/cours')->withHeader('Authorization', 'Bearer ' . $jeton)
        );

        $this->assertSame(401, $reponse->getStatusCode());
        $this->assertSame('Bearer', $reponse->getHeaderLine('WWW-Authenticate'));
    }

    public function test_mauvaise_audience_renvoie_401(): void
    {
        $jeton = $this->cles->jeton('user-1', 'membre', ['aud' => 'un-autre-service']);

        $reponse = $this->app->handle(
            $this->requetes->createServerRequest('GET', '/cours')->withHeader('Authorization', 'Bearer ' . $jeton)
        );

        $this->assertSame(401, $reponse->getStatusCode());
    }

    public function test_jeton_signe_par_une_autre_cle_renvoie_401(): void
    {
        $autre = new ClesJwtDeTest(kid: $this->cles->kid);
        $jeton = $autre->jeton('user-1', 'admin');

        $reponse = $this->app->handle(
            $this->requetes->createServerRequest('GET', '/cours')->withHeader('Authorization', 'Bearer ' . $jeton)
        );

        $this->assertSame(401, $reponse->getStatusCode());
    }

    public function test_jeton_annoncant_un_autre_algorithme_renvoie_401(): void
    {
        $jeton = $this->cles->jetonHs256AvecClePublique('user-1', 'admin');

        $reponse = $this->app->handle(
            $this->requetes->createServerRequest('GET', '/cours')->withHeader('Authorization', 'Bearer ' . $jeton)
        );

        $this->assertSame(401, $reponse->getStatusCode());
    }

    public function test_admin_signe_peut_creer_un_cours(): void
    {
        $jeton = $this->cles->jeton('admin-1', 'admin');
        $requete = $this->requetes->createServerRequest('POST', '/cours')
            ->withHeader('Authorization', 'Bearer ' . $jeton)
            ->withHeader('Content-Type', 'application/json')
            ->withParsedBody([
                'intitule' => 'Yoga',
                'places' => 10,
                'debut' => '2026-12-01T10:00:00+01:00',
            ]);

        $reponse = $this->app->handle($requete);

        $this->assertSame(201, $reponse->getStatusCode());
    }

    public function test_membre_signe_ne_peut_pas_creer_un_cours(): void
    {
        $jeton = $this->cles->jeton('user-1', 'membre');
        $requete = $this->requetes->createServerRequest('POST', '/cours')
            ->withHeader('Authorization', 'Bearer ' . $jeton)
            ->withHeader('Content-Type', 'application/json')
            ->withParsedBody([
                'intitule' => 'Yoga',
                'places' => 10,
                'debut' => '2026-12-01T10:00:00+01:00',
            ]);

        $reponse = $this->app->handle($requete);

        $this->assertSame(403, $reponse->getStatusCode());
    }
}
