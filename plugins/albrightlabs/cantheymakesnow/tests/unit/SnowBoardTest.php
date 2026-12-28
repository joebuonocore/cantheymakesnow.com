<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowBoard;

require_once __DIR__ . '/../../classes/WeatherService.php';
require_once __DIR__ . '/../../classes/SnowBoard.php';

class SnowBoardTest extends TestCase
{
    private Carbon $now;

    protected function setUp(): void
    {
        $this->now = Carbon::parse('2026-12-10T18:00:00Z'); // 1 PM in New York
    }

    private function row(string $name, ?float $in24, ?float $in48, ?float $in72): array
    {
        return ['name' => $name, 'state' => 'VT', 'url' => "/resorts/{$name}", 'tier' => null, 'totals' => [24 => $in24, 48 => $in48, 72 => $in72], 'when' => null];
    }

    public function testRanksByTheChosenWindowThenName()
    {
        $rows = [
            $this->row('Bolton', 1.0, 4.0, 5.0),
            $this->row('Stowe', 3.0, 6.0, 6.0),
            $this->row('Jay', 0.0, 4.0, 9.0),
            $this->row('Alta', 0.5, 4.0, 4.0),
        ];

        $this->assertSame(['Stowe', 'Alta', 'Bolton', 'Jay'], array_column(SnowBoard::rank($rows, 48), 'name'));
        $this->assertSame(['Jay', 'Stowe', 'Bolton', 'Alta'], array_column(SnowBoard::rank($rows, 72), 'name'));
        $this->assertSame(['Stowe', 'Bolton', 'Alta', 'Jay'], array_column(SnowBoard::rank($rows, 24), 'name'));
    }

    public function testDropsResortsWithOnlyATraceInEveryWindow()
    {
        $rows = [
            $this->row('Dry', 0.0, 0.0, 0.05),
            $this->row('Unknown', null, null, null),
            $this->row('Later', 0.0, 0.0, 2.0),
        ];

        // "Later" stays (the 72-hour view shows it); the page hides it at 48 hours.
        $this->assertSame(['Later'], array_column(SnowBoard::rank($rows, 48), 'name'));
    }

    public function testRowCastsStoredDecimals()
    {
        $row = SnowBoard::row([
            'name' => 'Stowe', 'state' => 'VT', 'url' => '/resorts/stowe-mountain-resort', 'tier' => 'great',
            'totals' => [24 => '1.5', 48 => '6.2', 72 => null],
        ], $this->now);

        $this->assertSame([24 => 1.5, 48 => 6.2, 72 => null], $row['totals']);
        $this->assertSame('great', $row['tier']);
        $this->assertNull($row['when']);
    }

    public function testWhenAStormIsStillToCome()
    {
        // 9 PM to 6 AM New York time.
        $start = Carbon::parse('2026-12-11T02:00:00Z');
        $end = Carbon::parse('2026-12-11T11:00:00Z');

        $this->assertSame('Tonight 9 PM – 6 AM', SnowBoard::when($start, $end, 'America/New_York', $this->now, 'great'));
    }

    public function testWhenAStormStartsAndEndsTheSameDay()
    {
        // Saturday midnight to noon, New York time.
        $start = Carbon::parse('2026-12-12T05:00:00Z');
        $end = Carbon::parse('2026-12-12T17:00:00Z');

        $this->assertSame('Sat 12 AM – 12 PM', SnowBoard::when($start, $end, 'America/New_York', $this->now, 'great'));
    }

    public function testWhenAStormHasStarted()
    {
        $start = Carbon::parse('2026-12-10T15:00:00Z');
        $end = Carbon::parse('2026-12-11T23:00:00Z'); // 6 PM tomorrow in New York

        $this->assertSame('Now until tomorrow night 6 PM', SnowBoard::when($start, $end, 'America/New_York', $this->now, 'great'));
    }

    private function smRow(string $name, ?int $hours, int $great = 0, ?float $coldest = null): array
    {
        return ['name' => $name, 'totals' => [24 => 0.0, 48 => 0.0, 72 => 0.0], 'snowmaking' => ['hours' => $hours, 'greatHours' => $great, 'coldestWetBulbC' => $coldest, 'starts' => null]];
    }

    public function testRanksSnowmakingByHoursThenGreatHoursThenColdest()
    {
        $rows = SnowBoard::rankSnowmaking([
            $this->smRow('Bolton', 12, 2, -4.5),
            $this->smRow('Stowe', 18, 9, -8.0),
            $this->smRow('Jay', 12, 2, -6.0),
            $this->smRow('Alta', 12, 5, -3.0),
            $this->smRow('None', 0),
            $this->smRow('Unknown', null),
        ]);

        $this->assertSame(['Stowe', 'Alta', 'Jay', 'Bolton'], array_column($rows, 'name'));
    }

    public function testSnowmakingRowAndStartLabel()
    {
        $row = SnowBoard::row([
            'name' => 'Stowe', 'state' => 'VT', 'url' => '/resorts/stowe', 'totals' => [],
            'timeZone' => 'America/New_York', 'smHours' => '14', 'smGreatHours' => '6', 'smColdest' => '-7.25',
            'smNextStart' => Carbon::parse('2026-12-11T02:00:00Z'),
        ], $this->now);

        $this->assertSame(['hours' => 14, 'greatHours' => 6, 'coldestWetBulbC' => -7.25, 'starts' => 'tonight 9 PM'], $row['snowmaking']);
        $this->assertSame('now', SnowBoard::startLabel(Carbon::parse('2026-12-10T17:00:00Z'), 'America/New_York', $this->now, 'great'));
        $this->assertNull(SnowBoard::startLabel(null, 'America/New_York', $this->now, 'great'));
    }

    public function testBestRanksNewSnowThenSnowmakingNow()
    {
        $row = fn ($name, $in24, $tier, $hours = 0) => ['name' => $name, 'tier' => $tier, 'totals' => [24 => $in24, 48 => $in24, 72 => $in24], 'snowmaking' => ['hours' => $hours]];
        $rows = SnowBoard::rankBest([
            $row('Warm and dry', 0.0, 'too_warm'),
            $row('Marginal', 0.0, 'marginal', 30),
            $row('Ideal', 0.0, 'ideal', 10),
            $row('Dusting', 0.3, 'too_warm'),
            $row('Powder', 4.0, 'great'),
            $row('Great', 0.0, 'great', 48),
        ]);

        $this->assertSame(['Powder', 'Dusting', 'Ideal', 'Great', 'Marginal'], array_column($rows, 'name'));
        $this->assertSame(['Open'], array_column(SnowBoard::rankBest([$row('Not open yet', 9.0, 'ideal') + ['closed' => true], $row('Open', 1.0, 'great')]), 'name'));
    }

    public function testCompareDaysMarksTheBestResortEachDay()
    {
        $day = fn ($date, $in, $sm) => ['date' => $date, 'label' => 'X', 'snowIn' => $in, 'smHours' => $sm];
        $days = SnowBoard::compareDays([
            ['slug' => 'stowe', 'daily' => [$day('2026-12-10', 0.0, 10), $day('2026-12-11', 3.0, 0)]],
            ['slug' => 'jay', 'daily' => [$day('2026-12-10', 0.0, 20), $day('2026-12-11', 1.0, 24), $day('2026-12-12', 0.0, 0)]],
        ]);

        $this->assertSame(['2026-12-10', '2026-12-11', '2026-12-12'], array_column($days, 'date'));
        $this->assertSame('jay', $days[0]['best']);   // more snowmaking hours
        $this->assertSame('stowe', $days[1]['best']); // more snow wins
        $this->assertNull($days[2]['best']);          // nothing anywhere
        $this->assertNull($days[2]['cells']['stowe']);
        // Never a hill that's closed that day, or may not open.
        $cell = fn (?string $rating, float $snow, bool $check = false) => [['date' => '2026-12-28', 'label' => 'Mon', 'snowIn' => $snow, 'smHours' => 0, 'rating' => $rating, 'check' => $check]];
        $this->assertSame('open', SnowBoard::compareDays([
            ['slug' => 'shut', 'daily' => $cell('closed', 12)], ['slug' => 'maybe', 'daily' => $cell('good', 9, true)], ['slug' => 'open', 'daily' => $cell('fair', 2)],
        ])[0]['best']);
    }

    public function testNoWhenForAFinishedStormOrMissingTimeZone()
    {
        $this->assertNull(SnowBoard::when(Carbon::parse('2026-12-10T06:00:00Z'), Carbon::parse('2026-12-10T12:00:00Z'), 'America/New_York', $this->now, 'great'));
        $this->assertNull(SnowBoard::when(Carbon::parse('2026-12-11T02:00:00Z'), Carbon::parse('2026-12-11T11:00:00Z'), null, $this->now));
    }
}
