<?php
namespace App\Application;

final class ConflitDeVersion extends ErreurApplication
{
    public function __construct(string $coursId)
    {
        parent::__construct("Conflit de version sur le cours {$coursId}");
    }
}
