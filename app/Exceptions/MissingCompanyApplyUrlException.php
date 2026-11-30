<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Staff tried to queue a match whose listing has no usable company apply URL
 * (board-only, bare homepage, or empty).
 */
class MissingCompanyApplyUrlException extends RuntimeException
{
    public function __construct(
        string $message = 'missing_company_apply_url',
        private readonly string $reason = 'missing_company_apply_url',
    ) {
        parent::__construct($message);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
