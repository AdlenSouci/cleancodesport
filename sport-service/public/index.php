<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Application\ConsulterCours;
use App\Application\ConsulterInscription;
use App\Application\AnnulerCours;
use App\Application\CreerCours;
use App\Application\DesinscrireParticipant;
use App\Application\InscrireParticipant;
use App\Application\ListerCours;
use App\Infrastructure\Http\CreerApplicationHttp;
use App\Infrastructure\Http\VerificateurJetonJwks;
use App\Infrastructure\Http\LimiteurDebitMiddleware;
use App\Infrastructure\Redis\LimiteurDebitRedis;
use App\Infrastructure\Postgres\CoursRepositoryCacheAside;
use App\Infrastructure\RabbitMq\PublieurPlaceLibereeRabbitMq;
use App\Infrastructure\RabbitMq\PublieurCoursAnnuleRabbitMq;
use App\Infrastructure\Postgres\CoursRepositoryPostgres;
use App\Infrastructure\Uuid\GenerateurUuid;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use Predis\Client as RedisClient;

$limiteApiBrute = getenv('RATE_LIMIT_API_MAX');
$limiteApi = $limiteApiBrute === false
    ? LimiteurDebitMiddleware::LIMITE_PAR_DEFAUT
    : filter_var($limiteApiBrute, FILTER_VALIDATE_INT);
if ($limiteApi === false || $limiteApi < 1) {
    throw new RuntimeException('RATE_LIMIT_API_MAX doit être un entier positif');
}

$cacheActiveBrut = getenv('CACHE_ENABLED');
$cacheActive = filter_var(
    $cacheActiveBrut === false ? 'true' : $cacheActiveBrut,
    FILTER_VALIDATE_BOOLEAN,
    FILTER_NULL_ON_FAILURE,
);
if ($cacheActive === null) {
    throw new RuntimeException('CACHE_ENABLED doit être un booléen');
}

$ttlCacheBrut = getenv('CACHE_TTL_SECONDS');
$ttlCache = $ttlCacheBrut === false ? 10 : filter_var($ttlCacheBrut, FILTER_VALIDATE_INT);
if ($ttlCache === false || $ttlCache < 1) {
    throw new RuntimeException('CACHE_TTL_SECONDS doit être un entier positif');
}

$databaseUrl = getenv('DATABASE_URL') ?: 'postgres://app:app@localhost:5433/sport';
$parts = parse_url($databaseUrl);
if ($parts === false || !isset($parts['host'], $parts['path'])) {
    throw new RuntimeException('DATABASE_URL invalide');
}

$pdo = new PDO(
    sprintf(
        'pgsql:host=%s;port=%d;dbname=%s',
        $parts['host'],
        $parts['port'] ?? 5432,
        ltrim($parts['path'], '/')
    ),
    $parts['user'] ?? 'app',
    $parts['pass'] ?? 'app',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$redisUrl = getenv('REDIS_URL') ?: 'redis://127.0.0.1:6379';
$redisClient = new RedisClient($redisUrl);
$repositoryPostgres = new CoursRepositoryPostgres($pdo);
$repository = $cacheActive
    ? new CoursRepositoryCacheAside($repositoryPostgres, $redisClient, $ttlCache)
    : $repositoryPostgres;
$generateur = new GenerateurUuid();

$amqpUrl = getenv('AMQP_URL') ?: 'amqp://guest:guest@localhost:5672/';
$amqp = parse_url($amqpUrl);
if (
    $amqp === false
    || ($amqp['scheme'] ?? null) !== 'amqp'
    || !isset($amqp['host'], $amqp['user'], $amqp['pass'])
) {
    throw new RuntimeException('AMQP_URL invalide');
}
$vhost = rawurldecode(trim($amqp['path'] ?? '', '/'));
if ($vhost === '') {
    $vhost = '/';
}
$connexionRabbitMq = new AMQPStreamConnection(
    $amqp['host'],
    $amqp['port'] ?? 5672,
    rawurldecode($amqp['user']),
    rawurldecode($amqp['pass']),
    $vhost,
);
$publieurPlaceLiberee = new PublieurPlaceLibereeRabbitMq($connexionRabbitMq->channel());
$publieurCoursAnnule = new PublieurCoursAnnuleRabbitMq($connexionRabbitMq->channel());
$limiteurDebit = new LimiteurDebitRedis($redisClient);
register_shutdown_function(static function () use ($connexionRabbitMq): void {
    if ($connexionRabbitMq->isConnected()) {
        $connexionRabbitMq->close();
    }
});

$creerCours = new CreerCours($repository, $generateur);
$listerCours = new ListerCours($repository);
$consulterCours = new ConsulterCours($repository);
$inscrireParticipant = new InscrireParticipant($repository);
$consulterInscription = new ConsulterInscription($repository);
$desinscrireParticipant = new DesinscrireParticipant($repository, $generateur, $publieurPlaceLiberee);
$annulerCours = new AnnulerCours($repository, $generateur, $publieurCoursAnnule);

$verificateur = new VerificateurJetonJwks(
    getenv('JWKS_URL') ?: 'http://auth-service:3001/.well-known/jwks.json',
    getenv('JWT_ISSUER') ?: 'http://auth-service:3001',
    getenv('JWT_AUDIENCE') ?: 'sport-service',
);

$app = CreerApplicationHttp::creer(
    $creerCours,
    $listerCours,
    $consulterCours,
    $inscrireParticipant,
    $consulterInscription,
    $verificateur,
    $desinscrireParticipant,
    $annulerCours,
    $limiteurDebit,
    $limiteApi,
);

$app->run();
