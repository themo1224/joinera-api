<?php

namespace App\Services;

use App\Models\AdminAlert;
use App\Models\MailboxIdentity;

class RecordMailboxDisconnectedAlert
{
    public function handle(MailboxIdentity $mailbox, string $code = 'gmx_auth_failed'): void
    {
        $userId = (int) $mailbox->user_id;

        $alreadyOpen = AdminAlert::query()
            ->where('kind', AdminAlert::KIND_MAILBOX_DISCONNECTED)
            ->where('payload->user_id', $userId)
            ->exists();

        if ($alreadyOpen) {
            return;
        }

        AdminAlert::query()->create([
            'kind' => AdminAlert::KIND_MAILBOX_DISCONNECTED,
            'site' => null,
            'payload' => [
                'user_id' => $userId,
                'mailbox_identity_id' => (int) $mailbox->id,
                'address' => (string) $mailbox->address,
                'code' => $code,
                'message' => sprintf(
                    'GMX mailbox disconnected for applicant #%d (%s): %s',
                    $userId,
                    (string) $mailbox->address,
                    $code,
                ),
            ],
        ]);
    }
}
