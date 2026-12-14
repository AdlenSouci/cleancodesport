<?php
namespace Tests\Doublures;

use App\Application\VerificateurJeton;

/** Accepte n'importe quel jeton non vide (tests HTTP sans auth-service). */
final class VerificateurJetonFactice implements VerificateurJeton
{
    public function verifier(string $jeton): object
    {
        return (object) [
            'sub' => 'participant-test',
            'role' => 'membre',
        ];
    }
}
