<?php
namespace Tests\Unit\Application;

use App\Application\DesinscrireParticipant;
use App\Application\CoursIntrouvable;
use App\Application\InscriptionIntrouvable;
use App\Domain\Capacite;
use App\Domain\Cours;
use App\Infrastructure\Memoire\CoursRepositoryEnMemoire;
use App\Infrastructure\Memoire\PublieurPlaceLibereeEnMemoire;
use PHPUnit\Framework\TestCase;
use Tests\Doublures\GenerateurIdentifiantPrevisible;

final class DesinscrireParticipantTest extends TestCase
{
    private CoursRepositoryEnMemoire $repository;
    private PublieurPlaceLibereeEnMemoire $publieur;
    private DesinscrireParticipant $desinscrire;

    protected function setUp(): void
    {
        $this->repository = new CoursRepositoryEnMemoire();
        $this->publieur = new PublieurPlaceLibereeEnMemoire();
        $this->desinscrire = new DesinscrireParticipant(
            $this->repository,
            new GenerateurIdentifiantPrevisible(),
            $this->publieur,
        );
    }

    private function unCoursAvecUneInscriptionEtUneAttente(): void
    {
        $cours = new Cours(
            'cours-1',
            'Yoga',
            new Capacite(1),
            new \DateTimeImmutable('2026-12-01T10:00:00+00:00'),
        );
        $cours->inscrire('participant-inscrit');
        $cours->inscrire('participant-en-attente');
        $this->repository->enregistrer($cours);
    }

    public function test_desinscrire_un_inscrit_enregistre_le_cours_et_publie_une_place_liberee(): void
    {
        $this->unCoursAvecUneInscriptionEtUneAttente();

        self::assertTrue($this->desinscrire->executer('cours-1', 'participant-inscrit'));

        $cours = $this->repository->parIdentifiant('cours-1');
        self::assertNotNull($cours);
        self::assertFalse($cours->estInscrit('participant-inscrit'));
        self::assertTrue($cours->estEnAttente('participant-en-attente'));

        $evenements = $this->publieur->evenementsPublies();
        self::assertCount(1, $evenements);
        self::assertSame('cours-1', $evenements[0]->coursId);
        self::assertSame('Yoga', $evenements[0]->coursIntitule);
        self::assertSame('participant-inscrit', $evenements[0]->participantLibereId);
        self::assertSame('participant-en-attente', $evenements[0]->premierEnAttenteId);
        self::assertNotSame('', $evenements[0]->eventId);
        self::assertSame(
            $evenements[0]->occurredAt->format(\DateTimeInterface::ATOM),
            $evenements[0]->jsonSerialize()['occurredAt'],
        );
    }

    public function test_retirer_une_personne_de_la_liste_d_attente_ne_publie_pas_de_place_liberee(): void
    {
        $this->unCoursAvecUneInscriptionEtUneAttente();

        self::assertFalse($this->desinscrire->executer('cours-1', 'participant-en-attente'));
        self::assertCount(0, $this->publieur->evenementsPublies());

        $cours = $this->repository->parIdentifiant('cours-1');
        self::assertNotNull($cours);
        self::assertFalse($cours->estEnAttente('participant-en-attente'));
        self::assertTrue($cours->estInscrit('participant-inscrit'));
    }

    public function test_une_inscription_absente_est_refusee_sans_publier_d_evenement(): void
    {
        $this->unCoursAvecUneInscriptionEtUneAttente();

        try {
            $this->desinscrire->executer('cours-1', 'participant-inconnu');
            self::fail('InscriptionIntrouvable aurait dû être levée');
        } catch (InscriptionIntrouvable) {
            self::assertCount(0, $this->publieur->evenementsPublies());
        }
    }

    public function test_un_cours_inexistant_est_refuse_sans_publier_d_evenement(): void
    {
        try {
            $this->desinscrire->executer('cours-inconnu', 'participant-1');
            self::fail('CoursIntrouvable aurait dû être levée');
        } catch (CoursIntrouvable) {
            self::assertCount(0, $this->publieur->evenementsPublies());
        }
    }
}
