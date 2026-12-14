<?php
namespace App\Infrastructure\Http;

use App\Application\NonAuthentifie;
use App\Application\VerificateurJeton;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use App\Application\NonAutorise;

final class AuthentificationJwt implements MiddlewareInterface
{
    public function __construct(private VerificateurJeton $verificateur)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getUri()->getPath() === '/sante') {
            return $handler->handle($request);
        }

        $authorization = $request->getHeaderLine('Authorization');
        if (!preg_match('/^Bearer\s+(\S+)/', $authorization, $m)) {
            throw new NonAuthentifie();
        }
        $methode = $request->getMethod();
        $claims = $this->verificateur->verifier($m[1]);
        $chemin = $request->getUri()->getPath();
        $role = $claims->role ?? null;
        
        if ($methode === 'POST' && $chemin === '/cours' && $role !== 'admin') {
            throw new NonAutorise('Réservé aux administrateurs');
        }
       

        return $handler->handle(
            $request
                ->withAttribute('jeton', $m[1])
                ->withAttribute('claims', $claims)
        );
    }
}
