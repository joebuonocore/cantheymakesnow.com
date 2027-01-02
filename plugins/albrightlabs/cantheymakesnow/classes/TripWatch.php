<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * Trip watch: when to write about a trip, and what has changed since we last did. Pure: dates and
 * ratings in, an answer out (SendTrips gets the ratings and sends the email).
 *
 * The rule, as a person planning a trip would want it:
 *  - We write in the early evening where the trip is (GoodDays' hours, 5 to 9 PM), once a day at most
 *    for each trip, and never once it has begun.
 *  - The first look: the evening its first day has a rating, a week before (or the first evening after
 *    it's confirmed, if that's later).
 *  - The whole trip: the evening its last day has a rating too, when that's after the first look and
 *    before the last word. (So not for a trip of seven days or more: its last day comes too late.)
 *  - Otherwise only when a day's rating has moved from what we last told them (or, for a day we haven't
 *    told them about, from the first rating it had):
 *      two steps or more (Good to Poor), or to or from Closed: that evening;
 *      one step (Good to Fair): only if it had moved that way the evening before too. A rating that
 *      wavers between two levels is the same forecast, not news.
 *    Near a town, also when a resort we haven't named is rated Good or better on a day (or Fair, when
 *    those we have are closed), and better than everything we have named, by the same two rules.
 *    A day their pass is blacked out is never the reason we write; on a trip kept to their passes, it
 *    isn't a change at all.
 *  - The last word: the evening before, whatever has changed.
 *  - Everything in range closed is news, and we say so. A rating that's missing (a forecast that hasn't
 *    updated) is not. When nothing has one, we try again the next hour, then the next evening.
 */
class TripWatch
{
    /** The longest trip, in days. */
    const MAX_DAYS = 10;
    /** The most resorts someone can pick, and the most an email shows. */
    const MAX_RESORTS = 4;
    /** Trips one address can have on. */
    const MAX_TRIPS = 3;
    /** How far ahead days are rated, from the evening on (DayVerdict::DAYS). */
    const RATED_DAYS = 7;
    /** Distances near a place, as the trip planner has them: miles, or hours of driving. */
    const WITHIN = ['25', '50', '100', '150', '200', '300', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    const SCORES = DayVerdict::SCORES;

    /** Today's date there, when it's the evening we write in; else null. */
    public static function evening(Carbon $now, string $zone): ?string
    {
        $local = $now->copy()->setTimezone($zone);
        return $local->hour >= GoodDays::FROM_HOUR && $local->hour < GoodDays::UNTIL_HOUR ? $local->toDateString() : null;
    }

    /** A date (Y-m-d) moved by some days: dates only, so clocks going forward in March change nothing. */
    public static function shift(string $date, int $days): string
    {
        return Carbon::parse($date, 'UTC')->addDays($days)->toDateString();
    }

    /** Every date of a trip, first to last. */
    public static function dates(string $from, string $to): array
    {
        $out = [];
        for ($d = $from; $d <= $to; $d = self::shift($d, 1)) {
            $out[] = $d;
        }
        return $out;
    }

    /** Where a trip is, on a day there: 'far', 'near' (its first day can have a rating), 'last' (the day before), 'on' or 'ended'. */
    public static function stage(string $today, string $from, string $to): string
    {
        return match (true) {
            $today > $to => 'ended',
            $today >= $from => 'on',
            self::shift($today, 1) === $from => 'last',
            self::shift($today, self::RATED_DAYS) >= $from => 'near',
            default => 'far',
        };
    }

    /** The day its first rating, and our first look, can come. */
    public static function firstLook(string $from): string
    {
        return self::shift($from, -self::RATED_DAYS);
    }

    /** Whether an email can still go out before it begins: until the last hour we write in, the evening before. */
    public static function canWrite(Carbon $now, string $zone, string $from): bool
    {
        $local = $now->copy()->setTimezone($zone);
        $last = self::shift($from, -1);
        return $local->toDateString() < $last || ($local->toDateString() === $last && $local->hour < GoodDays::UNTIL_HOUR - 1);
    }

    /** When canWrite() turns false: a link to confirm works no longer than this. */
    public static function until(string $zone, string $from): Carbon
    {
        return Carbon::parse(self::shift($from, -1), $zone)->setTime(GoodDays::UNTIL_HOUR - 1, 0);
    }

    /** The last day of this season a trip can have: May 31 in the north, November 30 in the south; the next one's once it's over. */
    public static function seasonEnds(Carbon $now, bool $south = false): string
    {
        $end = Carbon::create($now->year, $south ? 11 : 5, $south ? 30 : 31, 0, 0, 0, 'UTC');
        return ($now->toDateString() > $end->toDateString() ? $end->addYear() : $end)->toDateString();
    }

    /** What's wrong with a trip's dates, in words for the form, or null. $now: in the trip's own time zone. */
    public static function problem(string $from, string $to, Carbon $now, bool $south = false): ?string
    {
        $valid = fn ($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
        if (!$valid($from) || !$valid($to)) {
            return 'Pick the first and last day of your trip.';
        }
        if ($to < $from) {
            return 'The last day is before the first.';
        }
        if ($from <= $now->toDateString()) {
            return 'Pick a first day after today.';
        }
        if (self::shift($from, self::MAX_DAYS - 1) < $to) {
            return 'A trip can be up to ' . self::MAX_DAYS . ' days long.';
        }
        $ends = self::seasonEnds($now, $south);
        return $to > $ends ? 'We look one season ahead: pick days up to ' . Carbon::parse($ends)->format('F j, Y') . '.' : null;
    }

    /**
     * Whether the email for the whole trip comes, and the evening it can: its last day's first rating, after an
     * evening we've written already ($after) and before the last word. Not for a day or two when the last word is next.
     */
    public static function wholeOn(string $from, string $to, string $after): ?string
    {
        $on = self::firstLook($to);
        return $on > $after && self::wantsWhole($from, $to, $on) ? $on : null;
    }

    protected static function wantsWhole(string $from, string $to, string $today): bool
    {
        $last = self::shift($from, -1);
        return $today < $last && !(self::shift($from, 1) >= $to && self::shift($today, 1) === $last);
    }

    /**
     * What to send this evening, or null when it isn't time, it has been looked at today, or there's no
     * rating to go on (then nothing is remembered, and the next hour tries again).
     *
     * $state: what this returned last time ('state'), or []. $ratings: [slug => [date => rating]] now.
     * $shown: the slugs an email would show, best first. $area: near a place, where $shown can change.
     * $off: [slug => dates their pass is blacked out there]; $passOnly: a trip kept to their passes.
     * Returns ['kind' => 'first', 'whole', 'change', 'last' or null (nothing to say), 'changes' => [['slug', 'date',
     * 'was' => rating (null for a resort we hadn't named), 'now', 'off' => on such a day]], 'state'].
     */
    public static function next(array $state, array $ratings, array $shown, string $today, string $from, string $to, bool $area = false, array $off = [], bool $passOnly = false): ?array
    {
        $stage = self::stage($today, $from, $to);
        if (!in_array($stage, ['near', 'last'], true) || max($state['checked'] ?? '', $state['sent'] ?? '') >= $today) {
            return null;
        }
        $days = array_flip(self::dates($from, $to));
        $ratings = array_filter(array_map(fn ($r) => array_intersect_key($r, $days), $ratings));
        $told = array_intersect_key($ratings, array_flip($shown));
        if (!$told) {
            return null;
        }
        $base = $state['base'] ?? [];
        $first = empty($state['stage']);
        // (The last word needn't wait to be sure.)
        $seen = $stage === 'last' ? $ratings : ($state['seen'] ?? []);
        $isOff = fn (string $slug, string $date) => in_array($date, $off[$slug] ?? [], true);
        $changes = $first ? [] : self::moves($base, $seen, $ratings);
        if (!$first && $area) {
            $changes = array_merge($changes, self::newcomers($base, $seen, $ratings, array_diff($shown, array_keys($base)), $isOff));
        }
        $changes = array_map(fn ($c) => $c + ['off' => $isOff($c['slug'], $c['date'])], $changes);
        if ($passOnly) {
            $changes = array_values(array_filter($changes, fn ($c) => !$c['off']));
        }
        // (A resort they've heard about that has no rating tonight: not every day, then.)
        $whole = !array_filter($told, fn ($r) => !isset($r[$to])) && !array_diff_key(array_intersect_key($base, array_flip($shown)), $told);
        $kind = match (true) {
            $stage === 'last' => 'last',
            $first => 'first',
            $whole && empty($state['whole']) && self::wantsWhole($from, $to, $today) => 'whole',
            (bool) array_filter($changes, fn ($c) => !$c['off']) => 'change',
            default => null,
        };
        if ($kind) {
            // What they've now been told; a day missing tonight keeps what they were told before.
            $base = array_replace_recursive($area ? array_intersect_key($base, array_flip($shown)) : $base, $told);
        } else {
            // A day's first rating is what later ones are held against.
            foreach ($area ? array_intersect_key($ratings, $base) : $ratings as $slug => $r) {
                $base[$slug] = ($base[$slug] ?? []) + $r;
            }
        }
        $keep = array_flip(array_merge($shown, array_keys($base)));
        return ['kind' => $kind, 'changes' => $changes, 'state' => [
            'stage' => $kind ?: ($state['stage'] ?? null),
            'whole' => !empty($state['whole']) || ($kind && $whole),
            'sent' => $kind ? $today : ($state['sent'] ?? null),
            'checked' => $today,
            'base' => $base,
            'seen' => array_intersect_key(array_replace_recursive($state['seen'] ?? [], $ratings), $keep),
        ]];
    }

    /** The days whose rating has moved from $base far enough, or for long enough ($seen: the evening before), to write about; soonest first. */
    public static function moves(array $base, array $seen, array $now): array
    {
        $out = [];
        foreach ($base as $slug => $days) {
            foreach ($days as $date => $was) {
                $is = $now[$slug][$date] ?? null;
                if ($is !== null && $is !== $was && self::counts($was, $is, $seen[$slug][$date] ?? null)) {
                    $out[] = ['slug' => $slug, 'date' => $date, 'was' => $was, 'now' => $is];
                }
            }
        }
        usort($out, fn ($a, $b) => strcmp($a['date'], $b['date']));
        return $out;
    }

    /** Whether a move from one rating to another is news: two steps, to or from Closed, or one step that the evening before had too. */
    protected static function counts(string $was, string $is, ?string $before): bool
    {
        $step = self::score($is) - self::score($was);
        if (abs($step) >= 2 || $was === 'closed' || $is === 'closed') {
            return true;
        }
        return $before !== null && $before !== 'closed' && (self::score($before) - self::score($was)) * $step > 0;
    }

    /** Near a place: resorts we haven't named, rated Good or better on a day (Fair, when those we have are closed or blacked out) and better than all those we have. */
    protected static function newcomers(array $base, array $seen, array $now, array $slugs, callable $isOff): array
    {
        $out = [];
        foreach ($slugs as $slug) {
            foreach ($now[$slug] ?? [] as $date => $is) {
                $top = null;
                foreach ($base as $s => $days) {
                    $rating = $now[$s][$date] ?? $days[$date] ?? null;
                    $rating = $rating !== null && $isOff($s, $date) ? 'closed' : $rating; // (no use to them)
                    $top = $rating !== null && ($top === null || self::score($rating) > self::score($top)) ? $rating : $top;
                }
                if ($top !== null && self::score($is) >= self::score($top === 'closed' ? 'fair' : 'good')
                    && self::score($is) > self::score($top) && self::counts($top, $is, $seen[$slug][$date] ?? null)) {
                    $out[] = ['slug' => $slug, 'date' => $date, 'was' => null, 'now' => $is];
                }
            }
        }
        usort($out, fn ($a, $b) => [$a['date'], -self::score($a['now'])] <=> [$b['date'], -self::score($b['now'])]);
        return $out;
    }

    public static function score(?string $rating): int
    {
        return self::SCORES[$rating] ?? 0;
    }

    /**
     * Near a place: the resorts to show for a trip's days, best first, at most $top. By their days' ratings
     * summed (a day no pass covers, one it may not open, or Closed adds nothing), then new snow, then the nearest. A resort
     * with no rating on any of the days, or closed on all of them, is left out.
     * $ratings: DayRatings::all(). $distances: [slug => miles], those in range. $off: [slug => dates no pass covers].
     */
    public static function best(array $ratings, array $distances, array $dates, array $off = [], int $top = self::MAX_RESORTS): array
    {
        $rows = [];
        foreach ($distances as $slug => $miles) {
            $open = array_filter(array_intersect_key($ratings[$slug]['days'] ?? [], array_flip($dates)), fn ($d) => $d[0] !== 'closed');
            if (!$open) {
                continue;
            }
            $counted = array_filter(array_diff_key($open, array_flip($off[$slug] ?? [])), fn ($d) => !$d[3]);
            $rows[] = ['slug' => $slug, 'score' => array_sum(array_column($counted, 1)), 'new' => array_sum(array_column($counted, 4)), 'miles' => $miles, 'name' => $ratings[$slug]['name']];
        }
        usort($rows, fn ($a, $b) => [$b['score'], $b['new'], $a['miles'], $a['name']] <=> [$a['score'], $a['new'], $b['miles'], $b['name']]);
        return array_slice(array_column($rows, 'slug'), 0, $top);
    }

    /**
     * Near a place: the resorts an email shows, best() first. When every one in range is closed on all the days, the
     * nearest ones, since that's news; but [] when it may only look that way: under half have a rating, or one we
     * said was open ($base) has lost its own. $distances: [slug => miles].
     */
    public static function shown(array $ratings, array $distances, array $dates, array $off = [], array $base = []): array
    {
        if ($best = self::best($ratings, $distances, $dates, $off)) {
            return $best;
        }
        $rated = array_filter($distances, fn ($slug) => array_intersect_key($ratings[$slug]['days'] ?? [], array_flip($dates)), ARRAY_FILTER_USE_KEY);
        $lost = array_filter(array_diff_key($base, $rated), fn ($days, $slug) => isset($distances[$slug]) && array_diff($days, ['closed']), ARRAY_FILTER_USE_BOTH);
        if (!$rated || $lost || count($rated) * 2 < count($distances)) {
            return [];
        }
        asort($rated);
        return array_slice(array_keys($rated), 0, self::MAX_RESORTS);
    }

    /** A moment in a place's own words: "8 PM tonight, Eastern", "8 PM tomorrow, Tokyo time". $now: to tell which day. */
    public static function clockWords(Carbon $at, Carbon $now, string $zone): string
    {
        $local = $at->copy()->setTimezone($zone);
        $today = $now->copy()->setTimezone($zone)->toDateString();
        $day = match ($local->toDateString()) {
            $today => $local->hour >= 17 ? 'tonight' : 'today',
            self::shift($today, 1) => 'tomorrow',
            default => 'on ' . $local->format('l, M j'),
        };
        $names = ['E' => 'Eastern', 'C' => 'Central', 'M' => 'Mountain', 'P' => 'Pacific', 'AK' => 'Alaska', 'A' => 'Atlantic', 'N' => 'Newfoundland'];
        $america = preg_match('#^(America|US|Canada)/#', $zone) && preg_match('/^([A-Z]+)[SD]T$/', $local->format('T'), $m) ? $names[$m[1]] ?? null : null;
        return LiftHours::label([$local->hour, $local->minute]) . " {$day}, " . ($america ?? str_replace('_', ' ', substr($zone, strrpos($zone, '/') + 1)) . ' time');
    }
}
