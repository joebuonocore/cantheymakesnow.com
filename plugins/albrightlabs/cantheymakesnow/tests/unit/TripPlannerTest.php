<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripPlanner;

require_once __DIR__ . '/../../classes/AlertRules.php';
require_once __DIR__ . '/../../classes/AreaAlerts.php';
require_once __DIR__ . '/../../classes/TripPlanner.php';

class TripPlannerTest extends TestCase
{
    private function resort(string $name, string $state, float $lat, float $lon, array $snow, array $sm, bool $fresh = true): array
    {
        $daily = [];
        foreach ($snow as $i => $in) {
            $daily[] = ['date' => '2026-12-1' . $i, 'label' => 'D' . $i, 'snowIn' => $in, 'smHours' => $sm[$i]];
        }
        return ['name' => $name, 'state' => $state, 'url' => "/resorts/{$name}", 'lat' => $lat, 'lon' => $lon, 'fresh' => $fresh, 'daily' => $daily];
    }

    public function testRanksResortsInRangeOverTheChosenDays()
    {
        $resorts = [
            $this->resort('Killington', 'VT', 43.62, -72.80, [0, 2, 6], [10, 0, 20]),
            $this->resort('Stowe', 'VT', 44.53, -72.78, [5, 0, 0], [24, 24, 24]),
            $this->resort('Alta', 'UT', 40.59, -111.64, [20, 20, 20], [24, 24, 24]),     // far away
            $this->resort('Stale', 'VT', 43.9, -72.9, [30, 30, 30], [24, 24, 24], false), // not checked recently
        ];
        $results = TripPlanner::rank($resorts, ['lat' => 42.65, 'lon' => -73.76, 'radius' => 200], ['2026-12-11', '2026-12-12']);

        $this->assertSame(['Killington', 'Stowe'], array_column($results, 'name'));
        $this->assertSame(8.0, $results[0]['snowIn']);
        $this->assertSame(20, $results[0]['smHours']);
        $this->assertSame('2026-12-12', $results[0]['best']['date']);
        $this->assertCount(2, $results[0]['days']);
        $this->assertGreaterThan(50, $results[0]['distanceMi']);
    }

    public function testHowGoodTheDaysLookComesFirst()
    {
        // Killington has more snow, but rain makes both days Poor; Stowe's two Good days win.
        $killington = $this->resort('Killington', 'VT', 43.62, -72.80, [0, 2, 6], [10, 0, 20]);
        $killington['verdict'] = [['date' => '2026-12-11', 'rating' => 'poor', 'score' => 0], ['date' => '2026-12-12', 'rating' => 'poor', 'score' => 0]];
        $stowe = $this->resort('Stowe', 'VT', 44.53, -72.78, [5, 0, 0], [24, 24, 24]);
        $stowe['verdict'] = [['date' => '2026-12-11', 'rating' => 'good', 'score' => 2, 'early' => false], ['date' => '2026-12-12', 'rating' => 'good', 'score' => 2, 'early' => false]];
        $results = TripPlanner::rank([$killington, $stowe], ['lat' => 42.65, 'lon' => -73.76, 'radius' => 200], ['2026-12-11', '2026-12-12']);
        $this->assertSame(['Stowe', 'Killington'], array_column($results, 'name'));
        $this->assertSame([4, 0], array_column($results, 'verdictScore'));
        $this->assertSame(['good', 'good'], array_column($results[0]['days'], 'rating'));
    }

    public function testStateAreaAndNoBestDayWhenNothingHappens()
    {
        $resorts = [
            $this->resort('Alta', 'UT', 40.59, -111.64, [0, 0, 0], [0, 0, 0]),
            $this->resort('Killington', 'VT', 43.62, -72.80, [9, 9, 9], [9, 9, 9]),
        ];
        $results = TripPlanner::rank($resorts, ['state' => 'UT'], ['2026-12-10']);

        $this->assertSame(['Alta'], array_column($results, 'name'));
        $this->assertNull($results[0]['best']);
        $this->assertNull($results[0]['distanceMi']);
    }

    public function testAPassKeepsItsResortsAndSkipsBlackedOutDays()
    {
        $resorts = [
            ['slug' => 'killington'] + $this->resort('Killington', 'VT', 43.62, -72.80, [0, 2, 6], [10, 0, 20]),
            ['slug' => 'stowe'] + $this->resort('Stowe', 'VT', 44.53, -72.78, [5, 0, 9], [24, 24, 24]),
            ['slug' => 'stratton'] + $this->resort('Stratton', 'VT', 43.11, -72.91, [9, 9, 9], [24, 24, 24]),
            ['slug' => 'not-on-pass'] + $this->resort('Elsewhere', 'VT', 43.5, -72.8, [30, 30, 30], [24, 24, 24]),
        ];
        // Killington is blacked out on the 12th; Stratton on both chosen days.
        $blackouts = ['killington' => [['2026-12-12', '2026-12-12']], 'stowe' => [], 'stratton' => [['2026-12-10', '2026-12-13']]];
        $results = TripPlanner::rank($resorts, ['state' => 'VT'], ['2026-12-11', '2026-12-12'], $blackouts, $blackedOut);

        $this->assertSame(['Stowe', 'Killington'], array_column($results, 'name'));
        // Killington counts only the 11th: 2 inches and no snowmaking; the 12th is marked, not summed.
        $this->assertSame(2.0, $results[1]['snowIn']);
        $this->assertSame(0, $results[1]['smHours']);
        $this->assertSame([false, true], array_column($results[1]['days'], 'blackedOut'));
        $this->assertSame('2026-12-11', $results[1]['best']['date']);
        // Stratton is out on every chosen day, so it's listed apart; the resort not on the pass isn't anywhere.
        $this->assertSame(['Stratton'], array_column($blackedOut, 'name'));
    }

    public function testAClosedResortStaysClosedOnceTodayIsOver()
    {
        // In the evening the ratings start tomorrow: closed then means closed today too, an open one keeps no rating.
        $closed = $this->resort('Coronet', 'OT', -44.92, 168.73, [0, 0, 0], [0, 0, 0]);
        $closed['verdict'] = [['date' => '2026-12-11', 'rating' => 'closed', 'score' => null], ['date' => '2026-12-12', 'rating' => 'closed', 'score' => null]];
        $open = $this->resort('Open', 'OT', -44.90, 168.70, [0, 0, 0], [0, 0, 0]);
        $open['verdict'] = [['date' => '2026-12-11', 'rating' => 'good', 'score' => 2]];
        $results = TripPlanner::rank([$closed, $open], ['state' => 'OT'], ['2026-12-10', '2026-12-11'], null, $blackedOut, $left);
        $this->assertSame(['Open'], array_column($results, 'name'));
        $this->assertSame([null, 'good'], array_column($results[0]['days'], 'rating'));
        $this->assertSame(['Coronet'], array_column($left, 'name'));
    }

    public function testDaysStartTodayWhereTheAreaIs()
    {
        $sunday = Carbon::parse('2026-12-26T23:30:00Z'); // Sunday 8:30 AM in Tokyo, Saturday evening in New York
        $this->assertSame(['date' => '2026-12-27', 'label' => 'Today'], TripPlanner::days($sunday, 'Asia/Tokyo')[0]);

        $resorts = [
            ['timeZone' => 'Asia/Tokyo'] + $this->resort('Niseko', 'HK', 42.86, 140.70, [], []),
            ['timeZone' => 'America/Boise'] + $this->resort('Bogus', 'ID', 43.76, -116.10, [], []),
            ['timeZone' => 'America/Boise'] + $this->resort('Brundage', 'ID', 45.00, -116.15, [], []),
            ['timeZone' => 'America/Los_Angeles'] + $this->resort('Silver', 'ID', 47.54, -116.13, [], []),
        ];
        $this->assertSame('Asia/Tokyo', TripPlanner::timeZone($resorts, ['lat' => 35.68, 'lon' => 139.69, 'radius' => 200]));
        // A state in two zones uses its most common one; a point, its nearest resort's.
        $this->assertSame('America/Boise', TripPlanner::timeZone($resorts, ['state' => 'ID']));
        $this->assertSame('America/Los_Angeles', TripPlanner::timeZone($resorts, ['lat' => 47.66, 'lon' => -117.43, 'radius' => 200]));
        $this->assertSame('America/New_York', TripPlanner::timeZone($resorts, ['state' => 'VT']));
    }

    public function testAChosenDayAcrossTheDateLine()
    {
        $days = TripPlanner::days(Carbon::parse('2026-12-26T23:30:00Z'), 'Asia/Tokyo'); // Dec 27 to Jan 2
        $this->assertSame('2026-12-29', TripPlanner::pickDay('2026-12-29', $days, 0));
        // New York's "Today" (still the 26th) means today there; a day past the end is the last one.
        $this->assertSame('2026-12-27', TripPlanner::pickDay('2026-12-26', $days, 2));
        $this->assertSame('2027-01-02', TripPlanner::pickDay('2027-01-03', $days, 0));
        // An old link, or nothing: the default day.
        $this->assertSame(['2026-12-29', '2026-12-27'], [TripPlanner::pickDay('2026-11-01', $days, 2), TripPlanner::pickDay('', $days, 0)]);
    }

    public function testDaysStartTodayInEasternTimeUntilAPlaceIsPicked()
    {
        $days = TripPlanner::days(Carbon::parse('2026-12-11T03:00:00Z')); // 10 PM on the 10th in New York
        $this->assertCount(7, $days);
        $this->assertSame(['date' => '2026-12-10', 'label' => 'Today'], $days[0]);
        $this->assertSame('Tomorrow', $days[1]['label']);
        $this->assertSame('Sat 12', $days[2]['label']);
    }
}
