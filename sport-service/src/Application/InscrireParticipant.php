<?php
namespace App\Application;

use App\Domain\ResultatInscription;

final class InscrireParticipant
{
    private CoursRepository $coursRepository;
    private GenerateurIdentifiant $generateurIdentifiant;
    private PublierInscriptionEnregistree $publieur;

    public function __construct(
        CoursRepository $coursRepository,
        GenerateurIdentifiant $generateurIdentifiant,
        PublierInscriptionEnregistree $publieur,
    ) {
        $this->coursRepository = $coursRepository;
        $this->generateurIdentifiant = $generateurIdentifiant;
        $this->publieur = $publieur;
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

        $this->publieur->publier(new InscriptionEnregistree(
            $this->generateurIdentifiant->nouveau(),
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            $cours->id(),
            $cours->intitule(),
            $participantId,
            $resultat->value,
        ));

        return $resultat;
    }
}
