<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * Good-day alerts: "email me the evening before a Good or Powder day" on the days of the
 * week a subscriber picked. From each resort's stored "Should I go?" days (DayVerdict),
 * sent between 5 and 9 PM local the day before (SendGoodDays), once per day.
 */
class GoodDays
{
    const FROM_HOUR = 17;
    const UNTIL_HOUR = 21;
    const TOP = 5;
    const GOOD = ['good', 'powder'];

    /** Is it time to look at tomorrow for a subscriber in $timeZone, and which date is tomorrow? Null when not. */
    public static function tomorrowIfEvening(Carbon $now, string $timeZone): ?string
    {
        $local = $now->copy()->setTimezone($timeZone);
        return $local->hour >= self::FROM_HOUR && $local->hour < self::UNTIL_HOUR ? $local->copy()->addDay()->toDateString() : null;
    }

    /** Is $date one of the picked weekdays ("sat,sun")? */
    public static function wanted(string $date, array $days): bool
    {
        return in_array(strtolower(Carbon::parse($date)->format('D')), $days, true);
    }

    /** A resort's stored verdict day for $date when it's Good or better, else null. */
    public static function goodDay(?array $verdict, string $date): ?array
    {
        foreach ($verdict['days'] ?? [] as $day) {
            if ($day['date'] === $date) {
                // Not a holiday on a day it's usually shut: it may not open.
                return in_array($day['rating'], self::GOOD, true) && !DayVerdict::unsure($day) ? $day : null;
            }
        }
        return null;
    }

    /**
     * Resorts in an area with a Good or Powder day on $date, best first (Powder, then the
     * nearest), up to TOP. $resorts: slug, name, state, url, lat, lon, fresh, verdict (stored).
     * $area: lat, lon, radius (miles). $onPasses: slugs allowed (null for any).
     */
    public static function inArea(array $resorts, array $area, string $date, ?array $onPasses = null): array
    {
        $out = [];
        foreach ($resorts as $r) {
            if (empty($r['fresh']) || ($onPasses !== null && !in_array($r['slug'], $onPasses, true))) {
                continue;
            }
            $miles = AreaAlerts::distanceMi($area['lat'], $area['lon'], (float) $r['lat'], (float) $r['lon']);
            if ($miles > $area['radius'] || !($day = self::goodDay($r['verdict'] ?? null, $date))) {
                continue;
            }
            $out[] = $r + ['day' => $day, 'distanceMi' => (int) round($miles)];
        }
        usort($out, fn ($a, $b) => [$b['day']['score'], $a['distanceMi'], $a['name']] <=> [$a['day']['score'], $b['distanceMi'], $b['name']]);
        return array_slice($out, 0, self::TOP);
    }
}
