<?php

use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\BlockEvent;

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$id = (int) ($argv[1] ?? 0);
if ($id < 1) {
    fwrite(STDERR, "usage: php scripts/probe_app.php <application_id>\n");
    exit(1);
}

$attempts = ApplyAttempt::query()
    ->where('application_id', $id)
    ->orderByDesc('id')
    ->limit(3)
    ->get();
$application = Application::query()->find($id);
$block = BlockEvent::query()
    ->where('application_id', $id)
    ->whereNull('resolved_at')
    ->orderByDesc('id')
    ->first();

$recent = $attempts->map(static function (ApplyAttempt $attempt) {
    $fp = is_array($attempt->form_plan) ? $attempt->form_plan : [];
    $steps = collect($fp['steps'] ?? [])
        ->map(static fn ($s) => [
            'step' => $s['step'] ?? null,
            'action' => $s['action'] ?? null,
            'nav' => $s['nav'] ?? null,
            'url' => $s['url'] ?? null,
        ])
        ->all();

    $captcha = is_array($fp['captcha_resolve'] ?? null) ? $fp['captcha_resolve'] : null;
    $resume = is_array($fp['resume'] ?? null) ? $fp['resume'] : null;
    $confirmation = is_array($fp['confirmation'] ?? null) ? $fp['confirmation'] : null;

    return [
        'attempt_id' => $attempt->id,
        'kind' => $attempt->kind,
        'stop' => $attempt->stop_reason,
        'conf' => $attempt->confirmation_reference,
        'created' => (string) $attempt->created_at,
        'ats_hint' => $fp['ats_hint'] ?? null,
        'submit_clicked' => ($fp['submit_clicked'] ?? false) === true,
        'captcha_resolve' => $captcha === null ? null : [
            'resolved' => ($captcha['resolved'] ?? false) === true,
            'status' => $captcha['status'] ?? null,
            'method' => $captcha['method'] ?? null,
            'provider' => $captcha['provider'] ?? null,
            'trust_mode' => $captcha['trust_mode'] ?? null,
        ],
        'resume' => $resume === null ? null : [
            'enabled' => ($resume['enabled'] ?? false) === true,
            'mode' => $resume['mode'] ?? null,
            'from_attempt_id' => $resume['from_attempt_id'] ?? null,
            'submit_guard' => ($resume['submit_guard'] ?? false) === true,
        ],
        'confirmation' => $confirmation === null ? null : [
            'detected' => ($confirmation['detected'] ?? false) === true,
            'method' => $confirmation['method'] ?? null,
            'page_url' => $confirmation['page_url'] ?? null,
        ],
        'steps' => $steps,
    ];
})->all();

echo json_encode([
    'app_status' => $application?->status?->value ?? $application?->status,
    'manual' => $application?->manually_completed_at,
    'block' => $block ? [
        'id' => $block->id,
        'observed_kind' => $block->observed_kind,
    ] : null,
    'recent' => $recent,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
