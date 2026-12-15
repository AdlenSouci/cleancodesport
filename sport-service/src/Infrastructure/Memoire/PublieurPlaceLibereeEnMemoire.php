<?php
namespace App\Infrastructure\Memoire;

use App\Application\PlaceLiberee;
use App\Application\PublierPlaceLiberee;

final class PublieurPlaceLibereeEnMemoire implements PublierPlaceLiberee
{
    /** @var list<PlaceLiberee> */
    private array $evenements = [];

    public function publier(PlaceLiberee $evenement): void
    {
        $this->evenements[] = $evenement;
    }

    /** @return list<PlaceLiberee> */
    public function evenementsPublies(): array
    {
        return $this->evenements;
    }
}
