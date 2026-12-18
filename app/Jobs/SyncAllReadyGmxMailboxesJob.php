<?php

namespace App\Jobs;

use App\Enums\MailboxState;
use App\Models\MailboxIdentity;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Periodic GMX IMAP sweep.
 *
 * Includes Failed as well as Ready: a transient auth/network blip marks the
 * mailbox Failed, and Sync Now was the only recovery path until this job
 * retried it. Pending (no verified credentials yet) stays out.
 */
class SyncAllReadyGmxMailboxesJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        MailboxIdentity::query()
            ->whereIn('state', [MailboxState::Ready, MailboxState::Failed])
            ->whereNotNull('password')
            ->orderBy('id')
            ->pluck('id')
            ->each(function (int $id): void {
                SyncGmxMailboxJob::dispatch($id);
            });
    }
}
