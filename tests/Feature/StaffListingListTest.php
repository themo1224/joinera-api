<?php

namespace Tests\Feature;

use App\Enums\ListingKind;
use App\Models\Listing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffListingListTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_lists_listings_with_ops_payload(): void
    {
        $staff = User::factory()->staff()->create();
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Ausbildung zur Pflegefachkraft',
            'company' => 'Klinik Nord',
            'city' => 'Munich',
            'kind' => ListingKind::Ausbildung,
            'apply_url' => 'https://company.example/apply/1',
            'category' => 'pflegefachkraft',
            'country' => 'DE',
            'language_requirement' => 'B1',
            'education_requirement' => 'Mittlere Reife',
            'description' => 'Long description should be omitted from list.',
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('offset', 0)
            ->assertJsonPath('limit', 20)
            ->assertJsonPath('listings.0.id', $listing->id)
            ->assertJsonPath('listings.0.source', 'azubiyo')
            ->assertJsonPath('listings.0.externalId', $listing->external_id)
            ->assertJsonPath('listings.0.kind', 'ausbildung')
            ->assertJsonPath('listings.0.category', 'pflegefachkraft')
            ->assertJsonPath('listings.0.title', 'Ausbildung zur Pflegefachkraft')
            ->assertJsonPath('listings.0.company', 'Klinik Nord')
            ->assertJsonPath('listings.0.city', 'Munich')
            ->assertJsonPath('listings.0.country', 'DE')
            ->assertJsonPath('listings.0.applyUrl', 'https://company.example/apply/1')
            ->assertJsonPath('listings.0.applyLinkStatus', 'ready')
            ->assertJsonPath('listings.0.applyUrlFixedAt', null)
            ->assertJsonPath('listings.0.languageRequirement', 'B1')
            ->assertJsonPath('listings.0.educationRequirement', 'Mittlere Reife')
            ->assertJsonMissingPath('listings.0.description')
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('summary.ready', 1)
            ->assertJsonPath('summary.needsBetterLink', 0)
            ->assertJsonPath('summary.fixedThisWeek', 0)
            ->assertJsonStructure(['listings' => [['url', 'firstSeenAt', 'lastSeenAt', 'postedAt']]]);
    }

    public function test_list_does_not_call_apply_url_llm(): void
    {
        config(['joinera.mode_b.ai_apply_url.enabled' => true]);

        $fake = new \App\Services\Ai\FakeLlmClient;
        $fake->queueContent(json_encode([
            'class' => 'homepage',
            'confidence' => 0.99,
            'reason' => 'must not be consulted for list',
            'refuse_reason' => null,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(\App\Contracts\LlmClient::class, $fake);

        $staff = User::factory()->staff()->create();
        Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Ausbildung MFA Ready',
            'category' => 'mfa',
            'apply_url' => 'https://karriere.firma.example.test/jobs/1/bewerben',
            'url' => 'https://www.azubiyo.de/stellen/ready',
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings')
            ->assertOk()
            // Rules say ready; AI would have demoted to needs_better_link if consulted.
            ->assertJsonPath('listings.0.applyLinkStatus', 'ready')
            ->assertJsonPath('summary.ready', 1)
            ->assertJsonPath('summary.needsBetterLink', 0);

        $this->assertSame(
            1,
            $fake->pendingForcedCount(),
            'List/summary must not consume LLM responses',
        );
    }

    public function test_list_filters_and_summarizes_apply_link_status(): void
    {
        $staff = User::factory()->staff()->create();

        Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Ausbildung MFA Ready',
            'category' => 'mfa',
            'apply_url' => 'https://karriere.firma.example.test/jobs/1/bewerben',
            'url' => 'https://www.azubiyo.de/stellen/ready',
        ]);
        Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Ausbildung MFA Board',
            'category' => 'mfa',
            'apply_url' => 'https://www.azubiyo.de/stellen/board/bewerben',
            'url' => 'https://www.azubiyo.de/stellen/board',
            'apply_url_fixed_at' => now()->subDays(1),
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings')
            ->assertOk()
            ->assertJsonPath('summary.total', 2)
            ->assertJsonPath('summary.ready', 1)
            ->assertJsonPath('summary.needsBetterLink', 1)
            ->assertJsonPath('summary.fixedThisWeek', 1);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings?applyLinkStatus=ready')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('listings.0.applyLinkStatus', 'ready')
            ->assertJsonPath('listings.0.title', 'Ausbildung MFA Ready')
            ->assertJsonPath('summary.ready', 1)
            ->assertJsonPath('summary.needsBetterLink', 1);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings?applyLinkStatus=needs_better_link')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('listings.0.applyLinkStatus', 'needs_better_link')
            ->assertJsonPath('listings.0.title', 'Ausbildung MFA Board');
    }

    public function test_staff_shows_listing_with_description(): void
    {
        $staff = User::factory()->staff()->create();
        $listing = Listing::factory()->forSource('ausbildung.de')->create([
            'title' => 'Ausbildung MFA',
            'description' => 'Full listing body for detail.',
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings/'.$listing->id)
            ->assertOk()
            ->assertJsonPath('id', $listing->id)
            ->assertJsonPath('source', 'ausbildung.de')
            ->assertJsonPath('title', 'Ausbildung MFA')
            ->assertJsonPath('description', 'Full listing body for detail.');
    }

    public function test_admin_can_list_listings(): void
    {
        $admin = User::factory()->admin()->create();
        Listing::factory()->create([
            'title' => 'Ausbildung MFA (m/w/d)',
            'category' => 'mfa',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/listings')
            ->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_list_hides_off_path_by_default_and_include_flag_shows_them(): void
    {
        $staff = User::factory()->staff()->create();
        Listing::factory()->create([
            'title' => 'Ausbildung MFA (m/w/d)',
            'category' => 'mfa',
        ]);
        Listing::factory()->create([
            'title' => 'Ausbildung zum Straßenbauer (m/w/d)',
            'category' => 'strassenbauer',
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('listings.0.title', 'Ausbildung MFA (m/w/d)');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings?includeOffPath=1')
            ->assertOk()
            ->assertJsonPath('total', 2);
    }

    public function test_list_filters_by_source_kind_and_search(): void
    {
        $staff = User::factory()->staff()->create();

        Listing::factory()->forSource('azubiyo')->job()->create([
            'title' => 'Berlin Pflegefachkraft Role',
            'company' => 'Alpha Klinik',
            'city' => 'Berlin',
            'category' => 'pflegefachkraft',
        ]);
        Listing::factory()->forSource('ausbildung.de')->ausbildung()->create([
            'title' => 'Hamburg MFA Role',
            'company' => 'Beta GmbH',
            'city' => 'Hamburg',
            'category' => 'mfa',
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings?source=azubiyo')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('listings.0.source', 'azubiyo');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings?kind=ausbildung')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('listings.0.kind', 'ausbildung');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings?search=Alpha')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('listings.0.company', 'Alpha Klinik');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings?search=Hamburg')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('listings.0.city', 'Hamburg');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings?search=Pflegefachkraft')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('listings.0.title', 'Berlin Pflegefachkraft Role');
    }

    public function test_list_search_resolves_english_industry_to_pflege_listings(): void
    {
        $staff = User::factory()->staff()->create();

        $pflege = Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Ausbildung zur Pflegefachfrau (m/w/d)',
            'company' => 'Vivantes',
            'city' => 'Berlin',
            'category' => 'pflegefachkraft',
            'apply_url' => 'https://karriere.vivantes.example/apply/1',
        ]);
        Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Ausbildung MFA (m/w/d)',
            'company' => 'Praxis Nord',
            'city' => 'Hamburg',
            'category' => 'mfa',
            'apply_url' => 'https://karriere.praxis.example/apply/1',
        ]);

        $response = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings?search=nursing')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('listings.0.id', $pflege->id)
            ->assertJsonPath('listings.0.category', 'pflegefachkraft');

        $resolved = $response->json('searchResolved');
        $this->assertIsArray($resolved);
        $this->assertContains('pflegefachkraft', $resolved['familyKeys'] ?? []);
    }

    public function test_list_rejects_invalid_kind(): void
    {
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings?kind=not_a_kind')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'validation_failed');
    }

    public function test_user_role_cannot_list_listings(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/listings')
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_guest_cannot_list_listings(): void
    {
        $this->getJson('/api/v1/listings')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'invalid_credentials');
    }

    public function test_list_paginates_with_page_and_limit(): void
    {
        $staff = User::factory()->staff()->create();
        Listing::factory()->count(3)->create([
            'title' => 'Ausbildung MFA (m/w/d)',
            'category' => 'mfa',
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings?page=2&limit=2')
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('offset', 2)
            ->assertJsonPath('limit', 2)
            ->assertJsonCount(1, 'listings');
    }

    public function test_show_returns_404_for_missing_listing(): void
    {
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/listings/999999')
            ->assertNotFound();
    }
}
