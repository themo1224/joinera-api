<?php

namespace App\Jobs;

use App\Contracts\MailboxInboundSync;
use App\Enums\MailboxState;
use App\Models\MailboxIdentity;
use App\Services\Apply\HealApplicationsFromThankYouMail;
use App\Services\RecordMailboxDisconnectedAlert;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncGmxMailboxJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $mailboxIdentityId)
    {
    }

    public function handle(
        MailboxInboundSync $inboundSync,
        RecordMailboxDisconnectedAlert $recordMailboxDisconnectedAlert,
        HealApplicationsFromThankYouMail $healThankYouMail,
    ): void {
        $mailbox = MailboxIdentity::query()->find($this->mailboxIdentityId);

        if ($mailbox === null) {
            return;
        }

        if ($mailbox->state !== MailboxState::Ready && $mailbox->state !== MailboxState::Failed) {
            return;
        }

        if ((string) $mailbox->password === '') {
            $mailbox->forceFill([
                'state' => MailboxState::Failed,
                'last_sync_error' => 'gmx_auth_failed',
            ])->save();

            $recordMailboxDisconnectedAlert->handle($mailbox, 'gmx_auth_failed');

            return;
        }

        $result = $inboundSync->sync($mailbox);
        if ($result->authFailed || $result->error !== null) {
            return;
        }

        $fresh = MailboxIdentity::query()->find($this->mailboxIdentityId);
        if ($fresh !== null) {
            $healThankYouMail->forMailbox($fresh);
        }
    }
}
