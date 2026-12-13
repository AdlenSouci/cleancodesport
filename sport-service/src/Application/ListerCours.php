<?php
namespace App\Application;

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
