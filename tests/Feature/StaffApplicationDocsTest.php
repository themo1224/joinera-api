<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\DocArtifactKind;
use App\Enums\DocGenerationRule;
use App\Jobs\PrepareApplicationDocsJob;
use App\Models\Application;
use App\Models\DocArtifact;
use App\Models\Listing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P0-13 Staff/Admin ops HTTP for docs (download + force generate).
 * Candidates have no panel: Candidate callers get 403, not a download route.
 *
 * @see docs/api/IMPLEMENTATION_PHASES.md P0-13
 */
class StaffApplicationDocsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config([
            'joinera.docs.disk' => 'local',
            'joinera.docs.regenerate_max_per_hour' => 5,
            'joinera.queues.docs' => 'docs',
            'joinera.ai.driver' => 'fake',
        ]);
    }

    public function test_staff_can_download_cv_and_cover_pdfs(): void
    {
        $staff = User::factory()->staff()->create();
        $application = $this->makeApplicationWithArtifacts();

        foreach ([DocArtifactKind::Cv, DocArtifactKind::Cover] as $kind) {
            $response = $this->actingAs($staff, 'sanctum')
                ->get('/api/v1/applications/'.$application->id.'/docs/'.$kind->value);

            $response->assertOk();
            $response->assertHeader('content-type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $response->streamedContent());

            $payload = strtolower($response->streamedContent().json_encode($response->headers->all()));
            $this->assertStringNotContainsString('price', $payload);
            $this->assertStringNotContainsString('payment', $payload);
            $this->assertStringNotContainsString('"free"', $payload);
            $this->assertStringNotContainsString('llm_prompt_tokens', $payload);
        }
    }

    public function test_staff_download_inline_sets_inline_disposition(): void
    {
        $staff = User::factory()->staff()->create();
        $application = $this->makeApplicationWithArtifacts();

        $response = $this->actingAs($staff, 'sanctum')
            ->get('/api/v1/applications/'.$application->id.'/docs/cover?inline=1');

        $response->assertOk();
        $disposition = strtolower((string) $response->headers->get('content-disposition'));
        $this->assertStringContainsString('inline', $disposition);
        $this->assertStringNotContainsString('attachment', $disposition);
    }

    public function test_staff_can_get_and_update_cover_text_without_llm(): void
    {
        $staff = User::factory()->staff()->create();
        $application = $this->makeApplicationWithArtifacts(generatedCv: true);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id.'/docs/cover/text')
            ->assertOk()
            ->assertJsonPath('editable', true)
            ->assertJsonPath('cacheHit', false)
            ->assertJsonPath('text', 'Original cover letter body.');

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/applications/'.$application->id.'/docs/cover/text', [
                'text' => 'Staff-edited Anschreiben ohne erfundenen Inhalt.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('kind', 'cover');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id.'/docs/cover/text')
            ->assertOk()
            ->assertJsonPath('text', 'Staff-edited Anschreiben ohne erfundenen Inhalt.');

        $artifact = DocArtifact::query()
            ->where('application_id', $application->id)
            ->where('kind', DocArtifactKind::Cover)
            ->first();
        $this->assertNotNull($artifact);
        $this->assertFalse((bool) $artifact->cache_hit);
        $this->assertNull($artifact->llm_model);
        $this->assertTrue(Storage::disk('local')->exists($artifact->path.'.txt'));
        $this->assertSame(
            'Staff-edited Anschreiben ohne erfundenen Inhalt.',
            Storage::disk('local')->get($artifact->path.'.txt'),
        );
        $this->assertStringStartsWith('%PDF', (string) Storage::disk('local')->get($artifact->path));
    }

    public function test_staff_can_update_generated_cv_about_text(): void
    {
        $staff = User::factory()->staff()->create();
        $application = $this->makeApplicationWithArtifacts(generatedCv: true);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id.'/docs/cv/text')
            ->assertOk()
            ->assertJsonPath('editable', true)
            ->assertJsonPath('cacheHit', false)
            ->assertJsonPath('source', 'sidecar')
            ->assertJsonPath('text', 'Original CV about paragraph.');

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/applications/'.$application->id.'/docs/cv/text', [
                'text' => 'Überarbeiteter Profilabsatz aus dem Profil.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id.'/docs/cv/text')
            ->assertOk()
            ->assertJsonPath('text', 'Überarbeiteter Profilabsatz aus dem Profil.')
            ->assertJsonPath('source', 'sidecar');
    }

    public function test_staff_cv_text_falls_back_to_full_profile_draft_when_sidecar_missing(): void
    {
        $staff = User::factory()->staff()->create();
        $application = $this->makeApplicationWithArtifacts(generatedCv: true);

        $profile = $application->user?->profile;
        $this->assertNotNull($profile);
        $profile->fill([
            'about' => 'Profiltext aus dem Profil.',
            'experiences' => [[
                'organization' => 'Muster GmbH',
                'title' => 'Praktikant',
                'start' => '2024',
                'end' => '2025',
                'description' => 'Support und Dokumentation.',
            ]],
            'education_entries' => [[
                'program' => 'Fachinformatiker',
                'institution' => 'Berufsschule Berlin',
                'start' => '2022',
                'end' => '2025',
            ]],
            'skills' => [['name' => 'PHP', 'level' => 'gut']],
            'languages' => [['language' => 'Deutsch', 'level' => 'C1']],
        ]);
        $profile->save();

        $artifact = DocArtifact::query()
            ->where('application_id', $application->id)
            ->where('kind', DocArtifactKind::Cv)
            ->firstOrFail();
        Storage::disk('local')->delete($artifact->path.'.txt');

        $response = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id.'/docs/cv/text')
            ->assertOk()
            ->assertJsonPath('editable', true)
            ->assertJsonPath('source', 'profile');

        $text = (string) $response->json('text');
        $this->assertStringContainsString('Über mich', $text);
        $this->assertStringContainsString('Profiltext aus dem Profil.', $text);
        $this->assertStringContainsString('Berufserfahrung', $text);
        $this->assertStringContainsString('Muster GmbH', $text);
        $this->assertStringContainsString('Ausbildung', $text);
        $this->assertStringContainsString('Fachinformatiker', $text);
        $this->assertStringContainsString('Kenntnisse', $text);
        $this->assertStringContainsString('PHP', $text);
        $this->assertStringContainsString('Sprachen', $text);
        $this->assertStringContainsString('Deutsch', $text);
    }

    public function test_staff_can_save_full_cv_body_and_reread_it(): void
    {
        $staff = User::factory()->staff()->create();
        $application = $this->makeApplicationWithArtifacts(generatedCv: true);

        $body = "Über mich\nStarker Teamplayer.\n\nBerufserfahrung\nAcme — Entwickler\n2023 – heute\nAPIs gebaut.";

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/applications/'.$application->id.'/docs/cv/text', [
                'text' => $body,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('kind', 'cv');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id.'/docs/cv/text')
            ->assertOk()
            ->assertJsonPath('source', 'sidecar')
            ->assertJsonPath('text', $body);

        $artifact = DocArtifact::query()
            ->where('application_id', $application->id)
            ->where('kind', DocArtifactKind::Cv)
            ->firstOrFail();
        $this->assertFalse((bool) $artifact->cache_hit);
        $this->assertTrue(Storage::disk('local')->exists($artifact->path));
        $this->assertTrue(Storage::disk('local')->exists($artifact->path.'.txt'));
        $this->assertSame($body, Storage::disk('local')->get($artifact->path.'.txt'));
        $this->assertStringStartsWith('%PDF', (string) Storage::disk('local')->get($artifact->path));
    }

    public function test_staff_cannot_text_edit_cache_hit_cv(): void
    {
        $staff = User::factory()->staff()->create();
        $application = $this->makeApplicationWithArtifacts(generatedCv: false);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id.'/docs/cv/text')
            ->assertOk()
            ->assertJsonPath('editable', false)
            ->assertJsonPath('cacheHit', true);

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/applications/'.$application->id.'/docs/cv/text', [
                'text' => 'Should not land.',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'cv_text_not_editable');
    }

    public function test_staff_cannot_edit_docs_after_submitted(): void
    {
        $staff = User::factory()->staff()->create();
        $application = $this->makeApplicationWithArtifacts(generatedCv: true);
        $application->status = ApplicationStatus::Submitted;
        $application->save();

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/applications/'.$application->id.'/docs/cover/text', [
                'text' => 'Too late.',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'docs_edit_not_allowed');
    }

    public function test_empty_text_update_returns_422(): void
    {
        $staff = User::factory()->staff()->create();
        $application = $this->makeApplicationWithArtifacts(generatedCv: true);

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/applications/'.$application->id.'/docs/cover/text', [
                'text' => '   ',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');
    }

    public function test_candidate_cannot_read_or_update_doc_text(): void
    {
        $candidate = User::factory()->create();
        $application = $this->makeApplicationWithArtifacts(owner: $candidate, generatedCv: true);

        $this->actingAs($candidate, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id.'/docs/cover/text')
            ->assertForbidden();

        $this->actingAs($candidate, 'sanctum')
            ->putJson('/api/v1/applications/'.$application->id.'/docs/cover/text', [
                'text' => 'Nope.',
            ])
            ->assertForbidden();
    }

    public function test_staff_can_list_and_download_doc_sends(): void
    {
        $staff = User::factory()->staff()->create();
        $application = $this->makeApplicationWithArtifacts();

        $cvPath = sprintf('docs/sends/%d/1/cv.pdf', $application->id);
        $coverPath = sprintf('docs/sends/%d/1/cover.pdf', $application->id);
        Storage::disk('local')->put($cvPath, "%PDF-1.4\n%sent-cv\n%%EOF\n");
        Storage::disk('local')->put($coverPath, "%PDF-1.4\n%sent-cover\n%%EOF\n");

        $send = \App\Models\ApplicationDocSend::factory()->create([
            'application_id' => $application->id,
            'listing_title' => 'Fachinformatiker',
            'company' => 'Acme GmbH',
            'site' => 'azubiyo',
            'sent_at' => now(),
            'cv_disk' => 'local',
            'cv_path' => $cvPath,
            'cv_size' => 20,
            'cover_disk' => 'local',
            'cover_path' => $coverPath,
            'cover_size' => 22,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id.'/docs/sends')
            ->assertOk()
            ->assertJsonPath('sends.0.id', $send->id)
            ->assertJsonPath('sends.0.company', 'Acme GmbH')
            ->assertJsonPath('sends.0.hasCv', true)
            ->assertJsonPath('sends.0.hasCover', true);

        $response = $this->actingAs($staff, 'sanctum')
            ->get('/api/v1/applications/'.$application->id.'/docs/sends/'.$send->id.'/docs/cv?inline=1');

        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
        $this->assertStringContainsString('inline', strtolower((string) $response->headers->get('content-disposition')));
    }

    public function test_candidate_cannot_download_docs(): void
    {
        $candidate = User::factory()->create();
        $application = $this->makeApplicationWithArtifacts(owner: $candidate);

        $this->actingAs($candidate, 'sanctum')
            ->get('/api/v1/applications/'.$application->id.'/docs/cover')
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_staff_download_missing_kind_or_application_is_404(): void
    {
        $staff = User::factory()->staff()->create();
        $application = $this->makeApplicationWithArtifacts();

        $this->actingAs($staff, 'sanctum')
            ->get('/api/v1/applications/'.$application->id.'/docs/unknown')
            ->assertNotFound();

        $this->actingAs($staff, 'sanctum')
            ->get('/api/v1/applications/999999/docs/cover')
            ->assertNotFound();

        DocArtifact::query()
            ->where('application_id', $application->id)
            ->where('kind', DocArtifactKind::Cover)
            ->delete();

        $this->actingAs($staff, 'sanctum')
            ->get('/api/v1/applications/'.$application->id.'/docs/cover')
            ->assertNotFound();
    }

    public function test_generate_while_queued_preparing_or_applying_dispatches_force_job(): void
    {
        Queue::fake([PrepareApplicationDocsJob::class]);
        $staff = User::factory()->staff()->create();

        foreach ([
            ApplicationStatus::Queued,
            ApplicationStatus::PreparingDocs,
            ApplicationStatus::Applying,
        ] as $status) {
            $application = $status === ApplicationStatus::Queued
                ? Application::factory()->queued()->create()
                : Application::factory()->create(['status' => $status]);

            $this->actingAs($staff, 'sanctum')
                ->postJson('/api/v1/applications/'.$application->id.'/docs/generate')
                ->assertStatus(202)
                ->assertJsonPath('success', true)
                ->assertJsonPath('applicationId', $application->id)
                ->assertJsonMissing(['price' => true, 'payment' => true, 'free' => true]);

            Queue::assertPushed(PrepareApplicationDocsJob::class, function (PrepareApplicationDocsJob $job) use ($application): bool {
                return $job->applicationId === $application->id && $job->force === true;
            });
        }
    }

    public function test_generate_for_submitted_returns_409(): void
    {
        Queue::fake([PrepareApplicationDocsJob::class]);

        $staff = User::factory()->staff()->create();
        $application = Application::factory()->create([
            'status' => ApplicationStatus::Submitted,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/applications/'.$application->id.'/docs/generate')
            ->assertStatus(409)
            ->assertJsonPath('code', 'docs_generate_not_allowed');

        Queue::assertNothingPushed();
    }

    public function test_generate_when_rate_limited_returns_409(): void
    {
        Queue::fake([PrepareApplicationDocsJob::class]);

        $staff = User::factory()->staff()->create();
        $application = Application::factory()->applying()->create();

        config(['joinera.docs.regenerate_max_per_hour' => 1]);
        Cache::put('docs:prepare:'.$application->id, 1, now()->addHour());

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/applications/'.$application->id.'/docs/generate')
            ->assertStatus(409)
            ->assertJsonPath('code', 'docs_rate_limited');

        Queue::assertNothingPushed();
    }

    public function test_docs_approve_route_remains_404(): void
    {
        $staff = User::factory()->staff()->create();
        $application = Application::factory()->applying()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/applications/'.$application->id.'/docs/approve')
            ->assertNotFound();
    }

    public function test_guest_cannot_download_or_generate(): void
    {
        $application = $this->makeApplicationWithArtifacts();

        $this->getJson('/api/v1/applications/'.$application->id.'/docs/cover')
            ->assertUnauthorized();

        $this->postJson('/api/v1/applications/'.$application->id.'/docs/generate')
            ->assertUnauthorized();
    }

    public function test_admin_can_generate_docs(): void
    {
        Queue::fake([PrepareApplicationDocsJob::class]);
        $admin = User::factory()->admin()->create();
        $application = Application::factory()->preparingDocs()->create();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/applications/'.$application->id.'/docs/generate')
            ->assertStatus(202);

        Queue::assertPushed(PrepareApplicationDocsJob::class);
    }

    private function makeApplicationWithArtifacts(?User $owner = null, bool $generatedCv = false): Application
    {
        $user = $owner ?? User::factory()->create();
        $profile = $user->ensureProfile();
        $profile->fill([
            'industry' => ['IT'],
            'language' => 'de',
            'education' => 'Abitur',
            'desired_path' => 'ausbildung',
            'about' => 'Profiltext aus dem Profil.',
        ]);
        $profile->save();

        $listing = Listing::factory()->create([
            'company' => 'Beispiel GmbH',
            'title' => 'Fachinformatiker Systemintegration',
        ]);

        $application = Application::factory()
            ->for($user)
            ->for($listing)
            ->applying()
            ->create([
                'site' => (string) $listing->source,
            ]);

        foreach ([DocArtifactKind::Cv, DocArtifactKind::Cover] as $kind) {
            $path = sprintf('docs/%d/%s.pdf', $application->id, $kind->value);
            Storage::disk('local')->put($path, "%PDF-1.4\n%".$kind->value."\n%%EOF\n");

            $cacheHit = $kind === DocArtifactKind::Cv && ! $generatedCv;
            DocArtifact::factory()->create([
                'application_id' => $application->id,
                'kind' => $kind,
                'rule' => $generatedCv ? DocGenerationRule::CvAndCover : DocGenerationRule::CoverOnly,
                'cache_hit' => $cacheHit,
                'disk' => 'local',
                'path' => $path,
                'mime' => 'application/pdf',
                'size' => 24,
                'llm_model' => 'fake/llm',
                'llm_prompt_tokens' => 1,
                'llm_completion_tokens' => 1,
                'llm_total_tokens' => 2,
            ]);

            if ($kind === DocArtifactKind::Cover) {
                Storage::disk('local')->put($path.'.txt', 'Original cover letter body.');
            }
            if ($kind === DocArtifactKind::Cv && $generatedCv) {
                Storage::disk('local')->put($path.'.txt', 'Original CV about paragraph.');
            }
        }

        return $application;
    }
}
