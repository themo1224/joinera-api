<?php

namespace App\Support;

/**
 * Union-merge structured profile arrays with stable dedupe keys.
 */
final class MergeProfileStructuredLists
{
    /**
     * @param  list<array<string, mixed>>  $existing
     * @param  list<array<string, mixed>>  $incoming
     * @return list<array<string, mixed>>
     */
    public static function mergeSkills(array $existing, array $incoming): array
    {
        /** @var array<string, array<string, mixed>> $byName */
        $byName = [];

        foreach ([$existing, $incoming] as $list) {
            foreach ($list as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $name = trim((string) ($entry['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $key = mb_strtolower($name);
                if (! isset($byName[$key])) {
                    $byName[$key] = $entry;
                    $byName[$key]['name'] = $name;
                    continue;
                }
                $byName[$key] = self::preferRicherRow($byName[$key], $entry);
                $byName[$key]['name'] = $name !== '' ? $name : (string) ($byName[$key]['name'] ?? '');
            }
        }

        return array_values($byName);
    }

    /**
     * @param  list<array<string, mixed>>  $existing
     * @param  list<array<string, mixed>>  $incoming
     * @return list<array<string, mixed>>
     */
    public static function mergeEducationEntries(array $existing, array $incoming): array
    {
        /** @var array<string, array<string, mixed>> $byKey */
        $byKey = [];

        foreach ([$existing, $incoming] as $list) {
            foreach ($list as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $key = self::educationKey($entry);
                if ($key === '') {
                    continue;
                }
                if (! isset($byKey[$key])) {
                    $byKey[$key] = $entry;
                    continue;
                }
                $byKey[$key] = self::preferRicherRow($byKey[$key], $entry);
            }
        }

        return array_values($byKey);
    }

    /**
     * @param  list<array<string, mixed>>  $existing
     * @param  list<array<string, mixed>>  $incoming
     * @return list<array<string, mixed>>
     */
    public static function mergeExperiences(array $existing, array $incoming): array
    {
        /** @var array<string, array<string, mixed>> $byKey */
        $byKey = [];

        foreach ([$existing, $incoming] as $list) {
            foreach ($list as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $key = self::experienceKey($entry);
                if ($key === '') {
                    continue;
                }
                if (! isset($byKey[$key])) {
                    $byKey[$key] = $entry;
                    continue;
                }
                $byKey[$key] = self::preferRicherRow($byKey[$key], $entry);
            }
        }

        return array_values($byKey);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private static function educationKey(array $entry): string
    {
        $parts = [
            mb_strtolower(trim((string) ($entry['level'] ?? ''))),
            mb_strtolower(trim((string) ($entry['institution'] ?? ''))),
            mb_strtolower(trim((string) ($entry['program'] ?? ''))),
            mb_strtolower(trim((string) ($entry['start'] ?? ''))),
        ];

        $key = implode('|', $parts);

        return trim($key, '|') === '' ? '' : $key;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private static function experienceKey(array $entry): string
    {
        $parts = [
            mb_strtolower(trim((string) ($entry['title'] ?? ''))),
            mb_strtolower(trim((string) ($entry['organization'] ?? ''))),
            mb_strtolower(trim((string) ($entry['start'] ?? ''))),
        ];

        $key = implode('|', $parts);

        return trim($key, '|') === '' ? '' : $key;
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private static function preferRicherRow(array $base, array $incoming): array
    {
        $merged = $base;
        foreach ($incoming as $field => $value) {
            if ($value === null) {
                continue;
            }
            if (is_string($value) && trim($value) === '') {
                continue;
            }
            $current = $merged[$field] ?? null;
            if ($current === null || (is_string($current) && trim($current) === '')) {
                $merged[$field] = $value;
            }
        }

        return $merged;
    }
}
