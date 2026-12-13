<?php

namespace App\Services\Documents;

use App\Models\Profile;
use App\Support\Documents\PassportDobExtraction;
use Carbon\Carbon;

/**
 * Persist passport-sourced DOB onto the profile with overwrite rules.
 *
 * Strength: manual > mrz > passport > weaker (cv/certs/null).
 */
final class ApplyPassportDateOfBirth
{
    /**
     * @return array{
     *   action: 'fill'|'upgrade'|'flag'|'skip'|'protected',
     *   date_of_birth: ?string,
     *   source: ?string,
     *   flag: ?array{code: string, value: ?string, message: string, source: ?string}
     * }
     */
    public function apply(
        Profile $profile,
        PassportDobExtraction $extraction,
        bool $upgradeWeaker = true,
        bool $save = true,
    ): array {
        $currentDob = $this->currentDobString($profile);
        $currentSource = is_string($profile->date_of_birth_source) ? $profile->date_of_birth_source : null;
        $protected = $this->isProtected($profile, $currentSource);

        if (! $extraction->hasValidDob()) {
            $flag = $extraction->flag ?? [
                'code' => 'unreadable',
                'value' => null,
                'message' => 'Passport date of birth could not be read.',
                'source' => $extraction->source,
            ];
            $profile->date_of_birth_flag = $this->flagPayload($flag);
            if ($save) {
                $profile->save();
            }

            return [
                'action' => 'flag',
                'date_of_birth' => $currentDob,
                'source' => $currentSource,
                'flag' => $profile->date_of_birth_flag,
            ];
        }

        /** @var string $newDob */
        $newDob = $extraction->dateOfBirth;
        /** @var string $newSource */
        $newSource = $extraction->source ?? PassportDobExtraction::SOURCE_PASSPORT;

        if ($protected) {
            if ($currentDob !== null && $currentDob !== $newDob) {
                $profile->date_of_birth_flag = $this->flagPayload([
                    'code' => 'passport_dob_differs',
                    'value' => $newDob,
                    'message' => 'Passport DOB differs from staff-edited value. Review and correct manually if needed.',
                    'source' => $newSource,
                ]);
                if ($save) {
                    $profile->save();
                }

                return [
                    'action' => 'protected',
                    'date_of_birth' => $currentDob,
                    'source' => $currentSource,
                    'flag' => $profile->date_of_birth_flag,
                ];
            }

            // Protected empty or same value: leave value; clear stale unreadables if same.
            if ($currentDob === $newDob) {
                $profile->date_of_birth_flag = null;
                if ($save) {
                    $profile->save();
                }
            }

            return [
                'action' => 'skip',
                'date_of_birth' => $currentDob,
                'source' => $currentSource,
                'flag' => is_array($profile->date_of_birth_flag) ? $profile->date_of_birth_flag : null,
            ];
        }

        if ($currentDob === $newDob && $currentSource === $newSource) {
            $profile->date_of_birth_flag = null;
            if ($save) {
                $profile->save();
            }

            return [
                'action' => 'skip',
                'date_of_birth' => $currentDob,
                'source' => $currentSource,
                'flag' => null,
            ];
        }

        $currentStrength = PassportDobExtraction::sourceStrength($currentSource);
        $newStrength = PassportDobExtraction::sourceStrength($newSource);

        $canWrite = $currentDob === null
            || ($upgradeWeaker && $newStrength > $currentStrength)
            || ($currentSource === PassportDobExtraction::SOURCE_PASSPORT
                && $newSource === PassportDobExtraction::SOURCE_MRZ)
            || ($currentSource === PassportDobExtraction::SOURCE_MRZ
                && $newSource === PassportDobExtraction::SOURCE_MRZ
                && $currentDob !== $newDob);

        if (! $canWrite) {
            return [
                'action' => 'skip',
                'date_of_birth' => $currentDob,
                'source' => $currentSource,
                'flag' => is_array($profile->date_of_birth_flag) ? $profile->date_of_birth_flag : null,
            ];
        }

        $action = $currentDob === null ? 'fill' : 'upgrade';
        $profile->date_of_birth = $newDob;
        $profile->date_of_birth_source = $newSource;
        $profile->date_of_birth_flag = null;
        $profile->clearEditedFlags(['date_of_birth']);
        if ($save) {
            $profile->save();
        }

        return [
            'action' => $action,
            'date_of_birth' => $newDob,
            'source' => $newSource,
            'flag' => null,
        ];
    }

    /**
     * Staff PATCH of DOB: mark as manual and clear residual flag.
     */
    public function markManual(Profile $profile, ?string $dateOfBirth, bool $save = false): void
    {
        $profile->date_of_birth = $dateOfBirth;
        $profile->date_of_birth_source = $dateOfBirth !== null && $dateOfBirth !== ''
            ? PassportDobExtraction::SOURCE_MANUAL
            : null;
        $profile->date_of_birth_flag = null;
        if ($save) {
            $profile->save();
        }
    }

    private function isProtected(Profile $profile, ?string $currentSource): bool
    {
        if ($currentSource === PassportDobExtraction::SOURCE_MANUAL) {
            return true;
        }

        return $profile->shouldProtectFromParse('date_of_birth');
    }

    private function currentDobString(Profile $profile): ?string
    {
        $raw = $profile->date_of_birth;
        if ($raw instanceof \DateTimeInterface) {
            return Carbon::instance($raw)->format('Y-m-d');
        }

        if (is_string($raw) && trim($raw) !== '') {
            return trim($raw);
        }

        return null;
    }

    /**
     * @param  array{code: string, value: ?string, message: string, source: ?string}  $flag
     * @return array{code: string, value: ?string, message: string, source: ?string, at: string}
     */
    private function flagPayload(array $flag): array
    {
        return [
            'code' => $flag['code'],
            'value' => $flag['value'] ?? null,
            'message' => $flag['message'],
            'source' => $flag['source'] ?? null,
            'at' => now()->toIso8601String(),
        ];
    }
}
