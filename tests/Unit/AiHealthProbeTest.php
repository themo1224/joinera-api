<?php

namespace Tests\Unit;

use App\Services\Ai\AiHealthProbe;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AiHealthProbeTest extends TestCase
{
    #[Test]
    public function it_masks_keys_and_reports_provider_status(): void
    {
        config([
            'joinera.ai.driver' => 'routed',
            'joinera.ai.openai.api_key' => 'sk-proj-ABCDEFG1234567890XYZ',
            'joinera.ai.openai.base_url' => 'https://api.openai.com/v1',
            'joinera.ai.openai.connect_timeout' => 5,
            'joinera.ai.anthropic.api_key' => 'sk-ant-usr-ABCDEFG1234567890XYZ',
            'joinera.ai.anthropic.base_url' => 'https://api.anthropic.com',
            'joinera.ai.anthropic.version' => '2023-06-01',
            'joinera.ai.anthropic.connect_timeout' => 5,
            'joinera.ai.openrouter.api_key' => '',
            'joinera.ai.gemini.api_key' => '',
        ]);

        Http::fake([
            'api.openai.com/v1/models' => Http::response(['data' => []], 200),
            'api.anthropic.com/v1/messages' => Http::response([
                'content' => [['type' => 'text', 'text' => 'ok']],
            ], 200),
        ]);

        $result = app(AiHealthProbe::class)->probe();

        $this->assertSame('ok', $result['overall']);
        $this->assertSame('routed', $result['driver']);

        $openai = collect($result['providers'])->firstWhere('id', 'openai');
        $this->assertTrue($openai['configured']);
        $this->assertTrue($openai['ok']);
        $this->assertSame('sk-proj…0XYZ', $openai['key_hint']);
        $this->assertStringNotContainsString('ABCDEFG', (string) $openai['key_hint']);

        $anthropic = collect($result['providers'])->firstWhere('id', 'anthropic');
        $this->assertTrue($anthropic['ok']);
        $this->assertSame('sk-ant-…0XYZ', $anthropic['key_hint']);

        $this->assertNotEmpty($result['tasks']);
        $this->assertTrue(collect($result['tasks'])->every(fn (array $task): bool => $task['ready'] === true));
    }
}
