<?php
namespace Tests\Doublures;

use App\Application\CoursRepository;
use App\Domain\Cours;

final class CoursRepositoryPlante implements CoursRepository
{
    public function enregistrer(Cours $cours): void
    {
        throw new \RuntimeException('erreur interne simulee');
    }

    public function parIdentifiant(string $id): ?Cours
    {
        return null;
    }

    public function paginer(int $limit, int $offset): array
    {
        return [];
    }

    public function compter(): int
    {
        return 0;
    }
}
