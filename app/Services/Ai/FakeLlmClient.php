<?php

namespace App\Services\Ai;

use App\Contracts\LlmClient;
use App\Exceptions\LlmRequestException;
use App\Support\LlmChatResult;

class FakeLlmClient implements LlmClient
{
    public const FAIL_MARKER = 'FAIL_LLM';

    public const EMPTY_MARKER = 'EMPTY_LLM';

    /** @var list<string> */
    private array $forcedContents = [];

    public function queueContent(string $content): void
    {
        $this->forcedContents[] = $content;
    }

    public function pendingForcedCount(): int
    {
        return count($this->forcedContents);
    }

    public function chat(array $messages, array $options = []): LlmChatResult
    {
        $lastUser = $this->extractUserText($messages);

        if (str_contains($lastUser, self::FAIL_MARKER)) {
            throw new LlmRequestException('Fake LLM forced failure.', 500);
        }

        if ($this->forcedContents !== []) {
            $content = array_shift($this->forcedContents) ?? '';
        } elseif (str_contains($lastUser, self::EMPTY_MARKER)) {
            $content = '';
        } else {
            // Default replies must satisfy GeneratedDocCompleteness (cover closing / CV sentence end).
            $task = isset($options['task']) ? (string) $options['task'] : '';
            if (str_contains($task, 'cover')) {
                $content = "Sehr geehrte Damen und Herren,\n\n"
                    ."FAKE_COVER für die Bewerbung.\n\n"
                    .'Mit freundlichen Grüßen';
            } else {
                $content = 'FAKE_CV_ABOUT. Professionelle Zusammenfassung basierend auf dem Profil.';
            }
        }

        return new LlmChatResult(
            content: $content,
            model: 'fake/llm',
            finishReason: 'stop',
            usage: [
                'prompt_tokens' => 1,
                'completion_tokens' => 1,
                'total_tokens' => 2,
            ],
        );
    }

    /**
     * @param  list<array{role?: string, content?: mixed}>  $messages
     */
    private function extractUserText(array $messages): string
    {
        foreach (array_reverse($messages) as $message) {
            if (($message['role'] ?? null) !== 'user') {
                continue;
            }

            $content = $message['content'] ?? null;
            if (is_string($content)) {
                return $content;
            }

            if (! is_array($content)) {
                continue;
            }

            $parts = [];
            foreach ($content as $part) {
                if (! is_array($part)) {
                    continue;
                }
                if (($part['type'] ?? null) === 'text' && isset($part['text']) && is_string($part['text'])) {
                    $parts[] = $part['text'];
                }
            }

            if ($parts !== []) {
                return implode("\n", $parts);
            }
        }

        return '';
    }
}
