<?php

namespace Tests\Unit;

use App\Support\IndustryTaxonomy;
use PHPUnit\Framework\TestCase;

class IndustryTaxonomyTest extends TestCase
{
    public function test_labels_for_family_keys_includes_synonyms_and_unknown_keys(): void
    {
        $labels = IndustryTaxonomy::labelsForFamilyKeys(['pflegefachkraft', 'custom_path']);

        $this->assertContains('pflegefachkraft', $labels);
        $this->assertContains('krankenpfleger', $labels);
        $this->assertContains('custom_path', $labels);
        $this->assertSame($labels, array_values(array_unique($labels)));
    }

    public function test_family_key_unknown_returns_normalized_label(): void
    {
        $this->assertSame('it', IndustryTaxonomy::familyKey('it'));
        $this->assertNull(IndustryTaxonomy::familyKey(null));
        $this->assertNull(IndustryTaxonomy::familyKey(''));
    }

    public function test_known_family_key_null_for_unmapped(): void
    {
        $this->assertSame('pflegefachkraft', IndustryTaxonomy::knownFamilyKey('altenpfleger'));
        $this->assertNull(IndustryTaxonomy::knownFamilyKey('it'));
        $this->assertTrue(IndustryTaxonomy::familiesCompatible('pflegefachkraft', 'pflegehelfer'));
        $this->assertFalse(IndustryTaxonomy::familiesCompatible('pflegefachkraft', 'mfa'));
        $this->assertEqualsCanonicalizing(
            ['pflegefachkraft', 'pflegeassistent', 'pflegehelfer'],
            IndustryTaxonomy::compatibleFamilyKeys(['pflegefachkraft']),
        );
    }

    public function test_intake_search_terms_are_human_suchbegriffe(): void
    {
        $terms = IndustryTaxonomy::intakeSearchTerms();

        $this->assertContains('mfa', $terms);
        $this->assertContains('koch', $terms);
        $this->assertContains('pflegefachkraft', $terms);
        $this->assertNotContains('klinik_mvz', $terms);
        $this->assertNotContains('ambulante_pflege', $terms);
        $this->assertNotContains('hotel_service', $terms);
        $this->assertSame($terms, array_values(array_unique($terms)));
    }

    public function test_known_family_keys_are_the_eight_paths(): void
    {
        $keys = IndustryTaxonomy::knownFamilyKeys();

        $this->assertContains('pflegefachkraft', $keys);
        $this->assertContains('mfa', $keys);
        $this->assertContains('elektriker', $keys);
        $this->assertCount(8, $keys);
    }

    public function test_is_on_path_listing(): void
    {
        $this->assertTrue(IndustryTaxonomy::isOnPathListing(
            'Ausbildung zur Pflegefachkraft (m/w/d)',
            null,
        ));
        $this->assertTrue(IndustryTaxonomy::isOnPathListing(null, 'mfa'));
        $this->assertFalse(IndustryTaxonomy::isOnPathListing(
            'Ausbildung zum Straßenbauer (m/w/d)',
            null,
        ));
        $this->assertFalse(IndustryTaxonomy::isOnPathListing(
            'Fachkraft für Lagerlogistik',
            'lagerlogistik',
        ));
    }

    public function test_is_on_path_listing_includes_schwerpunkt_and_board_forms(): void
    {
        $this->assertTrue(IndustryTaxonomy::isOnPathListing(
            'Ausbildung zum Hotelfachmann / zur Hotelfachfrau',
            null,
        ));
        $this->assertTrue(IndustryTaxonomy::isOnPathListing(
            'Fachkraft Küche (Ausbildung)',
            'Fachpraktiker Küche',
        ));
        $this->assertTrue(IndustryTaxonomy::isOnPathListing(
            'Küchenhilfe mit Kassiertätigkeit (50%) (m/w/d)',
            'Helfer/in - Küche',
        ));
        $this->assertTrue(IndustryTaxonomy::isOnPathListing(null, 'Koch/Köchin'));
        $this->assertTrue(IndustryTaxonomy::isOnPathListing(null, 'medizinische/r fachangestellte/r'));
        $this->assertTrue(IndustryTaxonomy::isOnPathListing(null, 'zahnmedizinische/r fachangestellte/r'));
        $this->assertTrue(IndustryTaxonomy::isOnPathListing(null, 'Klinik / MVZ'));
        $this->assertTrue(IndustryTaxonomy::isOnPathListing(
            null,
            'Elektroniker/in - energie- und gebäudetechnik',
        ));
        $this->assertTrue(IndustryTaxonomy::isOnPathListing(
            'Betreuungskraft mit PC- Grundlagen',
            'Kranken-, Altenbetreuung - Menschen mit Demenzerkrankung',
        ));
        $this->assertSame('gastronomie', IndustryTaxonomy::inferCategoryFromTitle(
            'Ausbildung zum Hotelfachmann / zur Hotelfachfrau',
        ));
        $this->assertSame('koch', IndustryTaxonomy::inferCategoryFromTitle(
            'Fachkraft Küche (Ausbildung)',
        ));
    }

    public function test_is_on_path_listing_keeps_unrelated_berufe_off_path(): void
    {
        $this->assertFalse(IndustryTaxonomy::isOnPathListing(
            'Ausbildung Kaufmann/-frau im Einzelhandel (m/w/d)',
            null,
        ));
        $this->assertFalse(IndustryTaxonomy::isOnPathListing(
            'Erzieher*in - staatlich anerkannt - Vollzeit',
            null,
        ));
        $this->assertFalse(IndustryTaxonomy::isOnPathListing(
            'Ausbildung zum Fachinformatiker (m/w/d) Systemintegration',
            null,
        ));
        $this->assertFalse(IndustryTaxonomy::isOnPathListing(
            'Ausbildung Industriemechaniker (m/w/d)',
            null,
        ));
    }
}
