<?php
namespace App\Application;

final class NonAuthentifie extends ErreurApplication
{
    public function __construct(string $message = 'Jeton manquant ou invalide')
    {
        parent::__construct($message);
    }
}