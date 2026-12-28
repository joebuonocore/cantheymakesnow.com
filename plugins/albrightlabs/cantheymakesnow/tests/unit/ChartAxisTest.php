<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\ForecastChart;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowChart;

require_once __DIR__ . '/../../classes/WeatherService.php';
require_once __DIR__ . '/../../classes/ForecastChart.php';
require_once __DIR__ . '/../../classes/SnowChart.php';

class ChartAxisTest extends TestCase
{
    const VERMONT = ['America/New_York', 44.93, -72.5];

    /** A 72-hour snow chart of 6-hour bars. */
    private function snowAxis(string $start, array $place = self::VERMONT): array
    {
        $first = Carbon::parse($start)->utc();
        $buckets = array_map(fn ($i) => [
            'start' => $first->copy()->addHours($i * 6), 'end' => $first->copy()->addHours($i * 6 + 6), 'in' => 0.5,
        ], range(0, 11));
        return (new SnowChart())->build($buckets, ...$place)['axis'];
    }

    public function test_midnight_is_drawn_at_midnight_not_at_the_next_bar()
    {
        $axis = $this->snowAxis('2026-11-30T14:00:00-05:00'); // bars start at 2 PM, 8 PM, 2 AM...

        $midnight = round(10 / 72 * 100, 2); // 10 hours in; the next bar starts at 12
        $this->assertSame(['Today', 'Tue', 'Wed', 'Thu'], array_column($axis['days'], 'label'));
        $this->assertSame([null, 'Dec 1', 'Dec 2', 'Dec 3'], array_column($axis['days'], 'date'));
        $this->assertEqualsWithDelta($midnight, $axis['days'][1]['left'], 0.01);
        $this->assertEqualsWithDelta(100, array_sum(array_column($axis['days'], 'width')), 0.05);

        $this->assertSame(['6 PM', '12 AM', '6 AM', '12 PM'], array_slice(array_column($axis['hours'], 'label'), 0, 4));
        $this->assertSame([false, true, false, true], array_slice(array_column($axis['hours'], 'major'), 0, 4));
        $this->assertEqualsWithDelta($midnight, $axis['hours'][1]['x'], 0.01);
    }

    public function test_night_follows_the_sun_and_crosses_midnight_once()
    {
        $sky = $this->snowAxis('2026-11-30T14:00:00-05:00')['sky'];

        // Day and night alternate and fill the chart. 2 PM is daylight; sunset is a little after 4 PM.
        $this->assertSame([false, true, false, true, false, true, false], array_column($sky, 'night'));
        $this->assertEqualsWithDelta(100, array_sum(array_column($sky, 'width')), 0.05);
        $this->assertEqualsWithDelta(2.2, $sky[1]['left'] / 100 * 72, 0.4);
        $this->assertEqualsWithDelta(15, $sky[1]['width'] / 100 * 72, 0.5);
    }

    public function test_both_charts_share_the_scale()
    {
        $start = Carbon::parse('2026-11-30T14:00:00-05:00')->utc();
        $series = array_map(fn ($i) => [
            'time' => $start->copy()->addHours($i), 'wetBulbC' => -3.0, 'tier' => 'marginal', 'snow' => true,
        ], range(0, 47));
        $axis = (new ForecastChart())->build($series, ...self::VERMONT)['axis'];

        $this->assertSame(['Today', 'Tue', 'Wed'], array_column($axis['days'], 'label'));
        $this->assertEqualsWithDelta(10 / 48 * 100, $axis['days'][1]['left'], 0.01);
        $this->assertEqualsWithDelta(34 / 48 * 100, $axis['days'][2]['left'], 0.01);
    }

    public function test_the_clock_change_keeps_midnight_and_the_hours_right()
    {
        // Clocks go back on Nov 1, 2026, so that day is 25 hours long.
        $axis = $this->snowAxis('2026-10-31T18:00:00-04:00');
        $this->assertEqualsWithDelta(6 / 72 * 100, $axis['days'][1]['left'], 0.01);
        $this->assertEqualsWithDelta(25 / 72 * 100, $axis['days'][1]['width'], 0.02);
        $noon = array_values(array_filter($axis['hours'], fn ($h) => $h['label'] === '12 PM'))[0];
        $this->assertEqualsWithDelta(19 / 72 * 100, $noon['x'], 0.01);
    }

    public function test_polar_night_is_all_night()
    {
        $sky = $this->snowAxis('2026-12-20T12:00:00-09:00', ['America/Anchorage', 71.29, -156.79])['sky'];
        $this->assertSame([['left' => 0.0, 'width' => 100.0, 'night' => true]], $sky);
    }

    public function testTheSunOnTheRightDayInEveryTimeZone()
    {
        // Local noon in New Zealand's summer is the day before in UTC.
        foreach ([['Pacific/Auckland', -45.0, 168.7], ['Australia/Sydney', -36.5, 148.3], ['Asia/Tokyo', 42.9, 140.7], ['America/New_York', 43.6, -72.8], ['America/Los_Angeles', 39.2, -120.2], ['America/Anchorage', 61.0, -149.1]] as [$tz, $lat, $lon]) {
            foreach (['2026-12-28', '2027-03-20', '2027-07-10', '2027-10-05'] as $date) {
                $noon = \Carbon\Carbon::parse($date . ' 12:00', $tz);
                $sun = \AlbrightLabs\CanTheyMakeSnow\Classes\ForecastChart::sun($noon->copy()->startOfDay(), $lat, $lon);
                $this->assertSame($date, \Carbon\Carbon::createFromTimestamp($sun['sunrise'], $tz)->toDateString(), "{$tz} sunrise");
                $this->assertSame($date, \Carbon\Carbon::createFromTimestamp($sun['sunset'], $tz)->toDateString(), "{$tz} sunset");
                $this->assertTrue($sun['sunrise'] < $noon->timestamp && $noon->timestamp < $sun['sunset'], "{$tz} noon is daytime on {$date}");
            }
        }
    }
}
