<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * The Thursday "where to ski this weekend" email: the best resorts near a subscriber for
 * Saturday and Sunday. Friday counts too, since Friday's snow and Friday night's
 * snowmaking are what Saturday skis on. Built on TripPlanner::rank (area, passes,
 * blackouts), from each resort's stored day-by-day forecast.
 */
class WeekendPicks
{
    const TOP = 5;
    /** How many the sign-up card's preview shows. */
    const ROWS = 3;

    /** When it goes out, where the subscriber is: Thursday from this hour, in the next few if a run was missed. */
    const HOUR = 16;
    const LAST_HOUR = 20;

    public static function due(Carbon $now, string $timeZone): bool
    {
        $local = $now->copy()->setTimezone($timeZone);
        return $local->isThursday() && $local->hour >= self::HOUR && $local->hour < self::LAST_HOUR;
    }

    /** The coming Friday, Saturday and Sunday in $timeZone, as 'Y-m-d'. */
    public static function dates(Carbon $now, string $timeZone = TripPlanner::TIME_ZONE): array
    {
        $local = $now->copy()->setTimezone($timeZone)->startOfDay();
        $sat = $local->isSaturday() ? $local->copy() : $local->copy()->next(Carbon::SATURDAY);
        return ['fri' => $sat->copy()->subDay()->toDateString(), 'sat' => $sat->toDateString(), 'sun' => $sat->copy()->addDay()->toDateString()];
    }

    /**
     * Up to TOP resorts, best first: how good Saturday and Sunday look ("Should I go?"
     * scores), then most new snow Friday to Sunday (days the subscriber's passes are
     * blacked out don't count), then snowmaking hours, then the nearest.
     * Each adds fri, sat and sun (that day's forecast or null) and snowIn and smHours totals.
     */
    public static function pick(array $resorts, array $area, array $dates, ?array $blackouts = null): array
    {
        $ranked = TripPlanner::rank($resorts, $area, [$dates['sat'], $dates['sun']], $blackouts);
        foreach ($ranked as &$r) {
            $daily = collect($resorts)->firstWhere('slug', $r['slug'])['daily'] ?? [];
            $byDate = array_column($daily, null, 'date');
            $fri = $byDate[$dates['fri']] ?? null;
            $weekend = array_column($r['days'], null, 'date');
            $r['fri'] = $fri;
            $r['sat'] = $weekend[$dates['sat']] ?? null;
            $r['sun'] = $weekend[$dates['sun']] ?? null;
            $r['snowIn'] = round($r['snowIn'] + (float) ($fri['snowIn'] ?? 0), 1);
            $r['smHours'] = $r['smHours'] + (int) ($fri['smHours'] ?? 0);
        }
        unset($r);
        usort($ranked, fn ($a, $b) => [$b['verdictScore'] ?? 0, $b['snowIn'], $b['smHours'], $a['distanceMi'] ?? 0, $a['name']] <=> [$a['verdictScore'] ?? 0, $a['snowIn'], $a['smHours'], $b['distanceMi'] ?? 0, $b['name']]);
        return array_slice($ranked, 0, self::TOP);
    }

    /** Marks the blacked-out Saturdays and Sundays of picks that are really days the passes aren't valid (a midweek pass isn't blacked out at the weekend). $combined: Passes::combinedAccess(). */
    public static function markNotValid(array $picks, ?array $combined): array
    {
        foreach ($picks as $i => $p) {
            foreach (['sat', 'sun'] as $k) {
                if ($p[$k]) {
                    $picks[$i][$k]['notValid'] = in_array($p[$k]['date'] ?? null, $combined[$p['slug'] ?? '']['notValid'] ?? [], true);
                }
            }
        }
        return $picks;
    }

    /** Saturday's and Sunday's ratings for one pick, only the days worth going (Fair or better, not blacked out) and not over: on Saturday afternoon, Sunday is what's left. */
    private static function goodDays(array $pick, Carbon $local): array
    {
        $days = ['Saturday' => $local->isSaturday() && $local->hour >= 12 ? null : $pick['sat'], 'Sunday' => $pick['sun']];
        return array_filter(array_map(fn ($d) => empty($d['blackedOut']) && in_array($d['rating'] ?? null, ['powder', 'good', 'fair'], true) ? $d['rating'] : null, $days));
    }

    /**
     * The sign-up card's preview of the email: 'when' ("This weekend"), 'satOver' (Saturday afternoon: only Sunday is left) and 'rows', the first ROWS picks worth going
     * for, each with name, state, slug and its rating for 'sat' and 'sun' (null: that day is over or has no forecast
     * yet); picked for someone's passes, a day they can't use them has 'satOff' or 'sunOff' ("Blackout") instead. Null when the first pick's better day isn't at least Fair: no advert for a bad weekend.
     */
    public static function preview(array $picks, Carbon $now, string $timeZone): ?array
    {
        $local = $now->copy()->setTimezone($timeZone);
        if (!$picks || !self::goodDays($picks[0], $local)) {
            return null;
        }
        $over = $local->isSaturday() && $local->hour >= 12; // (on Sunday, the picks are for the next weekend)
        $worth = array_values(array_filter($picks, fn ($p) => self::goodDays($p, $local)));
        $off = fn (?array $d) => empty($d['blackedOut']) ? null : (empty($d['notValid']) ? 'Blackout' : 'Not valid');
        return ['when' => $local->isSunday() ? 'Next weekend' : 'This weekend', 'satOver' => $over, 'rows' => array_map(fn ($p) => [
            'name' => $p['name'], 'state' => Resort::stateLabel($p['state']), 'slug' => $p['slug'],
            'sat' => $over || $off($p['sat']) ? null : ($p['sat']['rating'] ?? null), 'sun' => $off($p['sun']) ? null : ($p['sun']['rating'] ?? null),
        ] + array_filter(['satOff' => $over ? null : $off($p['sat']), 'sunOff' => $off($p['sun'])]), array_slice($worth, 0, self::ROWS))];
    }

    /** A link for an email, tagged so GA4 counts the visit as from that email. */
    public static function tag(string $url, string $campaign): string
    {
        [$base, $hash] = array_pad(explode('#', $url, 2), 2, null);
        $base .= (str_contains($base, '?') ? '&' : '?') . http_build_query(['utm_source' => 'email', 'utm_medium' => 'email', 'utm_campaign' => $campaign]);
        return $hash === null ? $base : $base . '#' . $hash;
    }
}
