<?php

declare(strict_types=1);

namespace App\Api;

/** An API error with its HTTP status and a stable machine-readable code. */
final class ApiException extends \Exception
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message
    ) {
        parent::__construct($message);
    }
}
