<?php
namespace App\Application;

final class Demandeur
{
    public function __construct(
        public readonly string $id,
        public readonly string $role,
    ) {
    }
}
