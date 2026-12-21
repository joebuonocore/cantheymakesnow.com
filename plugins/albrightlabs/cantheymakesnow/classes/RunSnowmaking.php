<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * Tonight's wet-bulb at two reference heights (the base and summit
 * forecasts), so the terrain map can tell, run by run, whether it's cold
 * enough for snowmaking tonight: the wet-bulb at any elevation is read off
 * the line between the two heights, hour by hour (site.js does that per
 * run, from this profile; wetBulbAt() is the same sum).
 *
 * "Tonight" is 6 PM to 8 AM at the resort, from now when that's later.
 * Resorts with one forecast get a second height estimated with standard
 * lapse rates (WeatherService::adjustForElevation), 1,000 m higher.
 */
class RunSnowmaking
{
    const NIGHT_FROM = 18;
    const NIGHT_TO = 8;
    const ESTIMATE_M = 1000;

    /**
     * ['threshold' => °C, 'night' => [from, to labels], 'lowFt', 'highFt',
     * 'hours' => [['t' => '10 PM', 'low' => °C, 'high' => °C]]], or null
     * without hours tonight.
     */
    public static function profile(array $zones, string $timeZone, Carbon $now, WeatherService $weather): ?array
    {
        $base = $zones['base'] ?? null;
        if (!$base || empty($base['hourly']) || ($base['gridElevationFt'] ?? null) === null) {
            return null;
        }
        $lowFt = (float) $base['gridElevationFt'];
        $summit = $zones['summit'] ?? null;
        if ($summit && !empty($summit['hourly']) && ($summit['gridElevationFt'] ?? null) !== null && $summit['gridElevationFt'] - $lowFt >= 100) {
            $highFt = (float) $summit['gridElevationFt'];
            $high = $summit['hourly'];
        } else {
            $highFt = $lowFt + self::ESTIMATE_M * 3.28084;
            $high = $weather->adjustForElevation($base['hourly'], self::ESTIMATE_M, $lowFt / 3.28084);
        }
        [$from, $to] = self::night($now, $timeZone);
        $highByTime = [];
        foreach ($high as $p) {
            $highByTime[$p['time']->getTimestamp()] = $p['wetBulbC'];
        }
        $hours = [];
        foreach ($base['hourly'] as $p) {
            $t = $p['time']->copy()->setTimezone($timeZone);
            if ($t->lt($from->copy()->startOfHour()) || $t->gte($to) || !isset($highByTime[$p['time']->getTimestamp()]) || $p['wetBulbC'] === null) {
                continue;
            }
            $hours[] = ['t' => $t->format('g A'), 'low' => round($p['wetBulbC'], 2), 'high' => round($highByTime[$p['time']->getTimestamp()], 2)];
        }
        if (!$hours) {
            return null;
        }
        return [
            'threshold' => WeatherService::SNOWMAKING_THRESHOLD_C,
            'night' => [$from->format('g A'), $to->format('g A')],
            'lowFt' => (int) round($lowFt),
            'highFt' => (int) round($highFt),
            'estimated' => !$summit || $high !== ($summit['hourly'] ?? null),
            'hours' => $hours,
        ];
    }

    /** Tonight at the resort: [from, to], local. */
    public static function night(Carbon $now, string $timeZone): array
    {
        $local = $now->copy()->setTimezone($timeZone);
        if ($local->hour < self::NIGHT_TO) {
            return [$local->copy(), $local->copy()->setTime(self::NIGHT_TO, 0)];
        }
        $from = $local->copy()->setTime(self::NIGHT_FROM, 0);
        return [$from->gt($local) ? $from : $local->copy(), $local->copy()->addDay()->setTime(self::NIGHT_TO, 0)];
    }

    /** Wet-bulb at an elevation, read off the line between the two heights. */
    public static function wetBulbAt(float $ft, float $lowFt, float $low, float $highFt, float $high): float
    {
        return $low + ($high - $low) * ($ft - $lowFt) / (($highFt - $lowFt) ?: 1);
    }
}
