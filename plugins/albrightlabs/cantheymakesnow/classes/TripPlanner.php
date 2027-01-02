<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * Trip planner: resorts in an area ranked by new snow, then snowmaking
 * hours, over the days chosen (from each resort's stored 7-day outlook).
 * Pure: no framework dependencies.
 */
class TripPlanner
{
    const RADII = [25, 50, 100, 150, 200, 300, 500];
    const DEFAULT_RADIUS = 100;

    /** From 3 PM, tomorrow is the first day worth planning (site.js too). */
    const LATE_HOUR = 15;

    /** The days' time zone until a place is picked (site.js then starts them from the visitor's own today). */
    const TIME_ZONE = 'America/New_York';

    /**
     * The next 7 days as ['date' => 'Y-m-d', 'label' => 'Today' | 'Sat 21'], starting from
     * today in $timeZone (the area's own, timeZone()): on Sunday morning in Japan it's still
     * Saturday in New York.
     */
    public static function days(Carbon $now, string $timeZone = self::TIME_ZONE): array
    {
        $local = $now->copy()->setTimezone($timeZone)->startOfDay();
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $local->copy()->addDays($i);
            $days[] = ['date' => $d->format('Y-m-d'), 'label' => $i === 0 ? 'Today' : ($i === 1 ? 'Tomorrow' : $d->format('D j'))];
        }
        return $days;
    }

    /** The day to start from when none is picked, as a place in days(): today, or tomorrow once the lifts are about done. */
    public static function firstDay(Carbon $now, string $timeZone = self::TIME_ZONE): int
    {
        return $now->copy()->setTimezone($timeZone)->hour >= self::LATE_HOUR ? 1 : 0;
    }

    /**
     * The time zone of an area (as rank() takes it) from $resorts (state, lat, lon, timeZone):
     * a state's most common one, or the nearest resort's to a point. TIME_ZONE when that
     * resort hasn't been checked yet.
     */
    public static function timeZone(array $resorts, array $area): string
    {
        if (isset($area['state'])) {
            $zones = array_count_values(array_filter(array_column(array_filter($resorts, fn ($r) => $r['state'] === $area['state']), 'timeZone')));
            arsort($zones);
            return array_key_first($zones) ?? self::TIME_ZONE;
        }
        $nearest = null;
        foreach ($resorts as $r) {
            $miles = AreaAlerts::distanceMi($area['lat'], $area['lon'], (float) $r['lat'], (float) $r['lon']);
            if ($nearest === null || $miles < $nearest[0]) {
                $nearest = [$miles, $r['timeZone'] ?? null];
            }
        }
        return ($nearest[1] ?? null) ?: self::TIME_ZONE;
    }

    /**
     * A chosen date among days(), or the $default'th day. A date one day outside the list
     * is the visitor's own today (or last day) across the date line, so it becomes the
     * first (or last) day.
     */
    public static function pickDay(string $date, array $days, int $default): string
    {
        $dates = array_column($days, 'date');
        if (in_array($date, $dates, true)) {
            return $date;
        }
        return match ($date) {
            Carbon::parse($dates[0])->subDay()->toDateString() => $dates[0],
            Carbon::parse(end($dates))->addDay()->toDateString() => end($dates),
            default => $dates[min($default, count($dates) - 1)],
        };
    }

    /** How far a resort is when it's in the area: ['miles', 'minutes'] (null where they don't apply), or null when it isn't. */
    public static function reach(array $resort, array $area): ?array
    {
        if (isset($area['state'])) {
            return $resort['state'] === $area['state'] ? ['miles' => null, 'minutes' => null] : null;
        }
        // A drive time instead of miles (DriveTimes): none means more than 6 hours.
        $drive = $area['minutes'][$resort['slug'] ?? ''] ?? null;
        if (isset($area['minutes']) && ($drive === null || $drive > $area['maxMinutes'])) {
            return null;
        }
        $miles = AreaAlerts::distanceMi($area['lat'], $area['lon'], (float) $resort['lat'], (float) $resort['lon']);
        return isset($area['minutes']) || $miles <= $area['radius'] ? ['miles' => $miles, 'minutes' => $drive] : null;
    }

    /**
     * $resorts: arrays with name, state, url, lat, lon, fresh, daily
     * (WeatherService::dailySummary()) and verdict (the stored "Should I go?"
     * days: date, rating, score). $area: ['lat', 'lon', 'radius'] or
     * ['state' => 'VT']. $dates: 'Y-m-d' strings.
     * Each result adds snowIn and smHours (summed over the chosen days),
     * verdictScore (the days' "Should I go?" scores summed), days (those days
     * only, each with its rating), best (the best day: its rating, then its snow) and distanceMi.
     * Ranked by verdictScore, then new snow, then snowmaking hours.
     *
     * With $blackouts (a pass: slug => blackout ranges), only resorts on
     * the pass count; a blacked-out day is marked (blackedOut) and left out
     * of the sums and the best day; a resort blacked out on every chosen day
     * is left out and added to $blackedOut instead. A resort closed for the season on every
     * chosen day is left out and added to $closed (name, url, state, distanceMi, south), so the
     * page can say they're closed rather than that there are none.
     */
    public static function rank(array $resorts, array $area, array $dates, ?array $blackouts = null, ?array &$blackedOut = null, ?array &$closed = null): array
    {
        $results = [];
        $blackedOut = [];
        $closed = [];
        foreach ($resorts as $resort) {
            if (empty($resort['fresh'])) {
                continue;
            }
            if ($blackouts !== null && !array_key_exists($resort['slug'] ?? '', $blackouts)) {
                continue;
            }
            $reach = self::reach($resort, $area);
            if (!$reach) {
                continue;
            }
            $distance = $reach['miles'];
            $days = array_values(array_filter($resort['daily'] ?? [], fn ($d) => in_array($d['date'], $dates, true)));
            if (!$days) {
                continue;
            }
            // Each day's "Should I go?" rating, where the resort has one for it.
            $ratings = array_column($resort['verdict'] ?? [], null, 'date');
            $kept = ['days' => $resort['verdict'] ?? []];
            $days = array_map(fn ($d) => $d + [
                'rating' => DayVerdict::ratingOn($kept, $d['date']),
                'over' => DayVerdict::over($kept, $d['date']),
                'score' => $ratings[$d['date']]['score'] ?? null,
                'kinds' => $ratings[$d['date']]['kinds'] ?? [],
                'new' => $ratings[$d['date']]['new'] ?? null,
                'early' => $ratings[$d['date']]['early'] ?? null,
                'check' => DayVerdict::unsure($ratings[$d['date']] ?? null),
            ], $days);
            if ($blackouts !== null) {
                $ranges = $blackouts[$resort['slug']];
                $days = array_map(fn ($d) => $d + ['blackedOut' => (bool) array_filter($ranges, fn ($r) => $r[0] <= $d['date'] && $d['date'] <= $r[1])], $days);
                if (!array_filter($days, fn ($d) => !$d['blackedOut'])) {
                    $blackedOut[] = ['name' => $resort['name'], 'url' => $resort['url'], 'state' => $resort['state'], 'distanceMi' => $distance === null ? null : (int) round($distance)];
                    continue;
                }
            }
            // Days it's open for the season (and not blacked out); none: left out.
            $open = array_values(array_filter($days, fn ($d) => empty($d['blackedOut']) && ($d['rating'] ?? null) !== 'closed'));
            // Only today left, and its lifts are done: closed on every day there's still time for.
            if (!array_filter($open, fn ($d) => !$d['over']) && array_filter($days, fn ($d) => ($d['rating'] ?? null) === 'closed')) {
                $open = [];
            }
            if (!$open) {
                if (array_filter($days, fn ($d) => ($d['rating'] ?? null) === 'closed')) {
                    $closed[] = ['name' => $resort['name'], 'url' => $resort['url'], 'state' => $resort['state'], 'distanceMi' => $distance === null ? null : (int) round($distance), 'south' => Hemisphere::southern($resort['state'])];
                }
                continue;
            }
            // The best day by its rating, then its snow (DayVerdict::rank): 12 inches in a gale isn't the day to go.
            // None when every rated day is Poor or over, or no day has anything to offer.
            $best = null;
            $rank = fn ($d) => [...DayVerdict::rank($d['score'], $d['kinds'], $d['new'] ?? $d['snowIn']), $d['score'] === null ? (int) $d['smHours'] : 0];
            foreach ($open as $day) {
                // A rated day counts as it is; one we couldn't rate, by its snow or cold hours.
                $offers = ($day['rating'] ?? null) !== null || $day['snowIn'] >= 0.1 || $day['smHours'] > 0;
                if ($offers && !$day['check'] && !$day['over'] && ($day['rating'] ?? null) !== 'poor' && (!$best || $rank($day) > $rank($best))) {
                    $best = $day;
                }
            }
            $results[] = $resort + [
                // Days past NOAA's snowfall amounts (about 3 days) have no total: summed as 0, flagged.
                'snowIn' => round(array_sum(array_map(fn ($d) => (float) ($d['snowIn'] ?? 0), $open)), 1),
                'snowPartial' => (bool) array_filter($open, fn ($d) => ($d['snowIn'] ?? null) === null),
                'smHours' => array_sum(array_column($open, 'smHours')),
                // A day it may not open (a holiday on a day it's usually shut) doesn't lift it up the list.
                'verdictScore' => array_sum(array_map(fn ($d) => $d['check'] ? 0 : (int) ($d['score'] ?? 0), $open)),
                'days' => $days,
                'best' => $best,
                'distanceMi' => $distance === null ? null : (int) round($distance),
                'driveMinutes' => $reach['minutes'],
            ];
        }
        usort($results, fn ($a, $b) => [$b['verdictScore'], $b['snowIn'], $b['smHours'], $a['distanceMi'] ?? 0, $a['name']] <=> [$a['verdictScore'], $a['snowIn'], $a['smHours'], $b['distanceMi'] ?? 0, $b['name']]);
        usort($blackedOut, fn ($a, $b) => [$a['distanceMi'] ?? 0, $a['name']] <=> [$b['distanceMi'] ?? 0, $b['name']]);
        return $results;
    }

    /**
     * What to say above the list, from rank()'s results: null without a rating to go by, or
     *  kind: 'good' (some day is rated Good or better), 'fair' or 'poor' (the best there is), or 'over' (every day
     *        asked for is done: today, once its lifts are);
     *  good: how many of them ('of') have a day rated Good or better;
     *  maybe: whether the only days rated that are at resorts that may not be open;
     *  rating, date, early, slug, name, state, url: the best day there is, the same one its row gives as its best
     *        (of several, the one with the most new snow, from an inch on, as Compare picks it; then the one highest up
     *        the list). Not with 'poor' or 'over'.
     */
    public static function lead(array $results): ?array
    {
        $order = ['fair' => 1, 'good' => 2, 'powder' => 3];
        $top = null;
        $good = 0;
        $maybe = $poor = $left = false;
        foreach ($results as $r) {
            foreach ($r['days'] as $d) {
                if (empty($d['blackedOut']) && !$d['over']) {
                    $left = true;
                    $poor = $poor || ($d['rating'] === 'poor' && !$d['check']);
                    $maybe = $maybe || ($d['check'] && ($order[$d['rating']] ?? 0) >= 2);
                }
            }
            $rank = $order[$r['best']['rating'] ?? ''] ?? 0;
            $good += (int) ($rank >= 2);
            $snow = (float) ($r['best']['new'] ?? $r['best']['snowIn'] ?? 0);
            $snow = $snow >= 1 ? round($snow, 1) : 0.0;
            // (An evening session comes after a full day with the same rating, as in DayVerdict::rank.)
            $sort = [$rank - (in_array('evening', $r['best']['kinds'] ?? [], true) ? 0.5 : 0), $snow];
            if ($rank && (!$top || $sort > $top['sort'])) {
                $top = ['rank' => $rank, 'sort' => $sort, 'rating' => $r['best']['rating'], 'date' => $r['best']['date'], 'early' => !empty($r['best']['early'])]
                    + array_intersect_key($r, ['slug' => 1, 'name' => 1, 'state' => 1, 'url' => 1]);
            }
        }
        $kind = $top ? ($top['rank'] >= 2 ? 'good' : 'fair') : ($poor ? 'poor' : ($results && !$left ? 'over' : null));
        return $kind ? ['kind' => $kind, 'good' => $good, 'of' => count($results), 'maybe' => $maybe && !$good] + ($top ?? []) : null;
    }
}
