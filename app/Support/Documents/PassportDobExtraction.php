<?php

namespace App\Support\Documents;

/**
 * Result of passport DOB extraction. Never invents a birthday.
 *
 * @phpstan-type DobFlag array{code: string, value: ?string, message: string, source: ?string}
 */
final class PassportDobExtraction
{
    public const SOURCE_MRZ = 'mrz';

    public const SOURCE_PASSPORT = 'passport';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_CV = 'cv';

    public const SOURCE_EDUCATION_CERT = 'education_cert';

    public const SOURCE_LANGUAGE_CERT = 'language_cert';

    /**
     * @param  DobFlag|null  $flag
     * @param  array<string, mixed>  $mrz
     */
    public function __construct(
        public readonly ?string $dateOfBirth = null,
        public readonly ?string $source = null,
        public readonly ?array $flag = null,
        public readonly array $mrz = [],
    ) {
    }

    public function hasValidDob(): bool
    {
        return is_string($this->dateOfBirth)
            && trim($this->dateOfBirth) !== ''
            && $this->flag === null;
    }

    /**
     * Higher number = stronger provenance.
     */
    public static function sourceStrength(?string $source): int
    {
        return match ($source) {
            self::SOURCE_MANUAL => 100,
            self::SOURCE_MRZ => 80,
            self::SOURCE_PASSPORT => 60,
            self::SOURCE_EDUCATION_CERT, self::SOURCE_LANGUAGE_CERT => 30,
            self::SOURCE_CV => 20,
            default => 0,
        };
    }

    public static function isTrustedPassportSource(?string $source): bool
    {
        return in_array($source, [self::SOURCE_MRZ, self::SOURCE_PASSPORT], true);
    }
}
