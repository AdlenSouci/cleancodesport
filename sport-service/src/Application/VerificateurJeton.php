<?php
namespace App\Application;

interface VerificateurJeton
{
    /** @return object claims du jeton (sub, role, …) */
    public function verifier(string $jeton): object;
}
