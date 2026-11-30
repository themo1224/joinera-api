<?php

namespace App\Support;

/**
 * Shared password policy for GMX + job-board logins.
 * Meets typical DE portal rules: length + letter + digit + special.
 */
final class StrongPortalPassword
{
    public const MIN_LENGTH = 10;

    public static function isValid(string $password): bool
    {
        if (strlen($password) < self::MIN_LENGTH) {
            return false;
        }

        if (! preg_match('/[A-Za-z]/u', $password)) {
            return false;
        }

        if (! preg_match('/[0-9]/u', $password)) {
            return false;
        }

        if (! preg_match('/[^A-Za-z0-9]/u', $password)) {
            return false;
        }

        return true;
    }

    public static function message(): string
    {
        return 'Password must be at least 10 characters and include a letter, a number, and a special character.';
    }
}
