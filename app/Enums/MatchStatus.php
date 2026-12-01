<?php

namespace App\Enums;

enum MatchStatus: string
{
    case Proposed = 'proposed';
    case Review = 'review';
    case Skipped = 'skipped';
    case Queued = 'queued';
}
