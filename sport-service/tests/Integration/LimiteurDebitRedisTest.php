<?php
namespace Tests\Integration;

use App\Infrastructure\Redis\LimiteurDebitRedis;
use PHPUnit\Framework\TestCase;
use Predis\Client;

final class LimiteurDebitRedisTest extends TestCase
{
    private ?Client $redisA = null;
    private ?Client $redisB = null;

    protected function setUp(): void
    {
        $url = getenv('REDIS_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('Définir REDIS_URL pour lancer ce test.');
        }

        $this->redisA = new Client($url);
        $this->redisB = new Client($url);
    }

    protected function tearDown(): void
    {
        $this->redisA?->disconnect();
        $this->redisB?->disconnect();
    }

    public function test_deux_adapters_partagent_atomiquement_le_compteur_redis(): void
    {
        $cle = 'test:' . bin2hex(random_bytes(16));
        $limiteurA = new LimiteurDebitRedis($this->redisA);
        $limiteurB = new LimiteurDebitRedis($this->redisB);

        $premiere = $limiteurA->verifier($cle, 1, 60);
        $seconde = $limiteurB->verifier($cle, 1, 60);

        self::assertTrue($premiere->autorisee);
        self::assertFalse($seconde->autorisee);
        self::assertSame(0, $seconde->restantes);
        self::assertGreaterThanOrEqual(1, $seconde->retryApres);
    }
}
