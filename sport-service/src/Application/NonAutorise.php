<?php
namespace App\Application;

final class NonAutorise extends ErreurApplication
{
    public function __construct(string $message = 'Non autorisé')
    {
        parent::__construct($message);
    }
}