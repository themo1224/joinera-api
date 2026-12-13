<?php

namespace App\Services;

use App\Enums\ApprovalStatus;
use App\Enums\MailboxState;
use App\Enums\Role;
use App\Models\User;

class BuildApplicantDirectoryItem
{
    public function __construct(
        private readonly ResolveIdentityReadiness $readiness,
        private readonly ResolveCandidateEligibility $eligibility,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(User $user): array
    {
        if ($user->role !== Role::User) {
            abort(404);
        }

        $user->loadMissing(['profile.approvedBy', 'cvAsset', 'profileDocumentAssets', 'mailboxIdentity']);

        $profile = $user->profile;
        $mailbox = $user->mailboxIdentity;
        $readiness = $this->readiness->handle($user);
        $eligibility = $this->eligibility->handle($user);

        $approval = ($profile?->approval ?? ApprovalStatus::Pending)->value;
        $approvedBy = $profile?->approvedBy;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'industry' => $profile?->industryList() ?? [],
            'province' => $profile?->provinceList() ?? [],
            'language' => (string) ($profile?->language ?? ''),
            'education' => (string) ($profile?->education ?? ''),
            'desiredPath' => (string) ($profile?->desired_path ?? ''),
            'desiredPathTypes' => $profile?->desiredPathTypes() ?? [],
            'exclusionKeywords' => $profile?->exclusionKeywords() ?? [],
            'preferredOccupation' => (string) ($profile?->preferred_occupation ?? ''),
            'availableFrom' => $profile?->available_from?->format('Y-m-d'),
            'availabilitySeasons' => $profile?->availability_seasons ?? [],
            'willingToRelocate' => $profile?->willing_to_relocate,
            'educationEntries' => $profile?->education_entries ?? [],
            'experiences' => $profile?->experiences ?? [],
            'skills' => $profile?->skills ?? [],
            'languages' => $profile?->languages ?? [],
            'drivingLicenses' => $profile?->driving_licenses ?? [],
            'workResidenceNote' => (string) ($profile?->work_residence_note ?? ''),
            'about' => (string) ($profile?->about ?? ''),
            'phone' => $profile?->phone,
            'street' => $profile?->street,
            'houseNumber' => $profile?->house_number,
            'postalCode' => $profile?->postal_code,
            'residenceCity' => $profile?->residence_city,
            'dateOfBirth' => $profile?->date_of_birth?->format('Y-m-d'),
            'dateOfBirthSource' => is_string($profile?->date_of_birth_source) ? $profile->date_of_birth_source : null,
            'dateOfBirthFlag' => is_array($profile?->date_of_birth_flag) ? $profile->date_of_birth_flag : null,
            'documents' => $user->profileDocumentAssets
                ->map(static fn ($asset): array => $asset->toPublicArray())
                ->values()
                ->all(),
            'hasCv' => $user->cvAsset !== null,
            'cvOriginalName' => $user->cvAsset?->original_name,
            'profileComplete' => $profile?->isComplete($user->cvAsset) ?? false,
            'approval' => $approval,
            'approvedById' => $approvedBy !== null ? (string) $approvedBy->id : null,
            'approvedByEmail' => $approvedBy?->email,
            'approvedAt' => $profile?->approved_at?->toISOString(),
            'readiness' => $readiness['readiness'],
            'readinessReason' => $readiness['reason'],
            'matchEligible' => $eligibility['eligible'],
            'matchEligibilityReasons' => $eligibility['reasons'],
            'mailboxState' => ($mailbox?->state ?? MailboxState::Pending)->value,
            'mailboxDomain' => $mailbox?->domain,
            'mailboxAddress' => $mailbox?->address,
            'mailboxLastSyncedAt' => $mailbox?->last_synced_at?->toISOString(),
            'mailboxLastSyncError' => $mailbox?->last_sync_error,
            'createdAt' => $user->created_at?->toISOString() ?? now()->toISOString(),
        ];
    }
}
