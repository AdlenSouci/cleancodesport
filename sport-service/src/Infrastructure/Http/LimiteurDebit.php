<?php
namespace App\Infrastructure\Http;

interface LimiteurDebit
{
    public function verifier(string $cle, int $limite, int $fenetreSecondes): DecisionLimiteur;
}
