<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class LlmRequestException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        ?Throwable $previous = null,
        public readonly bool $retryable = true,
        public readonly bool $skipProvider = false,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
