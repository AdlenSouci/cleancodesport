<?php
namespace App\Application;

interface PublierInscriptionEnregistree
{
    public function publier(InscriptionEnregistree $evenement): void;
}
