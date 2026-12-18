<?php

namespace App\Jobs;

use App\Models\AdminAlert;
use App\Services\AdminAlerts\BuildAdminAlertOpsItem;
use App\Services\AdminAlerts\SendTelegramOpsMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Push a Staff ops alert to the configured Telegram chat. Fail-soft.
 */
class NotifyStaffOpsChannel implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public readonly int $adminAlertId,
    ) {
        $this->onQueue((string) config('joinera.queues.alerts', 'alerts'));
    }

    public function handle(
        BuildAdminAlertOpsItem $build,
        SendTelegramOpsMessage $telegram,
    ): void {
        $alert = AdminAlert::query()->find($this->adminAlertId);
        if ($alert === null) {
            return;
        }

        if (! in_array((string) $alert->kind, AdminAlert::PUSH_KINDS, true)) {
            return;
        }

        try {
            $item = $build->handle($alert);
            $adminBase = rtrim((string) config('joinera.notifications.admin_base_url', ''), '/');
            $link = $item['href'];
            if ($adminBase !== '' && str_starts_with($link, '/')) {
                $link = $adminBase.$link;
            }

            $text = sprintf(
                "[Joinera] %s\n%s\n%s",
                $item['title'],
                $item['body'],
                $link,
            );

            $telegram->handle($text);
        } catch (Throwable $e) {
            Log::warning('staff_ops_notify_failed', [
                'admin_alert_id' => $this->adminAlertId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
