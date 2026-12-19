<?php namespace AlbrightLabs\CanTheyMakeSnow\Tests\Unit;

use Carbon\Carbon;
use PluginTestCase;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftAlerts;

class LiftAlertsTest extends PluginTestCase
{
    private function day(string $date, array $lifts, array $trails = []): array
    {
        return ['date' => $date, 'lifts' => $lifts, 'trails' => $trails];
    }

    public function testWhatCountsAsNewlyOpen()
    {
        $week = [
            $this->day('2026-12-15', ['Chair 1'], ['A', 'B']),
            $this->day('2026-12-16', ['Chair 1'], ['A', 'B']),
            $this->day('2026-12-17', ['Chair 1', 'Chair 2'], ['A', 'B']),
        ];
        // Nothing new.
        $this->assertNull(LiftAlerts::compare($this->day('2026-12-18', ['Chair 1'], ['A']), $week));
        // A lift that hadn't run.
        $this->assertSame(['opening' => false, 'closedDays' => 3, 'lifts' => ['Gondola'], 'trails' => []],
            LiftAlerts::compare($this->day('2026-12-18', ['Chair 1', 'Gondola'], ['A', 'C']), $week));
        // Two new trails aren't enough; three are.
        $this->assertNull(LiftAlerts::compare($this->day('2026-12-18', ['Chair 1'], ['A', 'C', 'D']), $week));
        $this->assertSame(['C', 'D', 'E'], LiftAlerts::compare($this->day('2026-12-18', ['Chair 1'], ['A', 'C', 'D', 'E']), $week)['trails']);

        // Running again after a closed spell.
        $closed = [$this->day('2026-12-15', []), $this->day('2026-12-16', []), $this->day('2026-12-17', [])];
        $opening = LiftAlerts::compare($this->day('2026-12-18', ['Chair 1', 'Chair 2'], ['A']), $closed);
        $this->assertTrue($opening['opening']);
        $this->assertSame(['Chair 1', 'Chair 2'], $opening['lifts']);
        $this->assertSame(['Lifts are running again today, the first time in at least 3 days: Chair 1, Chair 2.', '1 newly open trail today, including A.'], LiftAlerts::lines($opening));

        // Too little history (tracking just started): nothing is "new" yet.
        $this->assertNull(LiftAlerts::compare($this->day('2026-12-18', ['Gondola']), array_slice($week, 0, 2)));
    }

    public function testTheDailyLogAndTheSendingWindow()
    {
        $now = Carbon::parse('2026-12-18 17:00', 'UTC');
        LiftAlerts::record(7, '2026-12-18', [['n' => 'Chair 1', 's' => 'open'], ['n' => 'Chair 2', 's' => 'closed']], [['n' => 'A', 's' => 'open']], $now);
        LiftAlerts::record(7, '2026-12-18', [['n' => 'Chair 2', 's' => 'open'], ['n' => 'Chair 1', 's' => 'closed']], [], $now);
        $row = DB::table(LiftAlerts::TABLE)->where('resort_id', 7)->first();
        // Anything open at any refresh that day counts.
        $this->assertSame(['Chair 1', 'Chair 2'], json_decode($row->open_lifts, true));
        $this->assertSame(['A'], json_decode($row->open_trails, true));
        $this->assertSame(1, (int) $row->lifts_open_max);

        foreach (['2026-12-15', '2026-12-16', '2026-12-17'] as $date) {
            LiftAlerts::record(7, $date, [['n' => 'Chair 1', 's' => 'open']], [], $now);
        }
        $this->assertSame(['Chair 2'], LiftAlerts::newlyOpen(7, '2026-12-18')['lifts']);
        $this->assertNull(LiftAlerts::newlyOpen(7, '2026-12-19'));

        // 9 AM to 1 PM at the resort.
        $this->assertTrue(LiftAlerts::inWindow(Carbon::parse('2026-12-18 15:00', 'UTC'), 'America/New_York'));
        $this->assertFalse(LiftAlerts::inWindow(Carbon::parse('2026-12-18 19:00', 'UTC'), 'America/New_York'));
    }
}
