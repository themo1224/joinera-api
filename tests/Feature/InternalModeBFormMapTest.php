<?php

namespace Tests\Feature;

use App\Contracts\LlmClient;
use App\Services\Ai\FakeLlmClient;
use Tests\TestCase;

/**
 * Form-map is stateless LLM I/O — no DB. Avoid RefreshDatabase (sqlite ALTER quirks).
 */
class InternalModeBFormMapTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'joinera.mode_b.worker_secret' => 'worker-secret',
            'joinera.mode_b.ai_form_map.enabled' => true,
            'joinera.mode_b.ai_form_map.min_confidence' => 0.7,
            'joinera.mode_b.ai_form_map.model' => '',
        ]);
    }

    public function test_rejects_missing_or_wrong_secret(): void
    {
        $this->postJson('/api/v1/internal/mode-b/form-map', [
            'snapshot' => $this->sampleSnapshot(),
        ])->assertForbidden();

        $this->withHeader('X-Mode-B-Worker-Secret', 'wrong')
            ->postJson('/api/v1/internal/mode-b/form-map', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertForbidden();
    }

    public function test_disabled_flag_returns_empty_without_llm_call(): void
    {
        config(['joinera.mode_b.ai_form_map.enabled' => false]);

        $response = $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/form-map', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'disabled')
            ->assertJsonPath('mappings', []);

        $this->assertSame('disabled', $response->json('refuse_reason'));
    }

    public function test_fake_llm_maps_custom_label_from_about(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'mappings' => [
                [
                    'field_id' => 'custom',
                    'action' => 'map',
                    'value' => 'Blau',
                    'confidence' => 0.92,
                    'source_key' => 'candidate.about',
                    'reason' => 'Lieblingsfarbe line in about',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/form-map', [
                'snapshot' => $this->sampleSnapshot([
                    'candidate' => [
                        'name' => 'Ada Lovelace',
                        'about' => "Lieblingsfarbe: Blau\nInteressen: Coding",
                    ],
                ]),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('mappings.0.field_id', 'custom')
            ->assertJsonPath('mappings.0.action', 'map')
            ->assertJsonPath('mappings.0.value', 'Blau')
            ->assertJsonPath('mappings.0.confidence', 0.92);
    }

    public function test_low_confidence_becomes_staff_for_required(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'mappings' => [
                [
                    'field_id' => 'custom',
                    'action' => 'map',
                    'value' => 'maybe',
                    'confidence' => 0.2,
                    'source_key' => 'candidate.about',
                    'reason' => 'guess',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/form-map', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('mappings.0.action', 'staff')
            ->assertJsonPath('mappings.0.value', null);
    }

    public function test_malformed_json_refuses(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent('not-json-at-all');
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/form-map', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai_refuse')
            ->assertJsonPath('mappings', []);
    }

    public function test_select_near_miss_folds_to_option(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'mappings' => [
                [
                    'field_id' => 'hobby',
                    'action' => 'map',
                    'value' => 'musik',
                    'confidence' => 0.95,
                    'source_key' => 'candidate.about',
                    'reason' => 'case fold',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/form-map', [
                'snapshot' => [
                    'schema_version' => 1,
                    'page' => ['url' => 'https://example.test/apply', 'title' => 'Apply'],
                    'fields' => [
                        [
                            'id' => 'hobby',
                            'name' => 'hobby',
                            'label' => 'Interessen*',
                            'type' => 'select',
                            'required' => true,
                            'options' => ['Bitte wählen', 'Musik', 'Sport'],
                        ],
                    ],
                    'candidate' => ['about' => 'Interessen: Musik'],
                    'unmapped_field_ids' => ['hobby'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('mappings.0.action', 'map')
            ->assertJsonPath('mappings.0.value', 'Musik');
    }

    public function test_required_select_unknown_value_best_effort_maps(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'mappings' => [
                [
                    'field_id' => 'hobby',
                    'action' => 'map',
                    'value' => 'Coding',
                    'confidence' => 0.95,
                    'source_key' => 'candidate.about',
                    'reason' => 'not in options',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/form-map', [
                'snapshot' => [
                    'schema_version' => 1,
                    'page' => ['url' => 'https://example.test/apply', 'title' => 'Apply'],
                    'fields' => [
                        [
                            'id' => 'hobby',
                            'name' => 'hobby',
                            'label' => 'Interessen*',
                            'type' => 'select',
                            'required' => true,
                            'options' => ['Bitte wählen', 'Musik', 'Sport'],
                        ],
                    ],
                    'candidate' => ['about' => 'Interessen: Coding'],
                    'unmapped_field_ids' => ['hobby'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('mappings.0.action', 'map')
            ->assertJsonPath('mappings.0.value', 'Musik');
    }

    public function test_binary_softgarden_custom_q_maps_ja(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'mappings' => [
                [
                    'field_id' => 'antworten_313',
                    'action' => 'map',
                    'value' => 'nein',
                    'confidence' => 0.88,
                    'source_key' => 'apply_intent',
                    'reason' => 'No prior Ausbildung in pack; question is binary eligibility',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/form-map', [
                'snapshot' => [
                    'schema_version' => 1,
                    'page' => [
                        'url' => 'https://bms.edeka.de/candidate/formapply',
                        'title' => 'Ausbildung Lagerlogistik',
                    ],
                    'fields' => [
                        [
                            'id' => 'antworten_313',
                            'name' => 'antworten[313]',
                            'label' => 'Hast Du bereits eine Ausbildung im Handel abgeschlossen?',
                            'type' => 'select',
                            'required' => true,
                            'options' => ['Bitte wählen...', 'ja', 'nein'],
                        ],
                    ],
                    'candidate' => [
                        'name' => 'Ada Lovelace',
                        'listing_title' => 'Ausbildung zur Fachkraft für Lagerlogistik',
                        'company' => 'EDEKA',
                    ],
                    'nearby_question_labels' => [
                        'Wann willst Du Deine Ausbildung / Studium beginnen?',
                        'Hast Du bereits eine Ausbildung im Handel abgeschlossen?',
                    ],
                    'unmapped_field_ids' => ['antworten_313'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('mappings.0.field_id', 'antworten_313')
            ->assertJsonPath('mappings.0.action', 'map')
            ->assertJsonPath('mappings.0.value', 'nein')
            ->assertJsonPath('mappings.0.confidence', 0.88);
    }

    public function test_invalid_snapshot_returns_422(): void
    {
        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/form-map', [
                'snapshot' => 'nope',
            ])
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
            'schema_version' => 1,
            'page' => ['url' => 'https://example.test/apply', 'title' => 'Bewerbung'],
            'fields' => [
                [
                    'id' => 'custom',
                    'name' => 'q',
                    'label' => 'Lieblingsfarbe*',
                    'type' => 'text',
                    'required' => true,
                ],
            ],
            'candidate' => [
                'name' => 'Ada Lovelace',
                'about' => '',
            ],
            'unmapped_field_ids' => ['custom'],
        ], $overrides);
    }
}
