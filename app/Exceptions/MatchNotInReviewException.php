<?php

namespace App\Exceptions;

use RuntimeException;

class MatchNotInReviewException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('match_not_in_review');
    }
}
