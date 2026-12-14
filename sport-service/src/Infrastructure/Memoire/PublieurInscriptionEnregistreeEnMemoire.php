<?php
namespace App\Infrastructure\Memoire;

use App\Application\InscriptionEnregistree;
use App\Application\PublierInscriptionEnregistree;

final class PublieurInscriptionEnregistreeEnMemoire implements PublierInscriptionEnregistree
{
    /** @var list<InscriptionEnregistree> */
    private array $evenements = [];

    public function publier(InscriptionEnregistree $evenement): void
    {
        $this->evenements[] = $evenement;
    }

    /** @return list<InscriptionEnregistree> */
    public function evenementsPublies(): array
    {
        return $this->evenements;
    }
}
