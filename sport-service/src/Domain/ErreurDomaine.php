<?php
namespace App\Domain;

//class abstraite qui va nous servir pour retourner des erreurs personnalisés
abstract class ErreurDomaine extends \DomainException
{
    abstract public function code(): string;
}
