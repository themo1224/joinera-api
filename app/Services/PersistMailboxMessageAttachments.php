<?php

namespace App\Services;

use App\Models\MailboxMessage;
use App\Models\MailboxMessageAttachment;
use Illuminate\Support\Facades\Storage;

class PersistMailboxMessageAttachments
{
    private const DISK = 'local';

    /**
     * @param  list<array{section:string,filename:string,mime:string,contents:string}>  $attachments
     */
    public function handle(MailboxMessage $message, array $attachments): int
    {
        if ($attachments === []) {
            return 0;
        }

        $stored = 0;

        foreach ($attachments as $attachment) {
            $section = (string) $attachment['section'];
            $existing = MailboxMessageAttachment::query()
                ->where('mailbox_message_id', $message->id)
                ->where('imap_section', $section)
                ->first();

            if ($existing !== null && Storage::disk($existing->storage_disk)->exists($existing->storage_path)) {
                continue;
            }

            $filename = $this->safeFilename((string) $attachment['filename']);
            $path = sprintf(
                'mailbox-attachments/%d/%d/%s',
                $message->mailbox_identity_id,
                $message->id,
                $filename,
            );

            $bytes = (string) $attachment['contents'];
            Storage::disk(self::DISK)->put($path, $bytes);

            MailboxMessageAttachment::query()->updateOrCreate(
                [
                    'mailbox_message_id' => $message->id,
                    'imap_section' => $section,
                ],
                [
                    'filename' => $filename,
                    'mime_type' => (string) ($attachment['mime'] ?: 'application/octet-stream'),
                    'size_bytes' => strlen($bytes),
                    'storage_disk' => self::DISK,
                    'storage_path' => $path,
                ],
            );

            $stored++;
        }

        return $stored;
    }

    private function safeFilename(string $filename): string
    {
        $filename = trim($filename);
        if ($filename === '') {
            return 'attachment.bin';
        }

        $filename = preg_replace('/[^\w.\-()+ @]/u', '_', $filename) ?? 'attachment.bin';
        $filename = ltrim($filename, '.');

        return $filename !== '' ? $filename : 'attachment.bin';
    }
}