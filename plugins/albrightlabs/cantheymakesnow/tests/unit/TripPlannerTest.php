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

    public function testTodayAfterClosingIsClosedOnlyWhenTheSeasonIs()
    {
        // Sunday afternoon: today's rating is gone, and Monday is closed.
        $hill = fn (string $kind) => ['verdict' => [['date' => '2026-12-11', 'rating' => 'closed', 'score' => null, 'kinds' => [$kind]]]] + $this->resort('Hill', 'VT', 43.62, -72.80, [3, 0, 0], [5, 0, 0]);
        $closed = [];
        $this->assertCount(1, TripPlanner::rank([$hill('day')], ['state' => 'VT'], ['2026-12-10']), 'Just not open on Mondays');
        $this->assertCount(0, TripPlanner::rank([$hill('season')], ['state' => 'VT'], ['2026-12-10']));
    }

    public function testADayAHillMayNotOpenDoesNotLiftItUpTheList()
    {
        $day = fn (string $date, string $kind) => ['date' => $date, 'rating' => 'powder', 'score' => 3, 'kinds' => [$kind, 'snow']];
        $sure = ['verdict' => [$day('2026-12-11', 'snow')]] + $this->resort('Sure', 'VT', 43.62, -72.80, [0, 6, 0], [0, 5, 0]);
        $maybe = ['verdict' => [$day('2026-12-11', 'check')]] + $this->resort('Maybe', 'VT', 43.70, -72.80, [0, 12, 0], [0, 5, 0]);
        $results = TripPlanner::rank([$maybe, $sure], ['state' => 'VT'], ['2026-12-11']);
        $this->assertSame(['Sure', 'Maybe'], array_column($results, 'name'));
        $this->assertSame([true, null], [$results[1]['days'][0]['check'], $results[1]['best']]);
    }

    public function testTheBestDayGoesByItsRatingFirst()
    {
        $day = fn (string $date, string $rating, int $score) => ['date' => $date, 'rating' => $rating, 'score' => $score, 'kinds' => []];
        $gale = ['verdict' => [$day('2026-12-10', 'poor', 0), $day('2026-12-11', 'good', 2), $day('2026-12-12', 'good', 2)]] + $this->resort('Gale', 'VT', 43.62, -72.80, [12, 0, 1], [0, 2, 0]);
        $best = fn (array $resort) => TripPlanner::rank([$resort], ['state' => 'VT'], ['2026-12-10', '2026-12-11', '2026-12-12'])[0]['best']['date'] ?? null;
        $this->assertSame('2026-12-12', $best($gale), 'Not the poor day with 12 inches; the snowier of the two good ones');
        $gale['verdict'] = [$day('2026-12-10', 'poor', 0), $day('2026-12-11', 'poor', 0), $day('2026-12-12', 'poor', 0)];
        $this->assertNull($best($gale), 'No best day when they are all Poor');
    }

    public function testTodayIsNeverTheBestDayOnceItsLiftsAreDone()
    {
        $day = fn (string $date, string $rating, array $kinds = []) => ['date' => $date, 'rating' => $rating, 'score' => ['poor' => 0, 'closed' => -1][$rating], 'kinds' => $kinds];
        $dates = ['2026-12-10', '2026-12-11', '2026-12-12'];
        $poor = ['verdict' => [$day('2026-12-11', 'poor'), $day('2026-12-12', 'poor')]] + $this->resort('Poor', 'VT', 43.62, -72.80, [6, 0, 0], [0, 2, 0]);
        $this->assertNull(TripPlanner::rank([$poor], ['state' => 'VT'], $dates)[0]['best']);
        // Shut on the next two days (Tuesday and Wednesday): nothing left to go for.
        $shut = ['verdict' => [$day('2026-12-11', 'closed', ['day']), $day('2026-12-12', 'closed', ['day'])]] + $this->resort('Shut', 'VT', 43.62, -72.80, [4, 0, 0], [0, 2, 0]);
        $this->assertSame([], TripPlanner::rank([$shut], ['state' => 'VT'], $dates, null, $out, $closed));
        $this->assertSame(['Shut'], array_column($closed, 'name'));
    }

    public function testARatedDayNeedsNoSnowToBeTheBest()
    {
        $day = fn (string $date, string $rating, int $score) => ['date' => $date, 'rating' => $rating, 'score' => $score, 'kinds' => []];
        $r = ['verdict' => [$day('2026-12-10', 'fair', 1), $day('2026-12-11', 'good', 2), $day('2026-12-12', 'good', 2)]] + $this->resort('Dry', 'VT', 43.62, -72.80, [0, 0, 0], [20, 0, 9]);
        $this->assertSame('2026-12-11', TripPlanner::rank([$r], ['state' => 'VT'], ['2026-12-10', '2026-12-11', '2026-12-12'])[0]['best']['date'], 'The first of the two good days, as its own page says');
    }

    /** The shipped drive times: every country's start points, and trips to every European resort. */
    public function testTheDriveTimeFilesCoverEveryCountry()
    {
        $dir = __DIR__ . '/../../data/drive-times/';
        $countries = $ids = [];
        $newBrunswick = 0;
        foreach (array_slice(gzfile($dir . 'origins.csv.gz'), 1) as $line) {
            [$id, $code, $country] = str_getcsv(trim($line), ',', '"', '');
            $countries[$country] = ($countries[$country] ?? 0) + 1;
            $ids[$id] = true;
            $newBrunswick += $country === 'CA' && $code[0] === 'E';
        }
        foreach (['US' => 30000, 'CA' => 1500, 'JP' => 1000, 'AU' => 500, 'NZ' => 100, 'AT' => 200, 'CH' => 300, 'FR' => 2000, 'IT' => 2000, 'DE' => 1000, 'LI' => 1] as $country => $least) {
            $this->assertGreaterThanOrEqual($least, $countries[$country] ?? 0, $country);
        }
        // European codes start with E, and so do New Brunswick's postal codes: both have to be there.
        $this->assertGreaterThan(100, $newBrunswick);
        $trips = [];
        $in = gzopen($dir . 'times.csv.gz', 'r');
        gzgets($in);
        while (($line = gzgets($in)) !== false) {
            $slug = strtok($line, ',');
            $trips[$slug] = isset($ids[strtok(',')]) ? ($trips[$slug] ?? 0) + 1 : $this->fail("{$slug}: a trip from nowhere");
        }
        gzclose($in);
        $europe = array_column(json_decode(file_get_contents(__DIR__ . '/../../updates/seeds/resorts-europe.json'), true), 'slug');
        $this->assertSame([], array_values(array_diff($europe, array_keys($trips))), 'A European resort nobody can drive to');
    }

    public function testOfEqualDaysTheSnowiestIsTheBestOne()
    {
        $hill = fn (string $name, string $rating, float $new) => ['name' => $name, 'slug' => strtolower($name), 'state' => 'VT', 'url' => '/x',
            'days' => [['rating' => $rating, 'over' => false, 'check' => false]], 'best' => ['rating' => $rating, 'date' => '2027-01-09', 'new' => $new, 'snowIn' => 9.0]];
        $best = fn (array $hills) => TripPlanner::lead($hills)['name'];
        // As Compare picks it: by the rating, then the new snow from an inch on, then the order of the list.
        $this->assertSame('Two', $best([$hill('One', 'good', 0.4), $hill('Two', 'good', 3.0), $hill('Three', 'fair', 8.0)]));
        $this->assertSame('One', $best([$hill('One', 'good', 0.2), $hill('Two', 'good', 0.9)]));
        $this->assertSame('One', $best([$hill('One', 'good', 3.0), $hill('Two', 'good', 3.0)]));
        $this->assertSame('Two', $best([$hill('One', 'good', 5.0), $hill('Two', 'powder', 0.0)]));
        // An evening session comes after a full day with the same rating, whatever fell, and before a lower one.
        $evening = $hill('Eve', 'good', 6.0);
        $evening['best']['kinds'] = ['evening'];
        $this->assertSame('One', $best([$evening, $hill('One', 'good', 0.0)]));
        $this->assertSame('Eve', $best([$hill('One', 'fair', 0.0), $evening]));
    }
}
