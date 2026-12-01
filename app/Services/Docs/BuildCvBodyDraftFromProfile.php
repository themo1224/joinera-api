<?php

namespace App\Services\Docs;

use App\Models\Profile;

/**
 * Builds a Staff-editable plain-text CV body from structured profile fields.
 * Used when an application CV sidecar is missing so Edit is not About-only.
 */
class BuildCvBodyDraftFromProfile
{
    public function handle(Profile $profile, ?string $aboutOverride = null): string
    {
        $sections = [];

        $about = trim((string) ($aboutOverride ?? $profile->about ?? ''));
        if ($about !== '') {
            $sections[] = "Über mich\n".$about;
        }

        $experienceLines = $this->experienceLines($profile);
        if ($experienceLines !== []) {
            $sections[] = "Berufserfahrung\n".implode("\n\n", $experienceLines);
        }

        $educationLines = $this->educationLines($profile);
        if ($educationLines !== []) {
            $sections[] = "Ausbildung\n".implode("\n\n", $educationLines);
        }

        $skills = $this->skillLabels($profile);
        if ($skills !== []) {
            $sections[] = "Kenntnisse\n".implode(', ', $skills);
        }

        $langs = $this->languageLabels($profile);
        if ($langs !== []) {
            $sections[] = "Sprachen\n".implode(', ', $langs);
        }

        $other = $this->otherLines($profile);
        if ($other !== []) {
            $sections[] = "Sonstiges\n".implode("\n", $other);
        }

        return trim(implode("\n\n", $sections));
    }

    /**
     * @return list<string>
     */
    private function experienceLines(Profile $profile): array
    {
        $lines = [];
        foreach (is_array($profile->experiences) ? $profile->experiences : [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $org = $this->str($entry['organization'] ?? null) ?? 'Organisation';
            $role = $this->str($entry['title'] ?? null);
            $loc = $this->str($entry['location'] ?? null);
            $start = $this->str($entry['start'] ?? null) ?? '';
            $end = ! empty($entry['current']) ? 'heute' : ($this->str($entry['end'] ?? null) ?? '');
            $period = trim($start.($end !== '' ? ' – '.$end : ''));
            $desc = $this->str($entry['description'] ?? null);

            $head = $org;
            if ($role !== null) {
                $head .= ' — '.$role;
            }
            if ($loc !== null) {
                $head .= ' ('.$loc.')';
            }
            if ($period !== '') {
                $head .= "\n".$period;
            }
            if ($desc !== null) {
                $head .= "\n".$desc;
            }
            $lines[] = $head;
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function educationLines(Profile $profile): array
    {
        $lines = [];
        foreach (is_array($profile->education_entries) ? $profile->education_entries : [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $degree = $this->str($entry['program'] ?? null)
                ?? $this->str($entry['level'] ?? null)
                ?? 'Ausbildung';
            $school = $this->str($entry['institution'] ?? null);
            $start = $this->str($entry['start'] ?? null);
            $end = $this->str($entry['end'] ?? null);
            $range = null;
            if ($start !== null && $end !== null) {
                $range = $start.'–'.$end;
            } else {
                $range = $start ?? $end;
            }

            $head = $degree;
            if ($school !== null) {
                $head .= ' — '.$school;
            }
            if ($range !== null) {
                $head .= "\n".$range;
            }
            $lines[] = $head;
        }

        if ($lines === []) {
            $scalar = $this->str($profile->education ?? null);
            if ($scalar !== null) {
                $lines[] = $scalar;
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function skillLabels(Profile $profile): array
    {
        $skills = [];
        foreach (is_array($profile->skills) ? $profile->skills : [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $name = $this->str($entry['name'] ?? null);
            if ($name === null) {
                continue;
            }
            $level = $this->str($entry['level'] ?? null);
            $skills[] = $level !== null ? $name.' ('.$level.')' : $name;
        }

        return $skills;
    }

    /**
     * @return list<string>
     */
    private function languageLabels(Profile $profile): array
    {
        $langs = [];
        foreach (is_array($profile->languages) ? $profile->languages : [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $language = $this->str($entry['language'] ?? null);
            if ($language === null) {
                continue;
            }
            $level = $this->str($entry['level'] ?? null);
            $langs[] = $level !== null ? $language.' ('.$level.')' : $language;
        }

        return $langs;
    }

    /**
     * @return list<string>
     */
    private function otherLines(Profile $profile): array
    {
        $lines = [];
        $licenses = is_array($profile->driving_licenses) ? $profile->driving_licenses : [];
        if ($licenses !== []) {
            $lines[] = 'Führerschein: '.implode(', ', array_map('strval', $licenses));
        }
        $note = $this->str($profile->work_residence_note ?? null);
        if ($note !== null) {
            $lines[] = 'Hinweis: '.$note;
        }
        $occupation = $this->str($profile->preferred_occupation ?? null);
        if ($occupation !== null) {
            $lines[] = 'Wunschberuf: '.$occupation;
        }

        return $lines;
    }

    private function str(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
