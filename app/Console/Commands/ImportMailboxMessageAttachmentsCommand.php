<?php

namespace App\Console\Commands;

use App\Models\MailboxMessage;
use App\Services\Gmx\MinimalImapClient;
use App\Services\PersistMailboxMessageAttachments;
use Illuminate\Console\Command;

class ImportMailboxMessageAttachmentsCommand extends Command
{
    protected $signature = 'mailbox:import-attachments {message_id : mailbox_messages.id}';

    protected $description = 'Re-fetch IMAP file attachments for one stored mailbox message (e.g. BA password PDF).';

    public function handle(
        MinimalImapClient $client,
        PersistMailboxMessageAttachments $persistMailboxMessageAttachments,
    ): int {
        $message = MailboxMessage::with('mailboxIdentity')->find((int) $this->argument('message_id'));

        if ($message === null || $message->mailboxIdentity === null) {
            $this->error('Message or mailbox not found.');

            return self::FAILURE;
        }

        $mailbox = $message->mailboxIdentity;
        $password = (string) $mailbox->password;
        if ($password === '') {
            $this->error('Mailbox password missing.');

            return self::FAILURE;
        }

        $host = (string) config('joinera.mailbox.imap.host', 'imap.gmx.net');
        $port = (int) config('joinera.mailbox.imap.port', 143);
        $enc = (string) config('joinera.mailbox.imap.encryption', 'starttls');

        $socket = $client->connect($host, $port, $enc);
        try {
            $client->login($socket, $mailbox->address, $password);
            $client->selectInbox($socket);
            $uid = $client->resolveUidForProviderId($socket, (string) $message->provider_message_id);
            if ($uid === null) {
                $this->error('IMAP UID not found for provider_message_id.');

                return self::FAILURE;
            }
            $attachments = $client->fetchAttachmentParts($socket, $uid);
        } finally {
            $client->logout($socket);
        }

        if ($attachments === []) {
            $this->warn('No file attachments returned from IMAP.');

            return self::SUCCESS;
        }

        $stored = $persistMailboxMessageAttachments->handle($message, $attachments);
        $this->info("Stored {$stored} attachment(s) for message {$message->id} (uid {$uid}).");

        foreach ($message->attachments()->orderBy('id')->get() as $row) {
            $this->line("- {$row->filename} ({$row->mime_type}, {$row->size_bytes} bytes) → {$row->storage_path}");
        }

        return self::SUCCESS;
    }
}