<?php

namespace App\AI\Rag;

use RuntimeException;

final class CompletionError extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 503)
    {
        parent::__construct($message);
    }
}
