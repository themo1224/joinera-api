<?php

namespace App\Models;

use App\Jobs\NotifyStaffOpsChannel;
use App\Services\AdminAlerts\ShouldPushStaffOpsAlert;
use Database\Factories\AdminAlertFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['kind', 'site', 'payload', 'read_at'])]
class AdminAlert extends Model
{
    /** @use HasFactory<AdminAlertFactory> */
    use HasFactory;

    public const KIND_INTAKE_SITE_REPEATED_FAILURE = 'intake_site_repeated_failure';

    public const KIND_APPLY_CHALLENGE = 'apply_challenge';

    public const KIND_MAILBOX_DISCONNECTED = 'mailbox_disconnected';

    public const KIND_STAFF_PARK_RELEASED = 'staff_park_released';

    /** P0 kinds that may push to the Staff ops channel. */
    public const PUSH_KINDS = [
        self::KIND_APPLY_CHALLENGE,
        self::KIND_MAILBOX_DISCONNECTED,
        self::KIND_STAFF_PARK_RELEASED,
    ];

    protected static function booted(): void
    {
        static::created(function (AdminAlert $alert): void {
            if (! app(ShouldPushStaffOpsAlert::class)->for($alert)) {
                return;
            }

            NotifyStaffOpsChannel::dispatch($alert->id);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'read_at' => 'datetime',
        ];
    }

    public function isUnread(): bool
    {
        return $this->read_at === null;
    }
}
