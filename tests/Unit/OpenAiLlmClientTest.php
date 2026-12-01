<?php

namespace Tests\Unit;

use App\Exceptions\AiUnavailableException;
use App\Exceptions\LlmRequestException;
use App\Services\Ai\OpenAiLlmClient;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OpenAiLlmClientTest extends TestCase
{
    #[Test]
    public function it_sends_chat_completions_request(): void
    {
        config([
            'joinera.ai.openai.api_key' => 'sk-test',
            'joinera.ai.openai.base_url' => 'https://api.openai.com/v1',
            'joinera.ai.openai.timeout' => 10,
            'joinera.ai.openai.connect_timeout' => 10,
            'joinera.ai.openai.retries' => 1,
        ]);

        Http::fake([
            'api.openai.com/v1/chat/completions' => Http::response([
                'model' => 'gpt-4o-mini',
                'choices' => [
                    [
                        'finish_reason' => 'stop',
                        'message' => ['role' => 'assistant', 'content' => 'hello'],
                    ],
                ],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            ], 200),
        ]);

        $result = app(OpenAiLlmClient::class)->chat([
            ['role' => 'user', 'content' => 'hi'],
        ], [
            'model' => 'gpt-4o-mini',
            'temperature' => 0,
            'max_tokens' => 32,
        ]);

        $this->assertSame('hello', $result->content);
        $this->assertSame('gpt-4o-mini', $result->model);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return $request->url() === 'https://api.openai.com/v1/chat/completions'
                && ($data['model'] ?? null) === 'gpt-4o-mini'
                && ($data['max_tokens'] ?? null) === 32;
        });
    }

    #[Test]
    public function it_skips_provider_on_pdf_parts(): void
    {
        config([
            'joinera.ai.openai.api_key' => 'sk-test',
        ]);

        Http::fake();

        try {
            app(OpenAiLlmClient::class)->chat([
                [
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => 'extract'],
                        [
                            'type' => 'file',
                            'file' => [
                                'filename' => 'cv.pdf',
                                'file_data' => 'data:application/pdf;base64,AAAA',
                            ],
                        ],
                    ],
                ],
            ], ['model' => 'gpt-4.1']);
            $this->fail('Expected LlmRequestException');
        } catch (LlmRequestException $e) {
            $this->assertTrue($e->skipProvider);
            $this->assertTrue($e->retryable);
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function it_requires_api_key(): void
    {
        config(['joinera.ai.openai.api_key' => '']);

        $this->expectException(AiUnavailableException::class);
        app(OpenAiLlmClient::class)->chat([['role' => 'user', 'content' => 'hi']]);
    }
}
