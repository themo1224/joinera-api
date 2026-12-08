<?php

namespace App\Enums;

enum MatchHardSkipReason: string
{
    case Industry = 'industry';
    case NotGermany = 'not_germany';
    case Education = 'education';
    case PathType = 'path_type';
    case ExclusionKeyword = 'exclusion_keyword';
    case Occupation = 'occupation';
    case MissingCompanyApplyUrl = 'missing_company_apply_url';
    case NotAFit = 'not_a_fit';
    case DuplicateProgram = 'duplicate_program';
}
