<?php

namespace Tests\Unit;

use App\Exceptions\AiUnavailableException;
use App\Exceptions\LlmRequestException;
use App\Services\Ai\AnthropicLlmClient;
use App\Services\Ai\OpenAiLlmClient;
use App\Services\Ai\RoutedLlmClient;
use App\Support\AiTask;
use App\Support\LlmChatResult;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RoutedLlmClientTest extends TestCase
{
    #[Test]
    public function it_falls_back_from_sonnet_to_haiku_then_openai(): void
    {
        config([
            'joinera.ai.openai.api_key' => 'sk-openai',
            'joinera.ai.anthropic.api_key' => 'sk-ant',
            'joinera.ai.tasks.'.AiTask::GENERATE_COVER_LETTER => [
                ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
                ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5'],
                ['provider' => 'openai', 'model' => 'gpt-4.1'],
            ],
        ]);

        $openai = Mockery::mock(OpenAiLlmClient::class);
        $anthropic = Mockery::mock(AnthropicLlmClient::class);

        $anthropic->shouldReceive('chat')
            ->once()
            ->withArgs(function (array $messages, array $options): bool {
                return ($options['model'] ?? null) === 'claude-sonnet-5-5';
            })
            ->andThrow(new LlmRequestException('overloaded', 529, null, retryable: true));

        $anthropic->shouldReceive('chat')
            ->once()
            ->withArgs(function (array $messages, array $options): bool {
                return ($options['model'] ?? null) === 'claude-haiku-5-5';
            })
            ->andThrow(new LlmRequestException('overloaded', 529, null, retryable: true));

        $openai->shouldReceive('chat')
            ->once()
            ->withArgs(function (array $messages, array $options): bool {
                return ($options['model'] ?? null) === 'gpt-4.1'
                    && ! array_key_exists('task', $options);
            })
            ->andReturn(new LlmChatResult('cover', 'gpt-4.1', 'stop', null));

        $routed = new RoutedLlmClient($openai, $anthropic);
        $result = $routed->chat([
            ['role' => 'user', 'content' => 'write'],
        ], [
            'task' => AiTask::GENERATE_COVER_LETTER,
        ]);

        $this->assertSame('cover', $result->content);
        $this->assertSame('gpt-4.1', $result->model);
    }

    #[Test]
    public function it_skips_openai_pdf_and_uses_anthropic(): void
    {
        config([
            'joinera.ai.openai.api_key' => 'sk-openai',
            'joinera.ai.anthropic.api_key' => 'sk-ant',
            'joinera.ai.tasks.'.AiTask::ANALYZE_DOCUMENTS => [
                ['provider' => 'openai', 'model' => 'gpt-4.1'],
                ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
            ],
        ]);

        $openai = Mockery::mock(OpenAiLlmClient::class);
        $anthropic = Mockery::mock(AnthropicLlmClient::class);

        $openai->shouldReceive('chat')
            ->once()
            ->andThrow(new LlmRequestException('pdf unsupported', 400, null, retryable: true, skipProvider: true));

        $anthropic->shouldReceive('chat')
            ->once()
            ->andReturn(new LlmChatResult('{"ok":true}', 'claude-sonnet-5-5', 'end_turn', null));

        $routed = new RoutedLlmClient($openai, $anthropic);
        $result = $routed->chat([
            ['role' => 'user', 'content' => 'pdf'],
        ], ['task' => AiTask::ANALYZE_DOCUMENTS]);

        $this->assertSame('{"ok":true}', $result->content);
    }

    #[Test]
    public function it_requires_task_option(): void
    {
        $routed = new RoutedLlmClient(
            Mockery::mock(OpenAiLlmClient::class),
            Mockery::mock(AnthropicLlmClient::class),
        );

        $this->expectException(LlmRequestException::class);
        $routed->chat([['role' => 'user', 'content' => 'x']]);
    }

    #[Test]
    public function it_reports_not_configured_when_no_keys(): void
    {
        config([
            'joinera.ai.openai.api_key' => '',
            'joinera.ai.anthropic.api_key' => '',
            'joinera.ai.tasks.'.AiTask::RESIDUAL_LLM => [
                ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
            ],
        ]);

        Http::fake();

        $routed = app(RoutedLlmClient::class);

        $this->expectException(AiUnavailableException::class);
        $routed->chat([['role' => 'user', 'content' => 'x']], ['task' => AiTask::RESIDUAL_LLM]);
    }
}
