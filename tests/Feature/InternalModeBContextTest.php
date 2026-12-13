<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Enums\DocArtifactKind;
use App\Enums\DocumentAssetKind;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\DocArtifact;
use App\Models\Listing;
use App\Models\MailboxIdentity;
use App\Models\Profile;
use App\Models\ProfileDocumentAsset;
use App\Models\SiteIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InternalModeBContextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config([
            'joinera.mode_b.worker_secret' => 'worker-secret',
            'joinera.docs.disk' => 'local',
        ]);
    }

    public function test_rejects_missing_or_wrong_secret(): void
    {
        $application = $this->makeApplicationWithArtifacts();

        $this->getJson('/api/v1/internal/mode-b/applications/'.$application->id)
            ->assertForbidden();

        $this->withHeader('X-Mode-B-Worker-Secret', 'wrong')
            ->getJson('/api/v1/internal/mode-b/applications/'.$application->id)
            ->assertForbidden();
    }

    public function test_returns_context_and_artifact_bytes(): void
    {
        $application = $this->makeApplicationWithArtifacts();

        $response = $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->getJson('/api/v1/internal/mode-b/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('user_id', $application->user_id)
            ->assertJsonPath('site_id', 'azubiyo')
            ->assertJsonPath('application_id', $application->id)
            ->assertJsonPath('site_login', 'cand@azubiyo.test')
            ->assertJsonPath('apply_url', 'https://www.azubiyo.de/stellen/1/bewerben')
            ->assertJsonPath('apply_target', 'board')
            ->assertJsonPath('listing_url', 'https://www.azubiyo.de/stellen/1')
            ->assertJsonPath('candidate.name', 'Ada Candidate')
            ->assertJsonPath('candidate.apply_email', 'ada.apply@gmx.de')
            ->assertJsonPath('candidate.date_of_birth', '1998-05-12')
            ->assertJsonPath('candidate.city', ['Berlin'])
            ->assertJsonPath('candidate.education', 'Mittlere Reife')
            ->assertJsonPath('candidate.desired_path', 'ausbildung')
            ->assertJsonPath('candidate.desired_path_types', ['ausbildung'])
            ->assertJsonPath('candidate.willing_to_relocate', true)
            ->assertJsonPath('candidate.company', 'IU Duales Studium')
            ->assertJsonPath(
                'candidate.listing_title',
                'Duales Studium BWL - Spezialisierung Handelsmanagement (B.A.) am Campus oder virtuell',
            );

        $this->assertIsString($response->json('artifacts.cv.url'));
        $this->assertIsString($response->json('artifacts.cover.url'));
        $this->assertIsString($response->json('artifacts.passport.url'));
        $this->assertIsString($response->json('artifacts.language_cert.url'));
        $this->assertIsString($response->json('artifacts.education_cert.url'));
        $this->assertSame(
            'Sehr geehrte Damen und Herren — Anschreiben für diese Stelle.',
            $response->json('candidate.cover_letter'),
        );
        // Milestone 3 — Staff About / optional fields must reach the worker for form-match reuse.
        $this->assertSame('Motiviert und zuverlässig.', $response->json('candidate.about'));
        $this->assertSame('Aufenthaltstitel vorhanden', $response->json('candidate.work_residence_note'));
        $this->assertSame('MFA', $response->json('candidate.preferred_occupation'));
        $this->assertSame(['MS Office'], $response->json('candidate.skills'));
        $this->assertSame(['Deutsch'], $response->json('candidate.languages'));
        $this->assertArrayNotHasKey('password', $response->json('candidate'));
        $this->assertArrayNotHasKey('email', $response->json('candidate'));
        $this->assertArrayNotHasKey('resume', $response->json());
        $this->assertNotSame('ada.login@example.test', $response->json('candidate.apply_email'));
        $json = $response->json();
        $this->assertStringNotContainsString('secret-mailbox-password', json_encode($json) ?: '');
        $this->assertStringNotContainsString('ada.login@example.test', json_encode($json) ?: '');

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->get('/api/v1/internal/mode-b/applications/'.$application->id.'/artifacts/cv')
            ->assertOk();

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->get('/api/v1/internal/mode-b/applications/'.$application->id.'/artifacts/cover')
            ->assertOk();

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->get('/api/v1/internal/mode-b/applications/'.$application->id.'/artifacts/passport')
            ->assertOk();
    }

    public function test_includes_mid_flow_resume_from_prior_retryable_attempt(): void
    {
        $application = $this->makeApplicationWithArtifacts();

        $attempt = ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'stuck_next_no_progress',
            'form_plan' => [
                'answers_all' => [
                    [
                        'field_id' => 'vorname',
                        'status' => 'mapped',
                        'value' => 'Ada',
                        'source' => 'candidate.name.first',
                    ],
                ],
                'steps' => [
                    ['step' => 1, 'action' => 'next', 'url' => 'https://karriere.firma.example.test/step1'],
                ],
            ],
        ]);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->getJson('/api/v1/internal/mode-b/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('resume.mode', 'mid_flow')
            ->assertJsonPath('resume.from_attempt_id', $attempt->id)
            ->assertJsonPath('resume.answers_all.0.field_id', 'vorname')
            ->assertJsonPath('resume.submit_clicked', false);
    }

    public function test_includes_confirm_only_resume_after_absenden_without_thank_you(): void
    {
        $application = $this->makeApplicationWithArtifacts();

        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'confirmation_not_found',
            'form_plan' => [
                'submit_clicked' => true,
                'answers_all' => [],
                'steps' => [
                    ['step' => 1, 'action' => 'final_submit', 'url' => 'https://karriere.firma.example.test/apply'],
                ],
            ],
        ]);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->getJson('/api/v1/internal/mode-b/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('resume.mode', 'confirm_only')
            ->assertJsonPath('resume.submit_clicked', true);
    }

    public function test_omits_resume_for_missing_info_prior(): void
    {
        $application = $this->makeApplicationWithArtifacts();

        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::HardFail,
            'stop_reason' => 'missing_info:Telefon',
            'form_plan' => [
                'answers_all' => [
                    ['field_id' => 'vorname', 'status' => 'mapped', 'value' => 'Ada'],
                ],
            ],
        ]);

        $response = $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->getJson('/api/v1/internal/mode-b/applications/'.$application->id)
            ->assertOk();

        $this->assertArrayNotHasKey('resume', $response->json());
    }

    public function test_uses_arbeitsagentur_identity_for_recruiting_apply_url_when_application_site_is_azubiyo(): void
    {
        $user = User::factory()->create([
            'name' => 'BA Candidate',
            'email' => 'ba.login@example.test',
        ]);

        MailboxIdentity::factory()->ready()->for($user)->create([
            'address' => 'ba.apply@gmx.de',
            'password' => 'secret-mailbox-password',
        ]);

        $listing = Listing::factory()->forSource('azubiyo')->create([
            'url' => 'https://www.azubiyo.de/stellen/ba-portal/1',
            'apply_url' => 'https://recruiting.arbeitsagentur.de/ba-karriere/stellensuche/index.html#/posting/56470094',
        ]);

        SiteIdentity::factory()->for($user)->healthy()->create([
            'site' => 'azubiyo',
            'site_login' => 'cand@azubiyo.test',
            'secret' => 'azubiyo-secret',
            'paused' => false,
        ]);

        SiteIdentity::factory()->for($user)->healthy()->create([
            'site' => 'arbeitsagentur.de',
            'site_login' => 'ba.portal@example.test',
            'secret' => 'ba-portal-secret',
            'paused' => false,
        ]);

        $application = Application::factory()
            ->for($user)
            ->for($listing)
            ->create([
                'site' => 'azubiyo',
                'status' => ApplicationStatus::Applying,
            ]);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->getJson('/api/v1/internal/mode-b/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('site_id', 'azubiyo')
            ->assertJsonPath('site_login', 'ba.portal@example.test')
            ->assertJsonPath('site_secret', 'ba-portal-secret')
            ->assertJsonPath('apply_target', 'company');
    }

    public function test_company_context_survives_undecryptable_site_secret(): void
    {
        $application = $this->makeApplicationWithArtifacts();

        // Corrupt ciphertext as if APP_KEY drifted — company-site context must not 500.
        SiteIdentity::query()
            ->where('user_id', $application->user_id)
            ->where('site', $application->site)
            ->update([
                'secret' => 'eyJpdiI6ImJhZCIsInZhbHVlIjoiYmFkIiwibWFjIjoiYmFkIiwidGFnIjoiIn0=',
            ]);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->getJson('/api/v1/internal/mode-b/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('site_login', 'cand@azubiyo.test')
            ->assertJsonPath('site_secret', null)
            ->assertJsonPath('apply_target', 'board');
    }

    public function test_candidate_pack_is_sparse_when_profile_and_mailbox_missing(): void
    {
        $user = User::factory()->create(['name' => 'Sparse User']);
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'url' => 'https://www.azubiyo.de/stellen/sparse',
            'apply_url' => 'https://karriere.firma.example.test/apply',
        ]);

        $application = Application::factory()
            ->for($user)
            ->for($listing)
            ->create([
                'site' => 'azubiyo',
                'status' => ApplicationStatus::Applying,
            ]);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->getJson('/api/v1/internal/mode-b/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('candidate.name', 'Sparse User')
            ->assertJsonPath('candidate.apply_email', null)
            ->assertJsonPath('candidate.date_of_birth', null)
            ->assertJsonPath('candidate.city', [])
            ->assertJsonPath('candidate.province', [])
            ->assertJsonPath('candidate.education_entries', [])
            ->assertJsonPath('candidate.experiences', [])
            ->assertJsonPath('candidate.skills', [])
            ->assertJsonPath('candidate.languages', [])
            ->assertJsonPath('artifacts.cv', null)
            ->assertJsonPath('artifacts.cover', null)
            ->assertJsonPath('artifacts.passport', null)
            ->assertJsonPath('artifacts.language_cert', null)
            ->assertJsonPath('artifacts.education_cert', null)
            ->assertJsonPath('candidate.cover_letter', null)
            ->assertJsonPath('apply_url', 'https://karriere.firma.example.test/apply')
            ->assertJsonPath('apply_target', 'company');
    }

    private function makeApplicationWithArtifacts(): Application
    {
        $user = User::factory()->create([
            'name' => 'Ada Candidate',
            'email' => 'ada.login@example.test',
        ]);

        Profile::factory()->for($user)->create([
            'industry' => ['Healthcare'],
            'city' => ['Berlin'],
            'province' => ['BE'],
            'language' => 'de',
            'education' => 'Mittlere Reife',
            'desired_path' => 'ausbildung',
            'preferred_occupation' => 'MFA',
            'available_from' => '2026-08-01',
            'willing_to_relocate' => true,
            'about' => 'Motiviert und zuverlässig.',
            'work_residence_note' => 'Aufenthaltstitel vorhanden',
            'date_of_birth' => '1998-05-12',
            'driving_licenses' => ['B'],
            'education_entries' => [
                ['level' => 'Mittlere Reife', 'institution' => 'Schule Berlin'],
            ],
            'experiences' => [
                ['title' => 'Praktikantin', 'company' => 'Klinik'],
            ],
            'skills' => ['MS Office'],
            'languages' => ['Deutsch'],
        ]);

        MailboxIdentity::factory()->ready()->for($user)->create([
            'address' => 'ada.apply@gmx.de',
            'password' => 'secret-mailbox-password',
        ]);

        $listing = Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Duales Studium BWL - Spezialisierung Handelsmanagement (B.A.) am Campus oder virtuell',
            'company' => 'IU Duales Studium',
            'url' => 'https://www.azubiyo.de/stellen/1',
            'apply_url' => 'https://www.azubiyo.de/stellen/1/bewerben',
        ]);

        SiteIdentity::factory()->for($user)->healthy()->create([
            'site' => 'azubiyo',
            'site_login' => 'cand@azubiyo.test',
            'secret' => 'plain-secret',
            'paused' => false,
        ]);

        $application = Application::factory()
            ->for($user)
            ->for($listing)
            ->create([
                'site' => 'azubiyo',
                'status' => ApplicationStatus::Applying,
            ]);

        foreach ([DocArtifactKind::Cv, DocArtifactKind::Cover] as $kind) {
            $path = 'docs/'.$application->id.'/'.$kind->value.'.pdf';
            Storage::disk('local')->put($path, "%PDF-1.4\n%".$kind->value."\n%%EOF\n");
            DocArtifact::factory()->create([
                'application_id' => $application->id,
                'kind' => $kind,
                'disk' => 'local',
                'path' => $path,
                'mime' => 'application/pdf',
                'size' => 24,
            ]);
        }

        Storage::disk('local')->put(
            'docs/'.$application->id.'/cover.pdf.txt',
            'Sehr geehrte Damen und Herren — Anschreiben für diese Stelle.',
        );

        $profileDocs = [
            [DocumentAssetKind::Passport, 'passport.pdf'],
            [DocumentAssetKind::LanguageCert, 'language.pdf'],
            [DocumentAssetKind::EducationCert, 'education.pdf'],
        ];
        foreach ($profileDocs as [$kind, $name]) {
            $path = 'profile-docs/'.$user->id.'/'.$kind->value.'.pdf';
            Storage::disk('local')->put($path, "%PDF-1.4\n%".$kind->value."\n%%EOF\n");
            ProfileDocumentAsset::query()->create([
                'user_id' => $user->id,
                'kind' => $kind,
                'disk' => 'local',
                'path' => $path,
                'original_name' => $name,
                'mime' => 'application/pdf',
                'size' => 32,
            ]);
        }

        return $application;
    }
}
