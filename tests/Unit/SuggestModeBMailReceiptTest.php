<?php

namespace Tests\Unit;

use App\Contracts\LlmClient;
use App\Services\Ai\FakeLlmClient;
use App\Services\Apply\MatchMailboxApplyReceipt;
use App\Services\Apply\SuggestModeBMailReceipt;
use Tests\TestCase;

class SuggestModeBMailReceiptTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'joinera.mode_b.ai_mail_receipt.enabled' => true,
            'joinera.mode_b.ai_mail_receipt.min_confidence' => 0.75,
            'joinera.mode_b.ai_mail_receipt.max_tokens' => 200,
        ]);
    }

    public function test_ai_receipt_when_regex_misses(): void
    {
        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'kind' => 'apply_receipt',
            'confidence' => 0.9,
            'matched_phrase' => 'Ihre Bewerbungsunterlagen sind bei uns angekommen',
            'reason' => 'employer receipt phrasing',
            'refuse_reason' => null,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(LlmClient::class, $fake);

        $matcher = new MatchMailboxApplyReceipt(app(SuggestModeBMailReceipt::class));
        $out = $matcher->classify(
            'Nachricht von der Personalabteilung',
            'Ihre Bewerbungsunterlagen sind bei uns angekommen. Wir melden uns.',
            'hr@firma.example',
        );

        $this->assertTrue($out['ok']);
        $this->assertSame('ai_receipt', $out['reason']);
    }

    public function test_regex_still_wins_without_ai(): void
    {
        config(['joinera.mode_b.ai_mail_receipt.enabled' => false]);
        $matcher = new MatchMailboxApplyReceipt(app(SuggestModeBMailReceipt::class));
        $out = $matcher->classify('Eingangsbestätigung Bewerbung', 'Danke');
        $this->assertTrue($out['ok']);
        $this->assertSame('subject_receipt', $out['reason']);
    }
}
