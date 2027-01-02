<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\GettingThere;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours;
use AlbrightLabs\CanTheyMakeSnow\Classes\NightSkiing;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripFilters;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripPlanner;

foreach (['AlertRules', 'AreaAlerts', 'DayVerdict', 'GettingThere', 'Holidays', 'LiftHours', 'NightSkiing', 'ResortHub', 'ResortLists', 'SeasonStatus', 'SkiCulture', 'TripFilters', 'TripPlanner'] as $class) {
    require_once __DIR__ . "/../../classes/{$class}.php";
}

/** The trip planner's must-haves. The days: Friday January 8 to Monday January 11, 2027. */
class TripFiltersTest extends TestCase
{
    private Carbon $now;

    protected function setUp(): void
    {
        $this->now = Carbon::parse('2027-01-08 12:00', 'America/New_York');
        LiftHours::use(['resorts' => []]);
        NightSkiing::use(['resorts' => []]);
        GettingThere::use(['resorts' => []]);
    }

    protected function tearDown(): void
    {
        LiftHours::use(null);
        NightSkiing::use(null);
        GettingThere::use(null);
    }

    /** One of rank()'s results. $days: date => what differs from a plain Good day. */
    private function result(string $slug, array $days = [], array $more = []): array
    {
        $days += $days ? [] : ['2027-01-08' => [], '2027-01-09' => [], '2027-01-10' => [], '2027-01-11' => []];
        return $more + ['slug' => $slug, 'name' => ucfirst($slug), 'state' => 'VT', 'timeZone' => 'America/New_York', 'verticalFt' => 1200,
            'days' => array_map(fn ($date, $d) => $d + ['date' => $date, 'rating' => 'good', 'over' => false, 'check' => false], array_keys($days), $days)];
    }

    private function night(array $entry): void
    {
        NightSkiing::use(['resorts' => ['hill' => $entry + ['schedule' => [], 'extra' => [], 'season' => null]]]);
    }

    private function ask(array $results, array $has, int $vertical = 0, array $facts = [], ?Carbon $now = null): array
    {
        $got = TripFilters::apply($results, $has, $vertical, $facts, $now ?? $this->now);
        return [array_column($got['results'], 'asked', 'slug'), $got['left']];
    }

    public function testOnlyRealChoicesAreRead()
    {
        $this->assertSame(['night', 'lot'], TripFilters::has(['lot', 'night', 'night', 'sauna', ['train']]));
        $this->assertSame([], TripFilters::has(null));
        $this->assertSame(['night'], TripFilters::has('night'));
        $this->assertSame([1000, 0, 0, 0, 0], array_map([TripFilters::class, 'vertical'], ['1000', '1001', '', ['500'], null]));
    }

    public function testNothingAskedKeepsEverything()
    {
        $this->assertSame([['a' => [], 'b' => []], ['no' => 0, 'ask' => 0, 'unknown' => 0]], $this->ask([$this->result('a'), $this->result('b', [], ['verticalFt' => null])], []));
    }

    public function testVerticalCountsTheSmallAndTheUnknownApart()
    {
        [$kept, $left] = $this->ask([$this->result('big'), $this->result('exact', [], ['verticalFt' => 1000]), $this->result('small', [], ['verticalFt' => 999]), $this->result('who-knows', [], ['verticalFt' => null])], [], 1000);
        $this->assertSame(['big', 'exact'], array_keys($kept));
        $this->assertSame(['no' => 1, 'ask' => 0, 'unknown' => 1], $left);
    }

    public function testNightSkiingMeansANightOnOneOfTheDays()
    {
        $this->night(['schedule' => [['days' => ['fri', 'sat'], 'close' => '22:00'], ['days' => ['sun'], 'close' => '20:00']]]);
        $this->assertSame(['hill' => ['Night skiing Fri and Sat until 10 PM, Sun until 8 PM']], $this->ask([$this->result('hill')], ['night'])[0]);
        // Monday only: it has night skiing, but not then.
        $this->assertSame([[], ['no' => 1, 'ask' => 0, 'unknown' => 0]], $this->ask([$this->result('hill', ['2027-01-11' => []])], ['night']));
        // Nor on a night it's closed, or the pass is blacked out.
        $this->assertSame([], $this->ask([$this->result('hill', ['2027-01-09' => ['rating' => 'closed'], '2027-01-10' => ['blackedOut' => true]])], ['night'])[0]);
        $this->night(['schedule' => [['days' => ['mon', 'fri', 'sat', 'sun'], 'close' => '21:00']]]);
        $this->assertSame(['hill' => ['Night skiing Fri to Mon until 9 PM']], $this->ask([$this->result('hill')], ['night'])[0]);
        $this->night(['schedule' => [['days' => ['sat', 'mon'], 'close' => '21:00']]]);
        $this->assertSame(['hill' => ['Night skiing Sat and Mon until 9 PM']], $this->ask([$this->result('hill')], ['night'])[0], 'In the order of the trip, not of the week');
        // A night on a day it may not open keeps its doubt.
        $this->assertSame(['hill' => ["Night skiing Sat until 9 PM, if it's open"]], $this->ask([$this->result('hill', ['2027-01-09' => ['check' => true]])], ['night'])[0]);
    }

    public function testTonightCountsUntilItsOver()
    {
        $this->night(['schedule' => [['days' => ['fri'], 'close' => '21:00']]]);
        $tonight = $this->result('hill', ['2027-01-08' => ['rating' => null, 'over' => true]]);
        $this->assertSame(['hill'], array_keys($this->ask([$tonight], ['night'], 0, [], Carbon::parse('2027-01-08 20:30', 'America/New_York'))[0]));
        $this->assertSame([], $this->ask([$tonight], ['night'], 0, [], Carbon::parse('2027-01-08 21:00', 'America/New_York'))[0]);
    }

    public function testLiftsThatRunLateAreNightSkiingToo()
    {
        LiftHours::use(['resorts' => ['hill' => ['weekday' => ['open' => '09:00', 'close' => '21:00'], 'weekend' => null, 'season' => null]]]);
        $this->assertSame(['hill' => ['Night skiing Fri until 9 PM']], $this->ask([$this->result('hill', ['2027-01-08' => []])], ['night'])[0]);
    }

    public function testNoNightSkiingAndNoIdeaAreCountedApart()
    {
        $facts = ['says-none' => ['noNight' => true], 'silent' => ['noNight' => false]];
        $this->assertSame([[], ['no' => 1, 'ask' => 0, 'unknown' => 1]], $this->ask([$this->result('says-none'), $this->result('silent')], ['night'], 0, $facts));
        // Only some of its nights are posted yet: the others aren't a no.
        $this->night(['partial' => true, 'extra' => [['from' => '2027-02-01', 'to' => '2027-02-05', 'days' => ['fri'], 'close' => '21:00']]]);
        $this->assertSame(['no' => 0, 'ask' => 0, 'unknown' => 1], $this->ask([$this->result('hill')], ['night'])[1]);
        // Nor are regular nights that hadn't started by its last word.
        $this->night(['waiting' => '2027-01-07', 'schedule' => [['days' => ['sat'], 'close' => '21:00']]]);
        $this->assertSame(['no' => 0, 'ask' => 0, 'unknown' => 1], $this->ask([$this->result('hill')], ['night'])[1]);
    }

    public function testTheWayThereWithoutACar()
    {
        GettingThere::use(['resorts' => ['car-only' => ['train' => 'none', 'text' => 'Chains.', 'source' => 'x']]]);
        $facts = ['rail' => ['way' => 'x', 'train' => 'resort'], 'taxi' => ['way' => 'x', 'train' => 'taxi'], 'bus' => ['way' => 'x', 'train' => null], 'car-only' => ['way' => null]];
        $this->assertSame([['rail' => ['Train to the resort'], 'taxi' => ['Train, then a taxi'], 'bus' => ['Bus or shuttle']], ['no' => 1, 'ask' => 0, 'unknown' => 1]],
            $this->ask(array_map(fn ($s) => $this->result($s), ['rail', 'taxi', 'bus', 'car-only', 'silent']), ['train'], 0, $facts));
    }

    public function testSleepingInTheLotIsTheResortsOwnYesAndSaysWhoFor()
    {
        $rules = ['rv' => ['lot' => 'yes', 'rv' => true, 'booking' => true], 'anyone' => ['lot' => 'yes', 'rv' => true, 'car' => true], 'van' => ['lot' => 'yes', 'rv' => true, 'vanOnly' => true],
            'ask' => ['lot' => 'ask'], 'leave-it' => ['lot' => 'park'], 'no' => ['lot' => 'no']];
        $facts = array_map(fn ($r) => ['lot' => $r], $rules) + ['campground' => ['camp' => [['name' => 'Pines']]]];
        $this->assertSame([['rv' => ['Overnight in the lot: RV or camper van, booked ahead'], 'anyone' => ['Overnight in the lot: car, RV or camper van'], 'van' => ['Overnight in the lot: camper van']],
            ['no' => 1, 'ask' => 2, 'unknown' => 1]], $this->ask(array_map(fn ($s) => $this->result($s), array_keys($facts)), ['lot'], 0, $facts));
    }

    public function testUphillIsAPolicyWithItsLimits()
    {
        $rules = ['yes' => ['allowed' => 'yes', 'pass' => true], 'limits' => ['allowed' => 'limited', 'pass' => true], 'holders' => ['allowed' => 'limited', 'only' => 'season'],
            'ask' => ['allowed' => 'ask'], 'paused' => ['allowed' => 'limited', 'paused' => true], 'no' => ['allowed' => 'no']];
        $facts = array_map(fn ($r) => ['skin' => $r], $rules);
        $this->assertSame([['yes' => ['Uphill with a pass or ticket'], 'limits' => ['Uphill with limits'], 'holders' => ['Uphill for season pass holders only']], ['no' => 1, 'ask' => 2, 'unknown' => 0]],
            $this->ask(array_map(fn ($s) => $this->result($s), array_keys($facts)), ['uphill'], 0, $facts));
    }

    public function testSeveralAtOnceEachResortCountedOnceByItsSurestAnswer()
    {
        $facts = ['both' => ['way' => 'x', 'train' => 'near', 'skin' => ['allowed' => 'yes']], 'half' => ['way' => 'x', 'train' => 'near', 'skin' => ['allowed' => 'no']], 'silent' => []];
        [$kept, $left] = $this->ask([$this->result('both'), $this->result('half'), $this->result('silent', [], ['verticalFt' => 300]), $this->result('mystery')], ['train', 'uphill'], 500, $facts);
        $this->assertSame(['both' => ['Train, then a bus or shuttle', 'Uphill allowed']], $kept);
        $this->assertSame(['no' => 2, 'ask' => 0, 'unknown' => 1], $left, 'too small is a no, whatever else we don\'t know');
    }

    // ---- The answer above the list (TripPlanner::lead()) ----

    /** A result whose days have these ratings, the best of them as rank() picks it. */
    private function rated(string $slug, array $ratings, array $day = []): array
    {
        $days = [];
        foreach ($ratings as $i => $rating) {
            $days[] = $day + ['date' => '2027-01-' . sprintf('%02d', 8 + $i), 'rating' => $rating, 'over' => false, 'check' => false, 'early' => false];
        }
        $order = ['fair' => 1, 'good' => 2, 'powder' => 3];
        $best = null;
        foreach ($days as $d) {
            if (!$d['over'] && !$d['check'] && ($order[$d['rating']] ?? 0) > ($order[$best['rating'] ?? ''] ?? 0)) {
                $best = $d;
            }
        }
        return ['slug' => $slug, 'name' => ucfirst($slug), 'state' => 'VT', 'url' => "/resorts/{$slug}", 'days' => $days, 'best' => $best];
    }

    public function testTheLeadNamesTheBestDayThereIs()
    {
        $lead = TripPlanner::lead([$this->rated('steady', ['fair', 'good']), $this->rated('storm', ['poor', 'powder']), $this->rated('meh', ['fair', 'fair'])]);
        $this->assertSame(['good', 2, 3, 'storm', 'powder', '2027-01-09'], [$lead['kind'], $lead['good'], $lead['of'], $lead['slug'], $lead['rating'], $lead['date']]);
        // Nothing Good: the best there is, and that better days are only where it may not be open.
        $lead = TripPlanner::lead([$this->rated('rain', ['poor', 'poor']), $this->rated('meh', ['poor', 'fair']), $this->rated('maybe', ['good'], ['check' => true])]);
        $this->assertSame(['fair', 0, 'meh', '2027-01-09', true], [$lead['kind'], $lead['good'], $lead['slug'], $lead['date'], $lead['maybe']]);
        $lead = TripPlanner::lead([$this->rated('rain', ['poor', 'poor'])]);
        $this->assertSame(['poor', false], [$lead['kind'], $lead['maybe']]);
        $this->assertArrayNotHasKey('name', $lead);
    }

    public function testTheLeadSaysWhenTodayIsOverAndNothingWithoutRatings()
    {
        $this->assertSame('over', TripPlanner::lead([$this->rated('done', [null], ['over' => true])])['kind']);
        $this->assertNull(TripPlanner::lead([$this->rated('unrated', [null, null])]));
        $this->assertNull(TripPlanner::lead([]));
    }

    public function testFromThreeTheDaysStartTomorrow()
    {
        $this->assertSame([0, 1, 0], [TripPlanner::firstDay(Carbon::parse('2027-01-08 14:59', 'America/New_York')), TripPlanner::firstDay(Carbon::parse('2027-01-08 15:00', 'America/New_York')),
            TripPlanner::firstDay(Carbon::parse('2027-01-08 15:00', 'America/New_York'), 'Asia/Tokyo')]);
    }
}
