<?php
namespace App\Infrastructure\Memoire;

use App\Application\CoursAnnule;
use App\Application\PublierCoursAnnule;

final class PublieurCoursAnnuleEnMemoire implements PublierCoursAnnule
{
    /** @var list<CoursAnnule> */
    private array $evenements = [];

    public function publier(CoursAnnule $evenement): void
    {
        $this->evenements[] = $evenement;
    }

    /** @return list<CoursAnnule> */
    public function evenementsPublies(): array
    {
        return $this->evenements;
    }
}
