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
        $this->assertSame('Yes. 14 of 22 lifts at Test Hill were running at 9:05 AM, by its own lift report. (As of Jan 6, 2027.)', $say('2027-01-06', [], status: $running));
        // Yesterday's report, or an old one, says nothing about today.
        $this->assertNull($say('2027-01-06', [], status: ['today' => false] + $running));
        $this->assertNull($say('2027-01-06', [], status: ['stale' => true] + $running));
        // Dates only: "should be".
        $this->assertSame("It should be open: Test Hill's published season is Nov 28, 2026 to Apr 4, 2027. (As of Jan 6, 2027.)", $say('2027-01-06', ['opens' => '2026-11-28', 'closes' => '2027-04-04']));
        $this->assertStringStartsWith("It should be open: Test Hill's own site showed it open on Dec 30, 2026.", $say('2027-01-06', ['open' => '2026-12-30']));
        $this->assertStringStartsWith("It should be open: OnTheSnow's ski report for Test Hill showed it open on Dec 29, 2026.", $say('2027-01-06', ['open' => '2026-12-29', 'source' => 'https://www.onthesnow.com/x/skireport']));
        // Not yet, with its day; and with none.
        $this->assertSame('Not yet. Test Hill plans to open on Saturday, Jan 9, 2027. (As of Jan 6, 2027.)', $say('2027-01-06', ['opens' => '2027-01-09']));
        $this->assertSame("Not yet. Test Hill hadn't opened as of Jan 2, and we found no opening day still to come. (As of Jan 6, 2027.)", $say('2027-01-06', ['waiting' => '2027-01-02']));
        // An old notice: we can't confirm it either way.
        $this->assertSame("We can't confirm it. As of Dec 20 we found no opening day for Test Hill, so check with the resort first. (As of Jan 6, 2027.)", $say('2027-01-06', ['waiting' => '2026-12-20']));
        $this->assertSame('No. Test Hill is closed for the season. (As of Apr 6, 2027.)', $say('2027-04-06', ['opens' => '2026-11-28', 'closes' => '2027-04-04']));
        $this->assertSame('No. Test Hill is closed for the season, and usually opens in June or July. (As of Jan 6, 2027.)', $say('2027-01-06', [], [], null, 'NW', 'Australia/Sydney'));
        // Nothing to go on: no answer, not a guess.
        $this->assertNull($say('2027-01-06'));
    }

    /** A lift report that shows nothing running in lift hours, and lifts turning out of season. */
    public function testAReportWithNoLiftsAndLiftsInSummer()
    {
        $report = fn (int $open, string $at) => ['stale' => false, 'today' => true, 'liftsOpen' => $open, 'liftsTotal' => 12, 'at' => $at];
        $with = function (array $status, array $on, string $day = '2027-01-06', array $season = []) {
            $f = $this->facts($day, $season, status: $status);
            return ['on' => $on + ['opens' => null, 'basis' => 'feed', 'source' => null, 'text' => null]] + $f;
        };
        $open = ['state' => 'open'];
        // Wind, weather or a day off: never "yes".
        $idle = $with($report(0, '12:10 PM'), $open);
        $this->assertSame('idle', SeasonFacts::open($idle));
        $this->assertSame("Not right now. No lifts at Test Hill were running at 12:10 PM, by its own lift report. It's open for the season, so check with the resort. (As of Jan 6, 2027.)", ResortAnswers::open('Test Hill', $idle));
        // Before they start, and after they stop, none running is as it should be.
        $this->assertSame(['open', 'open'], [SeasonFacts::open($with($report(0, '7:05 AM'), $open)), SeasonFacts::open($with($report(0, '5:30 PM'), $open))]);
        $this->assertStringStartsWith('Yes. 1 of 12 lifts at Test Hill was running', ResortAnswers::open('Test Hill', $with($report(1, '12:10 PM'), $open)));
        // Sightseeing rides, in July or months before the planned opening, aren't an open season.
        $this->assertSame('not-yet', SeasonFacts::open($with($report(3, '12:10 PM'), ['state' => 'not-yet'], '2027-07-10', ['opens' => '2026-11-13'])));
        $this->assertSame('closed', SeasonFacts::open($with($report(3, '12:10 PM'), ['state' => 'closed'], '2027-07-10')));
        // The morning it opens a little ahead of its day, they are.
        $this->assertSame('running', SeasonFacts::open($with($report(3, '12:10 PM'), ['state' => 'not-yet', 'opens' => '2027-01-09'], '2027-01-06', ['opens' => '2027-01-09'])));
    }

    /** With a lift report that has shown nothing running, its own site's word counts; an evening hill isn't idle at noon. */
    public function testWhatItsSiteSaysAgainstAQuietReport()
    {
        $feed = ['today' => '2027-01-06', 'days' => 30, 'openedOn' => null, 'lastOpen' => null, 'allSeason' => false];
        $on = fn (array $planned, array $f = []) => SeasonStatus::on(['planned' => $planned + ['source' => 'https://example.com'], 'feed' => $f + $feed, 'south' => false, 'now' => '2027-01-06'], Carbon::parse('2027-01-06'));
        // Days past its planned opening and not a lift: we can't confirm it. The first days, it should be.
        $late = $on(['opens' => '2026-12-12']);
        $this->assertStringContainsString('planned for Dec 12, no lifts reported running yet', $late['check']);
        $this->assertArrayNotHasKey('check', $on(['opens' => '2027-01-04']));
        $facts = ['on' => $late] + $this->facts('2027-01-06', ['opens' => '2026-12-12', 'waiting' => '2026-12-14']);
        $this->assertSame("We can't confirm it. Test Hill planned to open on Dec 12, 2026, and its lift report hasn't shown a lift running yet. (As of Jan 6, 2027.)", ResortAnswers::open('Test Hill', $facts));
        // Closed again, not running this winter, and seen open.
        $this->assertSame('Closed for now: we found no reopening day as of Jan 2', $on(['opens' => '2026-12-12', 'waiting' => '2027-01-02'])['text']);
        $this->assertSame('Closed for now: we found no reopening day as of Jan 2', $on(['opens' => '2026-12-12', 'waiting' => '2027-01-02'], ['openedOn' => '2026-12-12', 'lastOpen' => '2027-01-01'])['text']);
        $this->assertSame('Not running this winter', $on(['off' => '2026-12-27'])['text']);
        $this->assertSame(['open', 'seen'], array_values(array_intersect_key($on(['open' => '2026-12-29']), ['state' => 1, 'basis' => 1])));
        $this->assertSame('feed', $on(['opens' => '2026-12-12', 'waiting' => '2027-01-02'], ['openedOn' => '2026-12-12', 'lastOpen' => '2027-01-06'])['basis'], 'Lifts turning again settle it');

        $evening = $this->facts('2027-01-06', ['opens' => '2026-12-12'], ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'days' => ['sat', 'sun']]);
        $evening['hours']['now'] = 'Evening only today';
        $evening = ['on' => ['state' => 'open', 'basis' => 'feed', 'opens' => null, 'source' => null, 'text' => null], 'status' => ['stale' => false, 'today' => true, 'liftsOpen' => 0, 'liftsTotal' => 3, 'at' => '12:10 PM']] + $evening;
        $this->assertSame('open', SeasonFacts::open($evening));
        $this->assertStringContainsString('It runs in the evening only today.', ResortAnswers::open('Test Hill', $evening));
    }

    /** A glacier's summer opening counts for the winter it starts; regular nights don't start before the hill. */
    public function testOpeningsInSummerAndNightsFromTheOpeningDay()
    {
        $glacier = $this->facts('2027-01-06', ['opens' => '2026-09-19', 'closes' => '2027-05-09']);
        $this->assertStringStartsWith("It should be open: Test Hill's published season is Sep 19, 2026 to May 9, 2027.", ResortAnswers::open('Test Hill', $glacier));
        $this->assertNull(SeasonStatus::thisWinter(['opens' => '2026-04-01'], Carbon::parse('2027-01-06'))['opens'], "Last winter's");
        NightSkiing::use(['resorts' => ['hill' => ['schedule' => [['days' => ['sat'], 'close' => '21:00']], 'extra' => [], 'except' => ['2027-01-30', '2027-02-06'], 'season' => ['from' => '2026-12-19', 'to' => '2027-03-13'], 'source' => 'https://example.com']], 'none' => []]);
        $this->assertStringContainsString('Regular nights run Jan 16 to Mar 13, except Jan 30 and Feb 6.', ResortAnswers::night('Test Hill', 'hill', $this->facts('2027-01-06', ['opens' => '2027-01-16'])));
        // In May the question is whether it has closed: its hours aren't "once it opens".
        $may = $this->facts('2027-05-10', ['opens' => '2026-12-05']);
        $this->assertSame(['unsure', 'open'], [SeasonFacts::open($may), $may['state']]);
        $this->assertStringStartsWith('Lifts at Test Hill usually run 9 AM to 4 PM.', ResortAnswers::hours('Test Hill', $may));
    }

    /** What we call a published day is one: not the first of its posted hours, a tentative day, or a closing day alone. */
    public function testOnlyPublishedDaysAreCalledThat()
    {
        $both = fn (string $day, array $season, ?array $hours = null) => [ResortAnswers::open('Test Hill', $f = $this->facts($day, $season, $hours ?? ['weekday' => null])), ResortAnswers::season('Test Hill', $f)];
        // A closing day says nothing of whether it has opened, until February.
        [$open, $season] = $both('2027-01-06', ['closes' => '2027-04-18']);
        $this->assertSame("We can't confirm it. We found Test Hill's closing day, Apr 18, 2027, but nothing that says it has opened. (As of Jan 6, 2027.)", $open);
        $this->assertSame("Test Hill's published closing day is Apr 18, 2027. Dates can move with the snow.", $season);
        $this->assertStringStartsWith("It should be open: Test Hill's published closing day is Apr 18, 2027.", $both('2027-02-06', ['closes' => '2027-04-18'])[0]);
        // Its hours' first and last days.
        [$open, $season] = $both('2027-01-06', [], ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'season' => ['from' => '2026-12-26', 'to' => '2027-03-29']]);
        $this->assertStringStartsWith("It should be open: Test Hill's posted lift hours run from Dec 26, 2026 to Mar 29, 2027. (As of", $open);
        $this->assertSame("Test Hill's posted lift hours run from Dec 26, 2026 to Mar 29, 2027. Dates can move with the snow.", $season);
        $this->assertStringStartsWith("Test Hill's published opening day was Dec 12, 2026, and its posted lift hours run to Mar 29, 2027.", $both('2027-01-06', ['opens' => '2026-12-12'], ['weekday' => null, 'season' => ['from' => null, 'to' => '2027-03-29']])[1]);
        // Its page's own "tentative".
        $this->assertSame(['Not yet. Test Hill tentatively plans to open on Saturday, Jan 9, 2027. (As of Jan 6, 2027.)', "Test Hill's tentative season is Jan 9, 2027 to Mar 21, 2027. Dates can move with the snow."], $both('2027-01-06', ['opens' => '2027-01-09', 'closes' => '2027-03-21', 'tentative' => ['opens', 'closes']]));
        $this->assertStringStartsWith("Test Hill's published opening day was Dec 12, 2026, and its tentative closing day is Mar 21, 2027.", $both('2027-01-06', ['opens' => '2026-12-12', 'closes' => '2027-03-21', 'tentative' => ['closes']])[1]);
        // Waiting from a day that hasn't come there yet: nothing to go on, or the opening day still stands.
        $this->assertNull(ResortAnswers::open('Test Hill', $this->facts('2027-01-01', ['waiting' => '2027-01-02'], ['weekday' => null])));
        $this->assertStringStartsWith("It should be open: Test Hill's published opening day was Dec 12, 2026.", ResortAnswers::open('Test Hill', $this->facts('2027-01-01', ['opens' => '2026-12-12', 'waiting' => '2027-01-02'], ['weekday' => null])));
        // Opened and closed again; and not running at all.
        $this->assertSame(['Not today. Test Hill opened this season and has closed again. As of Jan 2 we found no reopening day. (As of Jan 6, 2027.)', null], $both('2027-01-06', ['opens' => '2026-12-12', 'waiting' => '2027-01-02']));
        $this->assertSame(["No. Test Hill isn't running this winter, by a notice on its own site. (As of Jan 6, 2027.)", null], $both('2027-01-06', ['closes' => '2026-11-30', 'off' => '2026-12-27']));
        // Seen open on another page than its closing day's.
        $this->assertStringStartsWith("It should be open: SkiCentral's ski report for Test Hill showed it open on Dec 29, 2026.", $both('2027-01-06', ['open' => '2026-12-29', 'closes' => '2027-04-04', 'openSource' => 'https://www.skicentral.com/x'])[0]);
        $this->assertStringStartsWith("It should be open: a report on Test Hill showed it open on Dec 29, 2026.", $both('2027-01-06', ['open' => '2026-12-29', 'openSource' => 'https://news.example.com/x'])[0]);
        $this->assertStringStartsWith("It should be open: Test Hill's own site showed it open on Dec 29, 2026.", $both('2027-01-06', ['open' => '2026-12-29', 'openSource' => 'https://www.example.com/another-page'])[0]);
    }

    /** An opening day alone runs out: April asks, summer is shut. And "seen open" lasts through March. */
    public function testAnOpeningDayAloneDoesntLastAllYear()
    {
        $kind = fn (string $day, array $season, string $state = 'VT', string $zone = 'America/New_York') => SeasonFacts::open($this->facts($day, $season, state: $state, zone: $zone));
        $this->assertSame(['open', 'open', 'unsure', 'closed', 'closed'], array_map(fn ($d) => $kind($d, ['opens' => '2026-12-05']), ['2027-03-31', '2027-04-30', '2027-05-01', '2027-06-01', '2027-09-30']));
        $this->assertSame(['open', 'open', 'unsure', 'closed'], array_map(fn ($d) => $kind($d, ['opens' => '2027-06-12'], 'NW', 'Australia/Sydney'), ['2027-06-12', '2027-09-30', '2027-10-01', '2027-11-01']));
        $this->assertSame(['open', null], array_map(fn ($d) => $kind($d, ['open' => '2026-12-29']), ['2027-03-31', '2027-04-01']));
        $this->assertStringContainsString("Test Hill's published opening day was Dec 5, 2026, and we haven't found its closing day.", ResortAnswers::open('Test Hill', $this->facts('2027-05-02', ['opens' => '2026-12-05'])));
    }

    /** Hours for a few dates only, days without times, and names two hills share. */
    public function testHoursThatReadAsSentences()
    {
        $hours = fn (string $day, array $season, array $h) => ResortAnswers::hours('Test Hill', $this->facts($day, $season, $h));
        $dated = ['weekday' => null, 'periods' => [['from' => '2027-01-31', 'to' => '2027-01-31', 'weekday' => ['open' => '09:00', 'close' => '17:00']]]];
        $this->assertSame("Test Hill's lift hours for Jan 31, if it's open by then: 9 AM to 5 PM.", $hours('2027-01-06', ['waiting' => '2027-01-02'], $dated));
        $this->assertSame("Test Hill's lift hours for Jan 31: 9 AM to 5 PM.", $hours('2027-01-06', ['opens' => '2026-12-12'], $dated));
        // No word that it's open: its usual hours, and nothing about today.
        $this->assertSame('Lifts at Test Hill usually run 9 AM to 4 PM weekdays, 8 AM to 4 PM weekends. Single lifts and holiday weeks can differ.', $hours('2027-01-06', [], ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'weekend' => ['open' => '08:00', 'close' => '16:00']]));
        $names = array_count_values(array_column(json_decode(json_encode(\AlbrightLabs\CanTheyMakeSnow\Models\Resort::isEnabled()->get(['name'])->toArray()), true), 'name'));
        $shared = array_keys(array_filter($names, fn ($n) => $n > 1));
        $this->assertSame([], array_diff($shared, ResortAnswers::SHARED), 'Two resorts with one name: add it to SHARED');
        $this->assertSame(['Crystal Mountain (Michigan)', 'Vail'], [ResortAnswers::name('Crystal Mountain', 'MI'), ResortAnswers::name('Vail', 'CO')]);
    }

    public function testDaysAHillDoesntRun()
    {
        $weekends = ['weekday' => null, 'weekend' => ['open' => '09:00', 'close' => '16:00'], 'days' => ['sat', 'sun']];
        $season = ['opens' => '2026-12-12', 'closes' => '2027-03-21'];
        $say = fn (string $day) => ResortAnswers::open('Test Hill', $this->facts($day, $season, $weekends));
        $this->assertStringStartsWith('Not today. Not open on Wednesdays: runs Sat and Sun. Test Hill is in season.', $say('2027-01-06'));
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
        $this->assertSame('Lifts at Test Hill usually run 9 AM to 4 PM weekdays, 8:30 AM to 4 PM weekends. On Jan 6: 9 AM to 4 PM. Single lifts and holiday weeks can differ. (Checked Dec 27, 2026.)', ResortAnswers::hours('Test Hill', $f));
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

        // Called off for now: not a plain yes, its planned dates aren't tonight's, and "Should I go?" rates no evening.
        $off = ['schedule' => [], 'extra' => [['from' => '2027-01-06', 'to' => '2027-01-06', 'close' => '22:00'], ['from' => '2027-01-08', 'to' => '2027-01-08', 'close' => '22:00']], 'season' => null, 'off' => '2027-01-04', 'source' => 'https://example.com', 'checked' => '2027-01-04'];
        NightSkiing::use(['resorts' => ['hill' => $off], 'none' => []]);
        $this->assertSame("Yes, but Test Hill's night skiing was off for now as of Jan 4. Planned: Jan 6 until 10 PM; Jan 8 until 10 PM. (Checked Jan 4, 2027.)", $night('hill', $this->facts('2027-01-06', ['opens' => '2026-11-28'])));
        $this->assertNull(NightSkiing::closeFor($off, null, Carbon::parse('2027-01-06')));
        // (Nor "regular nights run", on a hill that opened after its first planned night.)
        NightSkiing::use(['resorts' => ['hill' => ['schedule' => [['days' => ['sat'], 'close' => '21:00']], 'extra' => [], 'season' => ['from' => '2026-12-19', 'to' => '2027-03-13']] + $off], 'none' => []]);
        $this->assertSame("Yes, but Test Hill's night skiing was off for now as of Jan 4. Planned: Sat until 9 PM. (Checked Jan 4, 2027.)", $night('hill', $this->facts('2027-01-06', ['opens' => '2026-12-26'])));
        $this->assertSame('10 PM', NightSkiing::closeFor(['off' => '2026-12-20'] + $off, null, Carbon::parse('2027-01-06'))['label'], 'An old notice no longer counts');

        GettingThere::use(['resorts' => ['hill' => ['text' => 'Trains stop at Test Town, and a free bus goes on', 'source' => 'https://example.com', 'train' => 'near']]]);
        $this->assertSame('Trains stop at Test Town, and a free bus goes on.', ResortAnswers::transport($this->facts('2027-01-06')));
        $this->assertSame('near', GettingThere::train('hill'));
        GettingThere::use(['resorts' => []]);
        $this->assertNull(ResortAnswers::transport($this->facts('2027-01-06')));
    }

    public function testHowBigItIs()
    {
        $size = ['vertical' => '678 ft (207 m)', 'base' => '473 ft (144 m)', 'summit' => '1,151 ft (351 m)', 'lifts' => 10, 'trails' => 27, 'miles' => 6.1, 'runs' => '6.1 mi (9.8 km)'];
        $this->assertSame('By map elevations, Test Hill rises 678 ft (207 m), from 473 ft (144 m) at the base to 1,151 ft (351 m) at the summit. OpenStreetMap shows 10 lifts and 27 runs there, with 6.1 mi (9.8 km) of runs in all. The resort may give other figures.', ResortAnswers::size('Test Hill', $size));
        $this->assertSame('OpenStreetMap shows 1 lift there. The resort may give other figures.', ResortAnswers::size('Test Hill', ['lifts' => 1]));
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
            $this->assertContains($e['train'] ?? null, ['resort', 'near', 'taxi', 'none', null], $slug);
            if (!empty($e['rail']['station']) && empty($e['text'])) {
                $this->assertNotEmpty($e['train'] ?? null, "{$slug} has a station and no train");
            }
        }
        // Each page's part of the world has enough to list.
        $this->assertSame(['NA', 'EU', 'JP'], ResortLists::TOPICS['ski-by-train']['places']);
    }
}
