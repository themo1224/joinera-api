<?php

namespace Tests\Unit;

use App\Enums\Role;
use App\Models\CvAsset;
use App\Models\User;
use App\Services\Ai\AiReadiness;
use App\Services\Ai\FakeLlmClient;
use App\Services\AnalyzeApplicantCvWithAi;
use App\Services\AnalyzeApplicantDocumentsWithAi;
use App\Services\Documents\IdentityMismatchGuard;
use App\Services\Documents\Parsers\PassportMrzParser;
use App\Services\ParseProfileCv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AnalyzeApplicantCvWithAiTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_extracts_profile_fields_from_cv_only(): void
    {
        Storage::fake('local');
        $user = $this->makeApplicantWithCv('Othmane El Badaoui');

        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'suggested_name' => 'Othmane El Badaoui',
            'about' => 'Zuverlässiger Koch mit Hotel-Erfahrung.',
            'work_residence_note' => 'Aufenthaltserlaubnis zur Erwerbstätigkeit',
            'preferred_occupation' => 'Koch',
            'experiences' => [
                ['title' => 'Koch', 'organization' => 'Hotel Beispiel', 'current' => false],
            ],
            'skills' => [
                ['name' => 'HACCP', 'level' => null, 'source' => 'inferred'],
            ],
            'languages' => [
                ['language' => 'Deutsch', 'level' => 'B2'],
            ],
            'education_entries' => [
                ['level' => 'Fachhochschulreife', 'status' => 'completed'],
            ],
        ], JSON_UNESCAPED_UNICODE));

        $result = $this->makeCvAi($fake)->extract($user);

        $this->assertFalse($result->autoApplyBlocked);
        $this->assertSame('Othmane El Badaoui', $result->suggestedName);
        $this->assertSame('Zuverlässiger Koch mit Hotel-Erfahrung.', $result->about);
        $this->assertSame('Aufenthaltserlaubnis zur Erwerbstätigkeit', $result->workResidenceNote);
        $this->assertNotEmpty($result->experiences);
        $this->assertNotEmpty($result->skills);
        $this->assertTrue($result->ingestion['meta']['cv_ai_parse'] ?? false);
        $this->assertSame('ran', $result->ingestion['meta']['ai_status'] ?? null);
    }

    #[Test]
    public function parse_replaces_previous_cv_fields_and_clears_master_cv(): void
    {
        Storage::fake('local');
        $user = $this->makeApplicantWithCv('MohammadAli Mahboobi');
        $profile = $user->ensureProfile();
        $profile->user_edited_fields = [
            'about',
            'preferred_occupation',
            'experiences',
            'skills',
            'languages',
        ];
        $profile->about = 'Old Laravel developer bio';
        $profile->preferred_occupation = 'Senior Full-Stack Laravel Developer';
        $profile->experiences = [
            ['title' => 'Full-Stack Developer', 'organization' => 'Acme', 'current' => true],
        ];
        $profile->skills = [['name' => 'Laravel', 'level' => null]];
        $profile->languages = [['language' => 'German', 'level' => 'B2']];
        $profile->master_cv_body = "Über mich\nOld Laravel developer bio";
        $profile->save();

        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'suggested_name' => 'Mehrnaz Koohgard',
            'date_of_birth' => '1990-03-08',
            'about' => 'Erfahrene Pflegefachkraft mit B2 Deutsch.',
            'preferred_occupation' => 'Pflegefachkraft',
            'experiences' => [
                ['title' => 'Rezeption', 'organization' => 'Zahnarztpraxis', 'current' => false],
            ],
            'skills' => [
                ['name' => 'Erste Hilfe', 'level' => null],
            ],
            'languages' => [
                ['language' => 'Deutsch', 'level' => 'B2'],
            ],
        ], JSON_UNESCAPED_UNICODE));

        $parse = new ParseProfileCv(
            app(\App\Contracts\CvParser::class),
            $this->makeCvAi($fake),
        );
        $out = $parse->handle($user->fresh(['cvAsset', 'profile']));
        $profile = $out['profile']->fresh();

        $this->assertSame('Mehrnaz Koohgard', $user->fresh()->name);
        $this->assertSame('Erfahrene Pflegefachkraft mit B2 Deutsch.', $profile->about);
        $this->assertSame('Pflegefachkraft', $profile->preferred_occupation);
        $this->assertSame('1990-03-08', $profile->date_of_birth?->format('Y-m-d'));
        $this->assertCount(1, $profile->experiences);
        $this->assertSame('Rezeption', $profile->experiences[0]['title'] ?? null);
        $this->assertCount(1, $profile->skills);
        $this->assertSame('Erste Hilfe', $profile->skills[0]['name'] ?? null);
        $this->assertSame([['language' => 'Deutsch', 'level' => 'B2']], $profile->languages);
        $this->assertNull($profile->master_cv_body);
        $this->assertNotContains('about', $profile->editedFields());
        $this->assertNotContains('experiences', $profile->editedFields());
    }

    #[Test]
    public function parse_profile_cv_prefers_ai_and_applies_work_residence_note(): void
    {
        Storage::fake('local');
        $user = $this->makeApplicantWithCv('Anna Schmidt');

        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'suggested_name' => 'Anna Schmidt',
            'about' => 'Erfahrene Servicekraft.',
            'work_residence_note' => 'EU Bürgerin',
            'experiences' => [
                ['title' => 'Servicekraft', 'organization' => 'Cafe Nord', 'current' => true],
            ],
            'skills' => [
                ['name' => 'Service', 'level' => null],
            ],
        ], JSON_UNESCAPED_UNICODE));

        $parse = new ParseProfileCv(
            app(\App\Contracts\CvParser::class),
            $this->makeCvAi($fake),
        );

        $out = $parse->handle($user);
        $profile = $out['profile']->fresh();

        $this->assertSame('Erfahrene Servicekraft.', $profile->about);
        $this->assertSame('EU Bürgerin', $profile->work_residence_note);
        $this->assertNotEmpty($profile->experiences);
        $this->assertNotEmpty($profile->skills);
        $this->assertTrue($out['result']->ingestion['meta']['cv_ai_parse'] ?? false);
        $this->assertSame('Anna Schmidt', $user->fresh()->name);
    }

    private function makeCvAi(FakeLlmClient $fake): AnalyzeApplicantCvWithAi
    {
        $documentsAi = new AnalyzeApplicantDocumentsWithAi(
            $fake,
            new IdentityMismatchGuard,
            new AiReadiness,
            new PassportMrzParser,
        );

        return new AnalyzeApplicantCvWithAi(
            $documentsAi,
            new AiReadiness,
            new IdentityMismatchGuard,
        );
    }

    private function makeApplicantWithCv(string $name): User
    {
        $user = User::factory()->create(['role' => Role::User, 'name' => $name]);
        $user->ensureProfile();

        $cvPath = "cvs/{$user->id}/cv.pdf";
        Storage::disk('local')->put($cvPath, '%PDF-1.4 cv');
        CvAsset::query()->create([
            'user_id' => $user->id,
            'disk' => 'local',
            'path' => $cvPath,
            'original_name' => 'cv.pdf',
            'mime' => 'application/pdf',
            'size' => 12,
        ]);

        return $user->fresh(['cvAsset']);
    }
}
