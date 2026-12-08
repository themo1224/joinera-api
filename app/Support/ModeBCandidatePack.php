<?php

namespace App\Support;

use App\Enums\MailboxState;
use App\Models\MailboxIdentity;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Builds the Candidate pack for Mode B apply context (no secrets).
 */
class ModeBCandidatePack
{
    /**
     * @return array{
     *     name: string|null,
     *     apply_email: string|null,
     *     date_of_birth: string|null,
     *     city: list<mixed>,
     *     province: list<mixed>,
     *     language: string|null,
     *     education: string|null,
     *     desired_path: string|null,
     *     desired_path_types: list<string>,
     *     preferred_occupation: string|null,
     *     available_from: string|null,
     *     willing_to_relocate: bool|null,
     *     about: string|null,
     *     cover_letter: string|null,
     *     work_residence_note: string|null,
     *     driving_licenses: list<mixed>,
     *     education_entries: list<mixed>,
     *     experiences: list<mixed>,
     *     skills: list<mixed>,
     *     languages: list<mixed>
     * }
     */
    public static function fromUser(User $user): array
    {
        $profile = $user->relationLoaded('profile')
            ? $user->profile
            : $user->profile()->first();

        $mailbox = $user->relationLoaded('mailboxIdentity')
            ? $user->mailboxIdentity
            : $user->mailboxIdentity()->first();

        return self::fromParts($user, $profile, $mailbox);
    }

    /**
     * Empty pack when the application has no user row (should not happen in production).
     *
     * @return array{
     *     name: string|null,
     *     apply_email: string|null,
     *     date_of_birth: string|null,
     *     city: list<mixed>,
     *     province: list<mixed>,
     *     language: string|null,
     *     education: string|null,
     *     desired_path: string|null,
     *     desired_path_types: list<string>,
     *     preferred_occupation: string|null,
     *     available_from: string|null,
     *     willing_to_relocate: bool|null,
     *     about: string|null,
     *     cover_letter: string|null,
     *     work_residence_note: string|null,
     *     driving_licenses: list<mixed>,
     *     education_entries: list<mixed>,
     *     experiences: list<mixed>,
     *     skills: list<mixed>,
     *     languages: list<mixed>
     * }
     */
    public static function empty(): array
    {
        return self::fromParts(new User(['name' => '']), null, null);
    }

    /**
     * @return array{
     *     name: string|null,
     *     apply_email: string|null,
     *     phone: string|null,
     *     salutation: string,
     *     job_source: string,
     *     date_of_birth: string|null,
     *     city: list<mixed>,
     *     province: list<mixed>,
     *     language: string|null,
     *     education: string|null,
     *     desired_path: string|null,
     *     desired_path_types: list<string>,
     *     preferred_occupation: string|null,
     *     available_from: string|null,
     *     willing_to_relocate: bool|null,
     *     about: string|null,
     *     cover_letter: string|null,
     *     work_residence_note: string|null,
     *     driving_licenses: list<mixed>,
     *     education_entries: list<mixed>,
     *     experiences: list<mixed>,
     *     skills: list<mixed>,
     *     languages: list<mixed>
     * }
     */
    public static function fromParts(User $user, ?Profile $profile, ?MailboxIdentity $mailbox): array
    {
        $name = trim((string) $user->name);

        return [
            'name' => $name !== '' ? $name : null,
            // GMX apply mailbox only — never User.email / personal login.
            'apply_email' => self::gmxApplyEmail($mailbox),
            // Structured phone first; env fallback only when empty. About free-text remains worker fallback.
            'phone' => self::nullableString($profile?->phone ?? null)
                ?? self::nullableString(config('joinera.mode_b.fallback_phone')),
            'salutation' => self::nullableString($profile?->getAttribute('salutation') ?? null)
                ?? self::inferSalutationFromName($name)
                ?? 'Herr',
            'job_source' => 'Ausbildung.de',
            'date_of_birth' => self::dateString($profile?->date_of_birth),
            'city' => self::list($profile?->city),
            'province' => self::list($profile?->province),
            'street' => self::nullableString($profile?->street ?? null),
            'house_number' => self::nullableString($profile?->house_number ?? null),
            'postal_code' => self::nullableString($profile?->postal_code ?? null),
            'residence_city' => self::nullableString($profile?->residence_city ?? null),
            'language' => self::nullableString($profile?->language),
            'education' => self::nullableString($profile?->education),
            'desired_path' => self::nullableString($profile?->desired_path),
            'desired_path_types' => $profile !== null ? $profile->desiredPathTypes() : [],
            'preferred_occupation' => self::nullableString($profile?->preferred_occupation),
            'available_from' => self::dateString($profile?->available_from),
            'willing_to_relocate' => is_bool($profile?->willing_to_relocate) ? $profile->willing_to_relocate : null,
            'about' => self::nullableString($profile?->about),
            // Filled by InternalModeBContextController from cover artifact sidecar when present.
            'cover_letter' => null,
            'work_residence_note' => self::nullableString($profile?->work_residence_note),
            'driving_licenses' => self::list($profile?->driving_licenses),
            'education_entries' => self::list($profile?->education_entries),
            'experiences' => self::list($profile?->experiences),
            'skills' => self::list($profile?->skills),
            'languages' => self::list($profile?->languages),
        ];
    }

    /**
     * Ready + allowed GMX host only. Personal User.email must never appear here.
     */
    private static function gmxApplyEmail(?MailboxIdentity $mailbox): ?string
    {
        if ($mailbox === null || $mailbox->state !== MailboxState::Ready) {
            return null;
        }

        $address = self::nullableString($mailbox->address);
        if ($address === null) {
            return null;
        }

        $validator = app(GmxAddressValidator::class);
        if (! $validator->isAllowed($address)) {
            return null;
        }

        return $validator->normalize($address);
    }

    private static function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Light first-name heuristic when profiles.salutation is empty (APM Anrede).
     */
    private static function inferSalutationFromName(string $fullName): ?string
    {
        $first = strtolower(trim(explode(' ', $fullName, 2)[0] ?? ''));
        if ($first === '') {
            return null;
        }

        static $feminine = [
            'mehrnaz', 'anna', 'anne', 'maria', 'marie', 'sara', 'sarah', 'julia', 'laura',
            'lisa', 'nina', 'mira', 'zahra', 'fatemeh', 'maryam', 'elham', 'narges', 'sofia',
            'sophie', 'emma', 'lena', 'lea', 'mia', 'hannah', 'jennifer', 'jessica', 'nadine',
            'sabine', 'petra', 'claudia', 'monika', 'birgit', 'susanne', 'katharina', 'christina',
        ];

        return in_array($first, $feminine, true) ? 'Frau' : null;
    }

    private static function dateString(mixed $value): ?string
    {
        if ($value instanceof Carbon) {
            return $value->format('Y-m-d');
        }

        if (is_string($value) && trim($value) !== '') {
            return Carbon::parse($value)->format('Y-m-d');
        }

        return null;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values($value);
    }
}
