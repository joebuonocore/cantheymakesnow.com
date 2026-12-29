<?php namespace AlbrightLabs\CanTheyMakeSnow\Tests\Unit;

use Carbon\Carbon;
use PluginTestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHub;
use AlbrightLabs\CanTheyMakeSnow\Classes\RunSnowmaking;
use AlbrightLabs\CanTheyMakeSnow\Classes\Terrain;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeatherService;

class ResortHubTest extends PluginTestCase
{
    public function testNamesMatchWithoutTheFiller()
    {
        $this->assertSame(1.0, ResortHub::nameSimilarity('Killington Resort', 'Killington'));
        $this->assertSame(1.0, ResortHub::nameSimilarity('Mont Edouard', 'Station de ski Mont-Édouard'));
        $this->assertSame(0.0, ResortHub::nameSimilarity('Shawnee Peak', 'Pleasant Mountain'));
        $this->assertSame(0.5, ResortHub::nameSimilarity('Nubs Nob', "Nub's Nob"));
    }

    public function testASkiAreaIsPickedByNameThenByBeingAroundTheResort()
    {
        $square = fn (float $lat, float $lon, float $d) => ['rings' => [[[$lon - $d, $lat - $d], [$lon + $d, $lat - $d], [$lon + $d, $lat + $d], [$lon - $d, $lat + $d], [$lon - $d, $lat - $d]]], 'points' => [[$lon - $d, $lat - $d], [$lon + $d, $lat + $d]]];
        $resort = ['name' => 'Big Peak Resort', 'lat' => 44.0, 'lon' => -72.0, 'summit_lat' => null, 'summit_lon' => null];
        $areas = [
            ['id' => 'a', 'name' => 'Neighbour Hill', 'shape' => $square(44.0, -72.0, 0.01)],
            ['id' => 'b', 'name' => 'Big Peak', 'shape' => $square(44.015, -72.0, 0.005)],
            ['id' => 'c', 'name' => 'Big Peak Far', 'shape' => $square(45.0, -72.0, 0.01)],
        ];
        // A shared name beats containing the resort; too far never counts.
        $this->assertSame('b', ResortHub::pick($resort, $areas)['id']);
        $this->assertSame('a', ResortHub::pick($resort, [$areas[0], $areas[2]])['id']);
        $this->assertNull(ResortHub::pick($resort, [$areas[2]]));
        // Another name more than a kilometre away is a neighbour, not this resort.
        $this->assertNull(ResortHub::pick($resort, [['id' => 'd', 'name' => 'Other Place', 'shape' => $square(44.02, -72.0, 0.002)]]));
    }

    public function testFactsAndTheProfileReadPlainly()
    {
        $facts = ResortHub::skiAreaFacts([
            'id' => 'osm-1', 'wikidataID' => 'Q1', 'websites' => ['https://bigpeak.example'],
            'sources' => [['type' => 'skimap.org', 'id' => 42], ['type' => 'openstreetmap', 'id' => 'way/1']],
            'statistics' => [
                'maxElevation' => 1000, 'minElevation' => 500,
                'runs' => ['byActivity' => ['downhill' => ['byDifficulty' => ['easy' => ['count' => 3, 'lengthInKm' => 2], 'advanced' => ['count' => 2, 'lengthInKm' => 1.2]]]]],
                'lifts' => ['byType' => ['chair_lift' => ['count' => 2], 't-bar' => ['count' => 1]]],
            ],
        ]);
        $this->assertSame(['openskimap' => 'osm-1', 'skimap' => '42', 'osm' => 'way/1', 'wikidata' => 'Q1'], $facts['ids']);
        $this->assertSame(3281, $facts['stats']['topFt']);
        $profile = ResortHub::profileFor($facts['ids'], [
            'stats' => $facts['stats'], 'website' => $facts['website'], 'skiArea' => ['checked' => '2026-12-19'],
            'wikidata' => ['id' => 'Q1', 'opened' => 1958, 'operator' => ['Powdr'], 'owner' => ['Powdr', 'Someone'], 'wikipedia' => 'https://en.wikipedia.org/wiki/Big_Peak', 'checked' => '2026-12-19'],
        ]);
        $this->assertSame([['Opened', '1958'], ['Operated by', 'Powdr'], ['Owned by', 'Someone']], $profile['facts']);
        $this->assertSame(['total' => 5, 'byLength' => false, 'miles' => 1.99, 'byRating' => [
            ['key' => 'easy', 'label' => 'Beginner', 'symbol' => '●', 'n' => 3, 'share' => 60],
            ['key' => 'advanced', 'label' => 'Advanced', 'symbol' => '◆', 'n' => 2, 'share' => 40],
        ]], $profile['trails']);
        $this->assertSame(['total' => 3, 'byType' => [['key' => 'chair', 'label' => 'chairlifts', 'n' => 2], ['key' => 'surface', 'label' => 'surface lift', 'n' => 1]]], $profile['lifts']);
        $this->assertSame(['Official website', 'Trail maps through the years', 'Wikipedia'], array_column($profile['links'], 0));
        $this->assertSame('https://skimap.org/skiareas/view/42', $profile['links'][1][1]);
        $this->assertSame('OpenStreetMap (via OpenSkiMap), Wikidata and Skimap.org', $profile['sources']);
        $this->assertNull(ResortHub::profileFor([], []));
    }

    public function testLinesAreSimplifiedAndRunsKeptCompact()
    {
        // A straight line with a tiny wiggle keeps only its ends; a real bend stays.
        $line = [[-72.0, 44.0, 500], [-71.999, 44.00001, 490], [-71.998, 44.0, 480]];
        $this->assertCount(2, ResortHub::simplify($line));
        $bend = [[-72.0, 44.0], [-71.999, 44.001], [-71.998, 44.0]];
        $this->assertCount(3, ResortHub::simplify($bend));

        $run = Terrain::run(['geometry' => ['type' => 'LineString', 'coordinates' => $bend], 'properties' => ['name' => 'Fall Line', 'difficulty' => 'extreme', 'uses' => ['downhill'], 'snowmaking' => true]]);
        $this->assertSame(['n' => 'Fall Line', 'd' => 'expert', 's' => true], array_diff_key($run, ['l' => 1]));
        $this->assertSame([-71.999, 44.001, null], $run['l'][0][1]);
        $park = Terrain::run(['geometry' => ['type' => 'LineString', 'coordinates' => $bend], 'properties' => ['uses' => ['snow_park']]]);
        $this->assertSame('park', $park['d']);
        $this->assertNull(Terrain::lift(['geometry' => ['type' => 'Point', 'coordinates' => [0, 0]], 'properties' => []]));
    }

    public function testTonightsWetBulbForRuns()
    {
        // At 3 PM Eastern, tonight is 6 PM to 8 AM; after midnight, now to 8 AM.
        [$from, $to] = RunSnowmaking::night(Carbon::parse('2026-12-19 20:00', 'UTC'), 'America/New_York');
        $this->assertSame(['2026-12-19 18:00', '2026-12-20 08:00'], [$from->format('Y-m-d H:i'), $to->format('Y-m-d H:i')]);
        [$from] = RunSnowmaking::night(Carbon::parse('2026-12-20 07:30', 'UTC'), 'America/New_York');
        $this->assertSame('2026-12-20 02:30', $from->format('Y-m-d H:i'));
        $this->assertSame(-3.0, RunSnowmaking::wetBulbAt(1500, 1000, -2.0, 2000, -4.0));

        $hours = fn (float $wb) => array_map(fn ($h) => ['time' => Carbon::parse('2026-12-19 23:00', 'UTC')->addHours($h), 'wetBulbC' => $wb], range(0, 8));
        $profile = RunSnowmaking::profile([
            'base' => ['hourly' => $hours(-1.0), 'gridElevationFt' => 1000],
            'summit' => ['hourly' => $hours(-5.0), 'gridElevationFt' => 3000],
        ], 'America/New_York', Carbon::parse('2026-12-19 22:00', 'UTC'), new WeatherService());
        $this->assertSame([1000, 3000], [$profile['lowFt'], $profile['highFt']]);
        $this->assertSame(['t' => '6 PM', 'low' => -1.0, 'high' => -5.0], $profile['hours'][0]);
        $this->assertCount(9, $profile['hours']);
        $this->assertFalse($profile['estimated']);
    }

    public function testStatusFeedsAreNormalised()
    {
        $this->assertSame('open', LiftStatus::normalise('open_ski_ride_school_only'));
        $this->assertSame('season', LiftStatus::normalise('closed_for_season'));
        $this->assertSame('scheduled', LiftStatus::normalise('Expected'));
        $this->assertSame('closed', LiftStatus::normalise('work_in_progress'));
        $this->assertSame('expert', LiftStatus::difficulty('DoubleBlackDiamond'));
        $this->assertSame('advanced', LiftStatus::difficulty('BlueBlackSquare'));
        $this->assertSame('intermediate', LiftStatus::difficulty('more_difficult'));
        $this->assertSame('park', LiftStatus::difficulty('terrain-park'));

        $mtn = LiftStatus::mtnpowder([['MountainAreas' => [['Name' => 'Main', 'Lifts' => [['Name' => 'Chair 1', 'StatusEnglish' => 'open', 'LiftType' => 'Quad', 'UpdateDate' => '2026-12-19T08:15:00-0800']],
            'Trails' => [['Name' => 'Run A', 'StatusEnglish' => 'closed', 'TrailIcon' => 'GreenCircle', 'UpdateDate' => '2026-12-19T09:00:00-08:00']]]]]]);
        $this->assertSame([['n' => 'Chair 1', 's' => 'open', 't' => 'Quad', 'a' => 'Main']], $mtn['lifts']);
        $this->assertSame('easy', $mtn['trails'][0]['d']);
        $this->assertSame('2026-12-19 17:00', $mtn['reportedAt']->format('Y-m-d H:i'));

        $boyne = LiftStatus::boyne([['name' => 'Gondola', 'statusIcon' => 'scheduled', 'type' => 'Gondola']], [['name' => 'Bunny', 'statusIcon' => 'open', 'difficultyIcon' => 'beginner']]);
        $this->assertSame([[0, 1], [1, 1]], [LiftStatus::counts($boyne['lifts']), LiftStatus::counts($boyne['trails'])]);

        $powdr = LiftStatus::powdr([['name' => 'Lift', 'status' => 'open', 'updated' => 1797600000]], [
            ['name' => 'Summer', 'status' => 'open', 'season' => 'summer', 'type' => 'alpine_trail'],
            ['name' => 'Park', 'status' => 'open', 'season' => 'winter', 'type' => 'terrain_park_trail'],
            ['name' => 'Nordic', 'status' => 'open', 'season' => 'winter', 'type' => 'cross_country_trail'],
        ]);
        $this->assertSame(['Park'], array_column($powdr['trails'], 'n'));
        $this->assertSame('park', $powdr['trails'][0]['d']);

        $aspen = LiftStatus::aspen(['liftStatuses' => [['liftName' => 'Silver Queen', 'status' => 'Open']]], ['areas' => [['name' => 'Top', 'trails' => [['name' => 'Ruthie', 'isOpen' => false, 'difficulty' => 'expert']]]]]);
        $this->assertSame([[1, 1], [0, 1]], [LiftStatus::counts($aspen['lifts']), LiftStatus::counts($aspen['trails'])]);

        $this->assertSame('2026-27', LiftStatus::season(Carbon::parse('2027-02-01')));
        $this->assertSame('2027-28', LiftStatus::season(Carbon::parse('2027-07-01')));
    }

    public function testSingleResortStatusFeeds()
    {
        $this->assertSame('advanced', LiftStatus::difficulty('DOUBLE_BLUE_SQUARE'));
        $this->assertSame('expert', LiftStatus::difficulty('DOUBLE_BLACK_DIAMOND'));
        $this->assertSame('scheduled', LiftStatus::normalise('FORECAST'));

        $jackson = LiftStatus::jackson(['lastModified' => '2026-12-19T08:00:00-07:00',
            'lifts' => ['1' => ['name' => 'Teton Quad', 'openingStatus' => 'OPEN', 'liftType' => 'DETACHABLE_CHAIRLIFT']],
            'trails' => ['2' => ['name' => 'Nez Perce', 'openingStatus' => 'CLOSED', 'trailLevel' => 'DOUBLE_BLUE_SQUARE', 'trailType' => 'DOWNHILL_SKIING'],
                '3' => ['name' => 'Nordic Loop', 'openingStatus' => 'OPEN', 'trailType' => 'CROSS_COUNTRY']]]);
        $this->assertSame([[1, 1], [0, 1]], [LiftStatus::counts($jackson['lifts']), LiftStatus::counts($jackson['trails'])]);
        $this->assertSame('2026-12-19 15:00', $jackson['reportedAt']->format('Y-m-d H:i'));

        // propSNOW: stray commas, and statuses as a list.
        $bolton = LiftStatus::propsnow('{"report": {"updated": "2026-12-19T06:51:00-05:00", "facilities": {"lifts": [ , {"name": "Mid Mountain", "type": "Double", "statuses": ["Open"]}, ], "trails": [{"name": "Abenaki", "difficulty": "easiest", "statuses": ["Groomed", "Open"]}, {"name": "Old", "excluded": true, "statuses": ["Open"]},]}}}');
        $this->assertSame([[1, 1], [1, 1]], [LiftStatus::counts($bolton['lifts']), LiftStatus::counts($bolton['trails'])]);
        $this->assertSame('easy', $bolton['trails'][0]['d']);

        $shawnee = LiftStatus::shawnee(['addtl' => ['lifts' => ['b' => ['friendly' => 'B. Arrowhead', 'open' => true]], 'trails' => ['hard' => ['x' => ['friendly' => 'Tomahawk', 'open' => false]]]]]);
        $this->assertSame([['n' => 'Tomahawk', 's' => 'closed', 'd' => 'advanced', 'a' => null]], $shawnee['trails']);

        $alta = LiftStatus::alta('<script>window.Alta = {"liftStatus":{"lifts":[{"name":"Sunnyside","open":true,"runs":[{"name":"Crooked Mile","open":true,"difficulty":"green"}]}]}};</script>');
        $this->assertSame([[1, 1], [1, 1]], [LiftStatus::counts($alta['lifts']), LiftStatus::counts($alta['trails'])]);

        $bogus = LiftStatus::bogus("<x-filterable-lift-trail-status data-data='" . htmlspecialchars('{"lifts":[{"title":"Deer Point Express","openingStatus":"OPEN","trails":[{"title":"Claim Jumper","openingStatus":"CLOSED","trailType":"DOWNHILL_SKIING","trailLevel":"BLUE_SQUARE"}]}]}', ENT_QUOTES) . "'>");
        $this->assertSame([[1, 1], [0, 1]], [LiftStatus::counts($bogus['lifts']), LiftStatus::counts($bogus['trails'])]);

        $killington = LiftStatus::killington('<div data-lift-status="open" data-lift-type="Quad"><div class="lift-name"><span class="lift-type"><svg><path/></svg></span>North Ridge Quad</div></div><h3>Trails</h3><div data-type="alpine_trail" data-difficulty="black" data-trail-status="closed"><span class="trail-name">Powerline</span></div>');
        $this->assertSame([['n' => 'North Ridge Quad', 's' => 'open', 't' => null, 'a' => null]], $killington['lifts']);
        $this->assertSame([['n' => 'Powerline', 's' => 'closed', 'd' => 'advanced', 'a' => null]], $killington['trails']);

        $whistler = LiftStatus::whistler('<?xml version="1.0"?><Lifts updated="12/19/2026 9:51:30 AM"><Lift mountain="Blackcomb" name="7TH HEAVEN EXPRESS" status="OPEN" /></Lifts>');
        $this->assertSame('7th Heaven Express', $whistler['lifts'][0]['n']);
        $this->assertSame('2026-12-19 17:51', $whistler['reportedAt']->format('Y-m-d H:i'));

        $this->assertSame([1, 2], LiftStatus::counts(LiftStatus::bridger(['data' => ['lift_status' => [['display_name' => 'Bridger', 'status' => 'open'], ['display_name' => 'Pierre', 'status' => 'closed']]]])['lifts']));
        $this->assertSame([0, 1], LiftStatus::counts(LiftStatus::red(['MountainReport' => ['Lifts' => [['Name' => 'Grey Quad', 'Status' => '']]]])['lifts']));
        $this->assertSame([1, 1], LiftStatus::counts(LiftStatus::resortsInteractive(['lifts' => [['name' => 'Bear Rug Carpet', 'status' => 'Open']], 'trails' => []])['lifts']));
    }

    public function testPartsOfOneResortAddUp()
    {
        $a = ['runs' => ['easy' => 10, 'advanced' => 3], 'runCount' => 13, 'runKm' => 12.4, 'lifts' => ['chair_lift' => 5], 'liftCount' => 5, 'topFt' => 6500, 'bottomFt' => 5000];
        $b = ['runs' => ['easy' => 2, 'expert' => 1], 'runCount' => 3, 'runKm' => 1.5, 'lifts' => ['gondola' => 1, 'chair_lift' => 2], 'liftCount' => 3, 'topFt' => 7500, 'bottomFt' => 5200];
        $this->assertSame(['runs' => ['easy' => 12, 'advanced' => 3, 'expert' => 1], 'runCount' => 16, 'runKm' => 13.9, 'lifts' => ['chair_lift' => 7, 'gondola' => 1], 'liftCount' => 8, 'topFt' => 7500, 'bottomFt' => 5000], ResortHub::mergeStats($a, $b));
        $this->assertSame($a, ResortHub::mergeStats($a, []));
    }

    public function testAWebsiteLinkIsReplacedOnlyWhenItsSafe()
    {
        $this->assertSame(['https://www.hill.com/ski', false], ResortHub::reviewWebsite('https://hill.com/', 'https://www.hill.com/ski'));
        $this->assertSame(['https://hill.com/', true], ResortHub::reviewWebsite('https://hill.com/', 'https://loans.example/'), 'A different site waits for approval');
        $this->assertSame(['https://new.example/', false], ResortHub::reviewWebsite('https://hill.com/', null, 'https://new.example/'));
        // The domain lapsed and belongs to someone else now: no link at all.
        $this->assertSame([null, false], ResortHub::reviewWebsite('https://hill.com/', 'https://hill.com/', false));
    }

    public function testAnApprovedWebsiteBeatsWikidatas()
    {
        $link = fn ($approved) => array_column(ResortHub::profileFor(['skimap' => '1'], ['wikidata' => ['website' => 'http://old.example/'], 'website' => 'https://osm.example/'], null, $approved === null ? [] : ['website' => $approved])['links'], 1, 0)['Official website'] ?? null;
        $this->assertSame(['http://old.example/', 'https://new.example/', null], [$link(null), $link('https://new.example/'), $link(false)]);
        $this->assertFalse(ResortHub::overrides('norway-mountain')['website']);
        $this->assertSame('https://frostfirepark.org/', ResortHub::overrides('frost-fire-park')['website']);
        $this->assertArrayNotHasKey('website', ResortHub::overrides('killington-resort'));
        $opened = fn ($o) => array_column(ResortHub::profileFor([], ['wikidata' => ['opened' => 1998]], null, $o)['facts'], 1, 0)['Opened'];
        $this->assertSame(['1998', '1954'], [$opened([]), $opened(ResortHub::overrides('hanawa'))]);
    }

    /** Tignes and Val d'Isère are one area on the map: each gets the runs and lifts that start nearest its village. */
    public function testResortsThatShareAMappedArea()
    {
        $terrain = \AlbrightLabs\CanTheyMakeSnow\Classes\Terrain::class;
        $villages = [7 => [45.468, 6.906], 9 => [45.448, 6.980]];
        $line = fn (array $points, array $p = [], string $type = 'LineString') => ['geometry' => ['type' => $type, 'coordinates' => $points], 'properties' => $p];
        $palafour = $line([[6.905, 45.470, 2100], [6.899, 45.480, 2600]], ['liftType' => 'chair_lift']);
        $olympique = $line([[6.950, 45.450, 2827], [6.976, 45.447, 1849]], ['liftType' => 'cable_car']); // mapped from the top down
        $this->assertSame([7, 9], [$terrain::nearestVillage($palafour, $villages), $terrain::nearestVillage($olympique, $villages)]);
        $this->assertSame([true, true, false, false, false], array_map(fn ($s) => $terrain::working(['properties' => array_filter(['status' => $s])]), [null, 'operating', 'planned', 'construction', 'abandoned']));
        // An area's outline, and one without heights, go by what they have.
        $this->assertSame(9, $terrain::nearestVillage($line([[[6.981, 45.449], [6.982, 45.450], [6.981, 45.449]]], [], 'Polygon'), $villages));
        $run = $line([[6.95, 45.45, 2800], [6.95, 45.459, 2300]], ['difficulty' => 'intermediate']);
        $stats = array_reduce([$terrain::tally($olympique, 'lifts'), $terrain::tally($run, 'runs')], [ResortHub::class, 'mergeStats'], []);
        $this->assertSame([['cable_car' => 1], 1, ['intermediate' => 1], 1, 1.0, 9275, 6066], [$stats['lifts'], $stats['liftCount'], $stats['runs'], $stats['runCount'], round($stats['kmBy']['intermediate'], 1), $stats['topFt'], $stats['bottomFt']]);
    }

    /** Alpine runs go by colour and length: a red is an intermediate there, and the map has long runs in pieces. */
    public function testAlpineRunsGoByColourAndLength()
    {
        $terrain = \AlbrightLabs\CanTheyMakeSnow\Classes\Terrain::class;
        $run = fn (string $country, string $difficulty) => $terrain::run(['geometry' => ['type' => 'LineString', 'coordinates' => [[6.9, 45.4, 2100], [6.8, 45.5, 1800]]],
            'properties' => ['uses' => ['downhill'], 'difficulty' => $difficulty, 'places' => [['iso3166_1Alpha2' => $country]]]])['d'];
        $this->assertSame(['blue', 'red', 'black', 'green', 'easy', 'intermediate'], [$run('AT', 'easy'), $run('FR', 'intermediate'), $run('CH', 'expert'), $run('IT', 'novice'), $run('US', 'easy'), $run('JP', 'intermediate')]);

        $stats = ['runs' => ['easy' => 290, 'intermediate' => 80, 'expert' => 1, 'advanced' => 12], 'runCount' => 383, 'runKm' => 100.0, 'kmBy' => ['novice' => 0.3, 'easy' => 49.7, 'intermediate' => 40.0, 'expert' => 2.0, 'advanced' => 8.0]];
        $alpine = ResortHub::profileFor([], ['stats' => $stats], null, [], true)['trails'];
        $this->assertSame([['Easy (blue)', 50], ['Intermediate (red)', 40], ['Difficult (black)', 10]], array_map(fn ($b) => [$b['label'], $b['share']], $alpine['byRating']));
        $this->assertEqualsWithDelta(30.88, $alpine['byRating'][0]['miles'], 0.01, '49.7 km; under half a kilometre of green is left out');
        // At a small hill it may be half of all there is; and runs with no colour on the map get their own row, so the rows add up.
        $small = ResortHub::profileFor([], ['stats' => ['runs' => ['novice' => 2], 'runCount' => 5, 'runKm' => 2.0, 'kmBy' => ['novice' => 0.4, 'easy' => 0.6]]], null, [], true)['trails'];
        $this->assertSame([['Beginner (green)', 20], ['Easy (blue)', 30], ['No difficulty on the map', 50]], array_map(fn ($b) => [$b['label'], $b['share']], $small['byRating']));
        $american = ResortHub::profileFor([], ['stats' => $stats])['trails'];
        $this->assertSame([false, ['Beginner', 290]], [$american['byLength'], [$american['byRating'][0]['label'], $american['byRating'][0]['n']]]);
    }

    public function testALiftInOnlyALinkedAreaGoesToTheNearestResort()
    {
        $lift = fn (float $lat, float $lon, float $topLat, float $topLon) => ['geometry' => ['type' => 'LineString', 'coordinates' => [[$lon, $lat, 1536], [$topLon, $topLat, 1970]]]];
        $places = [7 => [[45.41, 6.35], [45.44, 6.40]], 8 => [[45.46, 6.44], [45.43, 6.41]]];
        $this->assertSame(7, \AlbrightLabs\CanTheyMakeSnow\Classes\Terrain::nearestResort($lift(45.415, 6.355, 45.42, 6.37), $places));
        $this->assertSame(8, \AlbrightLabs\CanTheyMakeSnow\Classes\Terrain::nearestResort($lift(45.459, 6.441, 45.45, 6.45), $places));
        $this->assertNull(\AlbrightLabs\CanTheyMakeSnow\Classes\Terrain::nearestResort($lift(45.60, 6.60, 45.61, 6.61), $places), 'nobody within 3 km');
    }

    public function testLiftNamesAreTidied()
    {
        $name = [\AlbrightLabs\CanTheyMakeSnow\Classes\Terrain::class, 'liftName'];
        $this->assertSame(['Rotwand - Croda Rossa', 'Baby Bois Méan', 'Lift 2, Nordseite', 'Snowdon Six'], [$name('Rotwand - Croda Rossa, Rotwand, Croda Rossa'), $name('Baby Bois Méan (ESseasonal:summer=no'), $name('Lift 2, Nordseite'), $name('Snowdon Six')]);
    }

    public function testLiftsTheMapOnlyNamesAsPlannedOrClosedAreLeftOut()
    {
        $working = fn (string $name) => \AlbrightLabs\CanTheyMakeSnow\Classes\Terrain::working(['properties' => ['name' => $name]]);
        $this->assertSame([false, false, true, true], [$working('(progetto) Ciuk-La Rocca'), $working('Col Saurel (fermé)'), $working('Les Fermes'), $working('Projet')]);
    }
}
