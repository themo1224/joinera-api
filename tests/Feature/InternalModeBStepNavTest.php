<?php

namespace Tests\Feature;

use App\Contracts\LlmClient;
use App\Services\Ai\FakeLlmClient;
use App\Services\Apply\SuggestModeBStepNav;
use App\Support\LlmChatResult;
use Tests\TestCase;

/**
 * Step-nav is stateless LLM I/O — no DB. Avoid RefreshDatabase.
 */
class InternalModeBStepNavTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'joinera.mode_b.worker_secret' => 'worker-secret',
            'joinera.mode_b.ai_step_nav.enabled' => true,
            'joinera.mode_b.ai_step_nav.min_confidence' => 0.75,
            'joinera.mode_b.ai_step_nav.max_tokens' => 400,
        ]);
    }

    public function test_rejects_missing_or_wrong_secret(): void
    {
        $this->postJson('/api/v1/internal/mode-b/step-nav', [
            'snapshot' => $this->sampleSnapshot(),
        ])->assertForbidden();

        $this->withHeader('X-Mode-B-Worker-Secret', 'wrong')
            ->postJson('/api/v1/internal/mode-b/step-nav', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertForbidden();
    }

    public function test_disabled_flag_returns_none_without_llm_call(): void
    {
        config(['joinera.mode_b.ai_step_nav.enabled' => false]);

        // Do not queue FakeLlm content — disabled path must short-circuit before chat().
        $response = $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/step-nav', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('action', 'none')
            ->assertJsonPath('source', 'disabled');

        $this->assertNull($response->json('confidence'));
    }

    public function test_fake_llm_success_returns_next(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'action' => 'next',
            'confidence' => 0.86,
            'control_id' => 'c0',
            'click' => [
                'strategy' => 'text',
                'text' => 'Add application documents',
            ],
            'reason' => 'documents step CTA',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/step-nav', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('action', 'next')
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('control_id', 'c0')
            ->assertJsonPath('confidence', 0.86);
    }

    public function test_low_confidence_and_malformed_refuse(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent('{"action":"next","confidence":0.2,"control_id":"c0"}');
        $fake->queueContent('not-json-at-all');
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/step-nav', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('action', 'none')
            ->assertJsonPath('source', 'ai_refuse');

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/step-nav', [
                'snapshot' => $this->sampleSnapshot(),
            ])
            ->assertOk()
            ->assertJsonPath('action', 'none')
            ->assertJsonPath('source', 'ai_refuse');
    }

    public function test_llm_client_is_fake_in_tests(): void
    {
        $this->assertInstanceOf(FakeLlmClient::class, app(LlmClient::class));
    }

    public function test_schema_v2_page_text_path_card_next(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'action' => 'next',
            'confidence' => 0.9,
            'control_id' => 'c1',
            'click' => [
                'strategy' => 'text',
                'text' => 'No CV required',
            ],
            'reason' => 'path card advance',
            'refuse_reason' => null,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/step-nav', [
                'snapshot' => $this->sampleSnapshotV2(),
            ])
            ->assertOk()
            ->assertJsonPath('action', 'next')
            ->assertJsonPath('source', 'ai')
            ->assertJsonPath('control_id', 'c1')
            ->assertJsonPath('confidence', 0.9);
    }

    public function test_entry_mode_empty_controls_with_screenshot_still_calls_llm(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'action' => 'none',
            'confidence' => 0.9,
            'control_id' => null,
            'reason' => 'already on Attachment wizard',
            'refuse_reason' => 'unsure',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $snapshot = $this->sampleSnapshot();
        $snapshot['controls'] = [];
        $snapshot['page_text'] = 'Dokumente hochladen Attachment Weiter';
        $snapshot['hints']['entry_mode'] = true;
        $snapshot['screenshot'] = 'data:image/jpeg;base64,'.base64_encode('fake-jpeg-bytes');

        $result = app(SuggestModeBStepNav::class)->handle($snapshot);

        $this->assertSame('ai', $result['source']);
        $this->assertSame('none', $result['action']);
        $this->assertSame('unsure', $result['refuse_reason']);
    }

    public function test_entry_mode_with_screenshot_sends_image_and_returns_next(): void
    {
        $captured = ['system' => null, 'user' => null, 'has_image' => false];
        $llm = new class($captured) implements LlmClient
        {
            /** @param array{system: ?string, user: mixed, has_image: bool} $captured */
            public function __construct(private array &$captured)
            {
            }

            public function chat(array $messages, array $options = []): LlmChatResult
            {
                foreach ($messages as $message) {
                    if (($message['role'] ?? null) === 'system' && is_string($message['content'] ?? null)) {
                        $this->captured['system'] = $message['content'];
                    }
                    if (($message['role'] ?? null) === 'user') {
                        $this->captured['user'] = $message['content'];
                        if (is_array($message['content'])) {
                            foreach ($message['content'] as $part) {
                                if (is_array($part) && ($part['type'] ?? null) === 'image_url') {
                                    $this->captured['has_image'] = true;
                                }
                            }
                        }
                    }
                }

                return new LlmChatResult(
                    content: json_encode([
                        'action' => 'next',
                        'confidence' => 0.91,
                        'control_id' => 'c0',
                        'click' => ['strategy' => 'text', 'text' => 'Hier bewerben'],
                        'reason' => 'entry cta from screenshot',
                    ], JSON_THROW_ON_ERROR),
                    model: 'fake/llm',
                );
            }
        };
        $this->app->instance(LlmClient::class, $llm);

        $snapshot = $this->sampleSnapshot();
        $snapshot['hints']['entry_mode'] = true;
        $snapshot['controls'][0]['text'] = 'Hier bewerben';
        $snapshot['screenshot'] = 'data:image/jpeg;base64,'.base64_encode('fake-jpeg-bytes');

        $result = app(SuggestModeBStepNav::class)->handle($snapshot);

        $this->assertSame('ai', $result['source']);
        $this->assertSame('next', $result['action']);
        $this->assertSame('c0', $result['control_id']);
        $this->assertTrue($captured['has_image']);
        $this->assertNotNull($captured['system']);
        $this->assertStringContainsString('Entry CTA mode', (string) $captured['system']);
        $this->assertStringContainsString('Hier bewerben', (string) $captured['system']);
    }

    public function test_cookie_mode_with_screenshot_picks_accept_all(): void
    {
        $captured = ['system' => null, 'has_image' => false];
        $llm = new class($captured) implements LlmClient
        {
            /** @param array{system: ?string, has_image: bool} $captured */
            public function __construct(private array &$captured)
            {
            }

            public function chat(array $messages, array $options = []): LlmChatResult
            {
                foreach ($messages as $message) {
                    if (($message['role'] ?? null) === 'system' && is_string($message['content'] ?? null)) {
                        $this->captured['system'] = $message['content'];
                    }
                    if (($message['role'] ?? null) === 'user' && is_array($message['content'] ?? null)) {
                        foreach ($message['content'] as $part) {
                            if (is_array($part) && ($part['type'] ?? null) === 'image_url') {
                                $this->captured['has_image'] = true;
                            }
                        }
                    }
                }

                return new LlmChatResult(
                    content: json_encode([
                        'action' => 'next',
                        'confidence' => 0.93,
                        'control_id' => 'c0',
                        'click' => ['strategy' => 'text', 'text' => 'Alle akzeptieren'],
                        'reason' => 'cookie accept all',
                    ], JSON_THROW_ON_ERROR),
                    model: 'fake/llm',
                );
            }
        };
        $this->app->instance(LlmClient::class, $llm);

        $snapshot = $this->sampleSnapshot();
        $snapshot['hints']['cookie_mode'] = true;
        $snapshot['controls'][0]['text'] = 'Alle akzeptieren';
        $snapshot['screenshot'] = 'data:image/jpeg;base64,'.base64_encode('fake-jpeg-bytes');

        $result = app(SuggestModeBStepNav::class)->handle($snapshot);

        $this->assertSame('ai', $result['source']);
        $this->assertSame('next', $result['action']);
        $this->assertSame('c0', $result['control_id']);
        $this->assertTrue($captured['has_image']);
        $this->assertStringContainsString('Cookie / CMP overlay mode', (string) $captured['system']);
        $this->assertStringContainsString('NEVER pick Jetzt bewerben', (string) $captured['system']);
        $this->assertStringContainsString('Multipage CMP', (string) $captured['system']);
        $this->assertStringContainsString('Gehe zur nächsten Seite', (string) $captured['system']);
    }

    public function test_tab_mode_prompt_prefers_apply_tab(): void
    {
        $captured = ['system' => null];
        $llm = new class($captured) implements LlmClient
        {
            /** @param array{system: ?string} $captured */
            public function __construct(private array &$captured)
            {
            }

            public function chat(array $messages, array $options = []): LlmChatResult
            {
                foreach ($messages as $message) {
                    if (($message['role'] ?? null) === 'system' && is_string($message['content'] ?? null)) {
                        $this->captured['system'] = $message['content'];
                    }
                }

                return new LlmChatResult(
                    content: json_encode([
                        'action' => 'next',
                        'confidence' => 0.9,
                        'control_id' => 't1',
                        'reason' => 'apply tab',
                    ], JSON_THROW_ON_ERROR),
                    model: 'fake/llm',
                );
            }
        };
        $this->app->instance(LlmClient::class, $llm);

        $snapshot = $this->sampleSnapshot();
        $snapshot['hints'] = ['tab_mode' => true];
        $snapshot['controls'] = [
            [
                'id' => 't0',
                'tag' => 'tab',
                'text' => 'Stellenmarkt listing',
                'url' => 'https://karriere.example/stellenmarkt/',
            ],
            [
                'id' => 't1',
                'tag' => 'tab',
                'text' => 'Bewerbung Formular',
                'url' => 'https://jobs.example.softgarden.io/job/1/Bewerbung',
            ],
        ];

        $result = app(SuggestModeBStepNav::class)->handle($snapshot);

        $this->assertSame('ai', $result['source']);
        $this->assertSame('t1', $result['control_id']);
        $this->assertStringContainsString('Tab / popup adopt mode', (string) $captured['system']);
        $this->assertStringContainsString('NEVER pick LinkedIn', (string) $captured['system']);
    }

    public function test_frame_mode_prompt_prefers_form_iframe(): void
    {
        $captured = ['system' => null];
        $llm = new class($captured) implements LlmClient
        {
            /** @param array{system: ?string} $captured */
            public function __construct(private array &$captured)
            {
            }

            public function chat(array $messages, array $options = []): LlmChatResult
            {
                foreach ($messages as $message) {
                    if (($message['role'] ?? null) === 'system' && is_string($message['content'] ?? null)) {
                        $this->captured['system'] = $message['content'];
                    }
                }

                return new LlmChatResult(
                    content: json_encode([
                        'action' => 'next',
                        'confidence' => 0.91,
                        'control_id' => 'f1',
                        'reason' => 'form iframe',
                    ], JSON_THROW_ON_ERROR),
                    model: 'fake/llm',
                );
            }
        };
        $this->app->instance(LlmClient::class, $llm);

        $snapshot = $this->sampleSnapshot();
        $snapshot['hints'] = ['frame_mode' => true];
        $snapshot['controls'] = [
            [
                'id' => 'f0',
                'tag' => 'iframe',
                'text' => 'Karriere banner',
                'url' => 'https://cdn.example/ad-frame',
            ],
            [
                'id' => 'f1',
                'tag' => 'iframe',
                'text' => 'Vorname E-Mail Bewerbung',
                'url' => 'about:srcdoc',
            ],
        ];

        $result = app(SuggestModeBStepNav::class)->handle($snapshot);

        $this->assertSame('ai', $result['source']);
        $this->assertSame('f1', $result['control_id']);
        $this->assertStringContainsString('Frame / iframe work-surface mode', (string) $captured['system']);
        $this->assertStringContainsString('about:srcdoc', (string) $captured['system']);
        $this->assertStringContainsString('NEVER pick captcha', (string) $captured['system']);
    }

    public function test_cookie_mode_stuck_prefers_dismiss_not_wizard_absenden(): void
    {
        $captured = ['system' => null];
        $llm = new class($captured) implements LlmClient
        {
            /** @param array{system: ?string} $captured */
            public function __construct(private array &$captured)
            {
            }

            public function chat(array $messages, array $options = []): LlmChatResult
            {
                foreach ($messages as $message) {
                    if (($message['role'] ?? null) === 'system' && is_string($message['content'] ?? null)) {
                        $this->captured['system'] = $message['content'];
                    }
                }

                return new LlmChatResult(
                    content: json_encode([
                        'action' => 'next',
                        'confidence' => 0.91,
                        'control_id' => 'c0',
                        'click' => ['strategy' => 'text', 'text' => 'Alle zulassen'],
                        'reason' => 'cookie stuck dismiss',
                    ], JSON_THROW_ON_ERROR),
                    model: 'fake/llm',
                );
            }
        };
        $this->app->instance(LlmClient::class, $llm);

        $snapshot = $this->sampleSnapshot();
        $snapshot['hints']['cookie_mode'] = true;
        $snapshot['hints']['stuck'] = true;
        $snapshot['controls'][0]['text'] = 'Alle zulassen';
        $snapshot['screenshot'] = 'data:image/jpeg;base64,'.base64_encode('fake-jpeg-bytes');

        $result = app(SuggestModeBStepNav::class)->handle($snapshot);

        $this->assertSame('ai', $result['source']);
        $this->assertStringContainsString('Stuck recovery in cookie mode', (string) $captured['system']);
        $this->assertStringContainsString('NEVER treat CMP page-next as job-wizard', (string) $captured['system']);
        $this->assertStringNotContainsString('zum letzten Schritt', (string) $captured['system']);
    }

    public function test_stuck_hint_adds_recovery_rules_and_keeps_page_text(): void
    {
        $captured = ['system' => null, 'user' => null];
        $llm = new class($captured) implements LlmClient
        {
            /** @param array{system: ?string, user: ?string} $captured */
            public function __construct(private array &$captured)
            {
            }

            public function chat(array $messages, array $options = []): LlmChatResult
            {
                foreach ($messages as $message) {
                    if (($message['role'] ?? null) === 'system' && is_string($message['content'] ?? null)) {
                        $this->captured['system'] = $message['content'];
                    }
                    if (($message['role'] ?? null) === 'user' && is_string($message['content'] ?? null)) {
                        $this->captured['user'] = $message['content'];
                    }
                }

                return new LlmChatResult(
                    content: json_encode([
                        'action' => 'final_submit',
                        'confidence' => 0.88,
                        'control_id' => 'c2',
                        'click' => ['strategy' => 'text', 'text' => 'Bewerbung absenden'],
                        'reason' => 'stuck alternate submit',
                    ], JSON_THROW_ON_ERROR),
                    model: 'fake/llm',
                );
            }
        };
        $this->app->instance(LlmClient::class, $llm);

        $snapshot = $this->sampleSnapshotV2();
        $snapshot['hints']['stuck'] = true;
        $snapshot['hints']['wizard_signature'] = 'step:personal|fields:3';
        $snapshot['controls'][] = [
            'id' => 'c2',
            'tag' => 'button',
            'role' => 'button',
            'type' => 'submit',
            'testid' => null,
            'name_attr' => null,
            'text' => 'Bewerbung absenden',
            'aria_label' => null,
            'classes' => [],
            'disabled' => false,
            'visible' => true,
            'kind' => 'button',
        ];

        $result = app(SuggestModeBStepNav::class)->handle($snapshot);

        $this->assertSame('ai', $result['source']);
        $this->assertSame('final_submit', $result['action']);
        $this->assertSame('c2', $result['control_id']);
        $this->assertNotNull($captured['system']);
        $this->assertStringContainsString('Stuck recovery', (string) $captured['system']);
        $this->assertNotNull($captured['user']);
        $this->assertStringContainsString('page_text', (string) $captured['user']);
        $this->assertStringContainsString('No CV required', (string) $captured['user']);
        $this->assertStringContainsString('"stuck":true', (string) $captured['user']);
    }

    public function test_successfactors_settle_mode_prefers_manual_apply_over_login(): void
    {
        $captured = ['system' => null, 'has_image' => false];
        $llm = new class($captured) implements LlmClient
        {
            /** @param array{system: ?string, has_image: bool} $captured */
            public function __construct(private array &$captured)
            {
            }

            public function chat(array $messages, array $options = []): LlmChatResult
            {
                foreach ($messages as $message) {
                    if (($message['role'] ?? null) === 'system' && is_string($message['content'] ?? null)) {
                        $this->captured['system'] = $message['content'];
                    }
                    if (($message['role'] ?? null) === 'user' && is_array($message['content'] ?? null)) {
                        foreach ($message['content'] as $part) {
                            if (is_array($part) && ($part['type'] ?? null) === 'image_url') {
                                $this->captured['has_image'] = true;
                            }
                        }
                    }
                }

                return new LlmChatResult(
                    content: json_encode([
                        'action' => 'next',
                        'confidence' => 0.92,
                        'control_id' => 'c1',
                        'click' => ['strategy' => 'text', 'text' => 'Apply Manually'],
                        'reason' => 'sf settle open wizard',
                    ], JSON_THROW_ON_ERROR),
                    model: 'fake/llm',
                );
            }
        };
        $this->app->instance(LlmClient::class, $llm);

        $snapshot = $this->sampleSnapshot();
        $snapshot['page']['url_host'] = 'career5.successfactors.eu';
        $snapshot['hints']['successfactors_settle_mode'] = true;
        $snapshot['controls'] = [
            [
                'id' => 'c0',
                'tag' => 'button',
                'role' => 'button',
                'type' => 'button',
                'testid' => null,
                'name_attr' => null,
                'text' => 'Sign In',
                'aria_label' => null,
                'classes' => [],
                'disabled' => false,
                'visible' => true,
            ],
            [
                'id' => 'c1',
                'tag' => 'button',
                'role' => 'button',
                'type' => 'button',
                'testid' => null,
                'name_attr' => null,
                'text' => 'Apply Manually',
                'aria_label' => null,
                'classes' => [],
                'disabled' => false,
                'visible' => true,
            ],
        ];
        $snapshot['screenshot'] = 'data:image/jpeg;base64,'.base64_encode('fake-sf-jpeg');

        $result = app(SuggestModeBStepNav::class)->handle($snapshot);

        $this->assertSame('ai', $result['source']);
        $this->assertSame('next', $result['action']);
        $this->assertSame('c1', $result['control_id']);
        $this->assertTrue($captured['has_image']);
        $this->assertNotNull($captured['system']);
        $this->assertStringContainsString('SuccessFactors settle mode', (string) $captured['system']);
        $this->assertStringContainsString('Apply manually', (string) $captured['system']);
        $this->assertStringContainsString('NEVER choose Log in', (string) $captured['system']);
        $this->assertStringContainsString('dead_shell', (string) $captured['system']);
    }

    public function test_workday_settle_mode_prefers_apply_manually_and_vision(): void
    {
        $captured = ['system' => null, 'has_image' => false];
        $llm = new class($captured) implements LlmClient
        {
            /** @param array{system: ?string, has_image: bool} $captured */
            public function __construct(private array &$captured)
            {
            }

            public function chat(array $messages, array $options = []): LlmChatResult
            {
                foreach ($messages as $message) {
                    if (($message['role'] ?? null) === 'system' && is_string($message['content'] ?? null)) {
                        $this->captured['system'] = $message['content'];
                    }
                    if (($message['role'] ?? null) === 'user' && is_array($message['content'] ?? null)) {
                        foreach ($message['content'] as $part) {
                            if (is_array($part) && ($part['type'] ?? null) === 'image_url') {
                                $this->captured['has_image'] = true;
                            }
                        }
                    }
                }

                return new LlmChatResult(
                    content: json_encode([
                        'action' => 'next',
                        'confidence' => 0.91,
                        'control_id' => 'c1',
                        'click' => ['strategy' => 'text', 'text' => 'Apply Manually'],
                        'reason' => 'workday settle open form',
                    ], JSON_THROW_ON_ERROR),
                    model: 'fake/llm',
                );
            }
        };
        $this->app->instance(LlmClient::class, $llm);

        $snapshot = $this->sampleSnapshot();
        $snapshot['page']['url_host'] = 'lindtspruengli.wd103.myworkdayjobs.com';
        $snapshot['hints']['workday_settle_mode'] = true;
        $snapshot['controls'] = [
            [
                'id' => 'c0',
                'tag' => 'button',
                'role' => 'button',
                'type' => 'button',
                'testid' => null,
                'name_attr' => null,
                'text' => 'Sign In',
                'aria_label' => null,
                'classes' => [],
                'disabled' => false,
                'visible' => true,
            ],
            [
                'id' => 'c1',
                'tag' => 'button',
                'role' => 'button',
                'type' => 'button',
                'testid' => null,
                'name_attr' => null,
                'text' => 'Apply Manually',
                'aria_label' => null,
                'classes' => [],
                'disabled' => false,
                'visible' => true,
            ],
        ];
        $snapshot['screenshot'] = 'data:image/jpeg;base64,'.base64_encode('fake-wd-jpeg');

        $result = app(SuggestModeBStepNav::class)->handle($snapshot);

        $this->assertSame('ai', $result['source']);
        $this->assertSame('next', $result['action']);
        $this->assertSame('c1', $result['control_id']);
        $this->assertTrue($captured['has_image']);
        $this->assertNotNull($captured['system']);
        $this->assertStringContainsString('Workday settle mode', (string) $captured['system']);
        $this->assertStringContainsString('Apply Manually', (string) $captured['system']);
        $this->assertStringContainsString('dead_shell', (string) $captured['system']);
    }

    public function test_settle_none_preserves_login_and_dead_shell_refuse(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'action' => 'none',
            'confidence' => 0.9,
            'control_id' => null,
            'reason' => 'login only',
            'refuse_reason' => 'login',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $snapshot = $this->sampleSnapshot();
        $snapshot['hints']['workday_settle_mode'] = true;
        $result = app(SuggestModeBStepNav::class)->handle($snapshot);

        $this->assertSame('ai', $result['source']);
        $this->assertSame('none', $result['action']);
        $this->assertSame('login', $result['refuse_reason']);

        $fake2 = new FakeLlmClient;
        $fake2->queueContent(json_encode([
            'action' => 'none',
            'confidence' => 0.85,
            'control_id' => null,
            'reason' => 'blank chrome',
            'refuse_reason' => 'dead_shell',
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake2);

        $result2 = app(SuggestModeBStepNav::class)->handle($snapshot);
        $this->assertSame('dead_shell', $result2['refuse_reason']);
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleSnapshot(): array
    {
        return [
            'schema_version' => 1,
            'page' => [
                'url_host' => 'jobs.example.com',
                'url_path' => '/apply/1',
                'title' => 'Apply',
            ],
            'step_index' => 1,
            'controls' => [
                [
                    'id' => 'c0',
                    'tag' => 'button',
                    'role' => 'button',
                    'type' => 'button',
                    'testid' => null,
                    'name_attr' => null,
                    'text' => 'Add application documents',
                    'aria_label' => null,
                    'classes' => [],
                    'disabled' => false,
                    'visible' => true,
                ],
            ],
            'hints' => [
                'filled_field_count' => 3,
                'has_file_input' => true,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleSnapshotV2(): array
    {
        return [
            'schema_version' => 2,
            'page' => [
                'url_host' => 'jobs.example.com',
                'url_path' => '/apply/methods',
                'title' => 'How would you like to apply?',
            ],
            'step_index' => 1,
            'page_text' => "How would you like to apply?\nNo CV required\nUpload your resume",
            'controls' => [
                [
                    'id' => 'c0',
                    'tag' => 'a',
                    'role' => 'link',
                    'type' => null,
                    'testid' => null,
                    'name_attr' => null,
                    'text' => 'Cancel',
                    'aria_label' => null,
                    'classes' => [],
                    'disabled' => false,
                    'visible' => true,
                    'kind' => 'link',
                ],
                [
                    'id' => 'c1',
                    'tag' => 'div',
                    'role' => 'button',
                    'type' => null,
                    'testid' => 'application-method-no-cv',
                    'name_attr' => null,
                    'text' => 'No CV required',
                    'aria_label' => null,
                    'classes' => ['method-card'],
                    'disabled' => false,
                    'visible' => true,
                    'kind' => 'card',
                ],
            ],
            'hints' => [
                'filled_field_count' => 0,
                'has_file_input' => false,
            ],
        ];
    }
}
