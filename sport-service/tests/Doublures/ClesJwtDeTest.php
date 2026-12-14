<?php
namespace Tests\Doublures;

use Firebase\JWT\JWT;

final class ClesJwtDeTest
{
    public readonly string $cheminJwks;
    public readonly string $issuer;
    public readonly string $audience;
    public readonly string $kid;

    private string $privee;
    private string $jwksJson;

    public function __construct(
        string $issuer = 'http://auth-test',
        string $audience = 'sport-service',
        string $kid = 'test-key',
    ) {
        $this->issuer = $issuer;
        $this->audience = $audience;
        $this->kid = $kid;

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
                'kid' => $kid,
                'use' => 'sig',
                'alg' => 'RS256',
                'n' => self::base64Url($details['rsa']['n']),
                'e' => self::base64Url($details['rsa']['e']),
            ]],
        ];

        $this->jwksJson = json_encode($jwks, JSON_THROW_ON_ERROR);
        $this->cheminJwks = tempnam(sys_get_temp_dir(), 'jwks') . '.json';
        file_put_contents($this->cheminJwks, $this->jwksJson);
    }

    public function publierJwksVers(string $chemin): void
    {
        file_put_contents($chemin, $this->jwksJson);
    }

    public function jetonHs256AvecClePublique(string $sub, string $role): string
    {
        $publique = openssl_pkey_get_details(openssl_pkey_get_private($this->privee))['key'];
        $maintenant = time();

        return JWT::encode(
            ['sub' => $sub, 'role' => $role, 'iss' => $this->issuer, 'aud' => $this->audience,
             'iat' => $maintenant, 'exp' => $maintenant + 3600],
            $publique,
            'HS256',
            $this->kid,
        );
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

        return JWT::encode($payload, $this->privee, 'RS256', $this->kid);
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
