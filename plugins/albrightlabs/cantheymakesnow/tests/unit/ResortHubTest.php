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
        $this->assertSame(['total' => 5, 'miles' => 2, 'byRating' => [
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
}
