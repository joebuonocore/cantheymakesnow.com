<?php

use AlbrightLabs\CanTheyMakeSnow\Classes\DayVotes;
use AlbrightLabs\CanTheyMakeSnow\Classes\TrackRecord;
use PHPUnit\Framework\TestCase;

/** How we did: the sums, on small made-up logs (TrackRecord, DayVotes). What the database hands them is in TrackRecordPagesTest. */
class TrackRecordTest extends TestCase
{
    /** A logged day with a lift report. */
    protected function logged(array $over = []): array
    {
        return $over + ['resort_id' => 1, 'date' => '2027-01-02', 'rating' => 'good', 'kinds' => 'calm', 'lifts_total' => 10,
            'lifts_open_11' => 8, 'holds_11' => 0, 'lifts_open_14' => 9, 'holds_14' => 0];
    }

    /** $n of them over $days different days, one resort each. */
    protected function many(int $n, array $over, int $days = 6): array
    {
        return array_map(fn ($i) => $this->logged($over + ['resort_id' => $i + 1, 'date' => sprintf('2027-01-%02d', 1 + $i % $days)]), range(0, $n - 1));
    }

    public function testWindWarningsAgainstLiftsOnHold()
    {
        $wind = TrackRecord::wind(array_merge(
            $this->many(10, ['kinds' => 'snow,wind', 'holds_11' => 2]), $this->many(30, ['kinds' => 'wind']),
            $this->many(2, ['holds_14' => 1]), $this->many(38, [])
        ));
        $this->assertTrue($wind['ready']);
        $this->assertSame([25, 10, 30, 40], [$wind['warned']['pct'], $wind['warned']['hits'], $wind['warned']['misses'], $wind['warned']['of']]);
        $this->assertSame([5, 2, 40], [$wind['calm']['pct'], $wind['calm']['hits'], $wind['calm']['of']]);
        // Of the 12 days with a hold, 10 had a warning; too few for a share.
        $this->assertSame([10, 2, null], [$wind['holds']['hits'], $wind['holds']['misses'], $wind['holds']['pct']]);
        $this->assertSame(['2027-01-01', '2027-01-06', 6, 38], [$wind['from'], $wind['to'], $wind['days'], $wind['resorts']]);
        $this->assertSame(10, $wind['showed'], 'resorts that have shown a hold');
    }

    public function testNoFigureFromTooFewCasesOrTooFewDays()
    {
        $calm = $this->many(40, []);
        $this->assertNull(TrackRecord::wind(array_merge($calm, $this->many(29, ['kinds' => 'wind'])))['warned']['pct']);
        $this->assertFalse(TrackRecord::wind(array_merge($calm, $this->many(29, ['kinds' => 'wind'])))['ready']);
        $this->assertSame(0, TrackRecord::wind(array_merge($calm, $this->many(30, ['kinds' => 'wind'])))['warned']['pct']);
        // One storm at 200 resorts is four days, not 200 cases.
        $storm = TrackRecord::wind(array_merge($calm, $this->many(200, ['kinds' => 'wind', 'holds_11' => 1], 4)));
        $this->assertSame([null, 200, 4], [$storm['warned']['pct'], $storm['warned']['of'], $storm['warned']['days']]);
        $this->assertFalse($storm['ready']);
        $none = TrackRecord::wind([]);
        $this->assertSame([false, null, null, 0, 0], [$none['ready'], $none['from'], $none['warned']['pct'], $none['days'], $none['idle']]);
    }

    public function testDaysThatSayNothingAboutWindAreLeftOut()
    {
        $wind = TrackRecord::wind([
            $this->logged(['lifts_open_11' => 0, 'lifts_open_14' => 0]),                     // midweek, early season, or shut for wind and marked closed
            $this->logged(['lifts_open_11' => 0, 'lifts_open_14' => 0, 'holds_11' => 3]),   // everything on hold: counts
            $this->logged(['lifts_open_11' => 0, 'lifts_open_14' => null]),
            $this->logged(['rating' => 'closed', 'kinds' => 'day']),
            $this->logged(['lifts_open_11' => null, 'lifts_open_14' => null, 'holds_11' => null, 'holds_14' => null]), // no report came
            $this->logged(['lifts_total' => null]),
            $this->logged(['kinds' => 'rain,windy']),                                       // not our word
        ]);
        $this->assertSame([2, 2, 1, 0], [$wind['idle'], $wind['calm']['of'], $wind['calm']['hits'], $wind['warned']['of']]);
    }

    /** One resort's days: $warned of them warned ($heldWarned with a hold), $quiet not ($heldQuiet with one). */
    protected function resortDays(int $resort, int $warned, int $heldWarned, int $quiet, int $heldQuiet): array
    {
        $day = fn (int $i, string $kinds, bool $held) => $this->logged(['resort_id' => $resort, 'date' => sprintf('2027-01-%02d', $i), 'kinds' => $kinds, 'holds_11' => $held ? 1 : 0]);
        return array_merge(
            array_map(fn ($i) => $day($i, 'wind', $i <= $heldWarned), $warned ? range(1, $warned) : []),
            array_map(fn ($i) => $day($warned + $i, 'calm', $i <= $heldQuiet), $quiet ? range(1, $quiet) : [])
        );
    }

    public function testAReportThatUsesHoldForSomethingElseIsLeftOut()
    {
        $odd = fn (...$days) => array_column(TrackRecord::wind($this->resortDays(7, ...$days))['odd'], 'resort') === [7];
        $this->assertTrue($odd(2, 2, 5, 5), 'Togari Onsen on January 2: on hold every day, warned or not');
        $this->assertFalse($odd(5, 5, 3, 2), 'Killington: on hold on 7 of 8 days, but we warned on 5');
        $this->assertFalse($odd(5, 5, 4, 3), 'and after another windy day we miss');
        $this->assertFalse($odd(20, 20, 4, 4), 'four days without a warning are too few to judge by, however windy');
        $this->assertTrue($odd(0, 0, 10, 8));
        $this->assertFalse($odd(0, 0, 10, 7), 'a mountain we often miss stays in: those are our misses');

        // The figures without it, and with it beside them.
        $rest = array_merge($this->many(8, ['kinds' => 'wind', 'holds_11' => 1]), $this->many(24, ['kinds' => 'wind']), $this->many(2, ['holds_11' => 1]), $this->many(38, []));
        $rest = array_map(fn ($r) => ['resort_id' => $r['resort_id'] + 100] + $r, $rest);
        $wind = TrackRecord::wind(array_merge($rest, $this->resortDays(7, 2, 2, 5, 5)));
        $this->assertSame([['resort' => 7, 'held' => 5, 'of' => 5]], $wind['odd']);
        $this->assertSame([[8, 32, 25], [2, 40, 5]], [[$wind['warned']['hits'], $wind['warned']['of'], $wind['warned']['pct']], [$wind['calm']['hits'], $wind['calm']['of'], $wind['calm']['pct']]]);
        $this->assertSame([[10, 34, 29], [7, 45, 16]], [[$wind['withOdd']['warned']['hits'], $wind['withOdd']['warned']['of'], $wind['withOdd']['warned']['pct']],
            [$wind['withOdd']['calm']['hits'], $wind['withOdd']['calm']['of'], $wind['withOdd']['calm']['pct']]]);
        $this->assertSame([38, 8], [$wind['resorts'], $wind['showed']], 'and it is not among the resorts counted');
        // With none left out the two are the same.
        $plain = TrackRecord::wind($rest);
        $this->assertSame([[], $plain['warned'], $plain['calm']], [$plain['odd'], $plain['withOdd']['warned'], $plain['withOdd']['calm']]);
        // Nor does its own page get a record, which would read as five misses out of five.
        $this->assertNull(TrackRecord::windText($this->resortDays(7, 6, 6, 5, 5)));
        $this->assertNotNull(TrackRecord::windText($this->resortDays(7, 5, 5, 3, 2)));
    }

    public function testAShareIsNeverRoundedToAllOrNothing()
    {
        $this->assertSame([99, 100, 1, 0, 50], [TrackRecord::percent(999, 1000), TrackRecord::percent(1000, 1000), TrackRecord::percent(1, 1000), TrackRecord::percent(0, 1000), TrackRecord::percent(1, 2)]);
    }

    /** A finished resort day: what we said 1, 2 and 3 days ahead, and how it ended. */
    protected function day(int $i, ?array $snow, ?array $making = null, ?array $rating = null, bool $us = true): array
    {
        $keys = [1, 2, 3, 'last'];
        $pair = fn ($v) => $v ? array_combine($keys, $v) : null;
        return ['resort' => $i, 'date' => sprintf('2026-12-%02d', 10 + $i % 7), 'us' => $us, 'snow' => $pair($snow), 'making' => $pair($making), 'rating' => $pair($rating)];
    }

    public function testNewSnowSaidAgainstTheLastForecast()
    {
        $cases = [];
        foreach (range(1, 30) as $i) { $cases[] = $this->day($i, [2.0, 1.0, 0.9, 1.0]); }      // held a day ahead; three days ahead we hadn't said it
        foreach (range(31, 40) as $i) { $cases[] = $this->day($i, [1.5, 7.0, 0.0, 0.4], us: false); } // said, and it came to less than an inch
        foreach (range(41, 60) as $i) { $cases[] = $this->day($i, [0.0, 0.0, 0.0, 0.0]); }     // dry, and we'd said so: no case either way
        $snow = TrackRecord::forecasts($cases)['snow'];
        $this->assertTrue($snow['ready']);
        $this->assertSame([75, 30, 10, 40, 7, 40], [$snow['said'][1]['pct'], $snow['said'][1]['hits'], $snow['said'][1]['misses'], $snow['said'][1]['of'], $snow['said'][1]['days'], $snow['said'][1]['resorts']]);
        $this->assertSame([0, null], [$snow['said'][3]['of'], $snow['said'][3]['pct']]);
        // Snow we missed is counted as plainly: the same 30 days, however far ahead.
        $this->assertSame([[30, 30, 100], [30, 30, 100], [0, 30, 0]], array_map(fn ($a) => [$snow['fell'][$a]['hits'], $snow['fell'][$a]['of'], $snow['fell'][$a]['pct']], [1, 2, 3]));
        $this->assertSame([10, 10, null], [$snow['big'][2]['misses'], $snow['big'][2]['of'], $snow['big'][2]['pct']]);
        $this->assertSame([60, 50], [$snow['cases'], $snow['us']]);
    }

    public function testSnowmakingHoursLeaveTheEasyDaysOut()
    {
        $cases = [];
        foreach (range(1, 40) as $i) { $cases[] = $this->day($i, null, [24, 24, 24, 24]); } // cold all day: easy
        foreach (range(41, 50) as $i) { $cases[] = $this->day($i, null, [0, 0, 0, 0]); }
        foreach (range(51, 74) as $i) { $cases[] = $this->day($i, null, [10, 11, 0, 8]); }  // 2 hours out, 3 hours out, far out
        foreach (range(75, 80) as $i) { $cases[] = $this->day($i, null, [24, 8, 8, 9]); }
        $making = TrackRecord::forecasts($cases)['making'];
        $this->assertSame([[24, 30, 80], [6, 30, 20], [6, 30, 20]], array_map(fn ($a) => [$making['mixed'][$a]['hits'], $making['mixed'][$a]['of'], $making['mixed'][$a]['pct']], [1, 2, 3]));
        $this->assertSame([74, 80], [$making['all'][1]['hits'], $making['all'][1]['of']]);
        $this->assertFalse(TrackRecord::forecasts(array_slice($cases, 0, 79))['making']['ready'], '29 days that could go either way, and 50 easy ones');
        // A day we'd called mixed that ended cold throughout counts, as the miss it was.
        $called = TrackRecord::forecasts([...$cases, $this->day(81, null, [12, 24, 24, 24])])['making']['mixed'];
        $this->assertSame([[24, 31], [7, 31]], [[$called[1]['hits'], $called[1]['of']], [$called[2]['hits'], $called[2]['of']]]);
    }

    public function testRatingsThatMoved()
    {
        $cases = [];
        foreach (range(1, 21) as $i) { $cases[] = $this->day($i, null, null, ['good', 'good', 'fair', 'good']); }
        foreach (range(22, 30) as $i) { $cases[] = $this->day($i, null, null, ['good', 'powder', 'powder', 'poor']); }
        $ratings = TrackRecord::forecasts($cases)['ratings'];
        $this->assertTrue($ratings['ready']);
        $this->assertSame([70, 70, 0], [$ratings['same'][1]['pct'], $ratings['same'][2]['pct'], $ratings['same'][3]['pct']]);
        $this->assertSame([[1 => 0, 2 => 0, 3 => 21], [1 => 9, 2 => 9, 3 => 9]], [$ratings['up'], $ratings['down']]);
        $this->assertFalse(TrackRecord::forecasts([])['ratings']['ready']);
        // It survives being kept as JSON.
        $this->assertEquals($ratings, json_decode(json_encode($ratings), true));
    }

    public function testWhatSkiersSaidByTheMorningsRating()
    {
        $row = fn ($i, $rating, $answer) => (object) ['resort_id' => $i, 'date' => sprintf('2027-01-%02d', 1 + $i % 6), 'rating' => $rating, 'answer' => $answer];
        $rows = [];
        foreach (range(1, 20) as $i) { $rows[] = $row($i, 'good', $i % 2 ? 'great' : 'good'); }
        foreach (range(21, 30) as $i) { $rows[] = $row($i, 'powder', 'ok'); }
        foreach (range(31, 40) as $i) { $rows[] = $row($i, 'poor', 'good'); }
        $rows[] = $row(41, 'closed', 'great');
        $skiers = TrackRecord::skiers($rows);
        $this->assertSame([true, 67, 20, 10], [$skiers['ready'], $skiers['good']['pct'], $skiers['good']['hits'], $skiers['good']['misses']]);
        $this->assertSame([10, null, 0], [$skiers['poor']['of'], $skiers['poor']['pct'], $skiers['fair']['of']]);
        $this->assertFalse(TrackRecord::skiers(array_slice($rows, 0, 29))['ready']);
        // Sixty answers about one hill's two days say how two days were, no more.
        $this->assertFalse(TrackRecord::skiers(array_map(fn ($i) => (object) (['date' => '2027-01-0' . (1 + $i % 2)] + (array) $row(1, 'good', 'great')), range(1, 60)))['ready']);
    }

    public function testWhatChangedSinceYesterday()
    {
        $day = fn ($date, $name, $rating, $kinds = []) => ['date' => $date, 'name' => $name, 'rating' => $rating, 'reasons' => array_map(fn ($k) => ['kind' => $k], $kinds)];
        $days = [$day('2027-01-08', 'Today', 'good'), $day('2027-01-09', 'Tomorrow', 'fair'), $day('2027-01-10', 'Sunday', 'powder')];
        $say = fn ($before, $now = null) => TrackRecord::movedText($now ?? $days, $before);
        $this->assertNull($say([]), 'no ratings kept yesterday');
        $this->assertNull($say(['2027-01-08' => 'good', '2027-01-09' => 'fair', '2027-01-10' => 'powder']), 'nothing moved');
        $this->assertSame('Sunday was Fair in yesterday’s first forecast, so it’s looking better.', $say(['2027-01-08' => 'good', '2027-01-10' => 'fair']));
        $this->assertSame('Tomorrow was a powder day in yesterday’s first forecast, so it’s looking worse.', $say(['2027-01-09' => 'powder']));
        $this->assertSame('Better than in yesterday’s first forecast: today (was Poor) and Sunday (was Good).', $say(['2027-01-08' => 'poor', '2027-01-10' => 'good']));
        $this->assertSame('Better than in yesterday’s first forecast: today (was Fair) and Sunday (was Good). Worse: tomorrow (was Good).', $say(['2027-01-08' => 'fair', '2027-01-09' => 'good', '2027-01-10' => 'good']));
        $worse = [$day('2027-01-08', 'Today', 'poor'), $day('2027-01-09', 'Tomorrow', 'poor'), $day('2027-01-10', 'Sunday', 'poor')];
        $this->assertSame('Worse than in yesterday’s first forecast: today (was Good), tomorrow (was Good) and Sunday (was Fair).', $say(['2027-01-08' => 'good', '2027-01-09' => 'good', '2027-01-10' => 'fair'], $worse));
        // Closed on either side is no forecast, and a day it may not open says nothing.
        $this->assertNull($say(['2027-01-08' => 'closed']));
        $this->assertNull($say(['2027-01-08' => 'good'], [$day('2027-01-08', 'Today', 'closed')]));
        $this->assertNull($say(['2027-01-08' => 'poor'], [$day('2027-01-08', 'Today', 'good', ['snow', 'unopened'])]));
    }

    public function testOneMountainsWindRecord()
    {
        $days = fn ($n, $over, $month = 1) => array_map(fn ($i) => $this->logged($over + ['date' => sprintf('2027-%02d-%02d', $month, $i)]), range(1, $n));
        $this->assertNull(TrackRecord::windText($days(4, ['kinds' => 'wind'])), 'four warnings are too few');
        // Days with nothing running don't count, either as warnings or as the start of the record.
        $this->assertNull(TrackRecord::windText(array_merge($days(4, ['kinds' => 'wind']), $days(3, ['kinds' => 'wind', 'lifts_open_11' => 0, 'lifts_open_14' => 0]))));
        $this->assertSame('Since January 1 we’ve warned of wind here on 5 days when lifts ran or were on hold. A lift was on hold on none of them.', TrackRecord::windText($days(5, ['kinds' => 'wind'])));
        $this->assertSame('Since January 1 we’ve warned of wind here on 8 days when lifts ran or were on hold. A lift was on hold on 5 of them, and on 1 of the 21 days we didn’t warn.',
            TrackRecord::windText(array_merge($days(5, ['kinds' => 'wind', 'holds_11' => 1]), $days(3, ['kinds' => 'wind'], 2), $days(20, [], 2), $days(1, ['holds_14' => 2], 3))));
        $this->assertStringContainsString('on hold on all of them, and on none of the 6 days', TrackRecord::windText(array_merge($days(5, ['kinds' => 'wind', 'holds_14' => 4]), $days(6, [], 2))));
    }

    public function testWhatSkiersSaidInALine()
    {
        $this->assertNull(DayVotes::text('2027-01-01', ['good' => 4]));
        $this->assertSame('12 answers for Friday, January 1: mostly Good (2 Great, 8 Good, 2 OK).', DayVotes::text('2027-01-01', ['ok' => 2, 'good' => 8, 'great' => 2]));
        $this->assertSame('5 answers for Friday, January 1: Poor.', DayVotes::text('2027-01-01', ['poor' => 5]));
        // Half isn't most.
        $this->assertSame('6 answers for Friday, January 1: mixed (3 Great, 3 Poor).', DayVotes::text('2027-01-01', ['great' => 3, 'poor' => 3, 'nonsense' => 9]));
    }

    public function testWhichDaysCountAsOpen()
    {
        $open = fn (array $over) => DayVotes::wasOpen((object) ($over + ['rating' => 'good', 'kinds' => 'snow', 'lifts_open_11' => null, 'lifts_open_14' => null]));
        $this->assertTrue($open([]), 'rated, and no lift report to say otherwise');
        $this->assertTrue($open(['rating' => 'poor', 'kinds' => null, 'lifts_open_11' => 0, 'lifts_open_14' => 3]), 'a late start');
        $this->assertFalse($open(['rating' => 'closed', 'kinds' => 'day']));
        $this->assertFalse($open(['lifts_open_11' => 0]), 'its own report has nothing running');
        $this->assertTrue($open(['kinds' => 'evening,snow', 'lifts_open_11' => 0, 'lifts_open_14' => 0]), 'reports come before an evening hill opens');
        $this->assertFalse($open(['kinds' => 'check,snow']), 'we only said to check first');
        $this->assertTrue($open(['kinds' => 'unopened,snow', 'lifts_open_11' => 2]), 'and then lifts ran');
    }

    public function testAReportThatMisusesHoldTeachesNoWindLimit()
    {
        $day = fn (bool $warned, int $holds) => (object) ['rating' => 'good', 'kinds' => $warned ? 'snow,wind' : 'snow', 'gust_mph' => 40, 'lifts_total' => 9, 'lifts_open_11' => 7, 'holds_11' => $holds, 'lifts_open_14' => 7, 'holds_14' => 0];
        // On hold on every calm day: the word means something else there.
        $this->assertTrue(TrackRecord::misusesHolds(array_fill(0, 5, $day(false, 2))));
        // On hold on windy days, or on too few calm ones to say: it means what it says.
        $this->assertFalse(TrackRecord::misusesHolds([...array_fill(0, 6, $day(true, 2)), ...array_fill(0, 3, $day(false, 1))]));
        $this->assertFalse(TrackRecord::misusesHolds([...array_fill(0, 3, $day(false, 2)), ...array_fill(0, 3, $day(false, 0))]));
        $this->assertFalse(TrackRecord::misusesHolds([]));
    }
}
