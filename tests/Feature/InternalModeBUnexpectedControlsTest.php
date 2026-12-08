<?php

namespace Tests\Feature;

use App\Contracts\LlmClient;
use App\Services\Ai\FakeLlmClient;
use App\Services\Apply\SuggestModeBUnexpectedControls;
use Tests\TestCase;

/**
 * Unexpected-controls is stateless LLM I/O — no DB. Avoid RefreshDatabase.
 */
class InternalModeBUnexpectedControlsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'joinera.mode_b.worker_secret' => 'worker-secret',
            'joinera.mode_b.ai_unexpected_controls.enabled' => true,
            'joinera.mode_b.ai_unexpected_controls.min_confidence' => 0.7,
            'joinera.mode_b.ai_unexpected_controls.max_tokens' => 900,
            'joinera.mode_b.ai_unexpected_controls.model' => '',
        ]);
    }

    public function test_rejects_missing_or_wrong_secret(): void
    {
        $this->postJson('/api/v1/internal/mode-b/unexpected-controls', [
            'snapshot' => $this->sampleSnapshot(),
        ])->assertForbidden();

        $this->withHeader('X-Mode-B-Worker-Secret', 'wrong')
            ->postJson('/api/v1/internal/mode-b/unexpected-controls', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertForbidden();
    }

    public function test_disabled_flag_returns_without_llm_call(): void
    {
        config(['joinera.mode_b.ai_unexpected_controls.enabled' => false]);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/unexpected-controls', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'disabled')
            ->assertJsonPath('ready_to_submit', false)
            ->assertJsonPath('actions', []);
    }

    public function test_fake_llm_sets_doc_type_lebenslauf(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'actions' => [
                [
                    'op' => 'set_doc_type',
                    'field_id' => 'c0',
                    'selector_hint' => null,
                    'value' => null,
                    'option_label' => 'Lebenslauf',
                    'confidence' => 0.92,
                    'reason' => 'CV document type',
                ],
            ],
            'blockers' => [],
            'ready_to_submit' => true,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/unexpected-controls', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('ready_to_submit', true)
            ->assertJsonPath('actions.0.op', 'set_doc_type')
            ->assertJsonPath('actions.0.option_label', 'Lebenslauf')
            ->assertJsonPath('actions.0.field_id', 'c0');
    }

    public function test_low_confidence_and_bad_option_dropped(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'actions' => [
                [
                    'op' => 'set_doc_type',
                    'field_id' => 'c0',
                    'option_label' => 'Lebenslauf',
                    'confidence' => 0.2,
                    'reason' => 'too low',
                ],
                [
                    'op' => 'select_option',
                    'field_id' => 'c0',
                    'option_label' => 'NotAnOption',
                    'confidence' => 0.95,
                    'reason' => 'bad option',
                ],
            ],
            'blockers' => ['doc type unset'],
            'ready_to_submit' => false,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $response = $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/unexpected-controls', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai');

        // Max-apply: bad option folds to a real option (Lebenslauf); low-confidence dropped.
        $actions = $response->json('actions');
        $this->assertNotEmpty($actions);
        $this->assertSame('Lebenslauf', $actions[0]['option_label'] ?? null);
    }

    public function test_malformed_llm_refuses(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent('not-json-at-all');
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/unexpected-controls', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai_refuse')
            ->assertJsonPath('actions', []);
    }

    public function test_invalid_snapshot_returns_422(): void
    {
        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/unexpected-controls', [
                'snapshot' => 'nope',
            ])
            ->assertStatus(422)
            ->assertJsonPath('source', 'ai_refuse');
    }

    public function test_service_fuzzy_matches_option_label(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'actions' => [
                [
                    'op' => 'select_option',
                    'field_id' => 'c0',
                    'option_label' => 'lebenslauf',
                    'confidence' => 0.9,
                    'reason' => 'case fold',
                ],
            ],
            'blockers' => [],
            'ready_to_submit' => true,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $result = app(SuggestModeBUnexpectedControls::class)->handle($this->sampleSnapshot());
        $this->assertSame('ai', $result['source']);
        $this->assertSame('Lebenslauf', $result['actions'][0]['option_label']);
    }

    public function test_force_select_when_llm_returns_vague_blockers_only(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'actions' => [],
            'blockers' => ['required selects with empty value still present'],
            'ready_to_submit' => false,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $result = app(SuggestModeBUnexpectedControls::class)->handle($this->sampleSnapshot());
        $this->assertSame('ai', $result['source']);
        $this->assertNotEmpty($result['actions']);
        $this->assertSame('Lebenslauf', $result['actions'][0]['option_label']);
        $this->assertSame([], $result['blockers']);
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleSnapshot(): array
    {
        return [
            'schema_version' => 1,
            'page' => [
                'url' => 'https://jobs.example.com/apply',
                'title' => 'Bewerbung',
            ],
            'ats_hint' => 'concludis',
            'phase' => 'pre_submit',
            'controls' => [
                [
                    'id' => 'c0',
                    'label' => 'Dokument-Typ wählen…',
                    'type' => 'select',
                    'role_guess' => 'document_type',
                    'required' => true,
                    'value' => '',
                    'options' => ['Bitte wählen', 'Lebenslauf', 'Anschreiben', 'Zeugnis'],
                    'selector_hint' => 'select#file-123',
                    'nearby_text' => 'Lebenslauf hochladen',
                ],
            ],
            'candidate' => [
                'name' => 'Ada Lovelace',
                'listing_title' => 'Ausbildung',
            ],
            'hints' => [
                'has_file_input' => true,
            ],
        ];
    }
}
