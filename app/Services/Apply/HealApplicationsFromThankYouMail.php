<?php

namespace App\Services\Apply;

use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Enums\MailboxMessageDirection;
use App\Events\ApplicationStatusChanged;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\MailboxIdentity;
use App\Models\MailboxMessage;
use App\Services\ResolveOpenBlockEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * After IMAP sync: heal paused/applying apps that clicked Absenden but missed on-page thank-you
 * when a clear employer receipt lands in the candidate GMX inbox.
 */
final class HealApplicationsFromThankYouMail
{
    private const HEALABLE_STOPS = [
        'confirmation_not_found',
        'confirmation_ambiguous',
        'form_still_open',
    ];

    public function __construct(
        private readonly MatchMailboxApplyReceipt $matcher,
        private readonly ResolveOpenBlockEvents $resolveOpenBlockEvents,
    ) {}

    /**
     * @return array{healed: int, considered: int, skipped: int}
     */
    public function forMailbox(MailboxIdentity $mailbox): array
    {
        $userId = (int) $mailbox->user_id;
        if ($userId <= 0) {
            return ['healed' => 0, 'considered' => 0, 'skipped' => 0];
        }

        $messages = MailboxMessage::query()
            ->where('mailbox_identity_id', $mailbox->id)
            ->where('direction', MailboxMessageDirection::Inbound)
            ->orderByDesc('id')
            ->limit(40)
            ->get();

        $healed = 0;
        $considered = 0;
        $skipped = 0;

        foreach ($messages as $message) {
            $classified = $this->matcher->classify(
                (string) $message->subject,
                $message->body_text,
                is_string($message->from_address ?? null) ? $message->from_address : null,
            );
            if (! $classified['ok']) {
                $skipped++;

                continue;
            }

            $apps = Application::query()
                ->with(['listing', 'applyAttempts' => fn ($q) => $q->orderByDesc('id')])
                ->where('user_id', $userId)
                ->whereIn('status', [ApplicationStatus::Applying, ApplicationStatus::Paused])
                ->orderByDesc('id')
                ->limit(30)
                ->get();

            foreach ($apps as $application) {
                $considered++;
                if ($this->tryHeal($application, $message, $classified)) {
                    $healed++;
                    break;
                }
            }
        }

        if ($healed > 0) {
            Log::info('mailbox.thank_you_heal', [
                'mailbox_identity_id' => $mailbox->id,
                'user_id' => $userId,
                'healed' => $healed,
                'considered' => $considered,
            ]);
        }

        return compact('healed', 'considered', 'skipped');
    }

    /**
     * @param  array{ok: bool, reason: string, matched_phrase: string|null}  $classified
     */
    private function tryHeal(Application $application, MailboxMessage $message, array $classified): bool
    {
        /** @var ApplyAttempt|null $latest */
        $latest = $application->applyAttempts->first();
        if ($latest === null || $latest->kind === ApplyAttemptKind::Success) {
            return false;
        }

        if (! $this->isHealableStop((string) $latest->stop_reason)) {
            return false;
        }

        if (! $this->hadSubmitClicked($latest)) {
            return false;
        }

        $attemptAt = $latest->created_at;
        $mailAt = $message->received_at ?? $message->created_at;
        if ($attemptAt !== null && $mailAt !== null && $mailAt->lt($attemptAt->copy()->subMinutes(30))) {
            return false;
        }
        if ($attemptAt !== null && $mailAt !== null && $mailAt->gt($attemptAt->copy()->addDays(7))) {
            return false;
        }

        $listing = $application->listing;
        $affinity = $this->matcher->employerAffinity(
            (string) $message->from_address,
            (string) $message->subject,
            [
                'company' => $listing?->company,
                'apply_url' => $listing?->apply_url,
                'url' => $listing?->url,
                'title' => $listing?->title,
            ],
        );

        // Require subject/body receipt; prefer employer affinity when multiple apps compete.
        // Affinity 0 still allowed when only one healable app exists for this user+window.
        if ($affinity < 1 && ! $this->isSoleHealableCandidate($application)) {
            return false;
        }

        return $this->markSubmittedFromMailbox($application, $latest, $message, $classified, $affinity);
    }

    private function isHealableStop(string $stopReason): bool
    {
        $base = strtolower(trim(explode(':', $stopReason, 2)[0]));
        if (in_array($base, self::HEALABLE_STOPS, true)) {
            return true;
        }

        // Never heal validation / missing_info / challenges.
        if (
            str_starts_with($base, 'form_validation')
            || str_starts_with($base, 'missing_info')
            || str_starts_with($base, 'captcha')
            || str_starts_with($base, 'login')
        ) {
            return false;
        }

        return false;
    }

    private function hadSubmitClicked(ApplyAttempt $attempt): bool
    {
        $plan = is_array($attempt->form_plan) ? $attempt->form_plan : [];
        if (! empty($plan['submit_clicked'])) {
            return true;
        }
        $funnel = $plan['funnel']['reached'] ?? $plan['funnel_reached'] ?? null;
        if (is_array($funnel) && in_array('submitted', $funnel, true)) {
            return true;
        }

        // Confirmation audit sometimes records Absenden without funnel.
        $conf = is_array($plan['confirmation'] ?? null) ? $plan['confirmation'] : [];
        if (! empty($conf['submit_clicked'])) {
            return true;
        }

        return false;
    }

    private function isSoleHealableCandidate(Application $application): bool
    {
        $count = Application::query()
            ->where('user_id', $application->user_id)
            ->whereIn('status', [ApplicationStatus::Applying, ApplicationStatus::Paused])
            ->whereHas('applyAttempts', function ($q): void {
                $q->whereIn('kind', [
                    ApplyAttemptKind::Retryable->value,
                    ApplyAttemptKind::Challenge->value,
                ])->where(function ($inner): void {
                    foreach (self::HEALABLE_STOPS as $stop) {
                        $inner->orWhere('stop_reason', 'like', $stop.'%');
                    }
                });
            })
            ->count();

        return $count <= 1;
    }

    /**
     * @param  array{ok: bool, reason: string, matched_phrase: string|null}  $classified
     */
    private function markSubmittedFromMailbox(
        Application $application,
        ApplyAttempt $latest,
        MailboxMessage $message,
        array $classified,
        int $affinity,
    ): bool {
        $did = false;

        DB::transaction(function () use (
            $application,
            $latest,
            $message,
            $classified,
            $affinity,
            &$did,
        ): void {
            /** @var Application $locked */
            $locked = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [ApplicationStatus::Applying, ApplicationStatus::Paused], true)) {
                return;
            }

            /** @var ApplyAttempt|null $attempt */
            $attempt = ApplyAttempt::query()
                ->where('application_id', $locked->id)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            if ($attempt === null || $attempt->id !== $latest->id) {
                return;
            }
            if ($attempt->kind === ApplyAttemptKind::Success) {
                return;
            }
            if (! $this->isHealableStop((string) $attempt->stop_reason)) {
                return;
            }

            $from = $locked->status->value;
            $locked->status = ApplicationStatus::Submitted;
            $locked->save();

            ApplicationStatusChanged::dispatch(
                $locked->id,
                $from,
                ApplicationStatus::Submitted->value,
            );

            $ref = 'mailbox:'.$message->id;
            $phrase = $classified['matched_phrase'] ?? (string) $message->subject;
            $plan = is_array($attempt->form_plan) ? $attempt->form_plan : [];
            $plan['confirmation'] = array_merge(
                is_array($plan['confirmation'] ?? null) ? $plan['confirmation'] : [],
                [
                    'detected' => true,
                    'method' => 'mailbox',
                    'reference_source' => 'mailbox_receipt',
                    'matched_phrase' => $phrase,
                    'mailbox_message_id' => $message->id,
                    'mailbox_from' => $message->from_address,
                    'mailbox_subject' => $message->subject,
                    'mailbox_affinity' => $affinity,
                    'mailbox_classify' => $classified['reason'],
                ],
            );

            $attempt->kind = ApplyAttemptKind::Success;
            $attempt->stop_reason = null;
            $attempt->confirmation_reference = mb_substr($ref.'|'.(string) $phrase, 0, 255);
            $attempt->form_plan = $plan;
            $attempt->save();

            $this->resolveOpenBlockEvents->forApplication((int) $locked->id);
            $did = true;
        });

        return $did;
    }
}
