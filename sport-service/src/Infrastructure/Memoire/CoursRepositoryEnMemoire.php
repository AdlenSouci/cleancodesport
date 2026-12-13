<?php
namespace App\Infrastructure\Memoire;

use App\Application\CoursRepository;
use App\Domain\Cours;
final class CoursRepositoryEnMemoire implements CoursRepository
{
    private array $cours = [];

    public function enregistrer(Cours $cours): void
    {
        $this->cours[$cours->id()] = clone $cours;
    }

    public function parIdentifiant(string $id): ?Cours
    {
        if (!isset($this->cours[$id])) {
            return null;
        }
        return clone $this->cours[$id];
    }

    /** @return list<Cours> */
    public function paginer(int $limit, int $offset): array
    {
        $page = array_slice(array_values($this->cours), $offset, $limit);
        return array_map(static fn (Cours $c) => clone $c, $page);
    }

    public function compter(): int
    {
        return count($this->cours);
    }
}