<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

// The model only needs October's base Model class here, not the app.
if (!class_exists('Model')) {
    class_alias(\October\Rain\Database\Model::class, 'Model');
}
require_once __DIR__ . '/../../classes/WeatherService.php';
require_once __DIR__ . '/../../models/Resort.php';

/**
 * Region pages (/resorts/northeast) group states (Resort::REGIONS).
 */
class RegionsTest extends TestCase
{
    public function testEveryStateIsInExactlyOneRegion()
    {
        $counts = array_count_values(array_merge(...array_column(Resort::REGIONS, 'codes')));
        foreach (array_keys(Resort::SUBDIVISION_NAMES) as $code) {
            $this->assertSame(1, $counts[$code] ?? 0, "{$code} must be in exactly one region");
        }
        // And regions name only states the site knows.
        $this->assertSame([], array_values(array_diff(array_keys($counts), array_keys(Resort::SUBDIVISION_NAMES))));
    }

    public function testEverySeededResortHasARegion()
    {
        $seeds = array_merge(...array_map(fn ($f) => json_decode(file_get_contents($f), true), glob(__DIR__ . '/../../updates/seeds/resorts*.json')));
        $states = array_unique(array_column($seeds, 'state'));
        $this->assertNotEmpty($states);
        foreach ($states as $code) {
            $this->assertNotNull(Resort::regionOf($code), "{$code} has no region");
        }
    }

    public function testProvincesAreCanadianAndDontShareCodesWithStates()
    {
        $this->assertSame([], array_values(array_intersect(array_keys(Resort::STATE_NAMES), array_keys(Resort::PROVINCE_NAMES))));
        $this->assertSame('CA', Resort::countryOf('BC'));
        $this->assertSame('US', Resort::countryOf('VT'));
        $this->assertSame('canada', Resort::regionOf('QC'));
        $this->assertSame('british-columbia', Resort::stateSlug('BC'));
        $this->assertSame('QC', Resort::stateCodeForSlug('quebec'));
        $this->assertSame('Newfoundland and Labrador', Resort::statesName(['NL']));
    }

    public function testCountryCodes()
    {
        $this->assertContains('VT', Resort::countryCodes('US'));
        $this->assertNotContains('BC', Resort::countryCodes('US'));
        $this->assertSame(array_keys(Resort::PROVINCE_NAMES), Resort::countryCodes('ca'));
        $this->assertCount(count(Resort::SUBDIVISION_NAMES), Resort::countryCodes(null));
    }

    public function testRegionLookups()
    {
        $this->assertSame('northeast', Resort::regionOf('VT'));
        $this->assertSame('rocky-mountains', Resort::regionOf('CO'));
        $this->assertNull(Resort::regionOf('XX'));
        $this->assertSame('Northeast', Resort::regionForSlug('northeast')['name']);
        $this->assertSame('northeast', Resort::regionForSlug('northeast')['slug']);
        $this->assertNull(Resort::regionForSlug('vermont'));
    }

    public function testRegionSlugsDontClashWithStatesOrResorts()
    {
        $slugs = array_keys(Resort::REGIONS);
        $states = array_map([Resort::class, 'stateSlug'], array_keys(Resort::SUBDIVISION_NAMES));
        $resorts = array_column(array_merge(...array_map(fn ($f) => json_decode(file_get_contents($f), true), glob(__DIR__ . '/../../updates/seeds/resorts*.json'))), 'slug');
        $this->assertSame([], array_values(array_intersect($slugs, $states)));
        $this->assertSame([], array_values(array_intersect($slugs, $resorts)));
    }
}
