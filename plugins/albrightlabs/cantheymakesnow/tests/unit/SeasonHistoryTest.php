<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory;

require_once __DIR__ . '/../../classes/WeatherService.php';
require_once __DIR__ . '/../../classes/SeasonHistory.php';

class SeasonHistoryTest extends TestCase
{
    private function row(string $utc, ?float $base, ?float $summit = null, ?float $snow = 0.0): array
    {
        return ['hour' => Carbon::parse($utc, 'UTC'), 'base' => $base, 'summit' => $summit, 'snow' => $snow];
    }

    public function testGroupsByLocalWeekAndCountsEitherZone()
    {
        $weeks = SeasonHistory::weekly([
            $this->row('2026-11-16T03:00:00Z', 1.0, -3.0, 0.5),  // Sun 10 PM in New York: week of Nov 9
            $this->row('2026-11-16T06:00:00Z', -5.0, null, 0.25), // Mon 1 AM: week of Nov 16, great
            $this->row('2026-11-16T07:00:00Z', 1.0, 0.5),         // too warm
            $this->row('2026-11-16T08:00:00Z', null, -2.5, null), // summit only
        ], 'America/New_York');

        $this->assertSame(['2026-11-09', '2026-11-16'], array_column($weeks, 'start'));
        $this->assertSame('Nov 16', $weeks[1]['label']);
        $this->assertSame([1, 2], array_column($weeks, 'smHours'));
        $this->assertSame([0, 1], array_column($weeks, 'greatHours'));
        $this->assertSame([0.5, 0.3], array_column($weeks, 'snowIn'));
        $this->assertSame([1, 3], array_column($weeks, 'hoursLogged'));
    }

    public function testSeasonStartsOnOctoberFirst()
    {
        $this->assertSame('2026-10-01', SeasonHistory::seasonStart(Carbon::parse('2026-11-17'))->format('Y-m-d'));
        $this->assertSame('2026-10-01', SeasonHistory::seasonStart(Carbon::parse('2027-02-01'))->format('Y-m-d'));
    }

    public function testWatchRanksByTotalThenSoFar()
    {
        $rows = SeasonHistory::rankWatch([
            ['name' => 'B', 'soFar' => 10, 'next7' => 50],
            ['name' => 'A', 'soFar' => 40, 'next7' => 20],
            ['name' => 'C', 'soFar' => 0, 'next7' => 100],
        ]);

        $this->assertSame(['C', 'A', 'B'], array_column($rows, 'name'));
        $this->assertSame([100, 60, 60], array_column($rows, 'total'));
    }

    public function testDaysSplitByLocalDate()
    {
        $days = SeasonHistory::days([
            $this->row('2026-12-03T04:00:00Z', -3.0, -5.0, 0.4), // Dec 2, 11 PM in New York
            $this->row('2026-12-03T05:00:00Z', 1.0, -1.0, 0.0),  // Dec 3, midnight: too warm
            $this->row('2026-12-03T06:00:00Z', -8.0, null, 0.25),
        ], 'America/New_York');

        $this->assertSame(['2026-12-02', '2026-12-03'], array_keys($days));
        $this->assertSame(['snow_in' => 0.4, 'date' => '2026-12-02', 'sm_hours' => 1, 'great_hours' => 1, 'coldest_wb' => -5.0, 'hours_logged' => 1], $days['2026-12-02']);
        $this->assertSame([1, 1, -8.0, 0.25, 2], [$days['2026-12-03']['sm_hours'], $days['2026-12-03']['great_hours'], $days['2026-12-03']['coldest_wb'], $days['2026-12-03']['snow_in'], $days['2026-12-03']['hours_logged']]);
    }

    public function testSeasonStats()
    {
        $rows = [];
        // New York: Dec 2, 10 PM to Dec 3, 2 AM cold, then a gap in the log, then two more cold hours.
        foreach (['03:00', '04:00', '05:00', '06:00', '07:00'] as $h) {
            $rows[] = $this->row("2026-12-03T{$h}:00Z", -3.0, -5.0);
        }
        $rows[] = $this->row('2026-12-03T09:00:00Z', -9.5, null, 2.0); // after a missing hour
        $rows[] = $this->row('2026-12-03T10:00:00Z', -6.0, null, 1.5);
        $rows[] = $this->row('2026-12-03T20:00:00Z', 4.0, 1.0, 0.0);   // warm afternoon

        $s = SeasonHistory::seasonStats($rows, 'America/New_York');

        $this->assertSame('2026-12-03T03:00:00+00:00', $s['since']);
        $this->assertSame([8, 7, 7, 87.5], [$s['hoursLogged'], $s['smHours'], $s['greatHours'], $s['smShare']]);
        // The gap ends the first run: 5 hours, not 7.
        $this->assertSame(['hours' => 5, 'start' => '2026-12-03T03:00:00+00:00', 'end' => '2026-12-03T08:00:00+00:00'], $s['longestWindow']);
        $this->assertSame('2026-12-03T03:00:00+00:00', $s['firstSnowmaking']);
        $this->assertSame(['wetBulbC' => -9.5, 'at' => '2026-12-03T09:00:00+00:00'], $s['coldest']);
        $this->assertSame('2026-12-03', $s['bestDay']['date']);  // 5 of the 7 hours fall on Dec 3 local (the first two are Dec 2, 10 and 11 PM)
        $this->assertSame(5, $s['bestDay']['smHours']);
        $this->assertSame(['date' => '2026-12-03', 'snowIn' => 3.5], $s['snowiestDay']);
        $this->assertSame(3.5, $s['snowIn']);
    }

    public function testSeasonStatsBestDayTieGoesToMoreGreatHoursThenColder()
    {
        $s = SeasonHistory::seasonStats([
            $this->row('2026-12-04T17:00:00Z', -2.5),  // Dec 4: marginal
            $this->row('2026-12-05T17:00:00Z', -4.5),  // Dec 5: great
            $this->row('2026-12-06T17:00:00Z', -6.0),  // Dec 6: great and colder
        ], 'America/New_York');

        $this->assertSame('2026-12-06', $s['bestDay']['date']);
        $this->assertNull($s['snowiestDay']);
        $this->assertNull(SeasonHistory::seasonStats([], 'America/New_York'));
    }
}
