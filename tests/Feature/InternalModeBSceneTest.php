<?php

namespace Tests\Feature;

use App\Contracts\LlmClient;
use App\Services\Ai\FakeLlmClient;
use Tests\TestCase;

/**
 * Scene classifier is stateless LLM I/O — no DB. Avoid RefreshDatabase.
 */
class InternalModeBSceneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'joinera.mode_b.worker_secret' => 'worker-secret',
            'joinera.mode_b.ai_scene.enabled' => true,
            'joinera.mode_b.ai_scene.min_confidence' => 0.7,
            'joinera.mode_b.ai_scene.max_tokens' => 200,
        ]);
    }

    public function test_rejects_missing_or_wrong_secret(): void
    {
        $this->postJson('/api/v1/internal/mode-b/scene', [
            'snapshot' => $this->sampleSnapshot(),
        ])->assertForbidden();

        $this->withHeader('X-Mode-B-Worker-Secret', 'wrong')
            ->postJson('/api/v1/internal/mode-b/scene', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertForbidden();
    }

    public function test_disabled_flag_returns_without_llm_call(): void
    {
        config(['joinera.mode_b.ai_scene.enabled' => false]);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/scene', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'disabled')
            ->assertJsonPath('scene', null);
    }

    public function test_fake_llm_job_landing(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'scene' => 'job_landing',
            'confidence' => 0.88,
            'reason' => 'Apply now only',
            'refuse_reason' => null,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/scene', [
                'snapshot' => $this->sampleSnapshot([
                    'page_text' => 'Ausbildung Apply now Jetzt bewerben — no form fields.',
                    'heuristic' => [
                        'scene' => 'ambiguous',
                        'confidence' => 0.4,
                        'entry_cta' => true,
                        'form_signals' => false,
                    ],
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('scene', 'job_landing')
            ->assertJsonPath('confidence', 0.88);
    }

    public function test_invalid_scene_refused(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'scene' => 'not_a_real_scene',
            'confidence' => 0.99,
            'reason' => 'bad',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/scene', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai_refuse')
            ->assertJsonPath('scene', null);
    }

    public function test_login_wall_and_dead_shell_scenes_accepted(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'scene' => 'login_wall',
            'confidence' => 0.9,
            'reason' => 'Sign in required',
            'refuse_reason' => null,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/scene', [
                'snapshot' => $this->sampleSnapshot([
                    'page_text' => 'Sign in to continue. Create account. No guest apply.',
                    'heuristic' => [
                        'scene' => 'external_ats',
                        'confidence' => 0.4,
                        'form_signals' => false,
                        'ats_hint' => 'successfactors',
                    ],
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('scene', 'login_wall');

        $fake2 = new FakeLlmClient;
        $fake2->queueContent(json_encode([
            'scene' => 'dead_shell',
            'confidence' => 0.88,
            'reason' => 'Blank careers chrome',
            'refuse_reason' => null,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake2);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/scene', [
                'snapshot' => $this->sampleSnapshot([
                    'page_text' => 'Careers portal. No job selected.',
                    'heuristic' => [
                        'scene' => 'external_ats',
                        'confidence' => 0.4,
                        'form_signals' => false,
                        'ats_hint' => 'workday',
                    ],
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('scene', 'dead_shell');
    }

    public function test_low_confidence_refused(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'scene' => 'apply_form',
            'confidence' => 0.4,
            'reason' => 'weak',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/scene', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai_refuse')
            ->assertJsonPath('refuse_reason', 'low_confidence')
            ->assertJsonPath('scene', null);
    }

    public function test_missing_snapshot_returns_422(): void
    {
        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/scene', [])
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
            'page_text' => 'Jetzt bewerben',
            'heuristic' => [
                'scene' => 'ambiguous',
                'confidence' => 0.4,
                'form_signals' => false,
                'cookie_visible' => false,
                'entry_kind' => 'primary_cta',
                'entry_cta' => true,
                'method_chooser' => false,
                'ats_hint' => null,
            ],
        ], $overrides);
    }
}
