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
        // Canada, Japan, France and Italy hold smaller regions; those, and the rest, share no state. (The
        // Alps are across four countries.)
        $parents = array_unique(array_filter(array_column(Resort::REGIONS, 'parent')));
        $this->assertEqualsCanonicalizing(['canada', 'japan', 'france', 'italy'], $parents);
        $bottom = array_diff_key(Resort::REGIONS, array_flip($parents), ['alps' => 1]);
        $counts = array_count_values(array_merge(...array_column($bottom, 'codes')));
        foreach (array_keys(Resort::SUBDIVISION_NAMES) as $code) {
            // Hokkaido is a region by itself, right under Japan.
            $this->assertSame($code === 'HK' ? 0 : 1, $counts[$code] ?? 0, "{$code} must be in exactly one region");
        }
        foreach ($bottom as $slug => $region) {
            if (isset($region['parent'])) {
                $this->assertSame([], array_values(array_diff($region['codes'], Resort::REGIONS[$region['parent']]['codes'])), "{$slug} is inside its parent");
            }
        }
        $counts = array_count_values(array_merge(...array_column(Resort::REGIONS, 'codes')));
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
        $this->assertSame('eastern-canada', Resort::regionOf('QC'));
        $this->assertSame(['canada', 'eastern-canada'], Resort::regionsOf('QC'));
        $this->assertSame('british-columbia', Resort::stateSlug('BC'));
        $this->assertSame('QC', Resort::stateCodeForSlug('quebec'));
        $this->assertSame('Newfoundland and Labrador', Resort::statesName(['NL']));
    }

    public function testCountryCodes()
    {
        $this->assertContains('VT', Resort::countryCodes('US'));
        $this->assertNotContains('BC', Resort::countryCodes('US'));
        $this->assertSame(array_keys(Resort::PROVINCE_NAMES), Resort::countryCodes('ca'));
        // No country chosen: North America (the switch's default); 'ALL' for everything.
        $this->assertCount(count(Resort::STATE_NAMES) + count(Resort::PROVINCE_NAMES), Resort::countryCodes(null));
        $this->assertNotContains('HK', Resort::countryCodes(null));
        $this->assertCount(count(Resort::SUBDIVISION_NAMES), Resort::countryCodes('ALL'));
        $this->assertSame(array_keys(Resort::PREFECTURE_NAMES), Resort::countryCodes('JP'));
    }

    public function testJapan()
    {
        // Prefecture codes clash with no state or province (nor a US state we don't list).
        $this->assertEmpty(array_intersect_key(Resort::PREFECTURE_NAMES, Resort::STATE_NAMES + Resort::PROVINCE_NAMES));
        $this->assertEmpty(array_intersect(array_keys(Resort::PREFECTURE_NAMES), ['AL', 'AR', 'AS', 'DC', 'DE', 'FL', 'GA', 'GU', 'HI', 'KS', 'KY', 'LA', 'MP', 'MS', 'NE', 'OK', 'PR', 'RI', 'SC', 'TX', 'VI', 'NT', 'NU', 'PE']));
        $this->assertSame(['JP', 'CA', 'US'], [Resort::countryOf('HK'), Resort::countryOf('BC'), Resort::countryOf('VT')]);
        $this->assertSame(['Hokkaido', 'VT'], [Resort::stateLabel('HK'), Resort::stateLabel('VT')]);
        $this->assertSame(['japan', 'chubu'], Resort::regionsOf('NA'));
        $this->assertSame(['japan'], Resort::regionsOf('HK'), 'Hokkaido sits right under Japan');
        $this->assertSame('hokkaido', Resort::stateSlug('HK'));
        $this->assertSame([0, 1, 2], [Resort::countryRank('US'), Resort::countryRank('CA'), Resort::countryRank('jp')]);
        $this->assertSame(['Hyogo', 'JP', 'western-japan'], [Resort::stateLabel('HY'), Resort::countryOf('HY'), Resort::regionOf('HY')]);
    }

    public function testAustraliaAndNewZealand()
    {
        // Every code belongs to one country only, and none is a US or Canadian code we don't list.
        $all = array_merge(...array_map('array_keys', array_values(Resort::COUNTRY_SUBDIVISIONS)));
        $this->assertSame(count($all), count(array_unique($all)));
        $this->assertCount(count(Resort::SUBDIVISION_NAMES), $all);
        $this->assertEmpty(array_intersect(array_keys(Resort::AU_STATE_NAMES + Resort::NZ_REGION_NAMES), ['AL', 'AR', 'AS', 'DC', 'DE', 'FL', 'GA', 'GU', 'HI', 'KS', 'KY', 'LA', 'MP', 'MS', 'NE', 'OK', 'PR', 'RI', 'SC', 'TX', 'VI', 'NT', 'NU', 'PE']));
        $this->assertSame(['AU', 'NZ', 'US'], [Resort::countryOf('NW'), Resort::countryOf('OT'), Resort::countryOf('XX')]);
        $this->assertSame(['NSW', 'Otago', 'New South Wales'], [Resort::stateLabel('NW'), Resort::stateLabel('OT'), Resort::SUBDIVISION_NAMES['NW']]);
        $this->assertSame(['australia', 'new-zealand'], [Resort::regionOf('VC'), Resort::regionOf('CB')]);
        $this->assertSame(array_keys(Resort::AU_STATE_NAMES + Resort::NZ_REGION_NAMES), Resort::countryCodes('anz'));
        $this->assertNotContains('NW', Resort::countryCodes(null));
        $this->assertSame([3, 4], [Resort::countryRank('AU'), Resort::countryRank('NZ')]);
        $this->assertSame('new-south-wales', Resort::stateSlug('NW'));
    }

    public function testCodesFromOpenSkiMap()
    {
        $this->assertSame(['VT', 'QC', 'NA', 'TS', 'TM', 'JP-08'], array_map([Resort::class, 'codeFromIso'], ['US-VT', 'CA-QC', 'JP-20', 'AU-TAS', 'NZ-TAS', 'JP-08']));
        foreach (Resort::ISO_CODES as $iso => $code) {
            $this->assertSame(substr($iso, 0, 2), Resort::countryOf($code), $iso);
        }
        // Every prefecture, Australian state and New Zealand region we have is there once.
        $this->assertEqualsCanonicalizing(array_merge(Resort::countryCodes('JP'), Resort::countryCodes('ANZ')), array_values(Resort::ISO_CODES));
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

    public function testEurope()
    {
        // Every code in one country, in that country's page, and (France, Italy) in one part of it.
        foreach (['AT' => 'austria', 'CH' => 'switzerland', 'FR' => 'france', 'IT' => 'italy'] as $cc => $slug) {
            $codes = array_keys(Resort::COUNTRY_SUBDIVISIONS[$cc]);
            $this->assertEqualsCanonicalizing($codes, Resort::REGIONS[$slug]['codes'], $slug);
            $this->assertSame([], array_filter($codes, fn ($c) => Resort::countryOf($c) !== $cc || !str_starts_with($c, "{$cc}-")));
            $parts = array_filter(Resort::REGIONS, fn ($r) => ($r['parent'] ?? null) === $slug);
            if ($parts) {
                $this->assertEqualsCanonicalizing($codes, array_merge(...array_values(array_column($parts, 'codes'))), "{$slug}'s parts");
            }
        }
        $this->assertSame([], array_diff(Resort::REGIONS['alps']['codes'], Resort::countryCodes('EU')));
        $this->assertSame(['Tyrol', 'Graubünden', 'Haute-Savoie', 'South Tyrol'], array_map([Resort::class, 'stateLabel'], ['AT-7', 'CH-GR', 'FR-74', 'IT-BZ']));
        $this->assertSame(['graubunden', 'st-gallen', 'jura', 'canton-of-jura', 'haute-savoie'], array_map([Resort::class, 'stateSlug'], ['CH-GR', 'CH-SG', 'FR-39', 'CH-JU', 'FR-74']));
        // Italian provinces belong to their region; Bolzano and Trento stay.
        $this->assertSame(['IT-34', 'IT-21', 'IT-BZ', 'AT-7', 'FR-73'], array_map([Resort::class, 'codeFromIso'], ['IT-BL', 'IT-TO', 'IT-BZ', 'AT-7', 'FR-73']));
        $this->assertSame(['alps', 'france', 'french-alps'], Resort::regionsOf('FR-74'));
        $this->assertSame(['france', 'pyrenees'], Resort::regionsOf('FR-65'));
        // The switch's default stays North America.
        $this->assertSame([], array_intersect(Resort::countryCodes(null), Resort::countryCodes('EU')));
    }

    public function testEuropesHolidaysMoneyAndWeather()
    {
        $on = fn (string $day, string $code) => \AlbrightLabs\CanTheyMakeSnow\Classes\Holidays::on($day, $code);
        $this->assertSame(['Christmas and New Year', 'Christmas and New Year', null, 'Christmas and New Year', null], [$on('2026-12-28', 'CH-VS'), $on('2027-01-05', 'AT-7'), $on('2027-01-05', 'CH-VS'), $on('2026-12-21', 'FR-73'), $on('2026-12-21', 'IT-BZ')]);
        $this->assertSame(['February school holidays', null, 'February school holidays', null], [$on('2027-02-03', 'AT-5'), $on('2027-02-03', 'FR-74'), $on('2027-03-05', 'FR-05'), $on('2027-03-05', 'IT-23')]);
        $this->assertSame(['Easter weekend', 'the December 8 holiday', null], [$on('2027-03-29', 'IT-25'), $on('2027-12-08', 'AT-8'), $on('2027-12-08', 'CH-BE')]);
        $this->assertSame(['€412', 'CHF 389'], [\AlbrightLabs\CanTheyMakeSnow\Classes\Units::money(412, 'EUR'), \AlbrightLabs\CanTheyMakeSnow\Classes\Units::money(389, 'CHF')]);
        // Zermatt, Chamonix, Corsica's Asco and Etna are Open-Meteo's; Vermont isn't.
        $box = fn (float $lat, float $lon) => \AlbrightLabs\CanTheyMakeSnow\Classes\SnowReport::inOpenMeteoBox($lat, $lon);
        $this->assertSame([true, true, true, true, false], [$box(46.02, 7.75), $box(45.92, 6.87), $box(42.4, 8.92), $box(37.75, 15.0), $box(44.3, -72.7)]);
    }

    /** site.js names Europe's regions beside resorts, and the menu offers every choice its styles know. */
    public function testTheScriptAndStylesKnowEveryChoice()
    {
        $js = file_get_contents(__DIR__ . '/../../../../../themes/site/assets/js/site.js');
        preg_match("/var EUROPE = \{(.*?)\n    \};/s", $js, $m);
        preg_match_all("/'([A-Z]{2}-\w+)': (?:'([^']*)'|\"([^\"]*)\")/u", $m[1], $names, PREG_SET_ORDER);
        $this->assertSame(\AlbrightLabs\CanTheyMakeSnow\Classes\Europe::ALL, array_column(array_map(fn ($n) => [$n[1], $n[2] !== '' ? $n[2] : $n[3]], $names), 1, 0));
        $css = file_get_contents(__DIR__ . '/../../../../../themes/site/assets/css/custom.css');
        $menu = array_merge(...array_values(\AlbrightLabs\CanTheyMakeSnow\Classes\Scopes::MENU));
        $this->assertEqualsCanonicalizing(array_keys(\AlbrightLabs\CanTheyMakeSnow\Classes\Scopes::ALL), $menu);
        foreach (array_diff($menu, ['both']) as $key) {
            $this->assertStringContainsString(":root:not([data-country=\"{$key}\"]) [data-scope=\"{$key}\"]", $css);
            $this->assertStringContainsString(":root[data-country=\"{$key}\"] [data-cc]", $css);
            $this->assertStringContainsString("'{$key}'", substr($js, strpos($js, 'var CHOICES'), 120));
        }
    }
}
