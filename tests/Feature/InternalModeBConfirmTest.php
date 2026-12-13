<?php

namespace Tests\Feature;

use App\Contracts\LlmClient;
use App\Services\Ai\FakeLlmClient;
use Tests\TestCase;

/**
 * Confirm judge is stateless LLM I/O — no DB. Avoid RefreshDatabase.
 */
class InternalModeBConfirmTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'joinera.mode_b.worker_secret' => 'worker-secret',
            'joinera.mode_b.ai_confirm.enabled' => true,
            'joinera.mode_b.ai_confirm.min_confidence' => 0.75,
            'joinera.mode_b.ai_confirm.max_tokens' => 350,
        ]);
    }

    public function test_rejects_missing_or_wrong_secret(): void
    {
        $this->postJson('/api/v1/internal/mode-b/confirm', [
            'snapshot' => $this->sampleSnapshot(),
        ])->assertForbidden();

        $this->withHeader('X-Mode-B-Worker-Secret', 'wrong')
            ->postJson('/api/v1/internal/mode-b/confirm', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertForbidden();
    }

    public function test_disabled_flag_returns_without_llm_call(): void
    {
        config(['joinera.mode_b.ai_confirm.enabled' => false]);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/confirm', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'disabled')
            ->assertJsonPath('verdict', null);
    }

    public function test_fake_llm_application_received(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'verdict' => 'application_received',
            'confidence' => 0.91,
            'matched_phrase' => 'Danke für Ihre Bewerbung',
            'reason' => 'explicit thank-you',
            'refuse_reason' => null,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/confirm', [
                'snapshot' => $this->sampleSnapshot([
                    'page_text' => 'Danke für Ihre Bewerbung. Wir melden uns in Kürze.',
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('verdict', 'application_received')
            ->assertJsonPath('confidence', 0.91)
            ->assertJsonPath('matched_phrase', 'Danke für Ihre Bewerbung');
    }

    public function test_fake_llm_form_still_open(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'verdict' => 'form_still_open',
            'confidence' => 0.95,
            'matched_phrase' => 'Persönliche Angaben Pflichtangaben',
            'reason' => 'form fields still visible',
            'refuse_reason' => null,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/confirm', [
                'snapshot' => $this->sampleSnapshot([
                    'page_text' => 'Persönliche Angaben Pflichtangaben Anrede Vorname Nachname Absenden',
                    'hints' => ['submit_clicked' => true, 'form_still_open' => false],
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('verdict', 'form_still_open');
    }

    public function test_low_confidence_application_received_becomes_ambiguous(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'verdict' => 'application_received',
            'confidence' => 0.4,
            'matched_phrase' => 'Vielen Dank',
            'reason' => 'weak',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/confirm', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('verdict', 'ambiguous')
            ->assertJsonPath('source', 'ai_refuse')
            ->assertJsonPath('refuse_reason', 'low_confidence');
    }

    public function test_accepts_screenshot_and_odd_wording_success(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'verdict' => 'application_received',
            'confidence' => 0.9,
            'matched_phrase' => 'Unterlagen soeben entgegengenommen',
            'reason' => 'odd wording + screenshot',
            'refuse_reason' => null,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/confirm', [
                'snapshot' => $this->sampleSnapshot([
                    'page_text' => 'Menü Login — Wir haben Ihre Unterlagen soeben entgegengenommen.',
                    'screenshot' => $png,
                    'hints' => [
                        'submit_clicked' => true,
                        'form_still_open' => true,
                        'submit_still_visible' => true,
                    ],
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('verdict', 'application_received')
            ->assertJsonPath('matched_phrase', 'Unterlagen soeben entgegengenommen');
    }

    public function test_screenshot_only_snapshot_is_accepted(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'verdict' => 'application_received',
            'confidence' => 0.87,
            'matched_phrase' => 'success banner',
            'reason' => 'vision thank-you',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/confirm', [
                'snapshot' => [
                    'schema_version' => 1,
                    'page' => ['url' => 'https://jobs.example/done', 'title' => ''],
                    'page_text' => '',
                    'screenshot' => $png,
                    'hints' => ['submit_clicked' => true, 'form_still_open' => false],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('verdict', 'application_received');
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
                'url' => 'https://jobs.example/success',
                'title' => 'Bewerbung',
            ],
            'page_text' => 'Danke für Ihre Bewerbung',
            'hints' => [
                'submit_clicked' => true,
                'form_still_open' => false,
                'submit_still_visible' => false,
                'ats_hint' => null,
            ],
        ], $overrides);
    }
}
