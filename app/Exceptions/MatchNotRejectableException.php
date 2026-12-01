<?php

namespace App\Exceptions;

use RuntimeException;

class MatchNotRejectableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('match_not_rejectable');
    }
}
