<?php
namespace App\Infrastructure\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class LimiteurDebitMiddleware implements MiddlewareInterface
{
    public const LIMITE_PAR_DEFAUT = 1000;
    private const FENETRE_SECONDES = 60;
    private const EXCLUSIONS = ['/sante', '/docs', '/openapi.yaml'];
    private const TYPE_BASE = 'https://exemple.fr/problemes/';

    public function __construct(
        private LimiteurDebit $limiteur,
        private int $limite,
        private ResponseFactoryInterface $fabriqueReponse,
    ) {
        if ($this->limite < 1) {
            throw new \InvalidArgumentException('La limite API doit être un entier positif.');
        }
    }

    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        $chemin = $request->getUri()->getPath();
        if (in_array($chemin, self::EXCLUSIONS, true)) {
            return $handler->handle($request);
        }

        $adresseIp = $request->getServerParams()['REMOTE_ADDR'] ?? 'inconnue';
        if (!is_string($adresseIp) || $adresseIp === '') {
            $adresseIp = 'inconnue';
        }

        try {
            $decision = $this->limiteur->verifier(
                'api:' . $adresseIp,
                $this->limite,
                self::FENETRE_SECONDES,
            );
        } catch (LimiteurIndisponible $erreur) {
            $detailErreur = $erreur->getPrevious()?->getMessage() ?? $erreur->getMessage();
            error_log('[sport-service] Limiteur de débit indisponible: ' . $detailErreur);
            return $this->probleme(
                $request,
                503,
                'limiteur-indisponible',
                'Service temporairement indisponible',
            );
        }

        if (!$decision->autorisee) {
            return $this->avecEntetesQuota(
                $this->probleme(
                    $request,
                    429,
                    'limite-debit-depassee',
                    'Limite de requêtes dépassée',
                ),
                $decision,
            )->withHeader('Retry-After', (string) $decision->retryApres);
        }

        return $this->avecEntetesQuota($handler->handle($request), $decision);
    }

    public static function avecEntetesQuota(Response $response, DecisionLimiteur $decision): Response
    {
        return $response
            ->withHeader('RateLimit-Limit', (string) $decision->limite)
            ->withHeader('RateLimit-Remaining', (string) $decision->restantes);
    }

    private function probleme(Request $request, int $statut, string $type, string $titre): Response
    {
        $reponse = $this->fabriqueReponse
            ->createResponse($statut)
            ->withHeader('Content-Type', 'application/problem+json');
        $reponse->getBody()->write(json_encode([
            'type' => self::TYPE_BASE . $type,
            'title' => $titre,
            'status' => $statut,
            'instance' => (string) $request->getUri()->getPath(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $reponse;
    }
}
