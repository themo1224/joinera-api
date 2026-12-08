<?php

namespace Tests\Unit;

use App\Exceptions\AiUnavailableException;
use App\Services\Ai\AnthropicLlmClient;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AnthropicLlmClientTest extends TestCase
{
    #[Test]
    public function it_maps_system_and_pdf_document_parts(): void
    {
        config([
            'joinera.ai.anthropic.api_key' => 'sk-ant-test',
            'joinera.ai.anthropic.base_url' => 'https://api.anthropic.com',
            'joinera.ai.anthropic.version' => '2023-06-01',
            'joinera.ai.anthropic.timeout' => 10,
            'joinera.ai.anthropic.connect_timeout' => 10,
            'joinera.ai.anthropic.retries' => 1,
        ]);

        Http::fake([
            'api.anthropic.com/v1/messages' => Http::response([
                'model' => 'claude-sonnet-5-5',
                'stop_reason' => 'end_turn',
                'content' => [
                    ['type' => 'text', 'text' => '{"suggested_name":"Ada"}'],
                ],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ], 200),
        ]);

        $result = app(AnthropicLlmClient::class)->chat([
            ['role' => 'system', 'content' => 'Extract JSON only.'],
            [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => 'Document slot: cv'],
                    [
                        'type' => 'file',
                        'file' => [
                            'filename' => 'cv.pdf',
                            'file_data' => 'data:application/pdf;base64,AAAA',
                        ],
                    ],
                ],
            ],
        ], [
            'model' => 'claude-sonnet-5-5',
            'max_tokens' => 200,
            'temperature' => 0,
        ]);

        $this->assertSame('{"suggested_name":"Ada"}', $result->content);
        $this->assertSame('claude-sonnet-5-5', $result->model);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return $request->url() === 'https://api.anthropic.com/v1/messages'
                && $request->hasHeader('x-api-key', 'sk-ant-test')
                && ($data['system'] ?? null) === 'Extract JSON only.'
                && ($data['model'] ?? null) === 'claude-sonnet-5-5'
                && ! array_key_exists('temperature', $data)
                && is_array($data['messages'] ?? null)
                && ($data['messages'][0]['content'][1]['type'] ?? null) === 'document';
        });
    }

    #[Test]
    public function it_requires_api_key(): void
    {
        config(['joinera.ai.anthropic.api_key' => '']);

        $this->expectException(AiUnavailableException::class);
        app(AnthropicLlmClient::class)->chat([['role' => 'user', 'content' => 'hi']]);
    }
}
