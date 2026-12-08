<?php

namespace App\Support;

/**
 * Shared option label resolution for Mode B form-map / unexpected-controls.
 * Mirrors browser-worker form-match pickOption / resolveOptionLabel rules.
 */
final class ModeBOptionMatch
{
    // Trailing dots / ellipsis are common on Concludis/EDEKA ("Bitte wählen...").
    private const PLACEHOLDER = '/^(bitte\s*w[äae]{1,2}hlen|dokument-?typ\s*w[äae]{1,2}hlen|w[äae]{1,2}hlen\s*sie|please\s*select|select\s*(a\s*)?(type|document)|keine\s*angabe|—|-|\.{3}|…)[\s.…\-]*$/iu';

    /**
     * @param  list<string>  $options
     */
    public static function isPlaceholder(string $option): bool
    {
        $t = trim($option);

        return $t === '' || (bool) preg_match(self::PLACEHOLDER, $t);
    }

    /**
     * @param  list<mixed>  $options
     * @return list<string>
     */
    public static function normalizeOptions(array $options): array
    {
        $out = [];
        foreach ($options as $opt) {
            if (is_string($opt) && trim($opt) !== '') {
                $out[] = trim($opt);
            } elseif (is_array($opt)) {
                $lab = isset($opt['label']) && is_string($opt['label']) ? trim($opt['label']) : '';
                if ($lab !== '') {
                    $out[] = $lab;
                }
            }
        }

        return $out;
    }

    /**
     * Resolve a needle to an exact option label, or null.
     *
     * @param  list<mixed>  $options
     */
    public static function resolve(?string $needle, array $options): ?string
    {
        $opts = self::normalizeOptions($options);
        if ($opts === []) {
            return null;
        }

        $n = mb_strtolower(trim((string) $needle));
        if ($n === '' || self::isPlaceholder((string) $needle)) {
            return null;
        }

        foreach ($opts as $o) {
            if (mb_strtolower($o) === $n) {
                return self::isPlaceholder($o) ? null : $o;
            }
        }

        $synonyms = [
            'germany' => ['deutschland', 'de', 'deu'],
            'deutschland' => ['germany', 'de', 'deu'],
            'de' => ['deutschland', 'germany'],
            'austria' => ['österreich', 'oesterreich', 'at'],
            'österreich' => ['austria', 'at'],
            'switzerland' => ['schweiz', 'ch'],
            'schweiz' => ['switzerland', 'ch'],
            'herr' => ['mr', 'männlich', 'male', 'm'],
            'frau' => ['ms', 'mrs', 'miss', 'weiblich', 'female', 'f', 'w'],
            'mr' => ['herr', 'männlich'],
            'mrs' => ['frau', 'weiblich'],
            'ms' => ['frau', 'weiblich'],
        ];
        if (isset($synonyms[$n])) {
            foreach ($synonyms[$n] as $alt) {
                foreach ($opts as $o) {
                    if (mb_strtolower($o) === $alt || str_starts_with(mb_strtolower($o), $alt)) {
                        return $o;
                    }
                }
            }
        }

        $localeMap = [
            'de' => ['deutsch', 'german'],
            'en' => ['englisch', 'english'],
            'fr' => ['französisch', 'franzosisch', 'french'],
            'es' => ['spanisch', 'spanish'],
            'it' => ['italienisch', 'italian'],
            'tr' => ['türkisch', 'turkisch', 'turkish'],
            'ar' => ['arabisch', 'arabic'],
            'fa' => ['farsi', 'persisch', 'persian'],
            'nl' => ['niederländisch', 'niederlandisch', 'dutch'],
        ];
        if (isset($localeMap[$n])) {
            foreach ($localeMap[$n] as $label) {
                foreach ($opts as $o) {
                    $ol = mb_strtolower($o);
                    if ($ol === $label || str_starts_with($ol, $label)) {
                        return $o;
                    }
                }
            }
        }

        if (mb_strlen($n) >= 3) {
            foreach ($opts as $o) {
                if (self::isPlaceholder($o)) {
                    continue;
                }
                $ol = mb_strtolower($o);
                if (str_contains($ol, $n) || (mb_strlen($ol) >= 3 && str_contains($n, $ol))) {
                    return $o;
                }
            }
        }

        $tokens = preg_split('/[^a-z0-9äöüß]+/iu', $n) ?: [];
        $tokens = array_values(array_filter(
            array_map(static fn (string $t): string => mb_strtolower($t), $tokens),
            static fn (string $t): bool => mb_strlen($t) >= 4,
        ));
        if ($tokens === []) {
            return null;
        }

        $best = null;
        $bestHits = 0;
        foreach ($opts as $o) {
            if (self::isPlaceholder($o)) {
                continue;
            }
            $ol = mb_strtolower($o);
            $hits = 0;
            foreach ($tokens as $t) {
                if (str_contains($ol, $t)) {
                    $hits++;
                }
            }
            if ($hits > $bestHits) {
                $bestHits = $hits;
                $best = $o;
            }
        }

        return $bestHits > 0 ? $best : null;
    }

    /**
     * Max-apply: first non-placeholder option, optionally preferring needles.
     *
     * @param  list<mixed>  $options
     * @param  list<string>  $prefer
     */
    public static function bestEffort(array $options, array $prefer = []): ?string
    {
        $opts = self::normalizeOptions($options);
        if ($opts === []) {
            return null;
        }

        foreach ($prefer as $needle) {
            $hit = self::resolve($needle, $opts);
            if ($hit !== null && ! self::isPlaceholder($hit)) {
                return $hit;
            }
        }

        foreach ($opts as $o) {
            if (! self::isPlaceholder($o)) {
                return $o;
            }
        }

        return null;
    }
}
