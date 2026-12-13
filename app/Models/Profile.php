<?php

namespace App\Models;

use App\Casts\StringListCast;
use App\Enums\ApprovalStatus;
use App\Enums\ParseStatus;
use App\Support\DetectListingPathType;
use App\Support\EducationRequirement;
use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'industry',
    'city',
    'province',
    'language',
    'education',
    'desired_path',
    'desired_path_types',
    'exclusion_keywords',
    'preferred_occupation',
    'available_from',
    'availability_seasons',
    'willing_to_relocate',
    'education_entries',
    'experiences',
    'skills',
    'languages',
    'driving_licenses',
    'work_residence_note',
    'about',
    'phone',
    'street',
    'house_number',
    'postal_code',
    'residence_city',
    'master_cv_body',
    'date_of_birth',
    'date_of_birth_source',
    'date_of_birth_flag',
    'parse_status',
    'user_edited_fields',
    'priorities',
    'approval',
    'approved_by',
    'approved_at',
])]
class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory;

    public const DEFAULT_PRIORITIES = ['industry'];

    public const DESIRED_PATHS = ['ausbildung', 'job', 'dual_study', 'either'];

    public const DESIRED_PATH_TYPES = DetectListingPathType::ALL;

    private const NAMED_FIELDS = [
        'industry',
        'language',
        'education',
        'desired_path',
        'desired_path_types',
        'exclusion_keywords',
        'preferred_occupation',
        'about',
        'work_residence_note',
        'phone',
        'street',
        'house_number',
        'postal_code',
        'residence_city',
        'date_of_birth',
        'education_entries',
        'experiences',
        'skills',
        'languages',
        'driving_licenses',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'industry' => StringListCast::class,
            'city' => StringListCast::class,
            'province' => StringListCast::class,
            'desired_path_types' => 'array',
            'exclusion_keywords' => 'array',
            'parse_status' => ParseStatus::class,
            'user_edited_fields' => 'array',
            'priorities' => 'array',
            'approval' => ApprovalStatus::class,
            'approved_at' => 'datetime',
            'available_from' => 'date',
            'availability_seasons' => 'array',
            'willing_to_relocate' => 'boolean',
            'education_entries' => 'array',
            'experiences' => 'array',
            'skills' => 'array',
            'languages' => 'array',
            'driving_licenses' => 'array',
            'date_of_birth' => 'date',
            'date_of_birth_flag' => 'array',
        ];
    }

    /**
     * Allowed match path types. Dual study is opt-in (not implied by "either").
     *
     * @return list<string>
     */
    public function desiredPathTypes(): array
    {
        $stored = $this->normalizePathTypes($this->desired_path_types);
        if ($stored !== []) {
            return $stored;
        }

        return self::pathTypesFromDesiredPath(
            is_string($this->desired_path) ? $this->desired_path : null,
        );
    }

    /**
     * Map legacy scalar desired_path to multi-select types.
     *
     * @return list<string>
     */
    public static function pathTypesFromDesiredPath(?string $desiredPath): array
    {
        return match ($desiredPath) {
            DetectListingPathType::AUSBILDUNG => [DetectListingPathType::AUSBILDUNG],
            DetectListingPathType::JOB => [DetectListingPathType::JOB],
            DetectListingPathType::DUAL_STUDY => [DetectListingPathType::DUAL_STUDY],
            'either' => [DetectListingPathType::AUSBILDUNG, DetectListingPathType::JOB],
            default => [],
        };
    }

    /**
     * Human-readable German label for a path type (CV / prompts).
     */
    public static function labelForPathType(string $type): string
    {
        return match ($type) {
            DetectListingPathType::AUSBILDUNG => 'Ausbildung',
            DetectListingPathType::DUAL_STUDY => 'Duales Studium',
            DetectListingPathType::JOB => 'Job',
            default => $type,
        };
    }

    /**
     * Comma-joined labels for the profile's allowed path types.
     */
    public function desiredPathTypesLabel(): string
    {
        $labels = [];
        foreach ($this->desiredPathTypes() as $type) {
            $labels[] = self::labelForPathType($type);
        }

        return implode(', ', $labels);
    }

    /**
     * @return list<string>
     */
    public function exclusionKeywords(): array
    {
        $raw = is_array($this->exclusion_keywords) ? $this->exclusion_keywords : [];
        $out = [];
        foreach ($raw as $item) {
            if (! is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed === '' || in_array($trimmed, $out, true)) {
                continue;
            }
            $out[] = $trimmed;
        }

        return $out;
    }

    /**
     * Sync scalar desired_path from multi-select types for older completeness gates.
     *
     * @param  list<string>  $types
     */
    public function syncDesiredPathFromTypes(array $types): void
    {
        $normalized = $this->normalizePathTypes($types);
        $this->desired_path_types = $normalized === [] ? null : $normalized;

        $this->desired_path = match (true) {
            $normalized === [DetectListingPathType::AUSBILDUNG] => DetectListingPathType::AUSBILDUNG,
            $normalized === [DetectListingPathType::JOB] => DetectListingPathType::JOB,
            $normalized === [DetectListingPathType::DUAL_STUDY] => DetectListingPathType::DUAL_STUDY,
            count($normalized) > 1 => 'either',
            default => $this->desired_path,
        };
    }

    /**
     * @param  mixed  $raw
     * @return list<string>
     */
    public function normalizePathTypes(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (! is_string($item)) {
                continue;
            }
            $value = trim($item);
            if (! in_array($value, self::DESIRED_PATH_TYPES, true) || in_array($value, $out, true)) {
                continue;
            }
            $out[] = $value;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    public function industryList(): array
    {
        return StringListCast::normalize($this->industry);
    }

    /**
     * @return list<string>
     */
    public function cityList(): array
    {
        return StringListCast::normalize($this->city);
    }

    /**
     * @return list<string>
     */
    public function provinceList(): array
    {
        return StringListCast::normalize($this->province);
    }

    public static function joinLabels(mixed $value): string
    {
        return implode(', ', StringListCast::normalize($value));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function approveOnce(User $actor): void
    {
        if ($this->approval === ApprovalStatus::Approved) {
            return;
        }

        $this->approval = ApprovalStatus::Approved;
        $this->approved_by = $actor->id;
        $this->approved_at = now();
        $this->save();
    }

    /**
     * @return list<string>
     */
    public function ensurePriorities(): array
    {
        $normalized = $this->normalizedPriorities();

        if ($this->priorities !== $normalized) {
            $this->priorities = $normalized;
            $this->save();
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $priorities
     * @return bool True when the stored order changed
     */
    public function setPriorities(array $priorities): bool
    {
        $next = array_values($priorities);
        $current = $this->normalizedPriorities();

        if ($next === $current) {
            if ($this->priorities === null || $this->priorities === []) {
                $this->priorities = $next;
                $this->save();
            }

            return false;
        }

        $this->priorities = $next;
        $this->save();

        return true;
    }

    /**
     * @return list<string>
     */
    public function normalizedPriorities(): array
    {
        /** @var list<string>|null $priorities */
        $priorities = $this->priorities;

        if ($priorities === self::DEFAULT_PRIORITIES) {
            return self::DEFAULT_PRIORITIES;
        }

        // Temporarily coerce legacy industry/city/province orders to industry-only.
        return self::DEFAULT_PRIORITIES;
    }

    /**
     * CV is optional enrichment — completeness is structured profile fields only.
     * Preferred province list is optional (empty = all provinces).
     * Legacy preferred city list is unused for completeness.
     */
    public function isComplete(?CvAsset $cvAsset = null): bool
    {
        return $this->industryList() !== []
            && $this->isFilled($this->language)
            && $this->isFilled($this->education)
            && $this->isFilled($this->desired_path);
    }

    /**
     * When scalar education is empty, sync from the highest-ranked education entry level.
     */
    public function syncEducationFromEntriesIfEmpty(): void
    {
        if ($this->isFilled($this->education)) {
            return;
        }

        $highest = $this->highestEducationEntryLevel();
        if ($highest !== null) {
            $this->education = $highest;
        }
    }

    public function highestEducationEntryLevel(): ?string
    {
        $entries = is_array($this->education_entries) ? $this->education_entries : [];
        $ranks = new EducationRequirement;
        $bestLevel = null;
        $bestRank = 0;

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $level = isset($entry['level']) && is_string($entry['level']) ? $entry['level'] : null;
            $rank = $ranks->rank($level);
            if ($rank !== null && $rank > $bestRank) {
                $bestRank = $rank;
                $bestLevel = trim($level ?? '');
            } elseif ($rank === null && $bestLevel === null && $this->isFilled($level)) {
                $bestLevel = trim((string) $level);
            }
        }

        return $this->isFilled($bestLevel) ? $bestLevel : null;
    }

    /**
     * @param  list<string>  $fields
     */
    public function markFieldsEdited(array $fields): void
    {
        $edited = $this->editedFields();

        foreach ($fields as $field) {
            if (in_array($field, self::NAMED_FIELDS, true) && ! in_array($field, $edited, true)) {
                $edited[] = $field;
            }
        }

        $this->user_edited_fields = $edited;
    }

    /**
     * @return list<string>
     */
    public function editedFields(): array
    {
        /** @var list<string>|null $fields */
        $fields = $this->user_edited_fields;

        return array_values(array_filter(
            $fields ?? [],
            fn (mixed $field): bool => is_string($field) && in_array($field, self::NAMED_FIELDS, true),
        ));
    }

    public function isFieldEdited(string $field): bool
    {
        return in_array($field, $this->editedFields(), true);
    }

    /**
     * Staff "edited" flags from an empty Save should not block CV/AI fill.
     * Only protect fields that are both marked edited and currently non-empty.
     */
    public function shouldProtectFromParse(string $field): bool
    {
        if (! $this->isFieldEdited($field)) {
            return false;
        }

        return $this->fieldHasParseContent($field);
    }

    public function fieldHasParseContent(string $field): bool
    {
        $current = $this->{$field} ?? null;

        if (is_array($current)) {
            return $current !== [];
        }

        if ($current instanceof \DateTimeInterface) {
            return true;
        }

        if (is_string($current)) {
            return trim($current) !== '';
        }

        return $current !== null;
    }

    /**
     * @param  list<string>  $fields
     */
    public function clearEditedFlags(array $fields): void
    {
        if ($fields === []) {
            return;
        }

        $remove = array_fill_keys($fields, true);
        $this->user_edited_fields = array_values(array_filter(
            $this->editedFields(),
            static fn (string $field): bool => ! isset($remove[$field]),
        ));
    }

    /**
     * After a full education_entries replace, refresh the scalar education summary.
     */
    public function syncEducationFromEntries(): void
    {
        $highest = $this->highestEducationEntryLevel();
        if ($highest !== null) {
            $this->education = $highest;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toOwnerArray(?CvAsset $cvAsset = null): array
    {
        $cvAsset ??= $this->user?->cvAsset;

        return [
            ...$this->toFieldArray($cvAsset),
            'cv' => $cvAsset === null ? null : [
                'original_name' => $cvAsset->original_name,
                'mime' => $cvAsset->mime,
                'size' => $cvAsset->size,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toStaffArray(?CvAsset $cvAsset = null): array
    {
        return $this->toFieldArray($cvAsset ?? $this->user?->cvAsset);
    }

    /**
     * @return array<string, mixed>
     */
    private function toFieldArray(?CvAsset $cvAsset): array
    {
        return [
            'industry' => $this->industryList(),
            'province' => $this->provinceList(),
            'language' => $this->language,
            'education' => $this->education,
            'desired_path' => $this->desired_path,
            'desired_path_types' => $this->desiredPathTypes(),
            'exclusion_keywords' => $this->exclusionKeywords(),
            'preferred_occupation' => $this->preferred_occupation,
            'available_from' => $this->available_from?->format('Y-m-d'),
            'availability_seasons' => $this->availability_seasons ?? [],
            'willing_to_relocate' => $this->willing_to_relocate,
            'education_entries' => $this->education_entries ?? [],
            'experiences' => $this->experiences ?? [],
            'skills' => $this->skills ?? [],
            'languages' => $this->languages ?? [],
            'driving_licenses' => $this->driving_licenses ?? [],
            'work_residence_note' => $this->work_residence_note,
            'about' => $this->about,
            'phone' => $this->phone,
            'street' => $this->street,
            'house_number' => $this->house_number,
            'postal_code' => $this->postal_code,
            'residence_city' => $this->residence_city,
            // Boolean only — full master CV text is served via staff profile/cv/text.
            'has_master_cv' => is_string($this->master_cv_body) && trim($this->master_cv_body) !== '',
            'date_of_birth' => $this->date_of_birth?->format('Y-m-d'),
            'date_of_birth_source' => is_string($this->date_of_birth_source) ? $this->date_of_birth_source : null,
            'date_of_birth_flag' => is_array($this->date_of_birth_flag) ? $this->date_of_birth_flag : null,
            'complete' => $this->isComplete($cvAsset),
            'parse_status' => ($this->parse_status ?? ParseStatus::Unparsed)->value,
            'approval' => ($this->approval ?? ApprovalStatus::Pending)->value,
            'documents' => $this->user?->relationLoaded('profileDocumentAssets')
                ? $this->user->profileDocumentAssets->map(
                    static fn (ProfileDocumentAsset $asset): array => $asset->toPublicArray(),
                )->values()->all()
                : [],
        ];
    }

    private function isFilled(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}
