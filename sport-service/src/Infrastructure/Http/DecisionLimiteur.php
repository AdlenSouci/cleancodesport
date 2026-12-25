<?php
namespace App\Infrastructure\Http;

final readonly class DecisionLimiteur
{
    public function __construct(
        public bool $autorisee,
        public int $limite,
        public int $restantes,
        public int $retryApres,
    ) {
    }
}
