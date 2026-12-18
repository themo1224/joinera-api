<?php

namespace App\Support;

/**
 * Strip form/UI junk (APM nationality option dumps, "nicht ausgewählt", Bitte wählen,
 * captcha/filter Label:value lines) from profile free-text before persistence.
 * Keep clean "Staatsangehörigkeit: …" and useful form-replay Label:value lines.
 */
final class SanitizeProfileFreeText
{
    private const MAX_CHARS = 2000;

    private const PLACEHOLDER_LINE_RE =
        '/^(bitte\s*(w[äa]hlen|ausw[äa]hlen)|dokument-?typ\s*w[äa]hlen|w[äa]hlen\s*sie|please\s*select|select\s*(a\s*)?(type|document)|nicht\s*ausgew[äa]hlt|not\s*selected|keine\s*angabe|—|-|\.{3}|…)[\s.…\-]*$/iu';

    /**
     * Same shape as Plan 40 / upsertLabeledLines (`Label: value`).
     * Colon only — never treat hyphens in ids like v-0-filter-label-2 as separators.
     */
    private const LABELED_LINE_RE = '/^\s*([^:\n]{2,120}?)\s*:\s*(.+?)\s*$/u';

    /**
     * @return array{about: ?string, work_residence_note: ?string}
     */
    public static function sanitizePair(?string $about, ?string $workResidenceNote): array
    {
        $nationality = self::extractNationalityLabel($about)
            ?? self::extractNationalityLabel($workResidenceNote);

        $cleanAbout = self::sanitizeAbout($about);
        $cleanNote = self::sanitizeWorkResidenceNote($workResidenceNote);
        $cleanNote = self::mergeNationalityIntoNote($cleanNote, $nationality);

        return [
            'about' => $cleanAbout,
            'work_residence_note' => $cleanNote,
        ];
    }

    public static function sanitizeAbout(?string $text): ?string
    {
        return self::sanitizeFreeText($text);
    }

    public static function sanitizeWorkResidenceNote(?string $text): ?string
    {
        return self::sanitizeFreeText($text);
    }

    public static function isFormJunkBlob(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return false;
        }

        if (self::isPlaceholderOnly($trimmed)) {
            return true;
        }

        return self::looksLikeNationalityOptionDump($trimmed);
    }

    /**
     * Recover "Staatsangehörigkeit: {value}" from labeled lines or option-dump tails.
     */
    public static function extractNationalityLabel(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $trimmed = trim($text);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match(
            '/(?:Staatsangeh[öo]rigkeit|Nationalit[äa]t|Citizenship)\s*:\s*([^\n,;]+)/iu',
            $trimmed,
            $m,
        ) === 1) {
            $value = trim($m[1]);
            $value = self::stripPlaceholderPrefix($value);
            if ($value !== '' && ! self::looksLikeNationalityOptionDump($value) && mb_strlen($value) <= 80) {
                return 'Staatsangehörigkeit: '.$value;
            }
        }

        if (! self::looksLikeNationalityOptionDump($trimmed)) {
            return null;
        }

        // Live APM dump tails: "… ar: iranisch" or ": iranisch"
        if (preg_match('/:\s*([A-Za-zÄÖÜäöüß]{3,40}isch)\s*$/u', $trimmed, $m) === 1) {
            return 'Staatsangehörigkeit: '.$m[1];
        }

        return null;
    }

    public static function mergeNationalityIntoNote(?string $note, ?string $nationalityLine): ?string
    {
        if ($nationalityLine === null || trim($nationalityLine) === '') {
            return $note;
        }

        $nationalityLine = trim($nationalityLine);
        $noteTrimmed = is_string($note) ? trim($note) : '';

        if ($noteTrimmed !== '' && preg_match('/Staatsangeh[öo]rigkeit\s*:/iu', $noteTrimmed) === 1) {
            return $noteTrimmed;
        }

        if ($noteTrimmed === '') {
            return mb_substr($nationalityLine, 0, self::MAX_CHARS);
        }

        return mb_substr($noteTrimmed."\n".$nationalityLine, 0, self::MAX_CHARS);
    }

    private static function sanitizeFreeText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $trimmed = trim($text);
        if ($trimmed === '') {
            return null;
        }

        $lines = preg_split('/\R/u', $trimmed) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (self::isPlaceholderOnly($line) || self::looksLikeNationalityOptionDump($line)) {
                continue;
            }
            // Drop lines that are mostly UI chrome prefixes then option soup.
            $withoutPlaceholder = self::stripPlaceholderPrefix($line);
            if ($withoutPlaceholder !== $line && self::looksLikeNationalityOptionDump($withoutPlaceholder)) {
                continue;
            }
            // Captcha / job-board filter Label:value — never persist on About.
            if (self::isJunkLabeledFormAnswerLine($line)) {
                continue;
            }
            $kept[] = $line;
        }

        if ($kept === []) {
            return null;
        }

        $joined = trim(implode("\n", $kept));
        $joined = preg_replace('/[ \t]+/u', ' ', $joined) ?? $joined;
        $joined = trim($joined);

        if ($joined === '' || self::isFormJunkBlob($joined)) {
            return null;
        }

        return mb_substr($joined, 0, self::MAX_CHARS);
    }

    /**
     * Label:value lines whose label is a non-profile missing_info junk key.
     */
    public static function isJunkLabeledFormAnswerLine(string $line): bool
    {
        $t = trim($line);
        if ($t === '' || preg_match(self::LABELED_LINE_RE, $t, $m) !== 1) {
            return false;
        }

        $label = trim($m[1]);

        return MissingInfoProfileTargets::isNonProfileMissingLabel($label);
    }

    private static function isPlaceholderOnly(string $text): bool
    {
        $normalized = trim($text);
        $normalized = preg_replace('/^[(\[{«"\']+/u', '', $normalized) ?? $normalized;
        $normalized = preg_replace('/[)\]}»"\']+$/u', '', $normalized) ?? $normalized;
        $normalized = trim($normalized);

        if ($normalized === '') {
            return true;
        }

        return preg_match(self::PLACEHOLDER_LINE_RE, $normalized) === 1;
    }

    private static function stripPlaceholderPrefix(string $text): string
    {
        $out = preg_replace(
            '/^\(?\s*nicht\s*ausgew[äa]hlt\s*\)?\s*/iu',
            '',
            trim($text),
        ) ?? trim($text);

        return trim($out);
    }

    /**
     * APM-style nationality option dumps: many adjectival *isch tokens,
     * often prefixed with (nicht ausgewählt).
     */
    private static function looksLikeNationalityOptionDump(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return false;
        }

        $ischHits = preg_match_all('/\b[\p{L}]+isch\b/u', $trimmed) ?: 0;
        $hasPlaceholderChrome = preg_match('/nicht\s*ausgew[äa]hlt/iu', $trimmed) === 1
            || preg_match('/bitte\s*(w[äa]hlen|ausw[äa]hlen)/iu', $trimmed) === 1;

        if ($hasPlaceholderChrome && $ischHits >= 2) {
            return true;
        }

        if ($ischHits < 3) {
            return false;
        }

        // Dense option soup: many *isch tokens, little sentence punctuation.
        $sentencePunct = preg_match_all('/[.!?]/u', $trimmed) ?: 0;
        $words = preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $wordCount = count($words);

        if ($wordCount > 0 && ($ischHits / $wordCount) >= 0.45 && $sentencePunct === 0) {
            return true;
        }

        if ($ischHits >= 5 && $sentencePunct === 0 && $wordCount <= ($ischHits + 4)) {
            return true;
        }

        // Explicit nationality chrome + option list without a clean single value line.
        if (
            preg_match('/staatsangeh[öo]rigkeit|nationalit[äa]t|citizenship/iu', $trimmed) === 1
            && $ischHits >= 3
            && $sentencePunct === 0
        ) {
            return true;
        }

        return false;
    }
}
