<?php

namespace Tests\Unit;

use App\Models\Profile;
use App\Services\Docs\BuildCvBodyDraftFromProfile;
use App\Services\Docs\ReadProfileMasterCvText;
use App\Support\CvBodyFormAnswerStrip;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CvBodyFormAnswerStripTest extends TestCase
{
    #[Test]
    public function strips_labeled_form_answer_lines_keeps_prose(): void
    {
        $raw = "Zuverlässiger Koch mit Teamgeist.\n"
            ."v-0-filter-label-2: Koch / Köchin — Ausbildung 2027, Vollzeit\n"
            ."Sicherheitsabfrage (Bitte Ergebnis eintragen): 8\n"
            ."Bewerbung intern/extern: extern\n"
            ."Motiviert und pünktlich.";

        $clean = CvBodyFormAnswerStrip::stripLabeledFormAnswerLines($raw);

        $this->assertStringContainsString('Zuverlässiger Koch mit Teamgeist.', $clean);
        $this->assertStringContainsString('Motiviert und pünktlich.', $clean);
        $this->assertStringNotContainsString('filter-label', $clean);
        $this->assertStringNotContainsString('Sicherheitsabfrage', $clean);
        $this->assertStringNotContainsString('Bewerbung intern/extern', $clean);
    }

    #[Test]
    public function strip_ueber_mich_only_leaves_sonstiges_fuehrerschein(): void
    {
        $body = "Über mich\n"
            ."v-0-filter-label-2: Koch listing\n"
            ."Guter Teamplayer.\n"
            ."\n"
            ."Berufserfahrung\n"
            ."Restaurant — Koch\n"
            ."\n"
            ."Sonstiges\n"
            ."Führerschein: B";

        $clean = CvBodyFormAnswerStrip::stripUeberMichLabeledLines($body);

        $this->assertStringContainsString('Guter Teamplayer.', $clean);
        $this->assertStringContainsString('Führerschein: B', $clean);
        $this->assertStringContainsString('Berufserfahrung', $clean);
        $this->assertStringNotContainsString('filter-label', $clean);
    }

    #[Test]
    public function drops_empty_ueber_mich_when_only_label_lines(): void
    {
        $body = "Über mich\n"
            ."Bewerbung intern/extern: extern\n"
            ."\n"
            ."Kenntnisse\n"
            ."Kochen";

        $clean = CvBodyFormAnswerStrip::stripUeberMichLabeledLines($body);

        $this->assertStringNotContainsString('Über mich', $clean);
        $this->assertStringContainsString('Kenntnisse', $clean);
        $this->assertStringContainsString('Kochen', $clean);
    }

    #[Test]
    public function draft_builder_omits_form_answers_from_ueber_mich(): void
    {
        $profile = new Profile([
            'about' => "Motivierter Bewerber.\nv-0-filter-label-3: Koch / Köchin\nSCHULABSCHLUSSNOTE: 4",
            'work_residence_note' => "Staatsangehörigkeit: marokkanisch\nLanger Freitext Hinweis.",
            'preferred_occupation' => 'Koch',
            'experiences' => [],
            'education_entries' => [],
            'skills' => [],
            'languages' => [],
            'driving_licenses' => ['B'],
        ]);

        $draft = (new BuildCvBodyDraftFromProfile)->handle($profile);

        $this->assertStringContainsString('Motivierter Bewerber.', $draft);
        $this->assertStringNotContainsString('filter-label', $draft);
        $this->assertStringNotContainsString('SCHULABSCHLUSSNOTE', $draft);
        $this->assertStringContainsString('Führerschein: B', $draft);
        $this->assertStringContainsString('Langer Freitext Hinweis.', $draft);
        $this->assertStringNotContainsString('Staatsangehörigkeit:', $draft);
    }

    #[Test]
    public function read_master_strips_polluted_stored_ueber_mich(): void
    {
        $profile = new Profile([
            'master_cv_body' => "Über mich\n"
                ."Sicherheitsabfrage (Bitte Ergebnis eintragen): 8\n"
                ."v-0-filter-label-2: Koch\n"
                ."\n"
                ."Sprachen\n"
                ."Deutsch (B2)",
        ]);

        $result = (new ReadProfileMasterCvText(new BuildCvBodyDraftFromProfile))->handle($profile);

        $this->assertSame('stored', $result['source']);
        $this->assertStringNotContainsString('Sicherheitsabfrage', $result['text']);
        $this->assertStringNotContainsString('filter-label', $result['text']);
        $this->assertStringContainsString('Sprachen', $result['text']);
        $this->assertStringContainsString('Deutsch (B2)', $result['text']);
        $this->assertStringNotContainsString('Über mich', $result['text']);
    }
}
