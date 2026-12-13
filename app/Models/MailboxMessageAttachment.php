<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'mailbox_message_id',
    'filename',
    'mime_type',
    'size_bytes',
    'storage_disk',
    'storage_path',
    'imap_section',
])]
class MailboxMessageAttachment extends Model
{
    /**
     * @return BelongsTo<MailboxMessage, $this>
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(MailboxMessage::class, 'mailbox_message_id');
    }

    /**
     * @return array{
     *     id: int,
     *     filename: string,
     *     mimeType: string,
     *     sizeBytes: int,
     *     createdAt: string|null
     * }
     */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'filename' => $this->filename,
            'mimeType' => $this->mime_type,
            'sizeBytes' => (int) $this->size_bytes,
            'createdAt' => $this->created_at?->toISOString(),
        ];
    }
}