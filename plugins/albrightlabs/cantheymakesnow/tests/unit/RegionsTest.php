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
        foreach (array_keys(Resort::STATE_NAMES) as $code) {
            $this->assertSame(1, $counts[$code] ?? 0, "{$code} must be in exactly one region");
        }
        // And regions name only states the site knows.
        $this->assertSame([], array_values(array_diff(array_keys($counts), array_keys(Resort::STATE_NAMES))));
    }

    public function testEverySeededResortHasARegion()
    {
        $states = array_unique(array_column(json_decode(file_get_contents(__DIR__ . '/../../updates/seeds/resorts.json'), true), 'state'));
        $this->assertNotEmpty($states);
        foreach ($states as $code) {
            $this->assertNotNull(Resort::regionOf($code), "{$code} has no region");
        }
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
        $states = array_map([Resort::class, 'stateSlug'], array_keys(Resort::STATE_NAMES));
        $resorts = array_column(json_decode(file_get_contents(__DIR__ . '/../../updates/seeds/resorts.json'), true), 'slug');
        $this->assertSame([], array_values(array_intersect($slugs, $states)));
        $this->assertSame([], array_values(array_intersect($slugs, $resorts)));
    }
}
