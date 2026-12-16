<?php

namespace Tests\Unit;

use App\Services\Apply\MatchMailboxApplyReceipt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MatchMailboxApplyReceiptTest extends TestCase
{
    private MatchMailboxApplyReceipt $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        // Regex-path coverage; AI fallback tested in SuggestModeBMailReceiptTest.
        config(['joinera.mode_b.ai_mail_receipt.enabled' => false]);
        $this->matcher = new MatchMailboxApplyReceipt;
    }

    public function test_rheinische_eingangsbestaetigung_subject_is_receipt(): void
    {
        $r = $this->matcher->classify('Eingangsbestätigung Bewerbung', 'Vielen Dank für das Interesse…');
        $this->assertTrue($r['ok']);
        $this->assertSame('subject_receipt', $r['reason']);
        $this->assertNotNull($r['matched_phrase']);
    }

    public function test_ba_registrierung_is_rejected(): void
    {
        $r = $this->matcher->classify(
            'Registrierung im Bewerberportal der Bundesagentur',
            'Bitte bestätigen Sie Ihre Registrierung.',
        );
        $this->assertFalse($r['ok']);
        $this->assertSame('registration_or_account', $r['reason']);
    }

    public function test_gmx_promo_is_not_receipt(): void
    {
        $r = $this->matcher->classify(
            'Wichtige Infos zu Ihrem GMX FreeMail Postfach',
            'Willkommen bei GMX',
        );
        $this->assertFalse($r['ok']);
    }

    public function test_body_receipt_without_subject_marker(): void
    {
        $r = $this->matcher->classify(
            'Ihre Unterlagen',
            'Wir haben Ihre Bewerbung erhalten und prüfen sie.',
        );
        $this->assertTrue($r['ok']);
        $this->assertSame('body_receipt', $r['reason']);
    }

    public function test_employer_affinity_matches_listing_host(): void
    {
        $score = $this->matcher->employerAffinity(
            'bewerbung@rheinische-post.de',
            'Eingangsbestätigung Bewerbung',
            [
                'company' => 'Rheinische Post Mediengruppe',
                'apply_url' => 'https://bewerben.rheinischepostmediengruppe.de/job',
                'url' => 'https://karriere.rheinischepostmediengruppe.de/jobs/x',
            ],
        );
        $this->assertGreaterThanOrEqual(2, $score);
    }

    public function test_softgarden_dr_wolff_receipt_and_affinity(): void
    {
        $r = $this->matcher->classify(
            'Eingangsbestätigung Ihrer Bewerbung bei Dr. Wolff',
            'Wir haben Ihre Bewerbung erhalten und werden uns in Kürze melden.',
        );
        $this->assertTrue($r['ok']);
        $this->assertSame('subject_receipt', $r['reason']);

        $score = $this->matcher->employerAffinity(
            'noreply@softgarden.io',
            'Eingangsbestätigung Ihrer Bewerbung bei Dr. Wolff Group',
            [
                'company' => 'Dr. Wolff Group',
                'apply_url' => 'https://karriere.drwolffgroup.com/Vacancies/1418/Application/New/1',
                'url' => 'https://karriere.drwolffgroup.com/Jobs/1',
            ],
        );
        // Company token "Wolff" in subject (≥4 chars) should score affinity.
        $this->assertGreaterThanOrEqual(2, $score);
    }

    public function test_softgarden_interest_only_is_not_receipt(): void
    {
        $r = $this->matcher->classify(
            'Vielen Dank für Ihr Interesse',
            'Vielen Dank für Ihr Interesse an der Dr. Wolff Group.',
        );
        $this->assertFalse($r['ok']);
        $this->assertSame('not_receipt', $r['reason']);
    }

    #[DataProvider('rejectProvider')]
    public function test_reject_cases(string $subject, string $body): void
    {
        $r = $this->matcher->classify($subject, $body);
        $this->assertFalse($r['ok'], $subject);
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function rejectProvider(): array
    {
        return [
            ['Passwort zurücksetzen', 'Ihr Kennwort'],
            ['Account activation', 'Please verify'],
            ['Hallo', 'Nur allgemeine Infos ohne Bewerbung'],
        ];
    }
}
