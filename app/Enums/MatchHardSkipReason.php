<?php

namespace App\Enums;

enum MatchHardSkipReason: string
{
    case Industry = 'industry';
    case NotGermany = 'not_germany';
    case Education = 'education';
    case PathType = 'path_type';
    case ExclusionKeyword = 'exclusion_keyword';
    case NotAFit = 'not_a_fit';
}
