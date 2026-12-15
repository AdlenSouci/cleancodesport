<?php
namespace App\Application;

use App\Domain\Cours;

final class AnnulerCours
{
    public function __construct(
        private CoursRepository $coursRepository,
        private GenerateurIdentifiant $generateurIdentifiant,
        private PublierCoursAnnule $publieur,
    ) {
    }

    public function executer(string $coursId, Demandeur $demandeur): Cours
    {
        if ($demandeur->role !== 'admin') {
            throw new NonAutorise('Réservé aux administrateurs');
        }

        $cours = $this->coursRepository->parIdentifiant($coursId);
        if ($cours === null) {
            throw new CoursIntrouvable($coursId);
        }

        if (!$cours->annuler()) {
            return $cours;
        }

        $this->coursRepository->enregistrer($cours);
        $this->publieur->publier(new CoursAnnule(
            $this->generateurIdentifiant->nouveau(),
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            $cours->id(),
            $cours->intitule(),
            $cours->inscrits(),
            $cours->listeAttente(),
        ));

        return $cours;
    }
}
