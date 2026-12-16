<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'worker_session_id',
    'application_id',
    'block_event_id',
    'apply_attempt_id',
    'kind',
    'status',
    'live_view_url',
    'page_url',
    'expires_at',
    'claimed_by',
    'claimed_at',
    'resumed_at',
    'abandoned_at',
    'release_reason',
])]
class ApplyStaffSession extends Model
{
    public const STATUS_WAITING_STAFF = 'waiting_staff';

    public const STATUS_STAFF_CONNECTED = 'staff_connected';

    public const STATUS_RESUMING = 'resuming';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_ABANDONED = 'abandoned';

    public const STATUS_COMPLETED = 'completed';

    public const RELEASE_CAPACITY = 'capacity';

    public const RELEASE_EXPIRED = 'expired';

    public const RELEASE_WORKER_GONE = 'worker_gone';

    public const RELEASE_ABANDONED = 'abandoned';

    public const RESIDUAL_KINDS = [
        BlockEvent::KIND_CAPTCHA,
        BlockEvent::KIND_LOGIN_WALL,
        BlockEvent::KIND_TWO_FACTOR,
        BlockEvent::KIND_MISSING_INFO,
        BlockEvent::KIND_SITE_BLOCKER,
    ];

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * @return BelongsTo<BlockEvent, $this>
     */
    public function blockEvent(): BelongsTo
    {
        return $this->belongsTo(BlockEvent::class);
    }

    /**
     * @return BelongsTo<ApplyAttempt, $this>
     */
    public function applyAttempt(): BelongsTo
    {
        return $this->belongsTo(ApplyAttempt::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function claimedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [
            self::STATUS_WAITING_STAFF,
            self::STATUS_STAFF_CONNECTED,
            self::STATUS_RESUMING,
        ], true);
    }

    public function isExpiredClock(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'claimed_at' => 'datetime',
            'resumed_at' => 'datetime',
            'abandoned_at' => 'datetime',
        ];
    }
}
