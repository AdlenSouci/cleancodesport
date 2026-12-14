<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Application\ConsulterCours;
use App\Application\ConsulterInscription;
use App\Application\CreerCours;
use App\Application\InscrireParticipant;
use App\Application\ListerCours;
use App\Infrastructure\Http\CreerApplicationHttp;
use App\Infrastructure\Http\VerificateurJetonJwks;
use App\Infrastructure\Postgres\CoursRepositoryPostgres;
use App\Infrastructure\Memoire\PublieurInscriptionEnregistreeEnMemoire;
use App\Infrastructure\Uuid\GenerateurUuid;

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

$repository = new CoursRepositoryPostgres($pdo); // ← avant c'était EnMemoire
$generateur = new GenerateurUuid();
$publieurInscription = new PublieurInscriptionEnregistreeEnMemoire();

$creerCours = new CreerCours($repository, $generateur);
$listerCours = new ListerCours($repository);
$consulterCours = new ConsulterCours($repository);
$inscrireParticipant = new InscrireParticipant($repository, $generateur, $publieurInscription);
$consulterInscription = new ConsulterInscription($repository);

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
);

$app->run();
