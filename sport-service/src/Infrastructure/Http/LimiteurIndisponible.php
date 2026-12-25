<?php
namespace App\Infrastructure\Http;

use RuntimeException;
use Throwable;

final class LimiteurIndisponible extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
