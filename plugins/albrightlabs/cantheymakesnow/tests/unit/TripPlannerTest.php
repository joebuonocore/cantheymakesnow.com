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

    public function testDaysStartTodayInEasternTime()
    {
        $days = TripPlanner::days(Carbon::parse('2026-12-11T03:00:00Z')); // 10 PM on the 10th in New York
        $this->assertCount(7, $days);
        $this->assertSame(['date' => '2026-12-10', 'label' => 'Today'], $days[0]);
        $this->assertSame('Tomorrow', $days[1]['label']);
        $this->assertSame('Sat 12', $days[2]['label']);
    }
}
