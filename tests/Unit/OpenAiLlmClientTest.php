<?php

namespace Tests\Unit;

use App\Exceptions\AiUnavailableException;
use App\Exceptions\LlmRequestException;
use App\Services\Ai\OpenAiLlmClient;
use App\Services\Documents\PdfPageImageRenderer;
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
    public function it_uses_max_completion_tokens_for_gpt5_models(): void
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
                'model' => 'gpt-5-mini',
                'choices' => [
                    [
                        'finish_reason' => 'stop',
                        'message' => ['role' => 'assistant', 'content' => 'ok'],
                    ],
                ],
            ], 200),
        ]);

        app(OpenAiLlmClient::class)->chat([
            ['role' => 'user', 'content' => 'hi'],
        ], [
            'model' => 'gpt-5-mini',
            'temperature' => 0,
            'max_tokens' => 1200,
        ]);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return ($data['model'] ?? null) === 'gpt-5-mini'
                && ($data['max_completion_tokens'] ?? null) === 1200
                && ! array_key_exists('max_tokens', $data)
                && ! array_key_exists('temperature', $data);
        });
    }

    #[Test]
    public function it_skips_provider_when_pdf_cannot_be_rasterized(): void
    {
        config([
            'joinera.ai.openai.api_key' => 'sk-test',
        ]);

        Http::fake();

        $renderer = new class extends PdfPageImageRenderer
        {
            public function isAvailable(): bool
            {
                return false;
            }

            public function renderPdfBytesToPngDataUris(string $pdfBytes, int $maxPages = 4): array
            {
                return [];
            }
        };

        try {
            (new OpenAiLlmClient($renderer))->chat([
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
    public function it_converts_pdf_file_parts_to_images_when_rasterizer_works(): void
    {
        config([
            'joinera.ai.openai.api_key' => 'sk-test',
            'joinera.ai.openai.base_url' => 'https://api.openai.com/v1',
            'joinera.ai.openai.timeout' => 10,
            'joinera.ai.openai.connect_timeout' => 10,
            'joinera.ai.openai.retries' => 1,
            'joinera.ai.analyze_documents.pdf_image_max_pages' => 2,
        ]);

        Http::fake([
            'api.openai.com/v1/chat/completions' => Http::response([
                'model' => 'gpt-4.1',
                'choices' => [
                    [
                        'finish_reason' => 'stop',
                        'message' => ['role' => 'assistant', 'content' => '{"skills":[]}'],
                    ],
                ],
            ], 200),
        ]);

        $renderer = new class extends PdfPageImageRenderer
        {
            public function renderPdfBytesToPngDataUris(string $pdfBytes, int $maxPages = 4): array
            {
                return [
                    'data:image/png;base64,aaa',
                    'data:image/png;base64,bbb',
                ];
            }
        };

        $result = (new OpenAiLlmClient($renderer))->chat([
            [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => 'extract'],
                    [
                        'type' => 'file',
                        'file' => [
                            'filename' => 'cv.pdf',
                            'file_data' => 'data:application/pdf;base64,'.base64_encode('%PDF-1.4'),
                        ],
                    ],
                ],
            ],
        ], ['model' => 'gpt-4.1']);

        $this->assertSame('{"skills":[]}', $result->content);

        Http::assertSent(function ($request): bool {
            $data = $request->data();
            $content = $data['messages'][0]['content'] ?? null;
            if (! is_array($content)) {
                return false;
            }
            $imageParts = array_values(array_filter(
                $content,
                static fn ($part): bool => is_array($part) && ($part['type'] ?? null) === 'image_url'
            ));

            return count($imageParts) === 2
                && ! collect($content)->contains(fn ($part) => is_array($part) && ($part['type'] ?? null) === 'file');
        });
    }

    #[Test]
    public function it_requires_api_key(): void
    {
        config(['joinera.ai.openai.api_key' => '']);

        $this->expectException(AiUnavailableException::class);
        app(OpenAiLlmClient::class)->chat([['role' => 'user', 'content' => 'hi']]);
    }
}
