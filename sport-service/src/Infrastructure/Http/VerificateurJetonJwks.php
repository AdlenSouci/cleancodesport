<?php
namespace App\Infrastructure\Http;

use App\Application\NonAuthentifie;
use App\Application\VerificateurJeton;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Throwable;

final class VerificateurJetonJwks implements VerificateurJeton
{
    private const TTL_SECONDES = 300;

    /** @var array<string, mixed>|null */
    private ?array $cles = null;
    private int $expireA = 0;

    public function __construct(
        private string $jwksUrl,
        private string $issuer,
        private string $audience,
        private int $ttlSecondes = self::TTL_SECONDES,
    ) {
    }

    public function verifier(string $jeton): object
    {
        try {
            $cles = $this->cles();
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

    /** @return array<string, mixed> */
    private function cles(): array
    {
        if ($this->cles !== null && time() < $this->expireA) {
            return $this->cles;
        }

        $brut = @file_get_contents($this->jwksUrl);
        if ($brut === false) {
            throw new NonAuthentifie('JWKS indisponible');
        }

        /** @var array{keys?: list<array<string, mixed>>} $jwks */
        $jwks = json_decode($brut, true, 512, JSON_THROW_ON_ERROR);
        $this->cles = JWK::parseKeySet($jwks);
        $this->expireA = time() + $this->ttlSecondes;

        return $this->cles;
    }
}
