<?php

namespace App\Http\Requests;

use App\Casts\StringListCast;
use App\Models\Profile;
use App\Support\AvailabilitySeasons;
use App\Support\DateOfBirthPlausibility;
use App\Support\GermanBundesland;
use App\Support\SanitizeProfileFreeText;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    private const SCALAR_STRINGS = [
        'language',
        'education',
        'desired_path',
        'preferred_occupation',
        'work_residence_note',
        'about',
        'phone',
        'street',
        'house_number',
        'postal_code',
        'residence_city',
    ];

    private const LABEL_LISTS = [
        'industry',
        'province',
    ];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (self::LABEL_LISTS as $field) {
            if (! $this->exists($field)) {
                continue;
            }
            $raw = $this->input($field);
            if (is_string($raw) || is_numeric($raw)) {
                $merge[$field] = StringListCast::normalize($raw);
            }
        }
        if (array_key_exists('province', $merge) || $this->exists('province')) {
            $raw = $merge['province'] ?? $this->input('province');
            if (is_array($raw)) {
                $merge['province'] = array_values(array_map(
                    static fn (mixed $item): mixed => is_string($item) ? strtoupper(trim($item)) : $item,
                    $raw,
                ));
            } elseif ($raw === null) {
                $merge['province'] = [];
            }
        }
        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'industry' => ['sometimes', 'required', 'array', 'min:1', 'max:60'],
            'industry.*' => ['required', 'string', 'min:1', 'max:255'],
            'province' => ['sometimes', 'nullable', 'array', 'max:16'],
            'province.*' => ['required', 'string', Rule::in(GermanBundesland::CODES)],
            'language' => ['sometimes', 'required', 'string', 'min:1', 'max:255'],
            'education' => ['sometimes', 'nullable', 'string', 'max:255'],
            'desired_path' => ['sometimes', 'nullable', 'string', Rule::in(Profile::DESIRED_PATHS)],
            'desired_path_types' => ['sometimes', 'nullable', 'array', 'max:3'],
            'desired_path_types.*' => ['required', 'string', Rule::in(Profile::DESIRED_PATH_TYPES)],
            'exclusion_keywords' => ['sometimes', 'nullable', 'array', 'max:40'],
            'exclusion_keywords.*' => ['required', 'string', 'min:1', 'max:80'],
            'preferred_occupation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'available_from' => ['sometimes', 'nullable', 'date'],
            'availability_seasons' => ['sometimes', 'nullable', 'array', 'max:12'],
            'availability_seasons.*.season' => ['required', 'string', Rule::in(AvailabilitySeasons::SEASONS)],
            'availability_seasons.*.year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'willing_to_relocate' => ['sometimes', 'nullable', 'boolean'],
            'education_entries' => ['sometimes', 'nullable', 'array', 'max:20'],
            'education_entries.*.level' => ['nullable', 'string', 'max:255'],
            'education_entries.*.institution' => ['nullable', 'string', 'max:255'],
            'education_entries.*.program' => ['nullable', 'string', 'max:255'],
            'education_entries.*.start' => ['nullable', 'string', 'max:32'],
            'education_entries.*.end' => ['nullable', 'string', 'max:32'],
            // Status/levels are coerced in normalize* — AI ingest may store free-form values.
            'education_entries.*.status' => ['nullable', 'string', 'max:32'],
            'education_entries.*.grade_note' => ['nullable', 'string', 'max:255'],
            'experiences' => ['sometimes', 'nullable', 'array', 'max:30'],
            'experiences.*.title' => ['nullable', 'string', 'max:255'],
            'experiences.*.organization' => ['nullable', 'string', 'max:255'],
            'experiences.*.location' => ['nullable', 'string', 'max:255'],
            'experiences.*.start' => ['nullable', 'string', 'max:32'],
            'experiences.*.end' => ['nullable', 'string', 'max:32'],
            'experiences.*.current' => ['nullable', 'boolean'],
            'experiences.*.description' => ['nullable', 'string', 'max:2000'],
            'skills' => ['sometimes', 'nullable', 'array', 'max:50'],
            'skills.*.name' => ['nullable', 'string', 'max:255'],
            'skills.*.level' => ['nullable', 'string', 'max:64'],
            'languages' => ['sometimes', 'nullable', 'array', 'max:20'],
            'languages.*.language' => ['nullable', 'string', 'max:255'],
            'languages.*.level' => ['nullable', 'string', 'max:32'],
            'driving_licenses' => ['sometimes', 'nullable', 'array', 'max:10'],
            'driving_licenses.*' => ['string', 'max:32'],
            'work_residence_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'about' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:64'],
            'street' => ['sometimes', 'nullable', 'string', 'max:255'],
            'house_number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'residence_city' => ['sometimes', 'nullable', 'string', 'max:255'],
            'date_of_birth' => ['sometimes', 'nullable', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->exists('language') && trim((string) $this->input('language')) === '') {
                $validator->errors()->add('language', 'The language field cannot be empty.');
            }

            if ($this->exists('industry') && StringListCast::normalize($this->input('industry')) === []) {
                $validator->errors()->add('industry', 'The industry field must include at least one value.');
            }

            if ($this->exists('date_of_birth')) {
                $raw = $this->input('date_of_birth');
                if ($raw !== null && $raw !== '') {
                    $code = DateOfBirthPlausibility::evaluate((string) $raw);
                    if ($code !== null) {
                        $validator->errors()->add(
                            'date_of_birth',
                            DateOfBirthPlausibility::messageFor($code),
                        );
                    }
                }
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function validatedFields(): array
    {
        $fields = [];

        foreach (self::LABEL_LISTS as $field) {
            if (! $this->exists($field)) {
                continue;
            }

            $fields[$field] = StringListCast::normalize($this->input($field));
        }

        if (array_key_exists('province', $fields)) {
            $normalized = GermanBundesland::normalizeList($fields['province']);
            $fields['province'] = $normalized === [] ? null : $normalized;
        }

        foreach (self::SCALAR_STRINGS as $field) {
            if (! $this->exists($field)) {
                continue;
            }

            $raw = $this->input($field);
            if ($raw === null) {
                $fields[$field] = null;

                continue;
            }

            $trimmed = trim((string) $raw);
            $fields[$field] = $trimmed === '' ? null : $trimmed;
        }

        if (array_key_exists('about', $fields) || array_key_exists('work_residence_note', $fields)) {
            $pair = SanitizeProfileFreeText::sanitizePair(
                array_key_exists('about', $fields) ? $fields['about'] : null,
                array_key_exists('work_residence_note', $fields) ? $fields['work_residence_note'] : null,
            );
            if (array_key_exists('about', $fields)) {
                $fields['about'] = $pair['about'];
            }
            if (array_key_exists('work_residence_note', $fields)) {
                $fields['work_residence_note'] = $pair['work_residence_note'];
            } elseif ($pair['work_residence_note'] !== null && array_key_exists('about', $fields)) {
                // Nationality recovered from junked about — persist on the note field too.
                $fields['work_residence_note'] = $pair['work_residence_note'];
            }
        }

        if ($this->exists('available_from')) {
            $raw = $this->input('available_from');
            $fields['available_from'] = $raw === null || $raw === '' ? null : (string) $raw;
        }

        // When seasons are sent (including []), normalize and derive available_from.
        // A lone available_from without seasons leaves availability_seasons unchanged.
        if ($this->exists('availability_seasons')) {
            $seasons = AvailabilitySeasons::normalize($this->input('availability_seasons'));
            $fields['availability_seasons'] = $seasons === [] ? null : $seasons;
            $fields['available_from'] = AvailabilitySeasons::earliestDate($seasons);
        }

        if ($this->exists('willing_to_relocate')) {
            $fields['willing_to_relocate'] = $this->input('willing_to_relocate') === null
                ? null
                : $this->boolean('willing_to_relocate');
        }

        if ($this->exists('education_entries')) {
            $fields['education_entries'] = $this->normalizeEducationEntries($this->input('education_entries'));
        }

        if ($this->exists('experiences')) {
            $fields['experiences'] = $this->normalizeExperiences($this->input('experiences'));
        }

        if ($this->exists('skills')) {
            $fields['skills'] = $this->normalizeSkills($this->input('skills'));
        }

        if ($this->exists('languages')) {
            $fields['languages'] = $this->normalizeLanguages($this->input('languages'));
        }

        if ($this->exists('driving_licenses')) {
            $fields['driving_licenses'] = $this->normalizeDrivingLicenses($this->input('driving_licenses'));
        }

        if ($this->exists('date_of_birth')) {
            $raw = $this->input('date_of_birth');
            $fields['date_of_birth'] = $raw === null || $raw === '' ? null : (string) $raw;
        }

        if ($this->exists('desired_path_types')) {
            $types = (new Profile)->normalizePathTypes($this->input('desired_path_types'));
            $fields['desired_path_types'] = $types === [] ? null : $types;
            $fields['desired_path'] = match (true) {
                $types === ['ausbildung'] => 'ausbildung',
                $types === ['job'] => 'job',
                $types === ['dual_study'] => 'dual_study',
                count($types) > 1 => 'either',
                default => $this->exists('desired_path')
                    ? ($fields['desired_path'] ?? null)
                    : null,
            };
        } elseif ($this->exists('desired_path')) {
            // Scalar-only updates (e.g. CV ingestion) keep desired_path_types in sync.
            $types = Profile::pathTypesFromDesiredPath(
                is_string($fields['desired_path'] ?? null) ? $fields['desired_path'] : null,
            );
            $fields['desired_path_types'] = $types === [] ? null : $types;
        }

        if ($this->exists('exclusion_keywords')) {
            $raw = $this->input('exclusion_keywords');
            $keywords = [];
            if (is_array($raw)) {
                foreach ($raw as $item) {
                    if (! is_string($item)) {
                        continue;
                    }
                    $trimmed = trim($item);
                    if ($trimmed === '' || in_array($trimmed, $keywords, true)) {
                        continue;
                    }
                    $keywords[] = $trimmed;
                }
            }
            $fields['exclusion_keywords'] = $keywords === [] ? null : $keywords;
        }

        return $fields;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeEducationEntries(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }
            $status = $this->nullableTrim($row['status'] ?? null);
            if ($status !== null && ! in_array($status, ['completed', 'ongoing'], true)) {
                $status = null;
            }
            $entry = [
                'level' => $this->nullableTrim($row['level'] ?? null),
                'institution' => $this->nullableTrim($row['institution'] ?? null),
                'program' => $this->nullableTrim($row['program'] ?? null),
                'start' => $this->nullableTrim($row['start'] ?? null),
                'end' => $this->nullableTrim($row['end'] ?? null),
                'status' => $status,
                'grade_note' => $this->nullableTrim($row['grade_note'] ?? null),
            ];
            if ($this->rowHasValue($entry)) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeExperiences(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }
            $entry = [
                'title' => $this->nullableTrim($row['title'] ?? null),
                'organization' => $this->nullableTrim($row['organization'] ?? null),
                'location' => $this->nullableTrim($row['location'] ?? null),
                'start' => $this->nullableTrim($row['start'] ?? null),
                'end' => $this->nullableTrim($row['end'] ?? null),
                'current' => (bool) ($row['current'] ?? false),
                'description' => $this->nullableTrim($row['description'] ?? null),
            ];
            if ($this->rowHasValue([
                $entry['title'],
                $entry['organization'],
                $entry['location'],
                $entry['start'],
                $entry['end'],
                $entry['description'],
            ]) || $entry['current']) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeSkills(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }
            $name = $this->nullableTrim($row['name'] ?? null);
            if ($name === null) {
                continue;
            }
            $level = $row['level'] ?? null;
            if (is_int($level)) {
                $level = (string) $level;
            } elseif (is_string($level)) {
                $level = trim($level) === '' ? null : trim($level);
            } else {
                $level = null;
            }
            $level = $this->normalizeSkillLevel($level);
            $out[] = ['name' => $name, 'level' => $level];
        }

        return $out;
    }

    /**
     * @return list<array{language: string, level: string|null}>
     */
    private function normalizeLanguages(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }
            $language = $this->nullableTrim($row['language'] ?? null);
            if ($language === null) {
                continue;
            }
            $level = $this->normalizeLanguageLevel($this->nullableTrim($row['level'] ?? null));
            $out[] = ['language' => $language, 'level' => $level];
        }

        return $out;
    }

    /**
     * Map free-form / AI skill levels onto the admin enum; unknown → null (keep the skill name).
     */
    private function normalizeSkillLevel(?string $level): ?string
    {
        if ($level === null) {
            return null;
        }

        $allowed = ['basic', 'good', 'very_good', '1', '2', '3', '4', '5'];
        if (in_array($level, $allowed, true)) {
            return $level;
        }

        $key = strtolower(str_replace(['-', ' '], '_', $level));
        $aliases = [
            'beginner' => 'basic',
            'elementary' => 'basic',
            'grundkenntnisse' => 'basic',
            'anfaenger' => 'basic',
            'anfänger' => 'basic',
            'intermediate' => 'good',
            'average' => 'good',
            'gut' => 'good',
            'mittel' => 'good',
            'advanced' => 'very_good',
            'expert' => 'very_good',
            'fluent' => 'very_good',
            'sehr_gut' => 'very_good',
            'sehrgut' => 'very_good',
            'excellent' => 'very_good',
        ];

        return $aliases[$key] ?? null;
    }

    /**
     * Map free-form / AI language levels onto CEFR / native; unknown → null.
     */
    private function normalizeLanguageLevel(?string $level): ?string
    {
        if ($level === null) {
            return null;
        }

        $allowed = ['A1', 'A2', 'B1', 'B2', 'C1', 'C2', 'native'];
        if (in_array($level, $allowed, true)) {
            return $level;
        }

        $upper = strtoupper(trim($level));
        if (in_array($upper, ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'], true)) {
            return $upper;
        }

        $key = strtolower(str_replace(['-', ' '], '_', $level));
        $aliases = [
            'native' => 'native',
            'muttersprachler' => 'native',
            'muttersprachlich' => 'native',
            'mother_tongue' => 'native',
            'first_language' => 'native',
            'fluent' => 'C1',
            'fliessend' => 'C1',
            'fließend' => 'C1',
            'advanced' => 'C1',
            'intermediate' => 'B1',
            'beginner' => 'A1',
            'elementary' => 'A2',
            'basic' => 'A2',
            'good' => 'B2',
            'very_good' => 'C1',
        ];

        return $aliases[$key] ?? null;
    }

    /**
     * @return list<string>
     */
    private function normalizeDrivingLicenses(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            $value = $this->nullableTrim(is_string($item) || is_numeric($item) ? (string) $item : null);
            if ($value !== null) {
                $out[] = $value;
            }
        }

        return array_values(array_unique($out));
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<int|string, mixed>  $values
     */
    private function rowHasValue(array $values): bool
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
            if ($value !== null && ! is_string($value) && $value !== false) {
                return true;
            }
        }

        return false;
    }
}
