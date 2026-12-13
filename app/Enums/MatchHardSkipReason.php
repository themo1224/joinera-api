<?php

namespace App\Enums;

enum MatchHardSkipReason: string
{
    case OffPath = 'off_path';
    case Industry = 'industry';
    case NotGermany = 'not_germany';
    case Province = 'province';
    case Education = 'education';
    case PathType = 'path_type';
    case ExclusionKeyword = 'exclusion_keyword';
    case Occupation = 'occupation';
    case MissingCompanyApplyUrl = 'missing_company_apply_url';
    case NotAFit = 'not_a_fit';
    case DuplicateProgram = 'duplicate_program';

    /**
     * Critical brand/quality skips: Staff cannot force-queue; Admin may override with reason.
     * (missing_company_apply_url stays absolute via the apply-URL gate, not this list.)
     *
     * @return list<self>
     */
    public static function forceQueueRequiresAdminOverride(): array
    {
        return [
            self::OffPath,
            self::Industry,
            self::Education,
            self::Occupation,
        ];
    }

    public function requiresAdminForceQueueOverride(): bool
    {
        return in_array($this, self::forceQueueRequiresAdminOverride(), true);
    }
}
