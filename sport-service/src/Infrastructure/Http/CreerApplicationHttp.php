<?php
namespace App\Infrastructure\Http;

use App\Application\ConflitDeVersion;
use App\Application\AnnulerCours;
use App\Application\ConsulterCours;
use App\Application\ConsulterInscription;
use App\Application\CoursIntrouvable;
use App\Application\DesinscrireParticipant;
use App\Application\InscriptionIntrouvable;
use App\Application\CreerCours;
use App\Application\EntreeInvalide;
use App\Application\NonAutorise;
use App\Application\ErreurApplication;
use App\Application\InscrireParticipant;
use App\Application\ListerCours;
use App\Application\VerificateurJeton;
use App\Domain\CapaciteInvalide;
use App\Domain\CoursNonActif;
use App\Domain\ErreurDomaine;
use App\Domain\ParticipantDejaInscrit;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Factory\AppFactory;
use Slim\Exception\HttpNotFoundException;
use App\Application\NonAuthentifie;

use Throwable;

final class CreerApplicationHttp
{
    private const TYPE_BASE = 'https://exemple.fr/problemes/';

    public static function creer(
        CreerCours $creerCours,
        ListerCours $listerCours,
        ConsulterCours $consulterCours,
        InscrireParticipant $inscrireParticipant,
        ConsulterInscription $consulterInscription,
        VerificateurJeton $verificateurJeton,
        ?DesinscrireParticipant $desinscrireParticipant = null,
        ?AnnulerCours $annulerCours = null,
        ?LimiteurDebit $limiteurDebit = null,
        int $limiteDebit = LimiteurDebitMiddleware::LIMITE_PAR_DEFAUT,
    ): \Slim\App {
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        $app->add(new AuthentificationJwt($verificateurJeton));

        RoutesCours::enregistrer(
            $app,
            $creerCours,
            $listerCours,
            $consulterCours,
            $inscrireParticipant,
            $consulterInscription,
            $desinscrireParticipant,
            $annulerCours,
        );

        $errorMiddleware = $app->addErrorMiddleware(false, true, true);
        $errorMiddleware->setDefaultErrorHandler(
            function (
                Request $request,
                Throwable $exception,
                bool $displayErrorDetails,
                bool $logErrors,
                bool $logErrorDetails,
            ) use ($app): Response {
                $response = $app->getResponseFactory()->createResponse();
                return self::probleme($request, $response, $exception);
            }
        );

        $app->add(new LimiteurDebitMiddleware(
            $limiteurDebit ?? new LimiteurDebitEnMemoire(),
            $limiteDebit,
            $app->getResponseFactory(),
        ));

        return $app;
    }

    private static function probleme(Request $request, Response $response, Throwable $exception): Response
    {
        [$status, $type, $title] = match (true) {
            $exception instanceof EntreeInvalide => [400, 'entree-invalide', $exception->getMessage()],
            $exception instanceof CapaciteInvalide => [422, $exception->code(), $exception->getMessage()],
            $exception instanceof ParticipantDejaInscrit => [409, $exception->code(), $exception->getMessage()],
            $exception instanceof ConflitDeVersion => [409, 'conflit-de-version', $exception->getMessage()],
            $exception instanceof CoursNonActif => [409, $exception->code(), $exception->getMessage()],
            $exception instanceof CoursIntrouvable => [404, 'cours-introuvable', $exception->getMessage()],
            $exception instanceof InscriptionIntrouvable => [404, 'inscription-introuvable', $exception->getMessage()],
            $exception instanceof HttpNotFoundException => [404, 'introuvable', 'Ressource introuvable'],
            $exception instanceof ErreurDomaine => [400, 'erreur-domaine', $exception->getMessage()],
            $exception instanceof NonAuthentifie => [401, 'non-authentifie', $exception->getMessage()],
            $exception instanceof NonAutorise => [403, 'non-autorise', $exception->getMessage()],
            $exception instanceof ErreurApplication => [400, 'erreur-application', $exception->getMessage()],
            
            default => [500, 'erreur-interne', 'Erreur interne'],
        };

        $corps = [
            'type' => self::TYPE_BASE . $type,
            'title' => $title,
            'status' => $status,
            'instance' => (string) $request->getUri()->getPath(),
        ];

        if ($exception instanceof EntreeInvalide && $exception->erreurs !== []) {
            $corps['erreurs'] = $exception->erreurs;
        }

        $response->getBody()->write(json_encode($corps, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $response = $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/problem+json');

        if ($status === 401) {
            $response = $response->withHeader('WWW-Authenticate', 'Bearer');
        }

        return $response;
    }
}
