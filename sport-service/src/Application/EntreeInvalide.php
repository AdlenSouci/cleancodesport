<?php
namespace App\Application;

// EntreeInvalide — entrée HTTP refusée à la frontière (schéma).
final class EntreeInvalide extends ErreurApplication
{
    /** @param list<array{champ: string, message: string}> $erreurs */
    public function __construct(
        string $message = 'Entrée invalide',
        public readonly array $erreurs = [],
    ) {
        parent::__construct($message);
    }
}
