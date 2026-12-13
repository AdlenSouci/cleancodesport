<?php
namespace App\Application;

final class InscriptionIntrouvable extends ErreurApplication
{
    public function __construct(string $coursId, string $participantId)
    {
        parent::__construct("Le participant {$participantId} n'a pas d'inscription au cours {$coursId}");
    }
}
