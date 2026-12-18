<?php

namespace App\Services\AdminAlerts;

use App\Models\AdminAlert;
use Carbon\CarbonImmutable;

/**
 * Phase B/C gate: only P0 kinds, Telegram configured, outside quiet hours,
 * and not a recent duplicate fingerprint.
 */
class ShouldPushStaffOpsAlert
{
    public function for(AdminAlert $alert): bool
    {
        if (! in_array((string) $alert->kind, AdminAlert::PUSH_KINDS, true)) {
            return false;
        }

        if (! (bool) config('joinera.notifications.push_enabled', true)) {
            return false;
        }

        $token = trim((string) config('joinera.notifications.telegram.bot_token', ''));
        $chatId = trim((string) config('joinera.notifications.telegram.chat_id', ''));
        if ($token === '' || $chatId === '') {
            return false;
        }

        if ($this->inQuietHours()) {
            return false;
        }

        if ($this->isRecentDuplicate($alert)) {
            return false;
        }

        return true;
    }

    private function inQuietHours(): bool
    {
        $start = trim((string) config('joinera.notifications.quiet_hours.start', ''));
        $end = trim((string) config('joinera.notifications.quiet_hours.end', ''));
        if ($start === '' || $end === '') {
            return false;
        }

        $tz = (string) config('joinera.notifications.quiet_hours.timezone', 'Europe/Berlin');
        $now = CarbonImmutable::now($tz);
        $startAt = $now->setTimeFromTimeString($start);
        $endAt = $now->setTimeFromTimeString($end);

        if ($startAt->equalTo($endAt)) {
            return false;
        }

        // Overnight window (e.g. 22:00 → 07:00).
        if ($startAt->greaterThan($endAt)) {
            return $now->greaterThanOrEqualTo($startAt) || $now->lessThan($endAt);
        }

        return $now->greaterThanOrEqualTo($startAt) && $now->lessThan($endAt);
    }

    private function isRecentDuplicate(AdminAlert $alert): bool
    {
        $windowSeconds = max(0, (int) config('joinera.notifications.dedupe_seconds', 120));
        if ($windowSeconds === 0) {
            return false;
        }

        $fingerprint = $this->fingerprint($alert);
        if ($fingerprint === null) {
            return false;
        }

        $since = now()->subSeconds($windowSeconds);

        return AdminAlert::query()
            ->where('kind', $alert->kind)
            ->where('id', '<', $alert->id)
            ->where('created_at', '>=', $since)
            ->get()
            ->contains(fn (AdminAlert $prior): bool => $this->fingerprint($prior) === $fingerprint);
    }

    private function fingerprint(AdminAlert $alert): ?string
    {
        /** @var array<string, mixed> $payload */
        $payload = is_array($alert->payload) ? $alert->payload : [];

        return match ((string) $alert->kind) {
            AdminAlert::KIND_APPLY_CHALLENGE => isset($payload['application_id'])
                ? 'app:'.(int) $payload['application_id']
                : null,
            AdminAlert::KIND_STAFF_PARK_RELEASED => isset($payload['staff_session_id'])
                ? 'session:'.(int) $payload['staff_session_id']
                : null,
            AdminAlert::KIND_MAILBOX_DISCONNECTED => isset($payload['user_id'])
                ? 'user:'.(int) $payload['user_id']
                : null,
            default => null,
        };
    }
}
