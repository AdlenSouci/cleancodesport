<?php
namespace App\Infrastructure\Http;

use App\Application\ConsulterCours;
use App\Application\ConsulterInscription;
use App\Application\AnnulerCours;
use App\Application\CreerCours;
use App\Application\Demandeur;
use App\Application\DesinscrireParticipant;
use App\Application\EntreeInvalide;
use App\Application\InscrireParticipant;
use App\Application\ListerCours;
use App\Application\NonAutorise;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;

final class RoutesCours
{
    private static ?ValideurRequete $valideur = null;

    public static function enregistrer(
        App $app,
        CreerCours $creerCours,
        ListerCours $listerCours,
        ConsulterCours $consulterCours,
        InscrireParticipant $inscrireParticipant,
        ConsulterInscription $consulterInscription,
        ?DesinscrireParticipant $desinscrireParticipant = null,
        ?AnnulerCours $annulerCours = null,
    ): void {
        $valideur = self::valideur();

        $app->get('/sante', function (Request $request, Response $response): Response {
            return self::json($response, ['statut' => 'ok']);
        });

        $app->get('/openapi.yaml', function (Request $request, Response $response): Response {
            $chemin = dirname(__DIR__, 3) . '/openapi.yaml';
            $response->getBody()->write((string) file_get_contents($chemin));
            return $response->withHeader('Content-Type', 'application/yaml');
        });

        $app->get('/docs', function (Request $request, Response $response): Response {
            $html = <<<'HTML'
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="utf-8"/>
  <title>sport-service — OpenAPI</title>
  <link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css"/>
</head>
<body>
  <div id="swagger-ui"></div>
  <script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js"></script>
  <script>
    SwaggerUIBundle({ url: '/openapi.yaml', dom_id: '#swagger-ui' });
  </script>
</body>
</html>
HTML;
            $response->getBody()->write($html);
            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        });

        $app->get('/cours', function (Request $request, Response $response) use ($listerCours, $valideur): Response {
            [$limit, $offset] = self::paginationDepuisRequete($request, $valideur);
            $page = $listerCours->executer($limit, $offset);
            $json = self::encoderJson(CoursJson::depuisPage($page));
            $etag = '"' . hash('sha256', $json) . '"';
            $response = $response
                ->withHeader('Cache-Control', 'no-cache')
                ->withHeader('ETag', $etag);

            if (self::ifNoneMatchCorrespond($request->getHeaderLine('If-None-Match'), $etag)) {
                return $response->withStatus(304);
            }

            $response->getBody()->write($json);
            return $response->withHeader('Content-Type', 'application/json');
        });

        $app->post('/cours', function (Request $request, Response $response) use ($creerCours, $valideur): Response {
            $corps = $valideur->valider(self::corpsJson($request), Schemas::creerCours());

            $cours = $creerCours->executer(
                $corps['intitule'],
                $corps['places'],
                new \DateTimeImmutable($corps['debut']),
                $request->getAttribute('demandeur'),
            );

            return self::json(
                $response->withHeader('Location', '/cours/' . $cours->id())->withStatus(201),
                CoursJson::depuisCours($cours),
            );
        });

        $app->get('/cours/{coursId}', function (Request $request, Response $response, array $args) use ($consulterCours, $valideur): Response {
            $ids = $valideur->valider(['coursId' => (string) $args['coursId']], Schemas::identifiantCours());
            $cours = $consulterCours->executer($ids['coursId']);
            return self::json($response, CoursJson::depuisCours($cours));
        });

        if ($annulerCours !== null) {
            $app->delete('/cours/{coursId}', function (Request $request, Response $response, array $args) use ($annulerCours, $valideur): Response {
                $ids = $valideur->valider(['coursId' => (string) $args['coursId']], Schemas::identifiantCours());
                $demandeur = $request->getAttribute('demandeur');
                if (!$demandeur instanceof Demandeur || $demandeur->role !== 'admin') {
                    throw new NonAutorise('Réservé aux administrateurs');
                }

                $annulerCours->executer($ids['coursId'], $demandeur);
                return $response->withStatus(204);
            });
        }

        $app->post('/cours/{coursId}/inscriptions', function (Request $request, Response $response, array $args) use ($inscrireParticipant, $valideur): Response {
            $ids = $valideur->valider(
                ['coursId' => (string) $args['coursId']],
                Schemas::identifiantCours(),
            );
            $corps = $valideur->valider(self::corpsJson($request), Schemas::inscrireParticipant());
            $coursId = $ids['coursId'];
            $participantId = $corps['participantId'];

            $resultat = $inscrireParticipant->executer($coursId, $participantId);

            return self::json(
                $response
                    ->withHeader('Location', "/cours/{$coursId}/inscriptions/{$participantId}")
                    ->withStatus(201),
                CoursJson::depuisResultat($participantId, $resultat),
            );
        });

        $app->get('/cours/{coursId}/inscriptions/{participantId}', function (Request $request, Response $response, array $args) use ($consulterInscription, $valideur): Response {
            $ids = $valideur->valider(
                [
                    'coursId' => (string) $args['coursId'],
                    'participantId' => (string) $args['participantId'],
                ],
                Schemas::identifiantsInscription(),
            );
            $cours = $consulterInscription->executer($ids['coursId'], $ids['participantId']);
            return self::json($response, CoursJson::depuisInscription($cours, $ids['participantId']));
        });

        if ($desinscrireParticipant !== null) {
            $app->delete('/cours/{coursId}/inscriptions/{participantId}', function (Request $request, Response $response, array $args) use ($desinscrireParticipant, $valideur): Response {
                $ids = $valideur->valider(
                    [
                        'coursId' => (string) $args['coursId'],
                        'participantId' => (string) $args['participantId'],
                    ],
                    Schemas::identifiantsInscription(),
                );
                $demandeur = $request->getAttribute('demandeur');
                if (!$demandeur instanceof Demandeur
                    || ($demandeur->id !== $ids['participantId'] && $demandeur->role !== 'admin')) {
                    throw new NonAutorise();
                }

                $desinscrireParticipant->executer($ids['coursId'], $ids['participantId']);

                return $response->withStatus(204);
            });
        }
    }

    /** @return array{0: int, 1: int} */
    private static function paginationDepuisRequete(Request $request, ValideurRequete $valideur): array
    {
        $q = $request->getQueryParams();
        $limit = 20;
        $offset = 0;

        $params = [];
        if (array_key_exists('limit', $q)) {
            if (!is_numeric($q['limit']) || str_contains((string) $q['limit'], '.')) {
                throw new EntreeInvalide('limit doit être un entier', [
                    ['champ' => 'limit', 'message' => 'doit être un entier'],
                ]);
            }
            $params['limit'] = (int) $q['limit'];
        }
        if (array_key_exists('offset', $q)) {
            if (!is_numeric($q['offset']) || str_contains((string) $q['offset'], '.')) {
                throw new EntreeInvalide('offset doit être un entier', [
                    ['champ' => 'offset', 'message' => 'doit être un entier'],
                ]);
            }
            $params['offset'] = (int) $q['offset'];
        }

        if ($params !== []) {
            $params = $valideur->valider($params, Schemas::pagination());
            $limit = $params['limit'] ?? $limit;
            $offset = $params['offset'] ?? $offset;
        }

        return [$limit, $offset];
    }

    private static function valideur(): ValideurRequete
    {
        return self::$valideur ??= new ValideurRequete();
    }

    /** @return array<string, mixed> */
    private static function corpsJson(Request $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }
        $brut = (string) $request->getBody();
        if ($brut === '') {
            return [];
        }
        $donnees = json_decode($brut, true);
        if (!is_array($donnees)) {
            throw new EntreeInvalide('Corps JSON invalide');
        }
        return $donnees;
    }

    /** @param array<string, mixed> $payload */
    private static function json(Response $response, array $payload): Response
    {
        $response->getBody()->write(self::encoderJson($payload));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /** @param array<string, mixed> $payload */
    private static function encoderJson(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function ifNoneMatchCorrespond(string $ifNoneMatch, string $etag): bool
    {
        foreach (explode(',', $ifNoneMatch) as $candidat) {
            $candidat = trim($candidat);
            if ($candidat === '*') {
                return true;
            }
            if (str_starts_with($candidat, 'W/')) {
                $candidat = substr($candidat, 2);
            }
            if ($candidat === $etag) {
                return true;
            }
        }

        return false;
    }
}