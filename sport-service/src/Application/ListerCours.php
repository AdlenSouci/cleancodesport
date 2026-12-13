<?php
namespace App\Application;

// ListerCours — CAS D'USAGE : collection paginée (offset).
final class ListerCours
{
    public function __construct(private CoursRepository $coursRepository)
    {
    }

    public function executer(int $limit, int $offset): PageCours
    {
        return new PageCours(
            $this->coursRepository->paginer($limit, $offset),
            $this->coursRepository->compter(),
            $limit,
            $offset,
        );
    }
}
