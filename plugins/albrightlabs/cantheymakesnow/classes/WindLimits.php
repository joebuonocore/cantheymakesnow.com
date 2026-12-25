<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

/**
 * Each mountain's wind limit, learned from verdict_checks (LogVerdicts): the forecast
 * lift-hour gust each day beside what its lift feed showed at 11 AM and 2 PM. A day is
 * "held" when a quarter or more of its lifts were on hold, or when far fewer lifts ran
 * than on its calm days. The limit is the lightest forecast gust on a held day; a mountain
 * that kept running through every windy day gets a little above its windiest one. It
 * needs MIN_WINDY days with gusts of WINDY_MPH or more, and stays within 30 to 60 mph;
 * until then "Should I go?" uses the shared 35 / 45 / 60.
 */
class WindLimits
{
    const MIN_WINDY = 6;
    const WINDY_MPH = 30;
    const CALM_MPH = 25;
    const HELD_SHARE = 0.25;
    const LOW = 30;
    const HIGH = 60;

    /**
     * The limit from a resort's logged days (rows with gust_mph, lifts_total, lifts_open_11,
     * holds_11, lifts_open_14, holds_14), or null without enough windy days.
     */
    public static function learn(array $rows): ?int
    {
        $days = [];
        foreach ($rows as $r) {
            $r = (array) $r;
            $total = (int) ($r['lifts_total'] ?? 0);
            if ($r['gust_mph'] === null || $total <= 0 || ($r['lifts_open_11'] === null && $r['lifts_open_14'] === null)) {
                continue;
            }
            $open = max((int) ($r['lifts_open_11'] ?? 0), (int) ($r['lifts_open_14'] ?? 0));
            $holds = max((int) ($r['holds_11'] ?? 0), (int) ($r['holds_14'] ?? 0));
            $days[] = ['gust' => (int) $r['gust_mph'], 'open' => $open / $total, 'holds' => $holds / $total];
        }
        $windy = array_values(array_filter($days, fn ($d) => $d['gust'] >= self::WINDY_MPH));
        if (count($windy) < self::MIN_WINDY) {
            return null;
        }
        $calm = array_column(array_filter($days, fn ($d) => $d['gust'] < self::CALM_MPH), 'open');
        sort($calm);
        $usual = count($calm) >= 3 ? $calm[intdiv(count($calm), 2)] : null;
        $held = array_filter($windy, fn ($d) => $d['holds'] >= self::HELD_SHARE || ($usual !== null && $d['open'] <= $usual - self::HELD_SHARE));
        $limit = $held ? min(array_column($held, 'gust')) : max(array_column($windy, 'gust')) + 5;
        return max(self::LOW, min(self::HIGH, $limit));
    }
}
