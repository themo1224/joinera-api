<?php

namespace App\Services\Ai;

use App\Support\AiTask;
use App\Support\AiTaskChain;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Staff-facing AI provider + task-chain health (never returns raw secrets).
 */
class AiHealthProbe
{
    /**
     * @return array{
     *   overall: 'ok'|'degraded'|'down',
     *   driver: string,
     *   providers: list<array{
     *     id: string,
     *     configured: bool,
     *     ok: bool|null,
     *     latency_ms: int|null,
     *     error: string|null,
     *     key_hint: string|null
     *   }>,
     *   tasks: list<array{
     *     id: string,
     *     ready: bool,
     *     chain: list<array{provider: string, model: string, provider_ok: bool|null, configured: bool}>
     *   }>
     * }
     */
    public function probe(): array
    {
        $driver = strtolower(trim((string) config('joinera.ai.driver', 'routed')));

        $providers = [
            $this->probeOpenAi(),
            $this->probeAnthropic(),
            $this->probeOpenRouter(),
            $this->probeGemini(),
        ];

        $byId = [];
        foreach ($providers as $provider) {
            $byId[$provider['id']] = $provider;
        }

        $tasks = [];
        foreach (AiTask::all() as $taskId) {
            $chain = AiTaskChain::parse(config("joinera.ai.tasks.{$taskId}"), []);
            $hops = [];
            $ready = false;
            foreach ($chain as $hop) {
                $providerId = $hop['provider'];
                $provider = $byId[$providerId] ?? null;
                $configured = is_array($provider) && ($provider['configured'] ?? false);
                $providerOk = is_array($provider) ? $provider['ok'] : null;
                if ($configured && $providerOk === true) {
                    $ready = true;
                }
                $hops[] = [
                    'provider' => $providerId,
                    'model' => $hop['model'],
                    'configured' => $configured,
                    'provider_ok' => $providerOk,
                ];
            }
            // Non-routed drivers: task readiness follows primary driver key.
            if ($driver !== 'routed' && $driver !== 'fake') {
                $ready = $this->legacyDriverReady($driver, $byId);
            }
            if ($driver === 'fake') {
                $ready = true;
            }
            $tasks[] = [
                'id' => $taskId,
                'ready' => $ready,
                'chain' => $hops,
            ];
        }

        $overall = $this->overallStatus($driver, $providers, $tasks);

        return [
            'overall' => $overall,
            'driver' => $driver,
            'providers' => $providers,
            'tasks' => $tasks,
        ];
    }

    /**
     * @return array{id: string, configured: bool, ok: bool|null, latency_ms: int|null, error: string|null, key_hint: string|null}
     */
    private function probeOpenAi(): array
    {
        $apiKey = trim((string) config('joinera.ai.openai.api_key'));
        $hint = $this->maskKey($apiKey);
        if ($apiKey === '') {
            return $this->providerResult('openai', false, null, null, 'OPENAI_API_KEY is missing.', null);
        }

        $baseUrl = rtrim((string) config('joinera.ai.openai.base_url', 'https://api.openai.com/v1'), '/');
        $timeout = max(5, min(30, (int) config('joinera.ai.openai.connect_timeout', 45)));
        $started = hrtime(true);

        try {
            $response = Http::withToken($apiKey)
                ->timeout($timeout)
                ->connectTimeout($timeout)
                ->acceptJson()
                ->get($baseUrl.'/models');
        } catch (ConnectionException $e) {
            return $this->providerResult('openai', true, false, $this->elapsedMs($started), 'Could not reach OpenAI.', $hint);
        } catch (Throwable $e) {
            return $this->providerResult('openai', true, false, $this->elapsedMs($started), 'OpenAI probe failed.', $hint);
        }

        $latency = $this->elapsedMs($started);
        if ($response->status() === 401 || $response->status() === 403) {
            return $this->providerResult('openai', true, false, $latency, 'OpenAI key was rejected.', $hint);
        }
        if ($response->failed()) {
            return $this->providerResult('openai', true, false, $latency, 'OpenAI probe HTTP '.$response->status().'.', $hint);
        }

        return $this->providerResult('openai', true, true, $latency, null, $hint);
    }

    /**
     * @return array{id: string, configured: bool, ok: bool|null, latency_ms: int|null, error: string|null, key_hint: string|null}
     */
    private function probeAnthropic(): array
    {
        $apiKey = trim((string) config('joinera.ai.anthropic.api_key'));
        $hint = $this->maskKey($apiKey);
        if ($apiKey === '') {
            return $this->providerResult('anthropic', false, null, null, 'ANTHROPIC_API_KEY is missing.', null);
        }

        $baseUrl = rtrim((string) config('joinera.ai.anthropic.base_url', 'https://api.anthropic.com'), '/');
        $version = trim((string) config('joinera.ai.anthropic.version', '2023-06-01'));
        $timeout = max(5, min(30, (int) config('joinera.ai.anthropic.connect_timeout', 45)));
        $started = hrtime(true);

        try {
            // Tiny messages call — models list is not always available on all plans.
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => $version !== '' ? $version : '2023-06-01',
                'Content-Type' => 'application/json',
            ])
                ->timeout($timeout)
                ->connectTimeout($timeout)
                ->acceptJson()
                ->post($baseUrl.'/v1/messages', [
                    'model' => 'claude-haiku-5-5',
                    'max_tokens' => 1,
                    'messages' => [
                        ['role' => 'user', 'content' => 'ping'],
                    ],
                ]);
        } catch (ConnectionException $e) {
            return $this->providerResult('anthropic', true, false, $this->elapsedMs($started), 'Could not reach Anthropic.', $hint);
        } catch (Throwable $e) {
            return $this->providerResult('anthropic', true, false, $this->elapsedMs($started), 'Anthropic probe failed.', $hint);
        }

        $latency = $this->elapsedMs($started);
        if ($response->status() === 401 || $response->status() === 403) {
            return $this->providerResult('anthropic', true, false, $latency, 'Anthropic key was rejected.', $hint);
        }
        // 200 OK, or 400/429 with authenticated body still means the key works.
        if ($response->successful() || in_array($response->status(), [400, 429], true)) {
            return $this->providerResult('anthropic', true, true, $latency, null, $hint);
        }

        return $this->providerResult('anthropic', true, false, $latency, 'Anthropic probe HTTP '.$response->status().'.', $hint);
    }

    /**
     * @return array{id: string, configured: bool, ok: bool|null, latency_ms: int|null, error: string|null, key_hint: string|null}
     */
    private function probeOpenRouter(): array
    {
        $apiKey = trim((string) config('joinera.ai.openrouter.api_key'));
        $hint = $this->maskKey($apiKey);
        if ($apiKey === '') {
            return $this->providerResult('openrouter', false, null, null, 'OPENROUTER_API_KEY is missing.', null);
        }

        $baseUrl = rtrim((string) config('joinera.ai.openrouter.base_url', 'https://openrouter.ai/api/v1'), '/');
        $timeout = max(5, min(30, (int) config('joinera.ai.openrouter.connect_timeout', 45)));
        $started = hrtime(true);

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'Content-Type' => 'application/json',
            ])
                ->timeout($timeout)
                ->connectTimeout($timeout)
                ->acceptJson()
                ->get($baseUrl.'/key');
        } catch (ConnectionException $e) {
            return $this->providerResult('openrouter', true, false, $this->elapsedMs($started), 'Could not reach OpenRouter.', $hint);
        } catch (Throwable $e) {
            return $this->providerResult('openrouter', true, false, $this->elapsedMs($started), 'OpenRouter probe failed.', $hint);
        }

        $latency = $this->elapsedMs($started);
        if ($response->status() === 401 || $response->status() === 403 || $response->status() === 402) {
            return $this->providerResult('openrouter', true, false, $latency, 'OpenRouter key rejected or no credit.', $hint);
        }
        if ($response->failed()) {
            return $this->providerResult('openrouter', true, false, $latency, 'OpenRouter probe HTTP '.$response->status().'.', $hint);
        }

        $limitRemaining = data_get($response->json(), 'data.limit_remaining');
        if (is_numeric($limitRemaining) && (float) $limitRemaining <= 0) {
            return $this->providerResult('openrouter', true, false, $latency, 'OpenRouter credit exhausted.', $hint);
        }

        return $this->providerResult('openrouter', true, true, $latency, null, $hint);
    }

    /**
     * @return array{id: string, configured: bool, ok: bool|null, latency_ms: int|null, error: string|null, key_hint: string|null}
     */
    private function probeGemini(): array
    {
        $apiKey = trim((string) config('joinera.ai.gemini.api_key'));
        $hint = $this->maskKey($apiKey);
        if ($apiKey === '') {
            return $this->providerResult('gemini', false, null, null, 'GEMINI_API_KEY is missing.', null);
        }

        // Gemini readiness historically only checks key presence (no live credit API).
        return $this->providerResult('gemini', true, true, 0, null, $hint);
    }

    /**
     * @param  array<string, array{id: string, configured: bool, ok: bool|null, latency_ms: int|null, error: string|null, key_hint: string|null}>  $byId
     */
    private function legacyDriverReady(string $driver, array $byId): bool
    {
        $provider = $byId[$driver] ?? null;
        if (! is_array($provider)) {
            return false;
        }

        return ($provider['configured'] ?? false) && ($provider['ok'] ?? false) === true;
    }

    /**
     * @param  list<array{id: string, configured: bool, ok: bool|null, latency_ms: int|null, error: string|null, key_hint: string|null}>  $providers
     * @param  list<array{id: string, ready: bool, chain: list<mixed>}>  $tasks
     * @return 'ok'|'degraded'|'down'
     */
    private function overallStatus(string $driver, array $providers, array $tasks): string
    {
        if ($driver === 'fake') {
            return 'ok';
        }

        if ($driver === 'routed') {
            $taskReady = array_values(array_filter($tasks, static fn (array $t): bool => $t['ready']));
            if ($taskReady === []) {
                return 'down';
            }
            if (count($taskReady) < count($tasks)) {
                return 'degraded';
            }

            return 'ok';
        }

        foreach ($providers as $provider) {
            if ($provider['id'] === $driver) {
                if (! ($provider['configured'] ?? false)) {
                    return 'down';
                }

                return ($provider['ok'] ?? false) === true ? 'ok' : 'down';
            }
        }

        return 'down';
    }

    /**
     * @return array{id: string, configured: bool, ok: bool|null, latency_ms: int|null, error: string|null, key_hint: string|null}
     */
    private function providerResult(
        string $id,
        bool $configured,
        ?bool $ok,
        ?int $latencyMs,
        ?string $error,
        ?string $keyHint,
    ): array {
        return [
            'id' => $id,
            'configured' => $configured,
            'ok' => $ok,
            'latency_ms' => $latencyMs,
            'error' => $error,
            'key_hint' => $keyHint,
        ];
    }

    private function maskKey(string $key): ?string
    {
        $key = trim($key);
        if ($key === '') {
            return null;
        }
        if (strlen($key) <= 12) {
            return substr($key, 0, 4).'…';
        }

        return substr($key, 0, 7).'…'.substr($key, -4);
    }

    private function elapsedMs(int $startedHrtime): int
    {
        return (int) max(0, round((hrtime(true) - $startedHrtime) / 1_000_000));
    }
}
