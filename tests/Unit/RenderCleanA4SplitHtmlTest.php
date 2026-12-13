<?php

namespace Tests\Unit;

use App\Models\Listing;
use App\Models\Profile;
use App\Models\User;
use App\Services\Docs\RenderCleanA4SplitHtml;
use App\Services\Docs\ResolveApplicantPhotoDataUri;
use PHPUnit\Framework\TestCase;

class RenderCleanA4SplitHtmlTest extends TestCase
{
    public function test_cv_html_uses_clean_a4_split_chrome_and_profile_fields(): void
    {
        $user = new User(['name' => 'Lena Hoffmann', 'email' => 'lena@example.test']);
        $profile = new Profile([
            'preferred_occupation' => 'Full-Stack Entwicklerin',
            'city' => 'Berlin',
            'province' => 'Berlin',
            'industry' => 'IT',
            'experiences' => [
                [
                    'title' => 'Senior Engineer',
                    'organization' => 'Nordwerk',
                    'location' => 'Berlin',
                    'start' => '2022',
                    'current' => true,
                    'description' => 'Pipeline und Ops.',
                ],
                [
                    'title' => 'Engineer',
                    'organization' => 'Klarform',
                    'location' => 'Hamburg',
                    'start' => '2019',
                    'end' => '2022',
                    'description' => 'APIs.',
                ],
                [
                    'title' => 'Junior',
                    'organization' => 'Freelance',
                    'location' => 'Remote',
                    'start' => '2017',
                    'end' => '2019',
                ],
            ],
            'education_entries' => [
                [
                    'program' => 'B.Sc. Informatik',
                    'institution' => 'TU Berlin',
                    'start' => '2013',
                    'end' => '2017',
                ],
            ],
            'skills' => [
                ['name' => 'Laravel', 'level' => 'sehr gut'],
                ['name' => 'PHP', 'level' => 'gut'],
            ],
            'languages' => [
                ['language' => 'Deutsch', 'level' => 'C1'],
            ],
        ]);

        $html = (new RenderCleanA4SplitHtml)->cv($user, $profile, 'Motivierte Bewerberin mit Fokus auf Ops.');

        $this->assertStringContainsString('Lena Hoffmann', $html);
        $this->assertStringContainsString('Full-Stack Entwicklerin', $html);
        $this->assertStringContainsString('Nordwerk', $html);
        $this->assertStringContainsString('class="pipe"', $html);
        $this->assertStringContainsString('Ausbildung', $html);
        $this->assertStringContainsString('Technische Kenntnisse', $html);
        $this->assertStringContainsString('Laravel (sehr gut)', $html);
        $this->assertStringContainsString('footer-bar', $html);
        $this->assertStringContainsString('#C9A227', $html);
        $this->assertStringNotContainsString('<h1>Lebenslauf</h1>', $html);
        // Profile preference city/province are temporarily unused in contact chrome.
        $this->assertStringNotContainsString('Berlin, Berlin', $html);
    }

    public function test_cover_html_includes_recipient_and_body(): void
    {
        $user = new User(['name' => 'Lena Hoffmann', 'email' => 'lena@example.test']);
        $profile = new Profile([
            'preferred_occupation' => 'Full-Stack Entwicklerin',
            'city' => 'Berlin',
        ]);
        $listing = new Listing([
            'title' => 'Software Engineer',
            'company' => 'Joinera GmbH',
        ]);

        $html = (new RenderCleanA4SplitHtml)->cover(
            $user,
            $profile,
            "Sehr geehrte Damen und Herren,\n\nmit Interesse bewerbe ich mich.",
            $listing,
        );

        $this->assertStringContainsString('Joinera GmbH', $html);
        $this->assertStringContainsString('Bewerbung als Software Engineer', $html);
        $this->assertStringContainsString('mit Interesse bewerbe ich mich.', $html);
        $this->assertStringContainsString('footer-bar', $html);
        $this->assertStringNotContainsString('<h1>Anschreiben</h1>', $html);
    }

    public function test_cv_maps_industry_slugs_dedupes_languages_and_formats_dates(): void
    {
        $user = new User(['name' => 'Mehrnaz Kouhgard', 'email' => 'mk@example.test']);
        $profile = new Profile([
            'preferred_occupation' => 'Pflegefachkraft',
            'desired_path_types' => ['ausbildung'],
            'industry' => [
                'krankenhaus',
                'altenpflege',
                'ambulante_pflege',
                'assistenz_krankenhaus',
                'assistenz_altenpflege',
                'assistenz_ambulant',
            ],
            'experiences' => [
                [
                    'title' => 'Pflegefachkraft',
                    'organization' => 'Zahnarztpraxis',
                    'location' => 'Ahvaz, Iran',
                    'start' => '2017-01-01',
                    'current' => true,
                    'description' => 'Assistenz.',
                ],
            ],
            'languages' => [
                ['language' => 'Persisch', 'level' => 'native'],
                ['language' => 'Deutsch', 'level' => 'B2'],
                ['language' => 'Englisch', 'level' => 'B1'],
                ['language' => 'German', 'level' => 'B2'],
            ],
        ]);

        $html = (new RenderCleanA4SplitHtml)->cv($user, $profile, 'Über mich Text.');

        $this->assertStringContainsString('Krankenhaus', $html);
        $this->assertStringContainsString('Ambulante Pflege', $html);
        $this->assertStringContainsString('Altenpflege', $html);
        $this->assertStringContainsString('Ausbildung', $html);
        $this->assertStringContainsString('01.2017 – heute', $html);
        $this->assertStringContainsString('Deutsch (B2)', $html);
        $this->assertStringNotContainsString('ambulante_pflege', $html);
        $this->assertStringNotContainsString('assistenz_krankenhaus', $html);
        $this->assertStringNotContainsString('German (B2)', $html);
        $this->assertSame(1, substr_count($html, 'Deutsch (B2)'));
        $this->assertStringContainsString('page-break-inside: auto', $html);
        $this->assertStringContainsString('class="cols"', $html);
    }

    public function test_cv_and_cover_embed_photo_when_resolver_returns_data_uri(): void
    {
        $user = new User(['name' => 'Lena Hoffmann', 'email' => 'lena@example.test']);
        $profile = new Profile(['preferred_occupation' => 'Engineerin']);
        $listing = new Listing(['title' => 'Engineer', 'company' => 'Joinera']);

        $photoUri = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        $resolver = $this->createMock(ResolveApplicantPhotoDataUri::class);
        $resolver->method('handle')->willReturn($photoUri);

        $renderer = new RenderCleanA4SplitHtml($resolver);

        $cv = $renderer->cv($user, $profile, 'About.');
        $cover = $renderer->cover($user, $profile, 'Cover body.', $listing);
        $cvBody = $renderer->cvBody($user, $profile, "Über mich\n\nText.");

        foreach ([$cv, $cover, $cvBody] as $html) {
            $this->assertStringContainsString('class="avatar-photo-wrap"', $html);
            $this->assertStringContainsString('class="avatar-photo"', $html);
            $this->assertStringContainsString('overflow: hidden', $html);
            $this->assertStringContainsString($photoUri, $html);
            $this->assertStringNotContainsString('class="avatar">LH</div>', $html);
        }
    }
}
