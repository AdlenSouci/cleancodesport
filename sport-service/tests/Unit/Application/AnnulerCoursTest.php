<?php
namespace Tests\Unit\Application;

use App\Application\AnnulerCours;
use App\Application\Demandeur;
use App\Application\NonAutorise;
use App\Domain\Capacite;
use App\Domain\Cours;
use App\Infrastructure\Memoire\CoursRepositoryEnMemoire;
use App\Infrastructure\Memoire\PublieurCoursAnnuleEnMemoire;
use PHPUnit\Framework\TestCase;
use Tests\Doublures\GenerateurIdentifiantPrevisible;

final class AnnulerCoursTest extends TestCase
{
    private CoursRepositoryEnMemoire $repository;
    private PublieurCoursAnnuleEnMemoire $publieur;
    private AnnulerCours $annuler;

    protected function setUp(): void
    {
        $this->repository = new CoursRepositoryEnMemoire();
        $this->publieur = new PublieurCoursAnnuleEnMemoire();
        $this->annuler = new AnnulerCours(
            $this->repository,
            new GenerateurIdentifiantPrevisible(),
            $this->publieur,
        );
    }

    public function test_annulation_persiste_le_statut_et_publie_les_destinataires_une_seule_fois(): void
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

        $this->annuler->executer('cours-1', new Demandeur('admin-1', 'admin'));
        $this->annuler->executer('cours-1', new Demandeur('admin-1', 'admin'));

        $annule = $this->repository->parIdentifiant('cours-1');
        self::assertNotNull($annule);
        self::assertTrue($annule->estAnnule());
        self::assertSame(['participant-inscrit'], $annule->inscrits());
        self::assertSame(['participant-en-attente'], $annule->listeAttente());

        $evenements = $this->publieur->evenementsPublies();
        self::assertCount(1, $evenements);
        self::assertSame('cours-1', $evenements[0]->coursId);
        self::assertSame('Yoga', $evenements[0]->coursIntitule);
        self::assertSame(['participant-inscrit'], $evenements[0]->inscritsIds);
        self::assertSame(['participant-en-attente'], $evenements[0]->listeAttenteIds);
        self::assertNotSame('', $evenements[0]->eventId);
        self::assertSame(
            $evenements[0]->occurredAt->format(\DateTimeInterface::ATOM),
            $evenements[0]->jsonSerialize()['occurredAt'],
        );
    }

    public function test_un_membre_ne_peut_pas_annuler_un_cours(): void
    {
        $this->repository->enregistrer(new Cours(
            'cours-1',
            'Yoga',
            new Capacite(1),
            new \DateTimeImmutable('2026-12-01T10:00:00+00:00'),
        ));

        try {
            $this->annuler->executer('cours-1', new Demandeur('membre-1', 'membre'));
            self::fail('NonAutorise aurait dû être levée');
        } catch (NonAutorise) {
            self::assertCount(0, $this->publieur->evenementsPublies());
        }
    }
}
