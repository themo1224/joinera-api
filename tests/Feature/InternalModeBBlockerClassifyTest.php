<?php

namespace Tests\Feature;

use App\Contracts\LlmClient;
use App\Services\Ai\FakeLlmClient;
use Tests\TestCase;

/**
 * Blocker classify is stateless LLM I/O — no DB.
 */
class InternalModeBBlockerClassifyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'joinera.mode_b.worker_secret' => 'worker-secret',
            'joinera.mode_b.ai_blocker_classify.enabled' => true,
            'joinera.mode_b.ai_blocker_classify.min_confidence' => 0.7,
            'joinera.mode_b.ai_blocker_classify.max_tokens' => 400,
        ]);
    }

    public function test_rejects_missing_or_wrong_secret(): void
    {
        $this->postJson('/api/v1/internal/mode-b/blocker-classify', [
            'snapshot' => $this->sampleSnapshot(),
        ])->assertForbidden();

        $this->withHeader('X-Mode-B-Worker-Secret', 'wrong')
            ->postJson('/api/v1/internal/mode-b/blocker-classify', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertForbidden();
    }

    public function test_disabled_flag_returns_without_llm_call(): void
    {
        config(['joinera.mode_b.ai_blocker_classify.enabled' => false]);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/blocker-classify', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'disabled')
            ->assertJsonPath('kind', null);
    }

    public function test_fake_llm_missing_info_schulzeugnis(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'kind' => 'missing_info',
            'labels' => ['Schulzeugnis'],
            'confidence' => 0.93,
            'matched_phrase' => 'Bitte füllen Sie dieses Pflichtfeld aus',
            'reason' => 'required empty Schulzeugnis upload',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/blocker-classify', [
                'snapshot' => $this->sampleSnapshot([
                    'page_text' => 'Bitte lade hier dein letztes Schulzeugnis hoch * Bitte füllen Sie dieses Pflichtfeld aus.',
                    'hints' => [
                        'submit_clicked' => true,
                        'visible_errors' => ['Schulzeugnis', 'Bitte füllen Sie dieses Pflichtfeld aus.'],
                        'captcha_widget_hint' => true,
                    ],
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('kind', 'missing_info')
            ->assertJsonPath('labels.0', 'Schulzeugnis');
    }

    public function test_fake_llm_captcha_only(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'kind' => 'captcha',
            'labels' => [],
            'confidence' => 0.9,
            'matched_phrase' => 'Anti-Roboter',
            'reason' => 'friendly captcha wall',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/blocker-classify', [
                'snapshot' => $this->sampleSnapshot([
                    'page_text' => 'Anti-Roboter Überprüfung bitte bestätigen',
                    'hints' => ['submit_clicked' => true, 'captcha_widget_hint' => true],
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('kind', 'captcha')
            ->assertJsonPath('source', 'ai');
    }

    public function test_low_confidence_refuses(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'kind' => 'captcha',
            'labels' => [],
            'confidence' => 0.2,
            'matched_phrase' => 'maybe',
            'reason' => 'weak',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/blocker-classify', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('kind', null)
            ->assertJsonPath('source', 'ai_refuse')
            ->assertJsonPath('refuse_reason', 'low_confidence');
    }

    public function test_fake_llm_already_applied(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'kind' => 'already_applied',
            'labels' => [],
            'confidence' => 0.92,
            'matched_phrase' => 'bereits auf diese Stelle beworben',
            'reason' => 'duplicate application soft reject',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/blocker-classify', [
                'snapshot' => $this->sampleSnapshot([
                    'page_text' => 'Sie haben sich bereits auf diese Stelle beworben.',
                    'hints' => [
                        'submit_clicked' => true,
                        'form_still_open' => false,
                        'captcha_widget_hint' => false,
                    ],
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('kind', 'already_applied')
            ->assertJsonPath('source', 'ai');
    }

    public function test_fake_llm_other_after_job_listing(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'kind' => 'other',
            'labels' => [],
            'confidence' => 0.88,
            'matched_phrase' => 'Offene Stellen',
            'reason' => 'job listing after submit, no thank-you',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/blocker-classify', [
                'snapshot' => $this->sampleSnapshot([
                    'page_text' => 'Wir verwenden Cookies. Offene Stellen Entdecken Sie aktuelle Jobangebote.',
                    'hints' => [
                        'submit_clicked' => true,
                        'form_still_open' => false,
                    ],
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('kind', 'other')
            ->assertJsonPath('source', 'ai');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function sampleSnapshot(array $overrides = []): array
    {
        return array_replace_recursive([
            'schema_version' => 1,
            'page' => [
                'url' => 'https://jobs.example/apply',
                'title' => 'Bewerbung',
            ],
            'page_text' => 'Bewerbungsformular Absenden',
            'screenshot' => null,
            'hints' => [
                'submit_clicked' => true,
                'form_still_open' => true,
                'surfaces_scanned' => 1,
                'visible_errors' => [],
                'watcher_snippet' => null,
                'captcha_widget_hint' => false,
            ],
        ], $overrides);
    }
}
