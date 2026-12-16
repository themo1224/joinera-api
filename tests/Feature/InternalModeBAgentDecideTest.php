<?php

namespace Tests\Feature;

use App\Contracts\LlmClient;
use App\Services\Ai\FakeLlmClient;
use Tests\TestCase;

/**
 * Agent decide is stateless LLM I/O — no DB.
 */
class InternalModeBAgentDecideTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'joinera.mode_b.worker_secret' => 'worker-secret',
            'joinera.mode_b.ai_agent_decide.enabled' => true,
            'joinera.mode_b.ai_agent_decide.min_confidence' => 0.65,
            'joinera.mode_b.ai_agent_decide.max_tokens' => 220,
        ]);
    }

    public function test_rejects_missing_or_wrong_secret(): void
    {
        $this->postJson('/api/v1/internal/mode-b/agent-decide', [
            'snapshot' => $this->sampleSnapshot(),
        ])->assertForbidden();

        $this->withHeader('X-Mode-B-Worker-Secret', 'wrong')
            ->postJson('/api/v1/internal/mode-b/agent-decide', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertForbidden();
    }

    public function test_disabled_flag_returns_without_llm_call(): void
    {
        config(['joinera.mode_b.ai_agent_decide.enabled' => false]);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/agent-decide', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'disabled')
            ->assertJsonPath('tool', null);
    }

    public function test_fake_llm_click_cta(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'tool' => 'click_cta',
            'confidence' => 0.9,
            'reason' => 'Apply now visible',
            'refuse_reason' => null,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/agent-decide', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('tool', 'click_cta')
            ->assertJsonPath('confidence', 0.9);
    }

    public function test_invalid_tool_refused(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'tool' => 'eval_js',
            'confidence' => 0.99,
            'reason' => 'bad',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/agent-decide', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai_refuse')
            ->assertJsonPath('tool', null);
    }

    public function test_low_confidence_refused(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'tool' => 'fill_mapped',
            'confidence' => 0.4,
            'reason' => 'weak',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/agent-decide', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai_refuse')
            ->assertJsonPath('refuse_reason', 'low_confidence')
            ->assertJsonPath('tool', null);
    }

    public function test_missing_snapshot_returns_422(): void
    {
        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/agent-decide', [])
            ->assertStatus(422)
            ->assertJsonPath('source', 'ai_refuse');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function sampleSnapshot(array $overrides = []): array
    {
        return array_replace_recursive([
            'page' => [
                'url' => 'https://jobs.example/ausbildung',
                'title' => 'Stelle',
            ],
            'page_text' => 'Jetzt bewerben — no personal form yet.',
            'observation' => [
                'scene' => 'job_landing',
                'confidence' => 0.8,
                'form_signals' => false,
                'cookie_visible' => false,
                'entry_cta' => true,
                'method_chooser' => false,
                'ats_hint' => null,
                'required_gaps' => false,
                'stuck' => false,
            ],
            'last_tools' => [],
            'open_targets' => [],
        ], $overrides);
    }
}
