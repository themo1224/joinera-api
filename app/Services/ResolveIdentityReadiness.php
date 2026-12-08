<?php

namespace App\Services;

use App\Enums\MailboxState;
use App\Models\User;

class ResolveIdentityReadiness
{
    /**
     * Identity readiness for apply setup.
     *
     * Mode B company-site apply uses the Candidate GMX mailbox + profile/docs.
     * Board SiteIdentity is optional for now (UI fan-out hidden); do not block
     * readiness on healthy/unpaused site logins.
     *
     * @return array{readiness: string, reason: string}
     */
    public function handle(User $user): array
    {
        if ($this->mailboxModeUnset()) {
            return $this->result('needs_staff', 'mailbox_provider_unset');
        }

        $mailbox = $user->mailboxIdentity;

        if ($mailbox === null || $mailbox->state !== MailboxState::Ready) {
            return $this->result('needs_staff', 'mailbox_not_ready');
        }

        return $this->result('ready', 'ready');
    }

    private function mailboxModeUnset(): bool
    {
        $mode = config('joinera.mailbox.mode');

        return ! is_string($mode) || $mode === '';
    }

    /**
     * @return array{readiness: string, reason: string}
     */
    private function result(string $readiness, string $reason): array
    {
        return [
            'readiness' => $readiness,
            'reason' => $reason,
        ];
    }
}
