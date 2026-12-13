<?php
namespace App\Application;

use App\Domain\Cours;

final class ConsulterCours
{
    public function __construct(private CoursRepository $coursRepository)
    {
    }

    public function executer(string $coursId): Cours
    {
        $cours = $this->coursRepository->parIdentifiant($coursId);
        if ($cours === null) {
            throw new CoursIntrouvable($coursId);
        }

        return $cours;
    }
}
