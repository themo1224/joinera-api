<?php

namespace App\Services;

use App\Contracts\MailboxInboundSync;
use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Enums\ApprovalStatus;
use App\Enums\MailboxState;
use App\Enums\SiteIdentityState;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\MailboxIdentity;
use App\Models\SiteIdentity;
use App\Services\Apply\TransitionApplicationOnApplyOutcome;
use App\Services\ArbeitsagenturDe\ArbeitsagenturDeListingApplyUrlUpgrader;
use App\Services\Azubiyo\AzubiyoExternalApplyResolver;
use App\Support\ApplyUrlPreference;
use App\Support\GmxAddressValidator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Exclusive Mode B claim for an Application already in applying.
 *
 * Creates an open ApplyAttempt (kind null) when claimable.
 * When status is applying but gates fail, writes a hard_fail
 * ApplyAttempt with a stop_reason so Staff never see a silent hang.
 *
 * Company-site apply (PRD 1.8 / plan 3): requires approved + complete profile
 * and a Ready allowed-GMX apply mailbox (never personal User.email).
 * Board SiteIdentity is NOT a claim gate for company URLs.
 * Board-only URLs hard-fail unless joinera.mode_b.allow_board_apply (legacy probes).
 */
class ClaimApplyingApplication
{
    public function __construct(
        private readonly TransitionApplicationOnApplyOutcome $transition = new TransitionApplicationOnApplyOutcome,
        private readonly ?ClassifyListingApplyLink $classifyListingApplyLink = null,
    ) {}

    public function handle(int $applicationId): ?ApplyAttempt
    {
        // Heal Failed GMX outside the claim lock — IMAP must not hold lockForUpdate.
        $this->healFailedMailboxBeforeClaim($applicationId);

        return DB::transaction(function () use ($applicationId): ?ApplyAttempt {
            /** @var Application|null $application */
            $application = Application::query()->whereKey($applicationId)->lockForUpdate()->first();
            if ($application === null) {
                return null;
            }

            if ($application->status === ApplicationStatus::Submitted) {
                return null;
            }

            if ($application->status !== ApplicationStatus::Applying) {
                return null;
            }

            $open = ApplyAttempt::query()
                ->where('application_id', $application->id)
                ->whereNull('kind')
                ->first();
            if ($open !== null) {
                return $open;
            }

            if (! $this->profileApproved($application)) {
                return $this->finalizeHardFail($application, 'profile_not_approved');
            }

            if (! $this->profileComplete($application)) {
                return $this->finalizeHardFail($application, 'profile_incomplete');
            }

            if (! $this->mailboxReady($application)) {
                return $this->finalizeHardFail($application, 'mailbox_not_ready');
            }

            $target = $this->applyTarget($application);

            // Azubiyo intake may have stored the /bewerben/ exit URL before interstitial
            // resolution existed — upgrade the listing once before failing closed.
            if ($target === 'board' || $target === 'missing') {
                $application->loadMissing('listing');
                $listing = $application->listing;

                if ($listing !== null) {
                    $source = (string) ($application->site ?: $listing->source);

                    if ($source === 'azubiyo') {
                        $target = app(AzubiyoExternalApplyResolver::class)->upgradeListingApplyUrl($listing);
                    } elseif ($source === 'arbeitsagentur.de') {
                        $target = app(ArbeitsagenturDeListingApplyUrlUpgrader::class)->upgradeListingApplyUrl($listing);
                    }

                    $application->unsetRelation('listing');
                }
            }

            if ($target === 'company') {
                $application->loadMissing('listing');
                $probeUrl = $application->listing?->apply_url ?: $application->listing?->url;
                $source = (string) ($application->site ?: $application->listing?->source);

                // A2 — AI apply-URL gate with rule fail-closed backup.
                $classifier = $this->classifyListingApplyLink ?? app(ClassifyListingApplyLink::class);
                $reason = $classifier->claimIssue(
                    $source,
                    is_string($probeUrl) ? $probeUrl : null,
                    $application->listing,
                );
                if ($reason !== null) {
                    return $this->finalizeHardFail($application, $reason);
                }

                if (app(ProbeCompanyApplyUrl::class)->isDead(is_string($probeUrl) ? $probeUrl : null)) {
                    return $this->finalizeHardFail($application, 'apply_url_not_found');
                }

                $attempt = new ApplyAttempt;
                $attempt->application_id = $application->id;
                $attempt->kind = null;
                $attempt->confirmation_reference = null;
                $attempt->save();

                return $attempt;
            }

            // Legacy board Easy-Apply (opt-in only).
            if ($target === 'board' && (bool) config('joinera.mode_b.allow_board_apply', false)) {
                if (! $this->siteReady($application)) {
                    return $this->finalizeHardFail($application, 'no_healthy_site');
                }

                $attempt = new ApplyAttempt;
                $attempt->application_id = $application->id;
                $attempt->kind = null;
                $attempt->confirmation_reference = null;
                $attempt->save();

                return $attempt;
            }

            return $this->finalizeHardFail($application, 'missing_company_apply_url');
        });
    }

    private function profileApproved(Application $application): bool
    {
        $application->loadMissing('user.profile');
        $profile = $application->user?->profile;

        return $profile !== null && $profile->approval === ApprovalStatus::Approved;
    }

    private function profileComplete(Application $application): bool
    {
        $application->loadMissing(['user.profile', 'user.cvAsset']);
        $user = $application->user;
        $profile = $user?->profile;

        if ($profile === null) {
            return false;
        }

        return $profile->isComplete($user->cvAsset);
    }

    /**
     * One inline Sync-now equivalent when the apply mailbox is Failed.
     * Transient GMX blips left mailboxes Failed until Staff clicked Sync;
     * claim would hard-fail mailbox_not_ready even though credentials were fine.
     */
    private function healFailedMailboxBeforeClaim(int $applicationId): void
    {
        $userId = Application::query()->whereKey($applicationId)->value('user_id');
        if ($userId === null) {
            return;
        }

        /** @var MailboxIdentity|null $mailbox */
        $mailbox = MailboxIdentity::query()
            ->where('user_id', $userId)
            ->where('state', MailboxState::Failed)
            ->first();

        if ($mailbox === null || (string) $mailbox->password === '') {
            return;
        }

        if (! app(GmxAddressValidator::class)->isAllowed((string) $mailbox->address)) {
            return;
        }

        try {
            app(MailboxInboundSync::class)->sync($mailbox);
        } catch (Throwable) {
            // GmxImapSync / FakeMailboxInboundSync already persist Failed + error.
        }
    }

    private function mailboxReady(Application $application): bool
    {
        /** @var MailboxIdentity|null $mailbox */
        $mailbox = MailboxIdentity::query()
            ->where('user_id', $application->user_id)
            ->where('state', MailboxState::Ready)
            ->first();

        if ($mailbox === null) {
            return false;
        }

        return app(GmxAddressValidator::class)->isAllowed((string) $mailbox->address);
    }

    private function siteReady(Application $application): bool
    {
        return SiteIdentity::query()
            ->where('user_id', $application->user_id)
            ->where('site', $application->site)
            ->where('state', SiteIdentityState::Healthy)
            ->where('paused', false)
            ->exists();
    }

    /**
     * @return 'company'|'board'|'missing'
     */
    private function applyTarget(Application $application): string
    {
        $application->loadMissing('listing');
        $listing = $application->listing;
        if ($listing === null) {
            return 'missing';
        }

        $url = $listing->apply_url ?: $listing->url;
        $source = (string) ($application->site ?: $listing->source);

        return ApplyUrlPreference::applyTarget($source, $url);
    }

    private function finalizeHardFail(Application $application, string $stopReason): ApplyAttempt
    {
        $attempt = new ApplyAttempt;
        $attempt->application_id = $application->id;
        $attempt->kind = ApplyAttemptKind::HardFail;
        $attempt->stop_reason = $stopReason;
        $attempt->confirmation_reference = null;
        $attempt->save();

        // Nested transaction joins the outer claim lock; pause after attempt is durable.
        $this->transition->pause($application);

        return $attempt;
    }
}
