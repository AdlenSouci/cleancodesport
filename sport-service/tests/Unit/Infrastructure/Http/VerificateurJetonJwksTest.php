<?php
namespace Tests\Unit\Infrastructure\Http;

use App\Application\NonAuthentifie;
use App\Infrastructure\Http\VerificateurJetonJwks;
use PHPUnit\Framework\TestCase;
use Tests\Doublures\ClesJwtDeTest;

// Le serveur PHP repart de zéro à chaque requête : chaque requête crée un NOUVEAU vérificateur.
// Ces tests simulent donc plusieurs requêtes par plusieurs instances partageant le même fichier de cache.
final class VerificateurJetonJwksTest extends TestCase
{
    private string $source; // ce que publie l'auth-service
    private string $cache;  // le cache partagé entre les requêtes

    protected function setUp(): void
    {
        $this->source = tempnam(sys_get_temp_dir(), 'jwks-source') . '.json';
        $this->cache = tempnam(sys_get_temp_dir(), 'jwks-cache') . '.json';
        @unlink($this->cache); // le cache n'existe pas encore
    }

    protected function tearDown(): void
    {
        @unlink($this->source);
        @unlink($this->cache);
    }

    private function verificateur(ClesJwtDeTest $cles): VerificateurJetonJwks
    {
        return new VerificateurJetonJwks($this->source, $cles->issuer, $cles->audience, $this->cache, 300, 0);
    }

    public function test_le_jwks_n_est_pas_relu_a_chaque_requete(): void
    {
        $cles = new ClesJwtDeTest();
        $cles->publierJwksVers($this->source);
        $this->verificateur($cles)->verifier($cles->jeton('u-1', 'membre')); // 1re requête : lit le JWKS

        unlink($this->source); // l'auth-service ne répond plus

        // 2e requête, nouvelle instance : elle doit vérifier depuis le cache, sans rappeler l'auth-service
        $claims = $this->verificateur($cles)->verifier($cles->jeton('u-1', 'membre'));
        $this->assertSame('u-1', $claims->sub);
    }

    public function test_un_kid_inconnu_recharge_le_jwks(): void
    {
        $avant = new ClesJwtDeTest(kid: 'cle-avant');
        $avant->publierJwksVers($this->source);
        $this->verificateur($avant)->verifier($avant->jeton('u-1', 'membre')); // cache : cle-avant

        // L'auth-service redémarre : nouvelle paire, nouveau kid
        $apres = new ClesJwtDeTest(kid: 'cle-apres');
        $apres->publierJwksVers($this->source);

        $claims = $this->verificateur($apres)->verifier($apres->jeton('u-2', 'membre'));
        $this->assertSame('u-2', $claims->sub);
    }

    public function test_un_kid_inconnu_ne_recharge_pas_plus_d_une_fois_par_intervalle(): void
    {
        $cles = new ClesJwtDeTest();
        $cles->publierJwksVers($this->source);
        // intervalle de 60 s entre deux rechargements forcés
        $verificateur = new VerificateurJetonJwks($this->source, $cles->issuer, $cles->audience, $this->cache, 300, 60);
        $verificateur->verifier($cles->jeton('u-1', 'membre'));

        $inconnue = new ClesJwtDeTest(kid: 'cle-inconnue');
        unlink($this->source); // si le vérificateur rappelait l'auth-service, il le saurait

        // un attaquant qui envoie des kid inventés ne doit pas faire rappeler l'auth-service à chaque requête
        $this->expectException(NonAuthentifie::class);
        $verificateur->verifier($inconnue->jeton('u-1', 'membre'));
    }
}
