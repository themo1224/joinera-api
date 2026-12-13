<?php

namespace Tests\Unit;

use App\Enums\DocumentAssetKind;
use App\Enums\Role;
use App\Exceptions\DocumentsIncompleteException;
use App\Exceptions\LlmRequestException;
use App\Models\CvAsset;
use App\Models\ProfileDocumentAsset;
use App\Models\User;
use App\Services\Ai\AiReadiness;
use App\Services\Ai\FakeLlmClient;
use App\Services\AnalyzeApplicantDocumentsWithAi;
use App\Services\Documents\IdentityMismatchGuard;
use App\Services\Documents\Parsers\PassportMrzParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AnalyzeApplicantDocumentsWithAiTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_fills_profile_from_queued_llm_json(): void
    {
        Storage::fake('local');
        $user = $this->makeApplicantWithFourDocs('Othmane El Badaoui');

        $fake = new FakeLlmClient;
        // Slot order: cv, language_cert, education_cert, passport
        $fake->queueContent(json_encode([
            'suggested_name' => 'Othmane El Badaoui',
            'date_of_birth' => '1998-04-12',
            'education' => 'Fachhochschulreife',
            'languages' => [
                ['language' => 'Deutsch', 'level' => 'B2'],
                ['language' => 'Englisch', 'level' => 'B1'],
            ],
            'experiences' => [
                ['title' => 'Koch', 'organization' => 'Hotel Beispiel', 'current' => false],
            ],
            'education_entries' => [
                ['level' => 'Fachhochschulreife', 'status' => 'completed'],
            ],
        ], JSON_UNESCAPED_UNICODE));
        $fake->queueContent('{}');
        $fake->queueContent('{}');
        $fake->queueContent('{}');

        $service = $this->makeService($fake);
        $result = $service->handle($user);

        $this->assertSame('ran', $result['ingestion']->meta['ai_status'] ?? null);
        $this->assertFalse($result['result']->autoApplyBlocked);
        $profile = $result['profile']->fresh();
        $this->assertSame('1998-04-12', $profile->date_of_birth?->format('Y-m-d'));
        $this->assertSame('Fachhochschulreife', $profile->education);
        $this->assertNotEmpty($profile->experiences);
        $languages = collect($profile->languages)->pluck('level', 'language')->all();
        $this->assertSame('B2', $languages['Deutsch'] ?? null);
        $this->assertSame('B1', $languages['Englisch'] ?? null);
        $this->assertSame('Othmane El Badaoui', $user->fresh()->name);
        $this->assertArrayHasKey('cv', $result['ingestion']->meta['slot_detections'] ?? []);
    }

    #[Test]
    public function passport_date_of_birth_wins_over_cv(): void
    {
        Storage::fake('local');
        $user = $this->makeApplicantWithFourDocs('Anna Schmidt');

        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'suggested_name' => 'Anna Schmidt',
            'date_of_birth' => '2030-01-15',
        ]));
        $fake->queueContent('{}');
        $fake->queueContent('{}');
        $fake->queueContent(json_encode([
            'suggested_name' => 'Anna Schmidt',
            'date_of_birth' => '1995-06-15',
        ]));

        $result = $this->makeService($fake)->handle($user);
        $profile = $result['profile']->fresh();

        $this->assertSame('1995-06-15', $profile->date_of_birth?->format('Y-m-d'));
        $this->assertSame('passport', $profile->date_of_birth_source);
        $this->assertSame([], $result['ingestion']->meta['field_flags'] ?? null);
        $this->assertSame('passport', $result['ingestion']->meta['dob_source'] ?? null);
    }

    #[Test]
    public function future_dob_from_cv_only_is_flagged_and_not_applied(): void
    {
        Storage::fake('local');
        $user = $this->makeApplicantWithFourDocs('Anna Schmidt');

        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'date_of_birth' => '2030-01-15',
            'education' => 'Abitur',
        ]));
        $fake->queueContent('{}');
        $fake->queueContent('{}');
        $fake->queueContent('{}');

        $result = $this->makeService($fake)->handle($user);
        $profile = $result['profile']->fresh();

        $this->assertNull($profile->date_of_birth);
        $this->assertSame('Abitur', $profile->education);
        $flags = $result['ingestion']->meta['field_flags'] ?? [];
        $this->assertNotEmpty($flags);
        $this->assertSame('date_of_birth', $flags[0]['field'] ?? null);
        $this->assertSame('future', $flags[0]['code'] ?? null);
        $payload = $result['ingestion']->toStaffPayload();
        $this->assertNotEmpty($payload['field_flags']);
    }

    #[Test]
    public function mrz_date_of_birth_overrides_passport_llm_date(): void
    {
        Storage::fake('local');
        $user = $this->makeApplicantWithFourDocs('Anna Maria Eriksson');

        $mrzText = "P<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<\n"
            ."L898902C36UTO7408122F1204159ZE184226B<<<<<10";

        $fake = new FakeLlmClient;
        $fake->queueContent('{}');
        $fake->queueContent('{}');
        $fake->queueContent('{}');
        $fake->queueContent(json_encode([
            'suggested_name' => 'Wrong Name',
            'date_of_birth' => '2001-01-01',
            'mrz_text' => $mrzText,
        ]));

        $result = $this->makeService($fake)->handle($user);
        $profile = $result['profile']->fresh();

        $this->assertSame('1974-08-12', $profile->date_of_birth?->format('Y-m-d'));
        $this->assertSame('mrz', $profile->date_of_birth_source);
        $this->assertSame('mrz', $result['ingestion']->meta['dob_source'] ?? null);
        $this->assertNotEmpty($result['ingestion']->passport);
        $this->assertSame('1974-08-12', $result['ingestion']->passport['date_of_birth'] ?? null);
    }

    #[Test]
    public function analyze_does_not_overwrite_staff_protected_dob(): void
    {
        Storage::fake('local');
        $user = $this->makeApplicantWithFourDocs('Anna Schmidt');
        $profile = $user->ensureProfile();
        $profile->date_of_birth = '1990-01-01';
        $profile->date_of_birth_source = 'manual';
        $profile->markFieldsEdited(['date_of_birth']);
        $profile->save();

        $fake = new FakeLlmClient;
        $fake->queueContent('{}');
        $fake->queueContent('{}');
        $fake->queueContent('{}');
        $fake->queueContent(json_encode([
            'suggested_name' => 'Anna Schmidt',
            'date_of_birth' => '1995-06-15',
        ]));

        $this->makeService($fake)->handle($user);
        $profile = $profile->fresh();

        $this->assertSame('1990-01-01', $profile->date_of_birth?->format('Y-m-d'));
        $this->assertSame('manual', $profile->date_of_birth_source);
        $this->assertSame('passport_dob_differs', $profile->date_of_birth_flag['code'] ?? null);
    }

    #[Test]
    public function it_rejects_incomplete_document_set(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['role' => Role::User, 'name' => 'Incomplete']);
        $user->ensureProfile();

        $service = $this->makeService(new FakeLlmClient);

        $this->expectException(DocumentsIncompleteException::class);
        $service->handle($user);
    }

    #[Test]
    public function it_does_not_invent_fields_when_llm_fails(): void
    {
        Storage::fake('local');
        $user = $this->makeApplicantWithFourDocs('Anna Schmidt');

        $throwing = new class extends FakeLlmClient
        {
            public function chat(array $messages, array $options = []): \App\Support\LlmChatResult
            {
                throw new LlmRequestException('forced', 500);
            }
        };

        $service = $this->makeService($throwing);

        try {
            $service->handle($user);
            $this->fail('Expected LlmRequestException');
        } catch (LlmRequestException) {
            $profile = $user->ensureProfile()->fresh();
            $this->assertTrue($profile->education === null || $profile->education === '');
            $this->assertTrue(($profile->experiences ?? []) === [] || $profile->experiences === null);
            $this->assertTrue(($profile->languages ?? []) === [] || $profile->languages === null);
        }
    }

    #[Test]
    public function it_merges_skills_and_education_across_slots_and_dedupes(): void
    {
        Storage::fake('local');
        $user = $this->makeApplicantWithFourDocs('Anna Schmidt');

        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'skills' => [
                ['name' => 'HACCP', 'level' => null],
                ['name' => 'Service', 'level' => null],
            ],
            'experiences' => [
                ['title' => 'Koch', 'organization' => 'Hotel A', 'start' => '2020'],
            ],
            'education_entries' => [
                ['level' => 'Abitur', 'institution' => 'School A', 'start' => '2016'],
            ],
        ], JSON_UNESCAPED_UNICODE));
        $fake->queueContent('{}');
        $fake->queueContent(json_encode([
            'skills' => [
                ['name' => 'haccp', 'level' => 'advanced'],
                ['name' => 'Teamwork', 'level' => null],
            ],
            'education_entries' => [
                ['level' => 'Abitur', 'institution' => 'School A', 'start' => '2016', 'status' => 'completed'],
                ['level' => 'Ausbildung', 'institution' => 'Berufsschule', 'program' => 'Koch'],
            ],
        ], JSON_UNESCAPED_UNICODE));
        $fake->queueContent('{}');

        $result = $this->makeService($fake)->handle($user);
        $profile = $result['profile']->fresh();

        $skillNames = collect($profile->skills)->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
        $this->assertContains('haccp', $skillNames);
        $this->assertContains('service', $skillNames);
        $this->assertContains('teamwork', $skillNames);
        $this->assertCount(3, $profile->skills);

        $this->assertCount(2, $profile->education_entries);
        $this->assertFalse($result['ingestion']->meta['parallel_slots'] ?? true);
    }

    #[Test]
    public function it_does_not_persist_nationality_option_dump_in_about(): void
    {
        Storage::fake('local');
        $user = $this->makeApplicantWithFourDocs('Anna Schmidt');
        $user->ensureProfile();

        $junk = '(nicht ausgewählt) afghanisch ägyptisch albanisch algerisch andorranisch angolanisch antiguanisch äquatorialguineisch ar: iranisch';

        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'about' => $junk,
            'preferred_occupation' => 'Koch/Köchin',
        ], JSON_UNESCAPED_UNICODE));
        $fake->queueContent('{}');
        $fake->queueContent('{}');
        $fake->queueContent('{}');

        $result = $this->makeService($fake)->handle($user->fresh(['cvAsset', 'profileDocumentAssets']));
        $profile = $result['profile']->fresh();

        $this->assertNull($profile->about);
        $this->assertStringNotContainsString('nicht ausgewählt', (string) $profile->about);
        $this->assertStringNotContainsString('afghanisch', (string) $profile->about);
        $this->assertSame('Staatsangehörigkeit: iranisch', $profile->work_residence_note);
        $this->assertSame('Koch/Köchin', $profile->preferred_occupation);
        $this->assertNull($result['ingestion']->about);
        $this->assertSame('Staatsangehörigkeit: iranisch', $result['ingestion']->workResidenceNote);
    }

    #[Test]
    public function it_replaces_existing_partial_profile_fields_on_analyze(): void
    {
        Storage::fake('local');
        $user = $this->makeApplicantWithFourDocs('Anna Schmidt');
        $profile = $user->ensureProfile();
        $profile->skills = [['name' => 'Excel', 'level' => null]];
        $profile->education_entries = [['level' => 'Mittlere Reife', 'institution' => 'Old School']];
        $profile->experiences = [['title' => 'Aushilfe', 'organization' => 'Cafe']];
        $profile->about = 'Old about from previous CV';
        $profile->master_cv_body = 'Stale master CV body';
        $profile->save();

        $fake = new FakeLlmClient;
        $fake->queueContent(json_encode([
            'about' => 'New about from documents',
            'skills' => [
                ['name' => 'excel', 'level' => 'B1'],
                ['name' => 'Word', 'level' => null],
            ],
            'education_entries' => [
                ['level' => 'Abitur', 'institution' => 'New School'],
            ],
            'experiences' => [
                ['title' => 'Koch', 'organization' => 'Hotel'],
            ],
        ], JSON_UNESCAPED_UNICODE));
        $fake->queueContent('{}');
        $fake->queueContent('{}');
        $fake->queueContent('{}');

        $result = $this->makeService($fake)->handle($user->fresh(['cvAsset', 'profileDocumentAssets']));
        $profile = $result['profile']->fresh();

        $this->assertSame('New about from documents', $profile->about);
        $this->assertNull($profile->master_cv_body);
        $skillNames = collect($profile->skills)->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
        $this->assertContains('excel', $skillNames);
        $this->assertContains('word', $skillNames);
        $this->assertCount(1, $profile->education_entries);
        $this->assertSame('New School', $profile->education_entries[0]['institution'] ?? null);
        $this->assertCount(1, $profile->experiences);
        $this->assertSame('Koch', $profile->experiences[0]['title'] ?? null);
    }

    private function makeService(FakeLlmClient $fake): AnalyzeApplicantDocumentsWithAi
    {
        return new AnalyzeApplicantDocumentsWithAi(
            $fake,
            new IdentityMismatchGuard,
            new AiReadiness,
            new PassportMrzParser,
        );
    }

    private function makeApplicantWithFourDocs(string $name): User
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

        foreach ([
            DocumentAssetKind::Passport,
            DocumentAssetKind::LanguageCert,
            DocumentAssetKind::EducationCert,
        ] as $kind) {
            $path = "profile-docs/{$user->id}/{$kind->value}/doc.pdf";
            Storage::disk('local')->put($path, '%PDF-1.4 '.$kind->value);
            ProfileDocumentAsset::query()->create([
                'user_id' => $user->id,
                'kind' => $kind,
                'disk' => 'local',
                'path' => $path,
                'original_name' => $kind->value.'.pdf',
                'mime' => 'application/pdf',
                'size' => 20,
            ]);
        }

        return $user->fresh(['cvAsset', 'profileDocumentAssets']);
    }
}
