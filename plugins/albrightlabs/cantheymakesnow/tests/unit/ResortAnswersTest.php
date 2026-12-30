<?php

use AlbrightLabs\CanTheyMakeSnow\Classes\GettingThere;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours;
use AlbrightLabs\CanTheyMakeSnow\Classes\NightSkiing;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortAnswers;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortLists;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonFacts;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus;
use Carbon\Carbon;

/**
 * What a resort's page answers about its season (ResortAnswers, from SeasonFacts): each only
 * when we hold a fact that answers it, as sure as its source, and never a "no" for want of one.
 */
class ResortAnswersTest extends PluginTestCase
{
    public function tearDown(): void
    {
        foreach ([LiftHours::class, NightSkiing::class, SeasonStatus::class, GettingThere::class] as $class) {
            $class::use(null);
        }
        parent::tearDown();
    }

    /** Facts at a made-up hill: 9 to 4, at noon there on $day. */
    private function facts(string $day, array $season = [], array $hours = ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'weekend' => null], ?array $status = null, string $state = 'VT', string $zone = 'America/New_York'): array
    {
        SeasonStatus::use(['resorts' => $season ? ['hill' => $season + ['source' => 'https://example.com']] : []]);
        LiftHours::use(['resorts' => $hours ? ['hill' => $hours + ['season' => null, 'source' => 'https://example.com']] : []]);
        return SeasonFacts::today((object) ['id' => 0, 'slug' => 'hill', 'state' => $state, 'time_zone' => $zone], $status, Carbon::parse("{$day} 12:00", $zone)->utc());
    }

    public function testIsItOpenTodayIsAsSureAsItsSource()
    {
        $say = fn (...$a) => ResortAnswers::open('Test Hill', $this->facts(...$a));
        $running = ['stale' => false, 'today' => true, 'liftsOpen' => 14, 'liftsTotal' => 22, 'at' => '9:05 AM'];
        // Its own lift report: a plain yes, with the count and the time.
        $this->assertSame('Yes. 14 of 22 lifts at Test Hill were running at 9:05 AM, by its own lift report. Its lifts run 9 AM to 4 PM today. (As of Jan 6, 2027.)', $say('2027-01-06', [], status: $running));
        // Yesterday's report, or an old one, says nothing about today.
        $this->assertNull($say('2027-01-06', [], status: ['today' => false] + $running));
        $this->assertNull($say('2027-01-06', [], status: ['stale' => true] + $running));
        // Dates only: "should be".
        $this->assertSame("It should be open: Test Hill's published season is Nov 28, 2026 to Apr 4, 2027. Its lifts run 9 AM to 4 PM today. (As of Jan 6, 2027.)", $say('2027-01-06', ['opens' => '2026-11-28', 'closes' => '2027-04-04']));
        $this->assertStringStartsWith("It should be open: Test Hill's own site showed it open on Dec 30, 2026.", $say('2027-01-06', ['open' => '2026-12-30']));
        $this->assertStringStartsWith("It should be open: OnTheSnow's ski report for Test Hill showed it open on Dec 29, 2026.", $say('2027-01-06', ['open' => '2026-12-29', 'source' => 'https://www.onthesnow.com/x/skireport']));
        // Not yet, with its day; and with none.
        $this->assertSame('Not yet. Test Hill plans to open on Saturday, Jan 9, 2027. (As of Jan 6, 2027.)', $say('2027-01-06', ['opens' => '2027-01-09']));
        $this->assertSame('Not yet. Test Hill had given no opening day as of Jan 2. (As of Jan 6, 2027.)', $say('2027-01-06', ['waiting' => '2027-01-02']));
        // An old notice: we can't confirm it either way.
        $this->assertSame("We can't confirm it. Test Hill had given no opening day as of Dec 20, so check with the resort first. (As of Jan 6, 2027.)", $say('2027-01-06', ['waiting' => '2026-12-20']));
        $this->assertSame('No. Test Hill is closed for the season. (As of Apr 6, 2027.)', $say('2027-04-06', ['opens' => '2026-11-28', 'closes' => '2027-04-04']));
        $this->assertSame('No. Test Hill is closed for the season, and usually opens in June or July. (As of Jan 6, 2027.)', $say('2027-01-06', [], [], null, 'NW', 'Australia/Sydney'));
        // Nothing to go on: no answer, not a guess.
        $this->assertNull($say('2027-01-06'));
    }

    public function testDaysAHillDoesntRun()
    {
        $weekends = ['weekday' => null, 'weekend' => ['open' => '09:00', 'close' => '16:00'], 'days' => ['sat', 'sun']];
        $season = ['opens' => '2026-12-12', 'closes' => '2027-03-21'];
        $say = fn (string $day) => ResortAnswers::open('Test Hill', $this->facts($day, $season, $weekends));
        $this->assertStringStartsWith('Not today. Not open on Wednesdays: runs Sat and Sun. Test Hill is open for the season.', $say('2027-01-06'));
        $this->assertStringStartsWith('It should be open:', $say('2027-01-09'));
        // Martin Luther King Jr. Day, a Monday: such hills often open.
        $this->assertSame("It may be. Test Hill usually runs Sat and Sun: check it's open. (As of Jan 18, 2027.)", $say('2027-01-18'));
        $this->assertSame(['shut', 'open', 'maybe'], array_map(fn ($d) => SeasonFacts::open($this->facts($d, $season, $weekends)), ['2027-01-06', '2027-01-09', '2027-01-18']));
    }

    public function testTodayIsTheResortsOwn()
    {
        SeasonStatus::use(['resorts' => ['hill' => ['opens' => '2027-01-09', 'closes' => null, 'source' => 'https://example.com']]]);
        $at = Carbon::parse('2027-01-08 16:00', 'UTC'); // already the 9th in Japan
        $kind = fn (string $zone, string $state) => SeasonFacts::open(SeasonFacts::today((object) ['id' => 0, 'slug' => 'hill', 'state' => $state, 'time_zone' => $zone], null, $at));
        $this->assertSame(['open', 'not-yet'], [$kind('Asia/Tokyo', 'HK'), $kind('America/New_York', 'VT')]);
    }

    public function testHoursSeasonNightsAndTheWayThere()
    {
        $f = $this->facts('2027-01-06', ['opens' => '2026-11-28', 'closes' => '2027-04-04', 'checked' => '2026-12-28'], ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'weekend' => ['open' => '08:30', 'close' => '16:00'], 'checked' => '2026-12-27']);
        $this->assertSame('Lifts at Test Hill usually run 9 AM to 4 PM weekdays, 8:30 AM to 4 PM weekends. Today: 9 AM to 4 PM. (Checked Dec 27, 2026.)', ResortAnswers::hours('Test Hill', $f));
        $this->assertSame("Test Hill's published season is Nov 28, 2026 to Apr 4, 2027. Dates can move with the snow. (Checked Dec 28, 2026.)", ResortAnswers::season('Test Hill', $f));
        $this->assertNull(ResortAnswers::season('Test Hill', $this->facts('2027-01-06')));
        $soon = $this->facts('2027-01-06', ['opens' => '2027-01-09', 'closes' => '2027-03-14']);
        $this->assertStringStartsWith('Test Hill plans to open on Jan 9, 2027 and close on Mar 14, 2027.', ResortAnswers::season('Test Hill', $soon));
        $this->assertStringStartsWith('Once Test Hill opens, its lifts run 9 AM to 4 PM.', ResortAnswers::hours('Test Hill', $soon));
        // Waiting with no new day: the old plan isn't repeated.
        $this->assertNull(ResortAnswers::season('Test Hill', $this->facts('2027-01-06', ['opens' => '2026-12-12', 'waiting' => '2027-01-02'])));

        // Night skiing: yes with its nights, "no" only where we looked and found none, else nothing.
        NightSkiing::use(['resorts' => ['hill' => ['schedule' => [['days' => ['wed', 'thu', 'fri', 'sat'], 'close' => '21:00']], 'extra' => [], 'season' => null, 'source' => 'https://example.com', 'checked' => '2026-12-27']], 'none' => ['plain' => ['source' => 'https://example.com', 'checked' => '2026-12-26']]]);
        $night = fn (string $slug, array $facts) => ResortAnswers::night('Test Hill', $slug, $facts);
        $this->assertStringStartsWith('Yes. Test Hill has night skiing Wed to Sat until 9 PM.', $night('hill', $this->facts('2027-01-06', ['opens' => '2026-11-28'])));
        $this->assertStringStartsWith('Yes. Once it opens, Test Hill has night skiing Wed to Sat until 9 PM.', $night('hill', $this->facts('2027-01-06', ['opens' => '2027-01-09'])));
        NightSkiing::use(['resorts' => [], 'none' => ['plain' => ['source' => 'https://example.com', 'checked' => '2026-12-26']]]);
        $this->assertSame('No. We found no night skiing listed for Test Hill. (Checked Dec 26, 2026.)', $night('plain', $this->facts('2027-01-06')));
        $this->assertNull($night('hill', $this->facts('2027-01-06')), 'No entry is not a "no"');

        GettingThere::use(['resorts' => ['hill' => ['text' => 'Trains stop at Test Town, and a free bus goes on', 'source' => 'https://example.com', 'train' => 'near']]]);
        $this->assertSame('Trains stop at Test Town, and a free bus goes on.', ResortAnswers::transport($this->facts('2027-01-06')));
        $this->assertSame('near', GettingThere::train('hill'));
        GettingThere::use(['resorts' => []]);
        $this->assertNull(ResortAnswers::transport($this->facts('2027-01-06')));
    }

    public function testHowBigItIs()
    {
        $size = ['vertical' => '678 ft (207 m)', 'base' => '473 ft (144 m)', 'summit' => '1,151 ft (351 m)', 'lifts' => 10, 'trails' => 27, 'runs' => '6.1 mi (9.8 km)'];
        $this->assertSame('Test Hill has 678 ft (207 m) of vertical, 10 lifts, 27 trails and 6.1 mi (9.8 km) of runs. Its base is at 473 ft (144 m) and its summit at 1,151 ft (351 m).', ResortAnswers::size('Test Hill', $size));
        $this->assertSame('Test Hill has 1 lift.', ResortAnswers::size('Test Hill', ['lifts' => 1]));
        $this->assertNull(ResortAnswers::size('Test Hill', ['vertical' => '678 ft (207 m)', 'base' => '473 ft (144 m)', 'summit' => '1,151 ft (351 m)']), 'Height alone is on the page already');
    }

    public function testTheUsualWeekForSearchEngines()
    {
        $this->assertSame([['days' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'opens' => '09:00', 'closes' => '16:00'], ['days' => ['sat', 'sun'], 'opens' => '08:30', 'closes' => '16:00']],
            LiftHours::usualWeek(['weekday' => ['open' => '09:00', 'close' => '16:00'], 'weekend' => ['open' => '08:30', 'close' => '16:00'], 'periods' => [['from' => '2026-11-30', 'to' => '2026-12-06', 'weekday' => ['open' => '10:00', 'close' => '14:00']]]]));
        $this->assertSame([['days' => ['fri'], 'opens' => '16:00', 'closes' => '01:00']], LiftHours::usualWeek(['weekday' => ['open' => '16:00', 'close' => '01:00'], 'weekend' => null, 'days' => ['fri']]));
        $this->assertSame([], LiftHours::usualWeek(null));
        $this->assertSame([], LiftHours::usualWeek(['weekday' => null, 'weekend' => null, 'days' => ['sat']]));
    }

    /** Every "by train" is one someone read and sorted, and says which kind. */
    public function testTrainsAreSortedByHand()
    {
        foreach (GettingThere::all()['resorts'] as $slug => $e) {
            $this->assertContains($e['train'] ?? null, ['resort', 'near', null], $slug);
            if (!empty($e['rail']['station']) && empty($e['text'])) {
                $this->assertNotEmpty($e['train'] ?? null, "{$slug} has a station and no train");
            }
        }
        // Each page's part of the world has enough to list.
        $this->assertSame(['NA', 'EU', 'JP', 'ANZ'], ResortLists::TOPICS['ski-by-train']['places']);
    }
}
