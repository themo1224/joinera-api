<?php

namespace App\Models;

use Database\Factories\ApplicationDocSendFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'application_id',
    'apply_attempt_id',
    'listing_title',
    'company',
    'site',
    'sent_at',
    'cv_disk',
    'cv_path',
    'cv_size',
    'cover_disk',
    'cover_path',
    'cover_size',
])]
class ApplicationDocSend extends Model
{
    /** @use HasFactory<ApplicationDocSendFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * @return BelongsTo<ApplyAttempt, $this>
     */
    public function applyAttempt(): BelongsTo
    {
        return $this->belongsTo(ApplyAttempt::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'cv_size' => 'integer',
            'cover_size' => 'integer',
        ];
    }
}
