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

    /**
     * The next 7 days as ['date' => 'Y-m-d', 'label' => 'Today' | 'Sat 21'].
     * Dates are Eastern time, which matches every US resort's date for all
     * but the last hours of the day.
     */
    public static function days(Carbon $now): array
    {
        $local = $now->copy()->setTimezone('America/New_York')->startOfDay();
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $local->copy()->addDays($i);
            $days[] = ['date' => $d->format('Y-m-d'), 'label' => $i === 0 ? 'Today' : ($i === 1 ? 'Tomorrow' : $d->format('D j'))];
        }
        return $days;
    }

    /**
     * $resorts: arrays with name, state, url, lat, lon, fresh, daily
     * (WeatherService::dailySummary()) and verdict (the stored "Should I go?"
     * days: date, rating, score). $area: ['lat', 'lon', 'radius'] or
     * ['state' => 'VT']. $dates: 'Y-m-d' strings.
     * Each result adds snowIn and smHours (summed over the chosen days),
     * verdictScore (the days' "Should I go?" scores summed), days (those days
     * only, each with its rating), best (the best day) and distanceMi.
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
            $distance = null;
            if (isset($area['state'])) {
                if ($resort['state'] !== $area['state']) {
                    continue;
                }
            } else {
                $distance = AreaAlerts::distanceMi($area['lat'], $area['lon'], (float) $resort['lat'], (float) $resort['lon']);
                if (isset($area['minutes'])) {
                    // A drive time instead of miles (DriveTimes): none means more than 6 hours.
                    $drive = $area['minutes'][$resort['slug'] ?? ''] ?? null;
                    if ($drive === null || $drive > $area['maxMinutes']) {
                        continue;
                    }
                } elseif ($distance > $area['radius']) {
                    continue;
                }
            }
            $days = array_values(array_filter($resort['daily'] ?? [], fn ($d) => in_array($d['date'], $dates, true)));
            if (!$days) {
                continue;
            }
            // Each day's "Should I go?" rating, where the resort has one for it.
            $ratings = array_column($resort['verdict'] ?? [], null, 'date');
            $days = array_map(fn ($d) => $d + [
                'rating' => $ratings[$d['date']]['rating'] ?? null,
                'score' => $ratings[$d['date']]['score'] ?? null,
                'early' => $ratings[$d['date']]['early'] ?? null,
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
            if (!$open) {
                if (array_filter($days, fn ($d) => ($d['rating'] ?? null) === 'closed')) {
                    $closed[] = ['name' => $resort['name'], 'url' => $resort['url'], 'state' => $resort['state'], 'distanceMi' => $distance === null ? null : (int) round($distance), 'south' => Hemisphere::southern($resort['state'])];
                }
                continue;
            }
            $best = null;
            foreach ($open as $day) {
                if (($day['snowIn'] >= 0.1 || $day['smHours'] > 0) && (!$best || [$day['snowIn'], $day['smHours']] > [$best['snowIn'], $best['smHours']])) {
                    $best = $day;
                }
            }
            $results[] = $resort + [
                // Days past NOAA's snowfall amounts (about 3 days) have no total: summed as 0, flagged.
                'snowIn' => round(array_sum(array_map(fn ($d) => (float) ($d['snowIn'] ?? 0), $open)), 1),
                'snowPartial' => (bool) array_filter($open, fn ($d) => ($d['snowIn'] ?? null) === null),
                'smHours' => array_sum(array_column($open, 'smHours')),
                'verdictScore' => array_sum(array_map(fn ($d) => (int) ($d['score'] ?? 0), $open)),
                'days' => $days,
                'best' => $best,
                'distanceMi' => $distance === null ? null : (int) round($distance),
                'driveMinutes' => isset($area['minutes']) ? ($area['minutes'][$resort['slug'] ?? ''] ?? null) : null,
            ];
        }
        usort($results, fn ($a, $b) => [$b['verdictScore'], $b['snowIn'], $b['smHours'], $a['distanceMi'] ?? 0, $a['name']] <=> [$a['verdictScore'], $a['snowIn'], $a['smHours'], $b['distanceMi'] ?? 0, $b['name']]);
        usort($blackedOut, fn ($a, $b) => [$a['distanceMi'] ?? 0, $a['name']] <=> [$b['distanceMi'] ?? 0, $b['name']]);
        return $results;
    }
}
