<?php

namespace Tests\Unit;

use App\Support\SanitizeProfileFreeText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SanitizeProfileFreeTextTest extends TestCase
{
    private const LIVE_NATIONALITY_DUMP =
        '(nicht ausgewählt) afghanisch ägyptisch albanisch algerisch andorranisch angolanisch antiguanisch äquatorialguineisch ar: iranisch';

    #[Test]
    public function live_nationality_option_dump_is_junk_and_not_kept_in_about(): void
    {
        $this->assertTrue(SanitizeProfileFreeText::isFormJunkBlob(self::LIVE_NATIONALITY_DUMP));
        $this->assertNull(SanitizeProfileFreeText::sanitizeAbout(self::LIVE_NATIONALITY_DUMP));
        $this->assertSame(
            'Staatsangehörigkeit: iranisch',
            SanitizeProfileFreeText::extractNationalityLabel(self::LIVE_NATIONALITY_DUMP),
        );

        $pair = SanitizeProfileFreeText::sanitizePair(self::LIVE_NATIONALITY_DUMP, null);
        $this->assertNull($pair['about']);
        $this->assertSame('Staatsangehörigkeit: iranisch', $pair['work_residence_note']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function placeholderProvider(): array
    {
        return [
            'nicht_ausgewählt' => ['(nicht ausgewählt)'],
            'bitte_wählen' => ['Bitte wählen'],
            'bitte_auswählen' => ['bitte auswählen'],
            'please_select' => ['Please select'],
        ];
    }

    #[Test]
    #[DataProvider('placeholderProvider')]
    public function placeholder_only_chrome_becomes_null(string $junk): void
    {
        $this->assertTrue(SanitizeProfileFreeText::isFormJunkBlob($junk));
        $this->assertNull(SanitizeProfileFreeText::sanitizeAbout($junk));
        $this->assertNull(SanitizeProfileFreeText::sanitizeWorkResidenceNote($junk));
    }

    #[Test]
    public function normal_cv_about_prose_is_unchanged(): void
    {
        $about = 'Zuverlässiger und teamfähiger Koch mit mehrjähriger Hotel-Erfahrung in der Systemgastronomie.';

        $this->assertFalse(SanitizeProfileFreeText::isFormJunkBlob($about));
        $this->assertSame($about, SanitizeProfileFreeText::sanitizeAbout($about));

        $pair = SanitizeProfileFreeText::sanitizePair($about, 'Aufenthaltserlaubnis zur Erwerbstätigkeit');
        $this->assertSame($about, $pair['about']);
        $this->assertSame('Aufenthaltserlaubnis zur Erwerbstätigkeit', $pair['work_residence_note']);
    }

    #[Test]
    public function mixed_good_paragraph_and_junk_line_keeps_paragraph(): void
    {
        $mixed = "Motiviert, zuverlässig und kundenorientiert.\n"
            .self::LIVE_NATIONALITY_DUMP;

        $this->assertSame(
            'Motiviert, zuverlässig und kundenorientiert.',
            SanitizeProfileFreeText::sanitizeAbout($mixed),
        );

        $pair = SanitizeProfileFreeText::sanitizePair($mixed, null);
        $this->assertSame('Motiviert, zuverlässig und kundenorientiert.', $pair['about']);
        $this->assertSame('Staatsangehörigkeit: iranisch', $pair['work_residence_note']);
    }

    #[Test]
    public function existing_staatsangehoerigkeit_line_is_not_duplicated(): void
    {
        $note = "Aufenthaltstitel vorhanden\nStaatsangehörigkeit: deutsch";
        $pair = SanitizeProfileFreeText::sanitizePair(self::LIVE_NATIONALITY_DUMP, $note);

        $this->assertNull($pair['about']);
        $this->assertSame($note, $pair['work_residence_note']);
    }

    #[Test]
    public function labeled_nationality_in_about_moves_cleanly_when_paired_with_junk_sibling(): void
    {
        $about = "Staatsangehörigkeit: türkisch\n".self::LIVE_NATIONALITY_DUMP;
        // Whole blob still looks like an option dump because of the second line —
        // line-wise sanitize keeps the labeled line when dump is on its own line.
        $this->assertSame(
            'Staatsangehörigkeit: türkisch',
            SanitizeProfileFreeText::sanitizeAbout($about),
        );
    }

    #[Test]
    public function prose_mentioning_a_few_isch_words_is_not_treated_as_option_dump(): void
    {
        $about = 'Ich spreche Deutsch und habe französisch und spanisch in der Schule gelernt.';

        $this->assertFalse(SanitizeProfileFreeText::isFormJunkBlob($about));
        $this->assertSame($about, SanitizeProfileFreeText::sanitizeAbout($about));
        $this->assertNull(SanitizeProfileFreeText::extractNationalityLabel($about));
    }

    #[Test]
    public function junk_filter_and_captcha_label_lines_are_dropped_useful_label_value_kept(): void
    {
        $about = "Zuverlässig und lernbereit.\n"
            ."v-0-filter-label-2: Koch / Köchin — Ausbildung 2027, Vollzeit\n"
            ."Sicherheitsabfrage (Bitte Ergebnis eintragen): 8\n"
            ."Bewerbung intern/extern: extern\n"
            ."SCHULABSCHLUSSNOTE: 4";

        $clean = SanitizeProfileFreeText::sanitizeAbout($about);

        $this->assertNotNull($clean);
        $this->assertStringContainsString('Zuverlässig und lernbereit.', $clean);
        $this->assertStringContainsString('Bewerbung intern/extern: extern', $clean);
        $this->assertStringContainsString('SCHULABSCHLUSSNOTE: 4', $clean);
        $this->assertStringNotContainsString('filter-label', $clean);
        $this->assertStringNotContainsString('Sicherheitsabfrage', $clean);
        $this->assertTrue(SanitizeProfileFreeText::isJunkLabeledFormAnswerLine(
            'v-0-filter-label-2: Koch listing',
        ));
        $this->assertFalse(SanitizeProfileFreeText::isJunkLabeledFormAnswerLine(
            'Bewerbung intern/extern: extern',
        ));
    }
}

