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

class GenerateCvText
{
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

        $maxTokens = max(200, (int) config('joinera.docs.cv_about_max_tokens', 800));

        $userPrompt = implode("\n", [
            'Write only the profile / About-me paragraph for a CV, in German.',
            'Exactly 3–5 complete sentences. The last sentence MUST end with a period, exclamation mark, or question mark.',
            'Match the tone to the job category. No section headings, no bullet lists.',
            'Use the structured profile data. Do not invent degrees, employers, or languages.',
            'No Markdown code blocks, no price or payment mentions. NEVER stop mid-sentence.',
            'Output language: German only.',
            '',
            ...ProfilePromptContext::lines($profile),
            '',
            'Target job:',
            '- Title: '.($listing->title ?? ''),
            '- Company: '.($listing->company ?? ''),
            '- Category: '.($listing->category ?? ''),
            '- Description:',
            $description,
        ]);

        $messages = [
            [
                'role' => 'system',
                'content' => 'You write short, complete German CV About-me paragraphs. Reply with the paragraph only. NEVER truncate mid-sentence.',
            ],
            [
                'role' => 'user',
                'content' => $userPrompt,
            ],
        ];

        $result = $this->llm->chat($messages, [
            'task' => AiTask::GENERATE_CV_TEXT,
            'temperature' => 0.3,
            'max_tokens' => $maxTokens,
        ]);

        if (! GeneratedDocCompleteness::isComplete($result->content, $result->finishReason)) {
            $result = $this->llm->chat($messages, [
                'task' => AiTask::GENERATE_CV_TEXT,
                'temperature' => 0.2,
                'max_tokens' => min(2000, $maxTokens * 2),
            ]);
        }

        $text = trim($result->content);
        if ($text === '' || ! GeneratedDocCompleteness::isComplete($text, $result->finishReason)) {
            throw new LlmRequestException(
                'CV about text was truncated or incomplete.',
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
}
