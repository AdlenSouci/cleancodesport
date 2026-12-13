<?php
namespace App\Application;

final class CoursIntrouvable extends ErreurApplication
{
    public function __construct(string $id)
    {
        parent::__construct("Le cours {$id} n'existe pas");
    }
}