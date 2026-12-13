<?php
namespace App\Application;

use App\Domain\Cours;

final class ConsulterInscription
{
    public function __construct(private CoursRepository $coursRepository)
    {
    }

    public function executer(string $coursId, string $participantId): Cours
    {
        $cours = $this->coursRepository->parIdentifiant($coursId);
        if ($cours === null) {
            throw new CoursIntrouvable($coursId);
        }
        if (!$cours->estInscrit($participantId) && !$cours->estEnAttente($participantId)) {
            throw new InscriptionIntrouvable($coursId, $participantId);
        }

        return $cours;
    }
}
