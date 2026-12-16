<?php

namespace Tests\Unit;

use App\Contracts\LlmClient;
use App\Services\Ai\FakeLlmClient;
use App\Services\Apply\SuggestModeBApplyUrl;
use Tests\TestCase;

class SuggestModeBApplyUrlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'joinera.mode_b.ai_apply_url.enabled' => true,
            'joinera.mode_b.ai_apply_url.min_confidence' => 0.7,
            'joinera.mode_b.ai_apply_url.max_tokens' => 180,
        ]);
    }

    public function test_disabled_refuses(): void
    {
        config(['joinera.mode_b.ai_apply_url.enabled' => false]);
        $out = app(SuggestModeBApplyUrl::class)->handle([
            'url' => 'https://jobs.example/apply',
        ]);
        $this->assertSame('disabled', $out['source']);
        $this->assertNull($out['class']);
    }

    public function test_form_ready_class(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'class' => 'form_ready',
            'confidence' => 0.91,
            'reason' => 'job_application path',
            'refuse_reason' => null,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $out = app(SuggestModeBApplyUrl::class)->handle([
            'url' => 'https://career5.successfactors.eu/career?company=x&career_job_req_id=1&job_application',
            'source' => 'azubiyo',
        ]);

        $this->assertSame('ai', $out['source']);
        $this->assertSame('form_ready', $out['class']);
    }

    public function test_invalid_class_refused(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'class' => 'magic',
            'confidence' => 0.99,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $out = app(SuggestModeBApplyUrl::class)->handle([
            'url' => 'https://jobs.example/x',
        ]);
        $this->assertSame('ai_refuse', $out['source']);
        $this->assertNull($out['class']);
    }
}
