<?php

namespace App\Services\Ai;

use App\Contracts\LlmClient;
use App\Exceptions\AiUnavailableException;
use App\Exceptions\LlmRequestException;
use App\Services\Documents\PdfPageImageRenderer;
use App\Support\LlmChatResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

class OpenAiLlmClient implements LlmClient
{
    public function __construct(
        private readonly PdfPageImageRenderer $pdfRenderer = new PdfPageImageRenderer,
    ) {
    }

    public function chat(array $messages, array $options = []): LlmChatResult
    {
        $apiKey = trim((string) config('joinera.ai.openai.api_key'));
        if ($apiKey === '') {
            throw new AiUnavailableException(
                AiUnavailableException::CODE_NOT_CONFIGURED,
                'AI is not configured (OPENAI_API_KEY is missing).',
            );
        }

        $model = isset($options['model']) && is_string($options['model'])
            ? trim($options['model'])
            : trim((string) config('joinera.ai.openai.model', 'gpt-4o-mini'));

        if ($model === '') {
            throw new LlmRequestException('OpenAI model is not configured.');
        }

        $maxPdfPages = max(1, (int) config('joinera.ai.analyze_documents.pdf_image_max_pages', 4));
        $normalized = $this->normalizeMessages($messages, $maxPdfPages);
        if ($normalized['has_unsupported_pdf']) {
            throw new LlmRequestException(
                'OpenAI chat completions cannot accept PDF file parts; try another provider.',
                400,
                null,
                retryable: true,
                skipProvider: true,
            );
        }

        $payload = [
            'model' => $model,
            'messages' => $normalized['messages'],
        ];

        // GPT-5 / o-series reject temperature and use max_completion_tokens.
        if (array_key_exists('temperature', $options) && $this->modelSupportsTemperature($model)) {
            $payload['temperature'] = (float) $options['temperature'];
        }
        if (array_key_exists('max_tokens', $options)) {
            $maxTokens = (int) $options['max_tokens'];
            if ($this->modelUsesMaxCompletionTokens($model)) {
                $payload['max_completion_tokens'] = $maxTokens;
            } else {
                $payload['max_tokens'] = $maxTokens;
            }
        }

        $baseUrl = rtrim((string) config('joinera.ai.openai.base_url', 'https://api.openai.com/v1'), '/');
        $timeout = max(5, (int) config('joinera.ai.openai.timeout', 120));
        $connectTimeout = max(5, (int) config('joinera.ai.openai.connect_timeout', 45));
        $attempts = max(1, (int) config('joinera.ai.openai.retries', 2));

        $response = null;
        $lastConnectionError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer '.$apiKey,
                    'Content-Type' => 'application/json',
                ])
                    ->timeout($timeout)
                    ->connectTimeout($connectTimeout)
                    ->acceptJson()
                    ->post($baseUrl.'/chat/completions', $payload);
                $lastConnectionError = null;
                break;
            } catch (ConnectionException $e) {
                $lastConnectionError = $e;
                if ($attempt >= $attempts) {
                    throw new LlmRequestException(
                        'OpenAI request failed to connect after '.$attempts.' attempts: '.$e->getMessage(),
                        null,
                        $e,
                        retryable: true,
                    );
                }
                usleep(250_000 * $attempt);
            } catch (Throwable $e) {
                throw new LlmRequestException(
                    'OpenAI request failed: '.$e->getMessage(),
                    null,
                    $e,
                );
            }
        }

        if ($response === null) {
            throw new LlmRequestException(
                'OpenAI request failed to connect'.($lastConnectionError ? ': '.$lastConnectionError->getMessage() : '.'),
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
                    'No AI credit remaining (OpenAI).',
                );
            }

            $skipProvider = $status === 401 || $status === 403;
            $lowerMessage = strtolower($message);
            $unsupportedParam = $status === 400 && (
                str_contains($lowerMessage, 'unsupported parameter')
                || str_contains($lowerMessage, 'unsupported_value')
            );
            // Deprecated / unknown model → try next hop in the task chain.
            $modelGone = str_contains($lowerMessage, 'deprecated')
                || str_contains($lowerMessage, 'model_not_found')
                || str_contains($lowerMessage, 'does not exist')
                || str_contains($lowerMessage, 'invalid model');
            $retryable = $skipProvider
                || $unsupportedParam
                || $modelGone
                || $status === 404
                || $status === 429
                || $status >= 500
                || $this->looksLikeOverloaded($message);

            throw new LlmRequestException(
                'OpenAI request failed: '.$message,
                $status,
                null,
                retryable: $retryable,
                skipProvider: $skipProvider,
            );
        }

        $data = $response->json();
        if (! is_array($data)) {
            throw new LlmRequestException('OpenAI returned a non-JSON body.', $response->status());
        }

        $content = data_get($data, 'choices.0.message.content');
        if (! is_string($content) || trim($content) === '') {
            throw new LlmRequestException('OpenAI returned an empty completion.', $response->status());
        }

        $usedModel = data_get($data, 'model');
        $finishReason = data_get($data, 'choices.0.finish_reason');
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
     * @return array{messages: list<array{role: string, content: mixed}>, has_unsupported_pdf: bool}
     */
    private function normalizeMessages(array $messages, int $maxPdfPages): array
    {
        $out = [];
        $hasUnsupportedPdf = false;

        foreach ($messages as $message) {
            if (! is_array($message)) {
                continue;
            }
            $role = (string) ($message['role'] ?? 'user');
            $content = $message['content'] ?? '';

            if (is_string($content)) {
                $out[] = ['role' => $role, 'content' => $content];
                continue;
            }

            if (! is_array($content)) {
                continue;
            }

            $parts = [];
            foreach ($content as $part) {
                if (! is_array($part)) {
                    continue;
                }
                $type = (string) ($part['type'] ?? '');
                if ($type === 'text' && isset($part['text']) && is_string($part['text'])) {
                    $parts[] = ['type' => 'text', 'text' => $part['text']];
                    continue;
                }
                if ($type === 'image_url') {
                    $parts[] = $part;
                    continue;
                }
                if ($type === 'file') {
                    $converted = $this->convertPdfFilePartToImages($part, $maxPdfPages);
                    if ($converted === []) {
                        $hasUnsupportedPdf = true;
                        continue;
                    }
                    foreach ($converted as $imagePart) {
                        $parts[] = $imagePart;
                    }
                }
            }

            if ($parts !== []) {
                $out[] = ['role' => $role, 'content' => $parts];
            }
        }

        return [
            'messages' => $out,
            'has_unsupported_pdf' => $hasUnsupportedPdf,
        ];
    }

    /**
     * @param  array<string, mixed>  $part
     * @return list<array{type: string, image_url: array{url: string}}>
     */
    private function convertPdfFilePartToImages(array $part, int $maxPdfPages): array
    {
        $file = $part['file'] ?? null;
        if (! is_array($file)) {
            return [];
        }

        $fileData = $file['file_data'] ?? null;
        if (! is_string($fileData) || $fileData === '') {
            return [];
        }

        $pdfBytes = $this->decodePdfDataUri($fileData);
        if ($pdfBytes === null) {
            return [];
        }

        $uris = $this->pdfRenderer->renderPdfBytesToPngDataUris($pdfBytes, $maxPdfPages);
        if ($uris === []) {
            return [];
        }

        $images = [];
        foreach ($uris as $uri) {
            $images[] = [
                'type' => 'image_url',
                'image_url' => ['url' => $uri],
            ];
        }

        return $images;
    }

    private function decodePdfDataUri(string $fileData): ?string
    {
        if (preg_match('#^data:application/pdf;base64,(.+)$#s', $fileData, $m)) {
            $decoded = base64_decode($m[1], true);

            return is_string($decoded) && $decoded !== '' ? $decoded : null;
        }

        // Raw base64 without data-URI prefix.
        if (preg_match('#^[A-Za-z0-9+/=\s]+$#', $fileData)) {
            $decoded = base64_decode(preg_replace('/\s+/', '', $fileData) ?? '', true);

            return is_string($decoded) && $decoded !== '' ? $decoded : null;
        }

        return null;
    }

    private function looksLikeInsufficientCredit(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'insufficient credits')
            || str_contains($lower, 'insufficient credit')
            || str_contains($lower, 'insufficient_quota')
            || str_contains($lower, 'billing')
            || str_contains($lower, 'quota');
    }

    private function looksLikeOverloaded(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'overloaded')
            || str_contains($lower, 'high demand')
            || str_contains($lower, 'temporarily unavailable')
            || str_contains($lower, 'rate limit');
    }

    /**
     * GPT-5 / o-series chat models reject temperature.
     */
    private function modelSupportsTemperature(string $model): bool
    {
        $m = strtolower(trim($model));
        if ($m === '') {
            return true;
        }

        if (preg_match('/\b(gpt-5|o1|o3|o4)(-|$)/i', $m) === 1) {
            return false;
        }

        return true;
    }

    /**
     * Newer OpenAI models require max_completion_tokens instead of max_tokens.
     */
    private function modelUsesMaxCompletionTokens(string $model): bool
    {
        $m = strtolower(trim($model));
        if ($m === '') {
            return false;
        }

        return preg_match('/\b(gpt-5|o1|o3|o4)(-|$)/i', $m) === 1;
    }
}
