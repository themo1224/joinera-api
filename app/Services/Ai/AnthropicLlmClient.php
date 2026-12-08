<?php

namespace App\Services\Ai;

use App\Contracts\LlmClient;
use App\Exceptions\AiUnavailableException;
use App\Exceptions\LlmRequestException;
use App\Support\LlmChatResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

class AnthropicLlmClient implements LlmClient
{
    public function chat(array $messages, array $options = []): LlmChatResult
    {
        $apiKey = trim((string) config('joinera.ai.anthropic.api_key'));
        if ($apiKey === '') {
            throw new AiUnavailableException(
                AiUnavailableException::CODE_NOT_CONFIGURED,
                'AI is not configured (ANTHROPIC_API_KEY is missing).',
            );
        }

        $model = isset($options['model']) && is_string($options['model'])
            ? trim($options['model'])
            : trim((string) config('joinera.ai.anthropic.model', 'claude-sonnet-5-5'));

        if ($model === '') {
            throw new LlmRequestException('Anthropic model is not configured.');
        }

        $converted = $this->toAnthropicPayload($messages);
        $maxTokens = array_key_exists('max_tokens', $options)
            ? max(1, (int) $options['max_tokens'])
            : 1024;

        $payload = [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'messages' => $converted['messages'],
        ];
        if ($converted['system'] !== null && $converted['system'] !== '') {
            $payload['system'] = $converted['system'];
        }
        // Claude 4.5 / 5.x reject temperature ("deprecated for this model").
        if (array_key_exists('temperature', $options) && $this->modelSupportsTemperature($model)) {
            $payload['temperature'] = (float) $options['temperature'];
        }

        $baseUrl = rtrim((string) config('joinera.ai.anthropic.base_url', 'https://api.anthropic.com'), '/');
        $version = trim((string) config('joinera.ai.anthropic.version', '2023-06-01'));
        $timeout = max(5, (int) config('joinera.ai.anthropic.timeout', 180));
        $connectTimeout = max(5, (int) config('joinera.ai.anthropic.connect_timeout', 45));
        $attempts = max(1, (int) config('joinera.ai.anthropic.retries', 2));

        $response = null;
        $lastConnectionError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = Http::withHeaders([
                    'x-api-key' => $apiKey,
                    'anthropic-version' => $version !== '' ? $version : '2023-06-01',
                    'Content-Type' => 'application/json',
                ])
                    ->timeout($timeout)
                    ->connectTimeout($connectTimeout)
                    ->acceptJson()
                    ->post($baseUrl.'/v1/messages', $payload);
                $lastConnectionError = null;
                break;
            } catch (ConnectionException $e) {
                $lastConnectionError = $e;
                if ($attempt >= $attempts) {
                    throw new LlmRequestException(
                        'Anthropic request failed to connect after '.$attempts.' attempts: '.$e->getMessage(),
                        null,
                        $e,
                        retryable: true,
                    );
                }
                usleep(250_000 * $attempt);
            } catch (Throwable $e) {
                throw new LlmRequestException(
                    'Anthropic request failed: '.$e->getMessage(),
                    null,
                    $e,
                );
            }
        }

        if ($response === null) {
            throw new LlmRequestException(
                'Anthropic request failed to connect'.($lastConnectionError ? ': '.$lastConnectionError->getMessage() : '.'),
                null,
                $lastConnectionError,
                retryable: true,
            );
        }

        if ($response->failed()) {
            $body = $response->json();
            $message = is_array($body)
                ? (string) data_get($body, 'error.message', $response->body())
                : $response->body();
            $status = $response->status();

            if ($status === 402 || $this->looksLikeInsufficientCredit($message)) {
                throw new AiUnavailableException(
                    AiUnavailableException::CODE_NO_CREDIT,
                    'No AI credit remaining (Anthropic).',
                );
            }

            $skipProvider = $status === 401 || $status === 403;
            $retryable = $skipProvider
                || $status === 429
                || $status >= 500
                || $this->looksLikeOverloaded($message);

            throw new LlmRequestException(
                'Anthropic request failed: '.$message,
                $status,
                null,
                retryable: $retryable,
                skipProvider: $skipProvider,
            );
        }

        $data = $response->json();
        if (! is_array($data)) {
            throw new LlmRequestException('Anthropic returned a non-JSON body.', $response->status());
        }

        $content = $this->extractText($data);
        if ($content === '') {
            throw new LlmRequestException('Anthropic returned an empty completion.', $response->status());
        }

        $usedModel = data_get($data, 'model');
        $finishReason = data_get($data, 'stop_reason');
        $usage = data_get($data, 'usage');

        return new LlmChatResult(
            content: $content,
            model: is_string($usedModel) && $usedModel !== '' ? $usedModel : $model,
            finishReason: is_string($finishReason) ? $finishReason : null,
            usage: is_array($usage) ? $usage : null,
        );
    }

    /**
     * @param  list<array{role: string, content: mixed}>  $messages
     * @return array{system: string|null, messages: list<array{role: string, content: mixed}>}
     */
    private function toAnthropicPayload(array $messages): array
    {
        $systemParts = [];
        $out = [];

        foreach ($messages as $message) {
            if (! is_array($message)) {
                continue;
            }
            $role = (string) ($message['role'] ?? 'user');
            $content = $message['content'] ?? '';

            if ($role === 'system') {
                if (is_string($content) && trim($content) !== '') {
                    $systemParts[] = $content;
                } elseif (is_array($content)) {
                    foreach ($content as $part) {
                        if (is_array($part) && ($part['type'] ?? null) === 'text' && is_string($part['text'] ?? null)) {
                            $systemParts[] = $part['text'];
                        }
                    }
                }
                continue;
            }

            $anthropicRole = $role === 'assistant' ? 'assistant' : 'user';

            if (is_string($content)) {
                $out[] = ['role' => $anthropicRole, 'content' => $content];
                continue;
            }

            if (! is_array($content)) {
                continue;
            }

            $blocks = [];
            foreach ($content as $part) {
                if (! is_array($part)) {
                    continue;
                }
                $type = (string) ($part['type'] ?? '');
                if ($type === 'text' && isset($part['text']) && is_string($part['text'])) {
                    $blocks[] = ['type' => 'text', 'text' => $part['text']];
                    continue;
                }
                if ($type === 'image_url') {
                    $url = (string) data_get($part, 'image_url.url', '');
                    $parsed = $this->parseDataUrl($url);
                    if ($parsed !== null) {
                        $blocks[] = [
                            'type' => 'image',
                            'source' => [
                                'type' => 'base64',
                                'media_type' => $parsed['media_type'],
                                'data' => $parsed['data'],
                            ],
                        ];
                    }
                    continue;
                }
                if ($type === 'file') {
                    $fileData = (string) data_get($part, 'file.file_data', '');
                    $parsed = $this->parseDataUrl($fileData);
                    if ($parsed !== null) {
                        $blocks[] = [
                            'type' => 'document',
                            'source' => [
                                'type' => 'base64',
                                'media_type' => $parsed['media_type'] !== ''
                                    ? $parsed['media_type']
                                    : 'application/pdf',
                                'data' => $parsed['data'],
                            ],
                        ];
                    }
                }
            }

            if ($blocks !== []) {
                $out[] = ['role' => $anthropicRole, 'content' => $blocks];
            }
        }

        if ($out === []) {
            throw new LlmRequestException('Anthropic request has no messages.');
        }

        return [
            'system' => $systemParts !== [] ? implode("\n\n", $systemParts) : null,
            'messages' => $out,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function extractText(array $data): string
    {
        $content = data_get($data, 'content');
        if (! is_array($content)) {
            return '';
        }

        $parts = [];
        foreach ($content as $block) {
            if (! is_array($block)) {
                continue;
            }
            if (($block['type'] ?? null) === 'text' && isset($block['text']) && is_string($block['text'])) {
                $parts[] = $block['text'];
            }
        }

        return trim(implode("\n", $parts));
    }

    /**
     * @return array{media_type: string, data: string}|null
     */
    private function parseDataUrl(string $url): ?array
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        if (preg_match('#^data:([^;]+);base64,(.+)$#s', $url, $m) === 1) {
            return [
                'media_type' => trim($m[1]),
                'data' => $m[2],
            ];
        }

        // Raw base64 without data: prefix (unlikely but safe).
        if (preg_match('#^[A-Za-z0-9+/=\s]+$#', $url) === 1) {
            return [
                'media_type' => 'application/pdf',
                'data' => preg_replace('/\s+/', '', $url) ?? $url,
            ];
        }

        return null;
    }

    /**
     * Newer Claude Messages models (4.5 / 5.x) reject temperature as deprecated.
     */
    private function modelSupportsTemperature(string $model): bool
    {
        $normalized = strtolower(trim($model));
        if ($normalized === '') {
            return true;
        }

        // claude-sonnet-5-5, claude-haiku-5-5, claude-opus-4-5, claude-sonnet-4.5, …
        if (preg_match('/claude-(opus|sonnet|haiku)-([5-9](?:[.-]|$)|4[.-]?5)/', $normalized) === 1) {
            return false;
        }

        return true;
    }

    private function looksLikeInsufficientCredit(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'credit')
            || str_contains($lower, 'billing')
            || str_contains($lower, 'quota')
            || str_contains($lower, 'insufficient');
    }

    private function looksLikeOverloaded(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'overloaded')
            || str_contains($lower, 'high demand')
            || str_contains($lower, 'temporarily unavailable')
            || str_contains($lower, 'rate limit');
    }
}
