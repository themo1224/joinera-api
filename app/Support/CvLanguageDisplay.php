<?php

namespace App\Support;

/**
 * Canonical German language names + dedupe for CV / cover rendering.
 */
final class CvLanguageDisplay
{
    /**
     * @var array<string, string>
     */
    private const ALIASES = [
        'german' => 'Deutsch',
        'deutsch' => 'Deutsch',
        'de' => 'Deutsch',
        'english' => 'Englisch',
        'englisch' => 'Englisch',
        'en' => 'Englisch',
        'persian' => 'Persisch',
        'farsi' => 'Persisch',
        'persisch' => 'Persisch',
        'fa' => 'Persisch',
        'french' => 'Französisch',
        'französisch' => 'Französisch',
        'francais' => 'Französisch',
        'français' => 'Französisch',
        'fr' => 'Französisch',
        'turkish' => 'Türkisch',
        'türkisch' => 'Türkisch',
        'turkisch' => 'Türkisch',
        'tr' => 'Türkisch',
        'arabic' => 'Arabisch',
        'arabisch' => 'Arabisch',
        'ar' => 'Arabisch',
        'spanish' => 'Spanisch',
        'spanisch' => 'Spanisch',
        'es' => 'Spanisch',
        'russian' => 'Russisch',
        'russisch' => 'Russisch',
        'ru' => 'Russisch',
    ];

    /**
     * @param  list<array<string, mixed>>|mixed  $languages
     * @return list<string> e.g. ["Persisch (native)", "Deutsch (B2)"]
     */
    public static function formatList(mixed $languages): array
    {
        if (! is_array($languages)) {
            return [];
        }

        /** @var array<string, array{label: string, level: string|null, rank: int}> $best */
        $best = [];

        foreach ($languages as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $rawName = isset($entry['language']) ? trim((string) $entry['language']) : '';
            if ($rawName === '') {
                continue;
            }
            $label = self::canonicalName($rawName);
            $level = isset($entry['level']) ? trim((string) $entry['level']) : '';
            $level = $level !== '' ? $level : null;
            $key = mb_strtolower($label);
            $rank = self::levelRank($level);

            if (! isset($best[$key]) || $rank > $best[$key]['rank']) {
                $best[$key] = [
                    'label' => $label,
                    'level' => $level,
                    'rank' => $rank,
                ];
            }
        }

        $out = [];
        foreach ($best as $row) {
            $out[] = $row['level'] !== null
                ? $row['label'].' ('.$row['level'].')'
                : $row['label'];
        }

        return $out;
    }

    public static function canonicalName(string $name): string
    {
        $trimmed = trim($name);
        $key = mb_strtolower($trimmed);

        return self::ALIASES[$key] ?? $trimmed;
    }

    private static function levelRank(?string $level): int
    {
        if ($level === null) {
            return 0;
        }
        $n = mb_strtolower(trim($level));
        if ($n === 'native' || $n === 'muttersprache' || $n === 'c2') {
            return 100;
        }
        if (preg_match('/^c1$/i', $n) === 1) {
            return 90;
        }
        if (preg_match('/^b2$/i', $n) === 1) {
            return 80;
        }
        if (preg_match('/^b1$/i', $n) === 1) {
            return 70;
        }
        if (preg_match('/^a2$/i', $n) === 1) {
            return 60;
        }
        if (preg_match('/^a1$/i', $n) === 1) {
            return 50;
        }

        return 10;
    }
}
