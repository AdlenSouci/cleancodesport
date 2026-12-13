<?php
namespace App\Application;

interface GenerateurIdentifiant
{
    public function nouveau(): string;
}