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
 *    Near a town, also when the best there is on a day gets better, by the same two rules, at a resort
 *    we haven't named.
 *    A day their pass is blacked out is never the reason we write; on a trip kept to their passes, it
 *    isn't a change at all. (Unless it's blacked out on all of them: then they're going anyway, and the
 *    trip is watched as it would be without a pass.)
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
     * $off: [slug => dates their pass is blacked out there]; $passOnly: a trip kept to their passes; $tops: near a place,
     * tops() of everything in range, under keys that aren't slugs.
     * Returns ['kind' => 'first', 'whole', 'change', 'last' or null (nothing to say), 'changes' => [['slug', 'date',
     * 'was' => rating (null for a resort we hadn't named), 'now', 'off' => on such a day, 'top' => its key in $tops or null]], 'state'].
     */
    public static function next(array $state, array $ratings, array $shown, string $today, string $from, string $to, bool $area = false, array $off = [], bool $passOnly = false, array $tops = []): ?array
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
        // The best there is on each day is followed like a resort of its own.
        $ratings += $best = array_filter(array_map(fn ($top) => array_intersect_key(array_map(fn ($t) => $t[0], $top), $days), $tops));
        $base = $state['base'] ?? [];
        $first = empty($state['stage']);
        // (The last word needn't wait to be sure.)
        $seen = $stage === 'last' ? $ratings : ($state['seen'] ?? []);
        $isOff = fn (string $slug, string $date) => in_array($date, $off[$slug] ?? [], true);
        $news = function (array $seen) use ($first, $base, $ratings, $tops, $isOff, $passOnly): array {
            $changes = [];
            foreach ($first ? [] : self::moves($base, $seen, $ratings) as $c) {
                if (!isset($tops[$c['slug']])) {
                    $changes["{$c['slug']} {$c['date']}"] = $c + ['off' => $isOff($c['slug'], $c['date']), 'top' => null];
                    continue;
                }
                // Better than it was, at a resort we haven't named. (At one we have, its own line says so.)
                $slug = $tops[$c['slug']][$c['date']][1];
                if (self::score($c['now']) > self::score($c['was']) && !isset($base[$slug])) {
                    $changes["{$slug} {$c['date']}"] ??= ['slug' => $slug, 'was' => null, 'off' => false, 'top' => $c['slug']] + $c;
                }
            }
            return $passOnly ? array_filter($changes, fn ($c) => !$c['off']) : $changes;
        };
        $changes = $news($seen);
        // (A resort they've heard about that has no rating tonight: not every day, then. One whose forecast is a day
        // shorter, as an evening hill's is, is waited for, but not past the evening before the last word.)
        $lasts = count(array_filter($told, fn ($r) => isset($r[$to])));
        $whole = ($lasts === count($told) || ($lasts && self::shift($today, 2) === $from)) && !array_diff_key(array_intersect_key($base, array_flip($shown)), $told);
        $kind = match (true) {
            $stage === 'last' => 'last',
            $first => 'first',
            $whole && empty($state['whole']) && self::wantsWhole($from, $to, $today) => 'whole',
            (bool) array_filter($changes, fn ($c) => !$c['off']) => 'change',
            default => null,
        };
        if ($kind) {
            // Writing anyway: every rating that isn't what we last told them is named, also one that moved a step just now.
            $changes += $news($ratings);
            // What they've now been told; a day missing tonight keeps what they were told before.
            $base = array_replace_recursive($area ? array_intersect_key($base, array_flip($shown)) : $base, $told, $best);
        } else {
            // A day's first rating is what later ones are held against.
            foreach ($area ? array_intersect_key($ratings, $base) : $ratings as $slug => $r) {
                $base[$slug] = ($base[$slug] ?? []) + $r;
            }
        }
        $keep = array_flip(array_merge($shown, array_keys($base), array_keys($best)));
        return ['kind' => $kind, 'changes' => array_values($changes), 'state' => [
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

    /**
     * The best rating there is on each day among some resorts, and where: [date => [rating, slug]]; of equals, the first
     * resort's. $off: [slug => dates to leave out]. Days a resort may not open don't count.
     */
    public static function tops(array $ratings, array $slugs, array $dates, array $off = []): array
    {
        $out = [];
        foreach ($dates as $date) {
            foreach ($slugs as $slug) {
                $day = $ratings[$slug]['days'][$date] ?? null;
                if ($day && !$day[3] && !in_array($date, $off[$slug] ?? [], true) && (!isset($out[$date]) || self::score($day[0]) > self::score($out[$date][0]))) {
                    $out[$date] = [$day[0], $slug];
                }
            }
        }
        return $out;
    }

    public static function score(?string $rating): int
    {
        return self::SCORES[$rating] ?? 0;
    }

    /**
     * Near a place: the resorts to show for a trip's days, best first, at most $top. By their days' ratings
     * summed (a day no pass covers, one it may not open, or Closed adds nothing), then new snow, then the nearest.
     * But always the one with the best single day, and the one with the best day their passes cover, which leads: an
     * email speaks for everything in range. A resort with no rating on any of the days, or closed on all of them, is left out.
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
        $slugs = array_column($rows, 'slug');
        $keep = array_values(array_unique(array_filter([self::topDay($ratings, $slugs, $dates, $off)['slug'] ?? null, self::topDay($ratings, $slugs, $dates)['slug'] ?? null])));
        $others = array_slice(array_values(array_diff($slugs, $keep)), 0, max(0, $top - count($keep)));
        $shown = array_slice($keep, 0, 1);
        // The leading one first, the rest in their order.
        return array_slice(array_merge($shown, array_values(array_filter($slugs, fn ($s) => !in_array($s, $shown, true) && (in_array($s, $keep, true) || in_array($s, $others, true))))), 0, $top);
    }

    /**
     * The best single day among some resorts, as ['slug', 'date', 'rating', 'rank', 'check' => it may not open that day], or
     * null when none is better than Poor: its rating, then its new snow (from an inch on, as on the site's tools); of equals, the first resort's first.
     * $off: [slug => dates to leave out]. A day it may not open counts only when there's no other.
     */
    public static function topDay(array $ratings, array $slugs, array $dates, array $off = []): ?array
    {
        $best = [false => null, true => null];
        foreach ($slugs as $slug) {
            foreach ($dates as $date) {
                [$rating, $score, , $check, $new] = $ratings[$slug]['days'][$date] ?? ['closed', -1, false, false, 0];
                $rank = [$score, $new >= 1 ? round((float) $new, 1) : 0.0];
                if ($rating !== 'closed' && $score > 0 && !in_array($date, $off[$slug] ?? [], true) && (!$best[$check] || $rank > $best[$check]['rank'])) {
                    $best[$check] = ['slug' => $slug, 'date' => $date, 'rating' => $rating, 'rank' => $rank, 'check' => $check];
                }
            }
        }
        return $best[false] ?? $best[true];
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

    /**
     * What someone gets from now on, for the form, the email that asks them to confirm and its page: only what this
     * trip can have. "a first look on Saturday, February 6, one when every day has a forecast, one if a day's rating
     * changes, and a last word on Friday, February 12", or "one email this evening, the last word before you go".
     */
    public static function promise(string $from, string $to, Carbon $now, string $zone): string
    {
        $local = $now->copy()->setTimezone($zone);
        $soon = $local->hour < GoodDays::UNTIL_HOUR - 1 ? 'this evening' : 'tomorrow evening';
        $start = self::shift($local->toDateString(), $soon === 'this evening' ? 0 : 1);
        $last = self::shift($from, -1);
        if ($start >= $last) {
            return "one email {$soon}, the last word before you go";
        }
        $day = fn (string $d) => 'on ' . Carbon::parse($d)->format('l, F j');
        $look = self::firstLook($from);
        return 'a first look ' . ($look > $start ? $day($look) : $soon) . ', '
            . (self::wholeOn($from, $to, max($look, $start)) ? 'one when every day has a forecast, ' : '')
            . ($from === $to ? 'one if its rating changes' : "one if a day's rating changes") . ', and a last word ' . $day($last);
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
