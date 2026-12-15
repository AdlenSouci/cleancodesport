<?php
namespace App\Application;

final class DesinscrireParticipant
{
    public function __construct(
        private CoursRepository $coursRepository,
        private GenerateurIdentifiant $generateurIdentifiant,
        private PublierPlaceLiberee $publieur,
    ) {
    }

    /**
     * Retourne true si une place réservée a été libérée.
     */
    public function executer(string $coursId, string $participantId): bool
    {
        $cours = $this->coursRepository->parIdentifiant($coursId);
        if ($cours === null) {
            throw new CoursIntrouvable($coursId);
        }

        $etaitInscrit = $cours->estInscrit($participantId);
        $etaitEnAttente = $cours->estEnAttente($participantId);
        if (!$etaitInscrit && !$etaitEnAttente) {
            throw new InscriptionIntrouvable($coursId, $participantId);
        }

        $cours->desinscrire($participantId);
        $this->coursRepository->enregistrer($cours);

        if (!$etaitInscrit) {
            return false;
        }

        $listeAttente = $cours->listeAttente();
        $this->publieur->publier(new PlaceLiberee(
            $this->generateurIdentifiant->nouveau(),
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            $cours->id(),
            $cours->intitule(),
            $participantId,
            $listeAttente[0] ?? null,
        ));

        return true;
    }
}
