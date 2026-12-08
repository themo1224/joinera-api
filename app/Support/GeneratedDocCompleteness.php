<?php

namespace App\Support;

/**
 * Detects truncated / mid-sentence LLM CV and cover letter output.
 */
final class GeneratedDocCompleteness
{
    /**
     * @param  list<string>  $allowedClosings  Extra complete endings (e.g. German letter closings)
     */
    public static function isComplete(string $text, ?string $finishReason = null, array $allowedClosings = []): bool
    {
        if (self::wasTruncatedByModel($finishReason)) {
            return false;
        }

        $trim = trim($text);
        if ($trim === '') {
            return false;
        }

        if (self::endsWithAllowedClosing($trim, $allowedClosings)) {
            return true;
        }

        // Complete sentence / clause ending (CV about paragraphs).
        if (preg_match('/[.!?…]["»]?\s*$/u', $trim) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Cover letters MUST end with an allowed German closing — a trailing period alone is not enough.
     *
     * @param  list<string>  $requiredClosings
     */
    public static function isCoverComplete(string $text, ?string $finishReason, array $requiredClosings): bool
    {
        if (self::wasTruncatedByModel($finishReason)) {
            return false;
        }

        $trim = trim($text);
        if ($trim === '') {
            return false;
        }

        return self::endsWithAllowedClosing($trim, $requiredClosings);
    }

    /**
     * @param  list<string>  $allowedClosings
     */
    public static function endsWithAllowedClosing(string $text, array $allowedClosings): bool
    {
        $trim = trim($text);
        foreach ($allowedClosings as $closing) {
            $closing = trim($closing);
            if ($closing !== '' && str_ends_with(mb_strtolower($trim), mb_strtolower($closing))) {
                return true;
            }
        }

        return false;
    }

    public static function wasTruncatedByModel(?string $finishReason): bool
    {
        if ($finishReason === null || $finishReason === '') {
            return false;
        }

        $normalized = strtolower(trim($finishReason));

        return in_array($normalized, [
            'length',
            'max_tokens',
            'max_token',
            'maxtokens',
            'max_output_tokens',
            'maxoutputtokens',
        ], true);
    }
}
