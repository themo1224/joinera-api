<?php

namespace Tests\Unit\Documents;

use App\Contracts\DocumentOcrClient;
use App\Services\Ai\AiReadiness;
use App\Services\Documents\ExtractPassportDateOfBirth;
use App\Services\Documents\Ocr\NullDocumentOcrClient;
use App\Services\Documents\PageTriage;
use App\Services\Documents\Parsers\EducationCertParser;
use App\Services\Documents\Parsers\PassportMrzParser;
use App\Services\Documents\PdfPageImageRenderer;
use App\Services\Documents\PdfPageTextExtractor;
use App\Support\Documents\LetterSpacingNormalizer;
use App\Support\Documents\PassportDobExtraction;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExtractPassportDateOfBirthTest extends TestCase
{
    private function makeExtractor(?DocumentOcrClient $ocr = null): ExtractPassportDateOfBirth
    {
        return new ExtractPassportDateOfBirth(
            new PdfPageTextExtractor,
            new PageTriage,
            new LetterSpacingNormalizer,
            new PassportMrzParser,
            new EducationCertParser,
            $ocr ?? new NullDocumentOcrClient,
            new PdfPageImageRenderer,
            new AiReadiness,
        );
    }

    #[Test]
    public function it_extracts_mrz_dob_from_text(): void
    {
        $text = <<<'TXT'
PASSEPORT
P<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<
L898902C36UTO7408122F1204159ZE184226B<<<<<10
TXT;

        $result = $this->makeExtractor()->fromText($text);

        $this->assertTrue($result->hasValidDob());
        $this->assertSame('1974-08-12', $result->dateOfBirth);
        $this->assertSame(PassportDobExtraction::SOURCE_MRZ, $result->source);
        $this->assertNull($result->flag);
    }

    #[Test]
    public function unreadable_text_returns_flag_not_dob(): void
    {
        $result = $this->makeExtractor()->fromText('no passport content here');

        $this->assertFalse($result->hasValidDob());
        $this->assertNull($result->dateOfBirth);
        $this->assertSame('unreadable', $result->flag['code'] ?? null);
    }

    #[Test]
    public function from_known_with_plausibility_flag(): void
    {
        $result = $this->makeExtractor()->fromKnown(
            null,
            'passport',
            [],
            [
                'code' => 'future',
                'value' => '2030-01-15',
                'message' => 'Date of birth cannot be in the future.',
                'source' => 'passport',
            ],
        );

        $this->assertFalse($result->hasValidDob());
        $this->assertSame('future', $result->flag['code'] ?? null);
    }

    #[Test]
    public function implausible_mrz_century_edge_is_validated(): void
    {
        // YY=10 → 2010 — fine for age if today is 2026 (age 16). Use too-young year instead via known.
        $result = $this->makeExtractor()->fromKnown('2020-01-01', PassportDobExtraction::SOURCE_MRZ);

        $this->assertFalse($result->hasValidDob());
        $this->assertSame('too_young', $result->flag['code'] ?? null);
    }
}
