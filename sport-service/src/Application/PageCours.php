<?php
namespace App\Application;

use App\Domain\Cours;

final class PageCours
{
    /** @param list<Cours> $items */
    public function __construct(
        public readonly array $items,
        public readonly int $total,
        public readonly int $limit,
        public readonly int $offset,
    ) {
    }
}
