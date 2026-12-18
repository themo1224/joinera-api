<?php

namespace App\Services\AdminAlerts;

use App\Models\AdminAlert;

class BuildAdminAlertOpsItem
{
    /**
     * @return array{
     *     id: int,
     *     kind: string,
     *     site: string|null,
     *     title: string,
     *     body: string,
     *     severity: string,
     *     status: string,
     *     href: string,
     *     createdAt: string,
     *     readAt: string|null,
     *     payload: array<string, mixed>
     * }
     */
    public function handle(AdminAlert $alert): array
    {
        /** @var array<string, mixed> $payload */
        $payload = is_array($alert->payload) ? $alert->payload : [];

        return [
            'id' => (int) $alert->id,
            'kind' => (string) $alert->kind,
            'site' => $alert->site !== null && $alert->site !== '' ? (string) $alert->site : null,
            'title' => $this->title($alert, $payload),
            'body' => $this->body($alert, $payload),
            'severity' => $this->severity((string) $alert->kind),
            'status' => $alert->isUnread() ? 'unread' : 'read',
            'href' => $this->href($alert, $payload),
            'createdAt' => $alert->created_at?->toIso8601String() ?? now()->toIso8601String(),
            'readAt' => $alert->read_at?->toIso8601String(),
            'payload' => $payload,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function title(AdminAlert $alert, array $payload): string
    {
        return match ((string) $alert->kind) {
            AdminAlert::KIND_APPLY_CHALLENGE => 'Live Take over available',
            AdminAlert::KIND_STAFF_PARK_RELEASED => $this->parkTitle($payload),
            AdminAlert::KIND_MAILBOX_DISCONNECTED => 'Mailbox disconnected',
            AdminAlert::KIND_INTAKE_SITE_REPEATED_FAILURE => 'Intake site repeated failure',
            default => 'Ops alert',
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function body(AdminAlert $alert, array $payload): string
    {
        $message = $payload['message'] ?? null;
        if (is_string($message) && trim($message) !== '') {
            return trim($message);
        }

        return match ((string) $alert->kind) {
            AdminAlert::KIND_INTAKE_SITE_REPEATED_FAILURE => sprintf(
                'Intake failed again for %s (run #%s).',
                (string) ($alert->site ?: 'site'),
                (string) ($payload['intake_run_id'] ?? '?'),
            ),
            AdminAlert::KIND_STAFF_PARK_RELEASED => sprintf(
                'Parked live session ended (%s) for application #%s.',
                (string) ($payload['release_reason'] ?? 'released'),
                (string) ($payload['application_id'] ?? '?'),
            ),
            default => 'Staff ops alert',
        };
    }

    private function severity(string $kind): string
    {
        return match ($kind) {
            AdminAlert::KIND_APPLY_CHALLENGE,
            AdminAlert::KIND_STAFF_PARK_RELEASED,
            AdminAlert::KIND_MAILBOX_DISCONNECTED => 'high',
            AdminAlert::KIND_INTAKE_SITE_REPEATED_FAILURE => 'medium',
            default => 'low',
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function href(AdminAlert $alert, array $payload): string
    {
        $applicationId = isset($payload['application_id']) ? (int) $payload['application_id'] : 0;
        $userId = isset($payload['user_id']) ? (int) $payload['user_id'] : 0;

        return match ((string) $alert->kind) {
            AdminAlert::KIND_APPLY_CHALLENGE => $applicationId > 0
                ? '/dashboard/queue/'.$applicationId.'?takeover=true'
                : '/dashboard/blocks',
            AdminAlert::KIND_STAFF_PARK_RELEASED => $applicationId > 0
                ? '/dashboard/queue/'.$applicationId
                : '/dashboard/blocks',
            AdminAlert::KIND_MAILBOX_DISCONNECTED => $userId > 0
                ? '/dashboard/mailbox/'.$userId
                : '/dashboard/mailbox',
            AdminAlert::KIND_INTAKE_SITE_REPEATED_FAILURE => '/dashboard/reports',
            default => '/dashboard/notifications',
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function parkTitle(array $payload): string
    {
        $reason = (string) ($payload['release_reason'] ?? '');

        return match ($reason) {
            'capacity' => 'Live Take over ended (capacity)',
            'worker_gone' => 'Live Take over ended (worker gone)',
            default => 'Live Take over ended',
        };
    }
}
