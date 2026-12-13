<?php
namespace App\Infrastructure\Http;

use App\Application\EntreeInvalide;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

final class ValideurRequete
{
    /** @param array<string, mixed> $donnees */
    public function valider(array $donnees, object $schema): array
    {
        $validator = new Validator();
        // Opis préfère un objet JSON, pas un tableau PHP associatif
        $payload = json_decode(json_encode($donnees, JSON_THROW_ON_ERROR));

        $resultat = $validator->validate($payload, $schema);

        if ($resultat->isValid()) {
            return $donnees;
        }

        $formatter = new ErrorFormatter();
        $details = $formatter->format($resultat->error());

        $erreurs = [];
        foreach ($details as $chemin => $messages) {
            foreach ((array) $messages as $message) {
                $erreurs[] = [
                    'champ' => $chemin === '/' ? '(racine)' : ltrim((string) $chemin, '/'),
                    'message' => (string) $message,
                ];
            }
        }

        throw new EntreeInvalide('Entrée invalide', $erreurs);
    }
}
