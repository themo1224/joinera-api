<?php

namespace Tests\Unit;

use App\Support\GeneratedDocCompleteness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GeneratedDocCompletenessTest extends TestCase
{
    #[DataProvider('completeProvider')]
    public function test_accepts_complete_text(string $text, ?string $finishReason): void
    {
        $this->assertTrue(GeneratedDocCompleteness::isComplete(
            $text,
            $finishReason,
            ['Mit freundlichen Grüßen'],
        ));
    }

    /**
     * @return list<array{0: string, 1: string|null}>
     */
    public static function completeProvider(): array
    {
        return [
            ['Ich bringe Motivation und Teamfähigkeit mit.', 'end_turn'],
            ["Sehr geehrte Damen und Herren,\n\nIch bewerbe mich.\n\nMit freundlichen Grüßen", 'stop'],
            ['Kurzer Satz!', null],
        ];
    }

    #[DataProvider('incompleteProvider')]
    public function test_rejects_incomplete_text(string $text, ?string $finishReason): void
    {
        $this->assertFalse(GeneratedDocCompleteness::isComplete(
            $text,
            $finishReason,
            ['Mit freundlichen Grüßen'],
        ));
    }

    /**
     * @return list<array{0: string, 1: string|null}>
     */
    public static function incompleteProvider(): array
    {
        return [
            ['Gern möchte ich meine praktischen Erfahrungen in die Ausbildung einb', 'end_turn'],
            ['Vollständiger Satz.', 'max_tokens'],
            ['Vollständiger Satz.', 'length'],
            ['', 'stop'],
            ['Mit Motivation und', null],
        ];
    }

    public function test_cover_requires_german_closing_not_period_alone(): void
    {
        $closings = ['Mit freundlichen Grüßen', 'Mit besten Grüßen'];

        $this->assertFalse(GeneratedDocCompleteness::isCoverComplete(
            'Ich freue mich auf Ihre Rückmeldung.',
            'end_turn',
            $closings,
        ));

        $this->assertTrue(GeneratedDocCompleteness::isCoverComplete(
            "Sehr geehrte Damen und Herren,\n\nIch bewerbe mich.\n\nMit freundlichen Grüßen",
            'end_turn',
            $closings,
        ));
    }

    public function test_cover_rejects_model_truncation_even_with_closing(): void
    {
        $this->assertFalse(GeneratedDocCompleteness::isCoverComplete(
            'Mit freundlichen Grüßen',
            'max_tokens',
            ['Mit freundlichen Grüßen'],
        ));
    }
}
