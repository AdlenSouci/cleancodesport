<?php
namespace App\Domain;

final class CoursNonActif extends ErreurDomaine
{
    public function __construct(string $coursId)
    {
        parent::__construct("Le cours {$coursId} est annulé.");
    }

    public function code(): string
    {
        return 'cours-annule';
    }
}
