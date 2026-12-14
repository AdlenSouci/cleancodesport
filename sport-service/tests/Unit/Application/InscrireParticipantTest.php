<?php
namespace Tests\Unit\Application;

use App\Application\CoursIntrouvable;
use App\Application\CreerCours;
use App\Application\Demandeur;
use App\Application\InscrireParticipant;
use App\Domain\ResultatInscription;
use App\Infrastructure\Memoire\CoursRepositoryEnMemoire;
use App\Infrastructure\Memoire\PublieurInscriptionEnregistreeEnMemoire;
use PHPUnit\Framework\TestCase;
use Tests\Doublures\GenerateurIdentifiantPrevisible;

final class InscrireParticipantTest extends TestCase
{
    private CoursRepositoryEnMemoire $repository;
    private GenerateurIdentifiantPrevisible $generateurIdentifiant;
    private PublieurInscriptionEnregistreeEnMemoire $publieur;
    private InscrireParticipant $inscrireParticipant;

    // Exécuté avant CHAQUE test : chaque test repart d'un repository vide,
    // donc aucun test ne dépend de l'ordre d'exécution (critère du TP).
    protected function setUp(): void
    {
        $this->repository = new CoursRepositoryEnMemoire();
        $this->generateurIdentifiant = new GenerateurIdentifiantPrevisible();
        $this->publieur = new PublieurInscriptionEnregistreeEnMemoire();
        $this->inscrireParticipant = new InscrireParticipant(
            $this->repository,
            $this->generateurIdentifiant,
            $this->publieur,
        );
    }

    // Prépare un cours existant via le cas d'usage 1 ; renvoie son id ("cours-1").
    private function unCoursExistant(int $places): string
    {
        $creerCours = new CreerCours($this->repository, $this->generateurIdentifiant);

        return $creerCours->executer('Yoga', $places, new \DateTimeImmutable('2026-12-01 10:00:00'), new Demandeur('test', 'admin'))->id();
    }

    public function test_un_participant_est_inscrit_et_l_inscription_est_enregistree(): void
    {
        $coursId = $this->unCoursExistant(2);

        $resultat = $this->inscrireParticipant->executer($coursId, 'alice');

        $this->assertSame(ResultatInscription::Inscrit, $resultat);
        // on RECHARGE depuis le repository : prouve que le cas d'usage a bien appelé enregistrer()
        $this->assertTrue($this->repository->parIdentifiant($coursId)->estInscrit('alice'));
        $evenements = $this->publieur->evenementsPublies();
        $this->assertCount(1, $evenements);
        $this->assertNotSame('', $evenements[0]->eventId);
        $this->assertNotSame($coursId, $evenements[0]->eventId);
        $this->assertSame($coursId, $evenements[0]->coursId);
        $this->assertSame('Yoga', $evenements[0]->coursIntitule);
        $this->assertSame('alice', $evenements[0]->participantId);
        $this->assertSame('inscrit', $evenements[0]->statut);
        $this->assertSame(
            $evenements[0]->occurredAt->format(\DateTimeInterface::ATOM),
            $evenements[0]->jsonSerialize()['occurredAt'],
        );
    }

    public function test_au_dela_de_la_capacite_le_participant_va_en_liste_d_attente(): void
    {
        $coursId = $this->unCoursExistant(1);

        $this->assertSame(ResultatInscription::Inscrit, $this->inscrireParticipant->executer($coursId, 'alice'));
        $this->assertSame(ResultatInscription::EnListeAttente, $this->inscrireParticipant->executer($coursId, 'bob'));

        // l'invariant tient aussi après enregistrement : 1 inscrit, bob en attente
        $cours = $this->repository->parIdentifiant($coursId);
        $this->assertSame(1, $cours->nombreInscrits());
        $this->assertTrue($cours->estEnAttente('bob'));
        $evenements = $this->publieur->evenementsPublies();
        $this->assertCount(2, $evenements);
        $this->assertSame('en_liste_attente', $evenements[1]->statut);
    }

    public function test_inscrire_a_un_cours_inexistant_est_refuse(): void
    {
        try {
            $this->inscrireParticipant->executer('inconnu', 'alice');
            $this->fail('CoursIntrouvable aurait dû être levée');
        } catch (CoursIntrouvable) {
            $this->assertCount(0, $this->publieur->evenementsPublies());
        }
    }

    public function test_une_inscription_refusee_ne_publie_pas_un_deuxieme_evenement(): void
    {
        $coursId = $this->unCoursExistant(1);
        $this->inscrireParticipant->executer($coursId, 'alice');

        try {
            $this->inscrireParticipant->executer($coursId, 'alice');
            $this->fail('ParticipantDejaInscrit aurait dû être levée');
        } catch (\App\Domain\ParticipantDejaInscrit) {
            $this->assertCount(1, $this->publieur->evenementsPublies());
        }
    }
}
