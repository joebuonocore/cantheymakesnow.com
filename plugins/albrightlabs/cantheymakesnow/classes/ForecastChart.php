<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * Geometry for the 48-hour wet-bulb column chart, rendered as inline SVG by
 * the theme. Columns grow from the snowmaking line (WeatherService::
 * SNOWMAKING_THRESHOLD_C): down for hours cold enough to make snow, up for
 * hours too warm. Pure: no framework dependencies.
 */
class ForecastChart
{
    const WIDTH = 480;
    const HEIGHT = 130;
    const PLOT_TOP = 18;
    const PLOT_BOTTOM = 126;
    const BAR_GAP = 2;
    const BAR_RADIUS = 2;
    const MIN_BAR = 2;

    /**
     * date_sun_info() for the calendar date of $day in its own time zone: asked at noon UTC on that
     * date, since local noon in New Zealand's summer is still the day before in UTC.
     */
    public static function sun(Carbon $day, float $lat, float $lon): array
    {
        return date_sun_info(gmmktime(12, 0, 0, $day->month, $day->day, $day->year), $lat, $lon);
    }

    /**
     * @param array $series WeatherService::hourlySeries() output
     */
    public function build(array $series, string $timeZone, float $lat, float $lon): array
    {
        $count = count($series);
        if (!$count) {
            return ['bars' => []];
        }

        $threshold = WeatherService::SNOWMAKING_THRESHOLD_C;
        $values = array_column($series, 'wetBulbC');
        $min = min(min($values), $threshold) - 1;
        $max = max(max($values), $threshold) + 1;
        $scale = (self::PLOT_BOTTOM - self::PLOT_TOP) / ($max - $min);
        $y = fn (float $v) => self::PLOT_TOP + ($max - $v) * $scale;

        $slot = self::WIDTH / $count;
        $barWidth = min(24, $slot - self::BAR_GAP);
        $baseline = $y($threshold);

        $bars = [];
        $coldest = 0;

        foreach ($series as $i => $point) {
            $local = $point['time']->copy()->setTimezone($timeZone);
            $x = $i * $slot + self::BAR_GAP / 2;
            $end = $y($point['wetBulbC']);
            if (abs($end - $baseline) < self::MIN_BAR) {
                $end = $point['snow'] ? $baseline + self::MIN_BAR : $baseline - self::MIN_BAR;
            }

            $bars[] = [
                'x' => round($i * $slot, 2),
                'slot' => round($slot, 2),
                'path' => $this->columnPath($x, $barWidth, $baseline, $end),
                'tier' => $point['tier'],
                'wetBulbC' => $point['wetBulbC'],
                'label' => $local->format('D g A'),
            ];

            if ($point['wetBulbC'] < $series[$coldest]['wetBulbC']) {
                $coldest = $i;
            }
        }

        return [
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
            'plotTop' => self::PLOT_TOP,
            'plotBottom' => self::PLOT_BOTTOM,
            'baseline' => round($baseline, 2),
            'bars' => $bars,
            'axis' => $this->timeAxis($series[0]['time'], end($series)['time']->copy()->addHour(), $timeZone, $lat, $lon),
            'coldest' => [
                'x' => round($coldest * $slot + $slot / 2, 2),
                'y' => round($y($series[$coldest]['wetBulbC']), 2),
                'wetBulbC' => $series[$coldest]['wetBulbC'],
                'snow' => $series[$coldest]['snow'],
                'index' => $coldest,
            ],
        ];
    }

    /**
     * Column from the baseline to $end with a rounded data end and a square base.
     */
    protected function columnPath(float $x, float $w, float $baseline, float $end): string
    {
        $r = min(self::BAR_RADIUS, $w / 2, abs($end - $baseline));
        $dir = $end < $baseline ? 1 : -1; // +1: data end is above the baseline
        $f = fn ($n) => round($n, 2);

        return sprintf(
            'M%s %sL%s %sQ%s %s %s %sL%s %sQ%s %s %s %sL%s %sZ',
            $f($x), $f($baseline),
            $f($x), $f($end + $dir * $r),
            $f($x), $f($end), $f($x + $r), $f($end),
            $f($x + $w - $r), $f($end),
            $f($x + $w), $f($end), $f($x + $w), $f($end + $dir * $r),
            $f($x + $w), $f($baseline)
        );
    }

    /**
     * The time scale under and behind a chart, as percentages of its width at
     * the real times (a bar can span midnight or sunset):
     * 'hours': every 6 hours ('major' at 12 AM and 12 PM), 'days': each date's
     * part of the chart, 'sky': alternating day and night.
     */
    protected function timeAxis(Carbon $from, Carbon $to, string $timeZone, float $lat, float $lon): array
    {
        $start = $from->timestamp;
        $end = $to->timestamp;
        $x = fn (int $t) => round((max($start, min($end, $t)) - $start) / ($end - $start) * 100, 2);

        $hours = $days = $nights = [];
        for ($day = $from->copy()->setTimezone($timeZone)->startOfDay(); $day->timestamp < $end; $day = $next) {
            $next = $day->copy()->addDay()->startOfDay();
            $days[] = [
                'left' => $x($day->timestamp),
                'width' => round($x($next->timestamp) - $x($day->timestamp), 2),
                'label' => $days ? $day->format('D') : 'Today',
                'date' => $days ? $day->format('M j') : null,
            ];

            foreach ([0, 6, 12, 18] as $hour) {
                $time = $day->copy()->setTime($hour, 0);
                if ($time->timestamp > $start && $time->timestamp < $end) {
                    $hours[] = ['x' => $x($time->timestamp), 'label' => $time->format('g A'), 'major' => $hour % 12 === 0];
                }
            }

            // Polar day/night: date_sun_info returns true/false instead of timestamps.
            $sun = self::sun($day, $lat, $lon);
            if (is_int($sun['sunrise']) && is_int($sun['sunset'])) {
                $dark = [[$day->timestamp, $sun['sunrise']], [$sun['sunset'], $next->timestamp]];
            } else {
                $dark = $sun['sunrise'] === false ? [[$day->timestamp, $next->timestamp]] : [];
            }
            foreach ($dark as [$dusk, $dawn]) {
                [$dusk, $dawn] = [max($dusk, $start), min($dawn, $end)];
                if ($dusk >= $dawn) {
                    continue;
                }
                $last = count($nights) - 1;
                if ($last >= 0 && $dusk <= $nights[$last][1]) {
                    $nights[$last][1] = $dawn; // one night, either side of midnight
                } else {
                    $nights[] = [$dusk, $dawn];
                }
            }
        }

        $sky = [];
        $band = function (int $a, int $b, bool $night) use (&$sky, $x) {
            if ($b > $a) {
                $sky[] = ['left' => $x($a), 'width' => round($x($b) - $x($a), 2), 'night' => $night];
            }
        };
        $at = $start;
        foreach ($nights as [$dusk, $dawn]) {
            $band($at, $dusk, false);
            $band($dusk, $dawn, true);
            $at = $dawn;
        }
        $band($at, $end, false);

        return ['hours' => $hours, 'days' => $days, 'sky' => $sky];
    }
}
