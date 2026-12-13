<?php

namespace App\Exceptions;

use App\Enums\MatchHardSkipReason;
use RuntimeException;

class ForceQueueHardSkipBlockedException extends RuntimeException
{
    public function __construct(
        public readonly MatchHardSkipReason $hardSkipReason,
    ) {
        parent::__construct(
            'This hard skip cannot be force-queued without an Admin override.',
        );
    }
}
