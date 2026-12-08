<?php

namespace App\Support;

use App\Models\Profile;

/**
 * Formats structured profile fields for LLM CV / cover prompts.
 */
class ProfilePromptContext
{
    /**
     * @return list<string>
     */
    public static function lines(Profile $profile): array
    {
        $lines = [
            'Profile:',
            '- Industry: '.Profile::joinLabels($profile->industry),
            '- App language: '.($profile->language ?? ''),
            '- Education level (matching): '.($profile->education ?? ''),
            '- Allowed job types: '.$profile->desiredPathTypesLabel(),
            '- Preferred occupation: '.($profile->preferred_occupation ?? ''),
            '- Available from: '.($profile->available_from?->format('Y-m-d') ?? ''),
            '- Available seasons: '.AvailabilitySeasons::formatLabels(
                is_array($profile->availability_seasons) ? $profile->availability_seasons : []
            ),
            '- Willing to relocate: '.self::boolLabel($profile->willing_to_relocate),
        ];

        $about = trim((string) ($profile->about ?? ''));
        if ($about !== '') {
            $lines[] = '- About / strengths: '.$about;
        }

        $note = trim((string) ($profile->work_residence_note ?? ''));
        if ($note !== '') {
            $lines[] = '- Residence / work note: '.$note;
        }

        $licenses = is_array($profile->driving_licenses) ? $profile->driving_licenses : [];
        if ($licenses !== []) {
            $lines[] = '- Driving license: '.implode(', ', array_map('strval', $licenses));
        }

        $lines = [...$lines, ...self::listBlock('Education (details)', self::formatEducationEntries($profile))];
        $lines = [...$lines, ...self::listBlock('Work experience', self::formatExperiences($profile))];
        $lines = [...$lines, ...self::listBlock('Skills', self::formatSkills($profile))];
        $lines = [...$lines, ...self::listBlock('Languages', self::formatLanguages($profile))];

        return $lines;
    }

    private static function boolLabel(mixed $value): string
    {
        if ($value === true) {
            return 'yes';
        }
        if ($value === false) {
            return 'no';
        }

        return '';
    }

    /**
     * @param  list<string>  $items
     * @return list<string>
     */
    private static function listBlock(string $title, array $items): array
    {
        if ($items === []) {
            return [];
        }

        return ['', $title.':', ...array_map(fn (string $item): string => '- '.$item, $items)];
    }

    /**
     * @return list<string>
     */
    private static function formatEducationEntries(Profile $profile): array
    {
        $entries = is_array($profile->education_entries) ? $profile->education_entries : [];
        $out = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $parts = array_filter([
                self::str($entry['level'] ?? null),
                self::str($entry['program'] ?? null),
                self::str($entry['institution'] ?? null),
                self::range(self::str($entry['start'] ?? null), self::str($entry['end'] ?? null)),
                self::str($entry['status'] ?? null),
                self::str($entry['grade_note'] ?? null),
            ]);
            if ($parts !== []) {
                $out[] = implode(' | ', $parts);
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function formatExperiences(Profile $profile): array
    {
        $entries = is_array($profile->experiences) ? $profile->experiences : [];
        $out = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $end = ! empty($entry['current']) ? 'present' : self::str($entry['end'] ?? null);
            $parts = array_filter([
                self::str($entry['title'] ?? null),
                self::str($entry['organization'] ?? null),
                self::str($entry['location'] ?? null),
                self::range(self::str($entry['start'] ?? null), $end),
                self::str($entry['description'] ?? null),
            ]);
            if ($parts !== []) {
                $out[] = implode(' | ', $parts);
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function formatSkills(Profile $profile): array
    {
        $entries = is_array($profile->skills) ? $profile->skills : [];
        $out = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $name = self::str($entry['name'] ?? null);
            if ($name === null) {
                continue;
            }
            $level = self::str($entry['level'] ?? null);
            $out[] = $level !== null ? $name.' ('.$level.')' : $name;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function formatLanguages(Profile $profile): array
    {
        $entries = is_array($profile->languages) ? $profile->languages : [];
        $out = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $language = self::str($entry['language'] ?? null);
            if ($language === null) {
                continue;
            }
            $level = self::str($entry['level'] ?? null);
            $out[] = $level !== null ? $language.' ('.$level.')' : $language;
        }

        return $out;
    }

    private static function str(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function range(?string $start, ?string $end): ?string
    {
        if ($start === null && $end === null) {
            return null;
        }
        if ($start !== null && $end !== null) {
            return $start.'–'.$end;
        }

        return $start ?? $end;
    }
}
