<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * What to do after "Should I go?": the hills near a resort that are rated higher on the same days, from
 * DayRatings (nothing is fetched). Pure: the ratings come in, rows for partials/next-step.htm go out.
 */
class Nearby
{
    /** How far we look, in miles; the second when fewer than ENOUGH open hills are within the first. */
    const RADIUS = 100;
    const WIDER = 200;
    const ENOUGH = 3;

    /** Days compared (the resort page's three tiles) and hills shown under the resort itself. */
    const DAYS = 3;
    const SHOW = 3;

    /**
     * $slug, $lat, $lon: the resort. $kept: its days as stored (DayVerdict::stored()['days']), soonest first.
     * $all: DayRatings::all(). Returns
     *  'mine'   => the resort's own rating for each of up to DAYS days (pills, as partials/rating-pill.htm takes them),
     *  'hills'  => up to SHOW hills: slug, name, state, lat, lon, distanceMi, days (a pill or null for each of those dates, with
     *              up: rated higher than here that day) and best (its highest rated of them, the first of equals),
     *  'open'   => how many hills in reach are open on at least one of the days, 'radius' => that reach in miles,
     *  'closed' => whether the resort itself is closed for the season on all of them,
     * or null without a rated day.
     *
     * A hill counts when it's open on at least one of the days: rated, not Closed, and not a "?" (a day it may not
     * open). Days are matched by date, so a hill whose today is over, or across a time zone, just has no rating then.
     *
     * Which hills, and in what order: those rated higher on at least one day. Each is worth the steps it gains on
     * its best day (Poor to Good is 2), plus a quarter of every step on the other days, less one step for every 100
     * miles. So a Powder day an hour away beats a Good one next door, and of two equals the nearer one leads.
     * A day the resort itself is closed counts as Poor: another hill's Poor day is no reason to drive there.
     * When the resort is closed for the season there's nothing to compare: the nearest open hills, whatever their rating.
     */
    public static function find(string $slug, float $lat, float $lon, array $kept, array $all): ?array
    {
        $kept = array_slice(array_values($kept), 0, self::DAYS);
        if (!$kept) {
            return null;
        }
        $closed = DayVerdict::seasonClosed(['days' => $kept]) && !array_filter($kept, fn ($d) => $d['rating'] !== 'closed');

        // Only the hills in a box around it are measured properly: this runs on every resort page.
        $tall = self::WIDER / 69;
        $wide = $tall / max(0.1, cos(deg2rad($lat)));
        $near = [];
        foreach ($all as $other => $r) {
            if ((string) $other === $slug || abs($r['lat'] - $lat) > $tall || abs($r['lon'] - $lon) > $wide) {
                continue;
            }
            $gains = [];
            $open = false;
            foreach ($kept as $mine) {
                [$rating, $score, , $check] = $r['days'][$mine['date']] ?? ['closed', 0, false, false];
                if ($rating !== 'closed' && !$check) {
                    $open = true;
                    $gains[] = max(0, max(0, $score) - max(0, (int) ($mine['score'] ?? 0)));
                }
            }
            $miles = $open ? AreaAlerts::distanceMi($lat, $lon, $r['lat'], $r['lon']) : null;
            if ($open && $miles <= self::WIDER) {
                $best = max($gains);
                $near[] = ['slug' => (string) $other, 'miles' => $miles, 'best' => $best, 'worth' => round($best + (array_sum($gains) - $best) / 4 - $miles / 100, 4)];
            }
        }

        $radius = self::RADIUS;
        $reach = array_filter($near, fn ($h) => $h['miles'] <= $radius);
        if (count($reach) < self::ENOUGH) {
            $radius = self::WIDER;
            $reach = $near;
        }
        $hills = $closed ? $reach : array_filter($reach, fn ($h) => $h['best'] > 0);
        usort($hills, fn ($a, $b) => [$closed ? 0 : $b['worth'], $a['miles'], $a['slug']] <=> [$closed ? 0 : $a['worth'], $b['miles'], $b['slug']]);
        return [
            'mine' => array_map(fn ($d) => self::pill($d['date'], [$d['rating'], (int) ($d['score'] ?? 0), !empty($d['early']), DayVerdict::unsure($d), $d['new'] ?? null]), $kept),
            'hills' => array_map(fn ($h) => self::hill($h, $kept, $all[$h['slug']]), array_slice($hills, 0, self::SHOW)),
            'open' => count($reach),
            'radius' => $radius,
            'closed' => $closed,
        ];
    }

    /** A hill as its card shows it: $h from find(), $row its entry in DayRatings::all(). */
    protected static function hill(array $h, array $kept, array $row): array
    {
        $days = array_map(function ($mine) use ($row) {
            $day = $row['days'][$mine['date']] ?? null;
            // (As find() counts it: a closed day is no better than Poor, and a "?" promises nothing.)
            return $day ? self::pill($mine['date'], $day) + ['up' => $day[0] !== 'closed' && !$day[3] && max(0, $day[1]) > max(0, (int) ($mine['score'] ?? 0))] : null;
        }, $kept);
        $rated = array_filter($days);
        usort($rated, fn ($a, $b) => [$b['score'], $a['date']] <=> [$a['score'], $b['date']]);
        return ['slug' => $h['slug'], 'name' => $row['name'], 'state' => $row['state'], 'lat' => $row['lat'], 'lon' => $row['lon'],
            'distanceMi' => max(1, (int) round($h['miles'])), 'days' => $days, 'best' => $rated[0] ?? null];
    }

    /** One day of DayRatings::all() as the rating pill takes it. */
    protected static function pill(string $date, array $day): array
    {
        [$rating, $score, $early, $check, $new] = $day;
        return ['date' => $date, 'short' => Carbon::parse($date)->format('D'), 'rating' => $rating, 'label' => DayVerdict::RATINGS[$rating] ?? $rating,
            'score' => $score, 'early' => $early, 'check' => $check, 'new' => $new];
    }
}
