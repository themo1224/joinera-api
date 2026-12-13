<?php

namespace App\Models;

use Database\Factories\BlockEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'site',
    'application_id',
    'observed_kind',
    'resolved_at',
])]
class BlockEvent extends Model
{
    /** @use HasFactory<BlockEventFactory> */
    use HasFactory;

    public const KIND_CAPTCHA = 'captcha';

    public const KIND_TWO_FACTOR = 'two_factor';

    public const KIND_LOGIN_WALL = 'login_wall';

    /** Plan 25 — undismissable cookie/CMP overlay. */
    public const KIND_COOKIE_WALL = 'cookie_wall';

    /** Dynamic agent — AI/heuristic declared a non-specific company-site blocker. */
    public const KIND_SITE_BLOCKER = 'site_blocker';

    /** Milestone 2 — required candidate fields missing; Staff must fill profile then retry. */
    public const KIND_MISSING_INFO = 'missing_info';

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function isOpen(): bool
    {
        return $this->resolved_at === null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }
}
