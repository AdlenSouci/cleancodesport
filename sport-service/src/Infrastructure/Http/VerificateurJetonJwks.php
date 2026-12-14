<?php
namespace App\Infrastructure\Http;

use App\Application\NonAuthentifie;
use App\Application\VerificateurJeton;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Throwable;

final class VerificateurJetonJwks implements VerificateurJeton
{
    private string $cheminCache;

    public function __construct(
        private string $jwksUrl,
        private string $issuer,
        private string $audience,
        ?string $cheminCache = null,
        private int $ttlSecondes = 300,
        private int $intervalleRechargementForce = 10,
    ) {
        $this->cheminCache = $cheminCache
            ?? sys_get_temp_dir() . '/sport-service-jwks-' . md5($jwksUrl) . '.json';
    }

    public function verifier(string $jeton): object
    {
        try {
            $cles = $this->cles();
            $kid = $this->kidDe($jeton);
            if ($kid !== null && !isset($cles[$kid]) && $this->rechargementForceAutorise()) {
                $cles = $this->cles(forcer: true);
            }

            $payload = JWT::decode($jeton, $cles);

            if (($payload->iss ?? null) !== $this->issuer) {
                throw new NonAuthentifie('Émetteur invalide');
            }

            $aud = $payload->aud ?? null;
            $audOk = $aud === $this->audience
                || (is_array($aud) && in_array($this->audience, $aud, true));
            if (!$audOk) {
                throw new NonAuthentifie('Audience invalide');
            }

            return $payload;
        } catch (NonAuthentifie $e) {
            throw $e;
        } catch (Throwable) {
            throw new NonAuthentifie('Jeton manquant ou invalide');
        }
    }

    private function cles(bool $forcer = false): array
    {
        $brut = null;
        if (!$forcer && is_file($this->cheminCache) && time() - filemtime($this->cheminCache) < $this->ttlSecondes) {
            $brut = @file_get_contents($this->cheminCache) ?: null;
        }

        if ($brut === null) {
            $brut = @file_get_contents($this->jwksUrl);
            if ($brut === false) {
                throw new NonAuthentifie('JWKS indisponible');
            }
            $this->ecrireCache($brut);
        }

        /** @var array{keys?: list<array<string, mixed>>} $jwks */
        $jwks = json_decode($brut, true, 512, JSON_THROW_ON_ERROR);

        return JWK::parseKeySet($jwks);
    }


    private function ecrireCache(string $contenu): void
    {
        $temporaire = $this->cheminCache . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($temporaire, $contenu) !== false) {
            @rename($temporaire, $this->cheminCache);
        }
    }

    private function rechargementForceAutorise(): bool
    {
        return !is_file($this->cheminCache)
            || time() - filemtime($this->cheminCache) >= $this->intervalleRechargementForce;
    }

    private function kidDe(string $jeton): ?string
    {
        $entete = explode('.', $jeton)[0] ?? '';
        $donnees = json_decode((string) JWT::urlsafeB64Decode($entete));

        return is_object($donnees) && isset($donnees->kid) && is_string($donnees->kid) ? $donnees->kid : null;
    }
}
