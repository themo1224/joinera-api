<?php

/**
 * Week 1 Day-0 readiness — env names only (never prints secret values).
 * Exit 0 only when CapSolver key + proxy server are set and apply-cap supports N=25.
 */

use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$cap = max(1, (int) config('joinera.apply.cap', 10));
$window = strtolower((string) config('joinera.apply.cap_window', 'daily'));
$board = (bool) config('joinera.mode_b.allow_board_apply', false);
$driver = (string) config('joinera.mode_b.driver', 'fixture');

$workerEnvPath = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'browser-worker'.DIRECTORY_SEPARATOR.'.env';
$rootEnvPath = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'.env';

$readEnvFile = static function (string $path): array {
    if (! is_file($path)) {
        return [];
    }
    $out = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $out[trim($k)] = trim($v, " \t\"'");
    }

    return $out;
};

$worker = $readEnvFile($workerEnvPath);
$root = $readEnvFile($rootEnvPath);

$pick = static function (array $a, array $b, string $key): string {
    $v = $a[$key] ?? '';
    if ($v !== '') {
        return $v;
    }

    return $b[$key] ?? '';
};

$provider = strtolower($pick($worker, $root, 'MODE_B_CAPTCHA_PROVIDER'));
$capsolverSet = $pick($worker, $root, 'MODE_B_CAPTCHA_CAPSOLVER_API_KEY') !== '';
$proxySet = $pick($worker, $root, 'MODE_B_BROWSER_PROXY_SERVER') !== '';
$headless = $pick($worker, $root, 'MODE_B_HEADLESS');
$headedOk = $headless === '' || $headless === '0';
$channel = $pick($worker, $root, 'MODE_B_BROWSER_CHROMIUM_CHANNEL');
$allowBoardWorker = $pick($worker, $root, 'ALLOW_BOARD_APPLY');
$capOk = $cap >= 25 || $window === 'weekly';

$checks = [
    'mode_b_driver_http' => $driver === 'http',
    'board_apply_disabled_api' => $board === false,
    'board_apply_disabled_worker' => $allowBoardWorker === '' || $allowBoardWorker === '0',
    'apply_cap_supports_n25' => $capOk,
    'headed_chrome' => $headedOk,
    'chromium_channel_set' => $channel !== '',
    'captcha_provider_capsolver' => $provider === 'capsolver',
    'capsolver_api_key_set' => $capsolverSet,
    'proxy_server_set' => $proxySet,
];

$pass = ! in_array(false, $checks, true);
$payload = [
    'plan' => 'week1-day0',
    'pass' => $pass,
    'checks' => $checks,
    'detail' => [
        'JOINERA_APPLY_CAP' => $cap,
        'JOINERA_APPLY_CAP_WINDOW' => $window,
        'MODE_B_CAPTCHA_PROVIDER' => $provider !== '' ? $provider : 'missing',
        'MODE_B_CAPTCHA_CAPSOLVER_API_KEY' => $capsolverSet ? 'set' : 'missing',
        'MODE_B_BROWSER_PROXY_SERVER' => $proxySet ? 'set' : 'missing',
        'MODE_B_HEADLESS' => $headless === '' ? 'unset(headed)' : $headless,
        'MODE_B_BROWSER_CHROMIUM_CHANNEL' => $channel !== '' ? $channel : 'missing',
    ],
    'blocker' => $pass ? null : 'Fill MODE_B_CAPTCHA_CAPSOLVER_API_KEY and MODE_B_BROWSER_PROXY_SERVER in repo root .env (Compose) and/or browser-worker/.env, then re-run. Do not invent secrets.',
    'next' => $pass
        ? 'Run preflight soak + joinera:company-site-go-live-check; then curate cohort.'
        : 'Day-0 paused per LIVE_PROOF — CapSolver + DE proxy required before Softgarden week.',
];

echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
exit($pass ? 0 : 1);
