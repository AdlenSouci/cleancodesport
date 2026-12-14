<?php
namespace Tests\Doublures;

use Firebase\JWT\JWT;

/** Paire RSA générée via OpenSSL + JWKS fichier local (sans auth-service). */
final class ClesJwtDeTest
{
    public readonly string $cheminJwks;
    public readonly string $issuer;
    public readonly string $audience;

    private string $privee;

    public function __construct(
        string $issuer = 'http://auth-test',
        string $audience = 'sport-service',
    ) {
        $this->issuer = $issuer;
        $this->audience = $audience;

        $configOpenssl = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'config' => dirname(__DIR__) . '/fixtures/openssl.cnf',
        ];

        $ressource = openssl_pkey_new($configOpenssl);
        if ($ressource === false) {
            $erreurs = [];
            while ($e = openssl_error_string()) {
                $erreurs[] = $e;
            }
            throw new \RuntimeException('openssl_pkey_new a échoué : ' . implode(' | ', $erreurs));
        }

        $privee = '';
        if (!openssl_pkey_export($ressource, $privee, null, $configOpenssl)) {
            throw new \RuntimeException('openssl_pkey_export a échoué');
        }
        $this->privee = $privee;

        $details = openssl_pkey_get_details($ressource);
        if ($details === false || !isset($details['rsa']['n'], $details['rsa']['e'])) {
            throw new \RuntimeException('Détails RSA indisponibles');
        }

        $jwks = [
            'keys' => [[
                'kty' => 'RSA',
                'kid' => 'test-key',
                'use' => 'sig',
                'alg' => 'RS256',
                'n' => self::base64Url($details['rsa']['n']),
                'e' => self::base64Url($details['rsa']['e']),
            ]],
        ];

        $this->cheminJwks = tempnam(sys_get_temp_dir(), 'jwks') . '.json';
        file_put_contents($this->cheminJwks, json_encode($jwks, JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $claimsExtra */
    public function jeton(string $sub, string $role, array $claimsExtra = []): string
    {
        $maintenant = time();
        $payload = array_merge([
            'sub' => $sub,
            'role' => $role,
            'iss' => $this->issuer,
            'aud' => $this->audience,
            'iat' => $maintenant,
            'exp' => $maintenant + 3600,
        ], $claimsExtra);

        return JWT::encode($payload, $this->privee, 'RS256', 'test-key');
    }

    public function __destruct()
    {
        if (is_file($this->cheminJwks)) {
            @unlink($this->cheminJwks);
        }
    }

    private static function base64Url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }
}
