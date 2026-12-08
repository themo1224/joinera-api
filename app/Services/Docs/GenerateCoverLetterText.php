<?php

namespace App\Services\Docs;

use App\Contracts\LlmClient;
use App\Exceptions\LlmRequestException;
use App\Models\Listing;
use App\Models\Profile;
use App\Support\AiTask;
use App\Support\GeneratedDocCompleteness;
use App\Support\GeneratedDocText;
use App\Support\ProfilePromptContext;

class GenerateCoverLetterText
{
    private const COVER_CLOSINGS = [
        'Mit freundlichen Grüßen',
        'Mit freundlichen Grüssen',
        'Freundliche Grüße',
        'Freundliche Grüsse',
        'Mit besten Grüßen',
        'Mit besten Grüsse',
    ];

    public function __construct(
        private readonly LlmClient $llm,
    ) {}

    /**
     * @throws LlmRequestException
     */
    public function handle(Profile $profile, Listing $listing): GeneratedDocText
    {
        $maxChars = (int) config('joinera.docs.listing_description_max_chars', 2000);
        $description = (string) ($listing->description ?? '');
        if (mb_strlen($description) > $maxChars) {
            $description = mb_substr($description, 0, $maxChars).'…';
        }

        $maxTokens = max(400, (int) config('joinera.docs.cover_letter_max_tokens', 1800));

        $userPrompt = implode("\n", [
            'Write a complete, professional German cover letter (Anschreiben) for this application.',
            'Structure MUST: (1) salutation, (2) 2–3 short paragraphs on motivation/fit/contribution, (3) closing with exactly „Mit freundlichen Grüßen“.',
            'Length: 180–280 German words. Every sentence MUST end completely. NEVER stop mid-word or mid-sentence.',
            'Plain prose only — no subject line, no heading, no name under the closing, no Markdown.',
            'Use the structured profile data. Do not invent facts, degrees, employers, or languages.',
            'No price or payment mentions.',
            'Output language: German only.',
            '',
            ...ProfilePromptContext::lines($profile),
            '',
            'Target job:',
            '- Title: '.($listing->title ?? ''),
            '- Company: '.($listing->company ?? ''),
            '- Category: '.($listing->category ?? ''),
            '- City: '.($listing->city ?? ''),
            '- Source: '.($listing->source ?? ''),
            '- Description:',
            $description,
        ]);

        $messages = [
            [
                'role' => 'system',
                'content' => 'You write complete German job application cover letters. Reply with the finished letter text only, including the closing formula. NEVER truncate.',
            ],
            [
                'role' => 'user',
                'content' => $userPrompt,
            ],
        ];

        $result = $this->llm->chat($messages, [
            'task' => AiTask::GENERATE_COVER_LETTER,
            'temperature' => 0.4,
            'max_tokens' => $maxTokens,
        ]);

        if (! $this->isCoverComplete($result->content, $result->finishReason)) {
            $result = $this->llm->chat($messages, [
                'task' => AiTask::GENERATE_COVER_LETTER,
                'temperature' => 0.3,
                'max_tokens' => min(4000, $maxTokens * 2),
            ]);
        }

        $text = trim($result->content);
        if ($text === '' || ! $this->isCoverComplete($text, $result->finishReason)) {
            throw new LlmRequestException(
                'Cover letter text was truncated or incomplete.',
                null,
                null,
                retryable: true,
            );
        }

        return new GeneratedDocText(
            text: $text,
            model: $result->model,
            usage: $result->usage,
        );
    }

    private function isCoverComplete(string $text, ?string $finishReason): bool
    {
        return GeneratedDocCompleteness::isCoverComplete(
            $text,
            $finishReason,
            self::COVER_CLOSINGS,
        );
    }
}
