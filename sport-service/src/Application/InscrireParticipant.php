<?php
namespace App\Application;

use App\Domain\ResultatInscription;

final class InscrireParticipant
{
    public function __construct(private CoursRepository $coursRepository)
    {
    }

    public function executer(string $coursId, string $participantId): ResultatInscription
    {
        $cours = $this->coursRepository->parIdentifiant($coursId);
        if ($cours === null) {
            throw new CoursIntrouvable($coursId);
        }

        // l'agrégat applique l'invariant (et refuse un doublon)
        $resultat = $cours->inscrire($participantId);

        // sans cet enregistrement, l'inscription serait perdue
        $this->coursRepository->enregistrer($cours);

        return $resultat;
    }
}
