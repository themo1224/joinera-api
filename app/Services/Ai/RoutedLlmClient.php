<?php

namespace App\Services\Ai;

use App\Contracts\LlmClient;
use App\Exceptions\AiUnavailableException;
use App\Exceptions\LlmRequestException;
use App\Support\AiTaskChain;
use App\Support\LlmChatResult;
use Throwable;

/**
 * Task-aware router: walks provider:model chains with cross-provider fallbacks.
 */
class RoutedLlmClient implements LlmClient
{
    public function __construct(
        private readonly OpenAiLlmClient $openai,
        private readonly AnthropicLlmClient $anthropic,
    ) {
    }

    public function chat(array $messages, array $options = []): LlmChatResult
    {
        $task = isset($options['task']) && is_string($options['task'])
            ? trim($options['task'])
            : '';

        if ($task === '') {
            throw new LlmRequestException(
                'Routed LLM calls require options.task.',
                400,
                null,
                retryable: false,
            );
        }

        $chain = $this->resolveChain($task, $options);
        if ($chain === []) {
            throw new AiUnavailableException(
                AiUnavailableException::CODE_NOT_CONFIGURED,
                "AI is not configured (no model chain for task {$task}).",
            );
        }

        $lastError = null;
        $skippedProviders = [];

        foreach ($chain as $hop) {
            $provider = $hop['provider'];
            $model = $hop['model'];

            if (isset($skippedProviders[$provider])) {
                continue;
            }

            if (! $this->providerConfigured($provider)) {
                continue;
            }

            $client = $this->clientFor($provider);
            if ($client === null) {
                continue;
            }

            $hopOptions = $options;
            unset($hopOptions['task']);
            $hopOptions['model'] = $model;

            try {
                return $client->chat($messages, $hopOptions);
            } catch (AiUnavailableException $e) {
                $lastError = $e;
                if ($e->errorCode === AiUnavailableException::CODE_NOT_CONFIGURED) {
                    $skippedProviders[$provider] = true;
                    continue;
                }
                // Credit / billing — try next hop; if all fail, surface this.
                continue;
            } catch (LlmRequestException $e) {
                $lastError = $e;
                if ($e->skipProvider) {
                    $skippedProviders[$provider] = true;
                    continue;
                }
                if ($e->retryable) {
                    continue;
                }
                // Non-retryable request shape error: stop the chain.
                throw $e;
            } catch (Throwable $e) {
                $lastError = new LlmRequestException(
                    'Routed LLM hop failed: '.$e->getMessage(),
                    null,
                    $e,
                    retryable: true,
                );
                continue;
            }
        }

        if ($lastError instanceof AiUnavailableException) {
            throw $lastError;
        }

        if ($lastError instanceof LlmRequestException) {
            throw $lastError;
        }

        throw new AiUnavailableException(
            AiUnavailableException::CODE_NOT_CONFIGURED,
            "AI is not configured (all providers unavailable for task {$task}).",
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<array{provider: string, model: string}>
     */
    private function resolveChain(string $task, array $options): array
    {
        // Explicit single-model override (legacy form-map env) collapses the chain.
        if (isset($options['model']) && is_string($options['model']) && trim($options['model']) !== '') {
            $override = trim($options['model']);
            if (str_contains($override, ':')) {
                return AiTaskChain::parse($override, []);
            }

            // Bare OpenAI-style model id → openai provider.
            $provider = str_starts_with($override, 'claude') ? 'anthropic' : 'openai';

            return [['provider' => $provider, 'model' => $override]];
        }

        $configured = config("joinera.ai.tasks.{$task}");

        return AiTaskChain::parse($configured, []);
    }

    private function providerConfigured(string $provider): bool
    {
        return match ($provider) {
            'openai' => trim((string) config('joinera.ai.openai.api_key')) !== '',
            'anthropic' => trim((string) config('joinera.ai.anthropic.api_key')) !== '',
            default => false,
        };
    }

    private function clientFor(string $provider): ?LlmClient
    {
        return match ($provider) {
            'openai' => $this->openai,
            'anthropic' => $this->anthropic,
            default => null,
        };
    }
}
