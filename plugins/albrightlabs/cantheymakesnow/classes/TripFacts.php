<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * What's known about a trip before there's a forecast for it, resort by resort: whether its published
 * dates say it's open then, which of the visitor's passes cover the days, holiday crowds and night
 * skiing. All from data we already keep (SeasonStatus, LiftHours, Passes, Holidays, NightSkiing), in
 * plain sentences; "not known" where there's nothing, and never a guess at the weather.
 */
class TripFacts
{
    /**
     * $resort: a Resort (or anything with id, slug, state and time_zone). $passIds: the visitor's passes.
     * Returns ['open' => text, 'shut' => dates it won't run (Y-m-d), 'passes' => [text], 'off' => dates none of
     * the passes cover, 'onPass' => one of them includes it, 'crowds' => text, 'night' => text].
     */
    public static function resort(object $resort, string $from, string $to, array $passIds = [], ?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now('UTC');
        $dates = TripWatch::dates($from, $to);
        [$open, $shut, $unsure] = self::open($resort, $dates, $now) + [2 => null];
        $passes = $passIds ? self::passes($resort->slug, $resort->state, $dates, $shut, $passIds) : ['texts' => [], 'off' => [], 'on' => false];
        return [
            'open' => $open, 'shut' => $shut,
            'passes' => $passes['texts'], 'off' => $passes['off'], 'onPass' => $passes['on'],
            'crowds' => self::crowds($dates, $resort->state),
            // (Nights it would run say nothing where we can't tell it's open.)
            'night' => $unsure === 'late' ? 'Not known.' : ($unsure === 'waiting' ? "If it's open by then: " . lcfirst(self::night($resort->slug, $resort->state, $dates, $shut)) : self::night($resort->slug, $resort->state, $dates, $shut)),
        ];
    }

    /**
     * The resorts within a distance of a point, nearest first: [slug => ['miles' => 42, 'minutes' => 65 or null]].
     * $within: miles, or "h3" for hours of driving (TripWatch::WITHIN); null when there are no drive times from there.
     */
    public static function inRange(iterable $resorts, float $lat, float $lon, string $within): ?array
    {
        $hours = str_starts_with($within, 'h') ? (int) substr($within, 1) : 0;
        $minutes = $hours ? DriveTimes::bySlug($lat, $lon) : null;
        if ($hours && $minutes === null) {
            return null;
        }
        $out = [];
        foreach ($resorts as $r) {
            $miles = AreaAlerts::distanceMi($lat, $lon, (float) $r->lat, (float) $r->lon);
            $drive = $minutes[$r->slug] ?? null;
            if ($hours ? $drive !== null && $drive <= $hours * 60 : $miles <= (int) $within) {
                $out[$r->slug] = ['miles' => (int) round($miles), 'minutes' => $drive];
            }
        }
        uasort($out, fn ($a, $b) => [$a['minutes'] ?? 0, $a['miles']] <=> [$b['minutes'] ?? 0, $b['miles']]);
        return $out;
    }

    /** "100 miles", "160 km" or "3 hours' drive", in someone's units. */
    public static function withinText(string $within, string $units = 'f'): string
    {
        if (str_starts_with($within, 'h')) {
            return $within === 'h1' ? "an hour's drive" : substr($within, 1) . " hours' drive";
        }
        return \AlbrightLabs\CanTheyMakeSnow\Models\Subscription::radius((int) $within, $units);
    }

    /** "all 4 days", "both days", "your day": a whole trip's days. */
    protected static function whole(int $n): string
    {
        return $n === 1 ? 'your day' : ($n === 2 ? 'both days' : "all {$n} days");
    }

    /** "Feb 14–15 and Feb 17", for dates (Y-m-d) in any order. */
    public static function days(array $dates): string
    {
        return Passes::rangesText(Passes::packDays(array_values($dates)));
    }

    protected static function day(string $ymd): string
    {
        return Carbon::parse($ymd)->format('M j');
    }

    /** Whether it should be open, from its published days, in a sentence or two; the dates it won't be; and why we can't tell: 'late' (in spring, with no last day), 'waiting' (not open yet, with no day). */
    protected static function open(object $resort, array $dates, Carbon $now): array
    {
        $slug = $resort->slug;
        $zone = $resort->time_zone ?: 'America/New_York';
        $today = $now->copy()->setTimezone($zone)->toDateString();
        $south = Hemisphere::southern($resort->state);
        $planned = SeasonStatus::planned($slug);
        $first = Carbon::parse($dates[0]);
        $season = SeasonStatus::thisWinter($planned, $first, $south);
        $n = count($dates);

        if (!empty($season['off'])) {
            return ['Not running this winter, by its own site.', $dates];
        }
        // Its own lift report says the season's over (it may have stopped before its planned day).
        $feed = SeasonStatus::feedFacts((int) $resort->id, LiftStatus::forResort((int) $resort->id, $zone, $now), $zone, $now);
        $current = $feed ? SeasonStatus::on(['planned' => $planned, 'feed' => $feed, 'south' => $south, 'now' => $today], Carbon::parse($today)) : null;
        if (($current['state'] ?? null) === 'closed' && $current['basis'] === 'feed' && Hemisphere::seasonStart($first, $south)->eq(Hemisphere::seasonStart(Carbon::parse($today), $south))) {
            return ['Closed for the season, by its lift report.', $dates];
        }

        $running = ($current['state'] ?? null) === 'open' && $current['basis'] === 'feed';
        // No opening day given yet: by then it may well have opened, so that's not the same as shut.
        $waiting = !$running && !empty($season['waiting']) && ($season['opens'] ?? '') <= $season['waiting'];
        $states = [];
        foreach ($dates as $d) {
            $states[$d] = SeasonStatus::on(['planned' => $waiting ? ['waiting' => null] + $season : $season, 'feed' => null, 'south' => $south, 'now' => $today], Carbon::parse($d))['state'] ?? null;
        }
        $closes = $season['closes'] ?? null;
        $opens = $waiting ? null : ($season['opens'] ?? null);
        $outside = array_keys(array_filter($states, fn ($s) => in_array($s, ['closed', 'not-yet'], true)));
        $tentative = fn (string $k) => in_array($k, $season['tentative'] ?? [], true) ? ' (tentative)' : '';
        $why = match (true) {
            $closes && $closes < end($dates) => 'its planned last day is ' . self::day($closes) . $tentative('closes'),
            $opens && $opens > $dates[0] => 'it plans to open ' . self::day($opens) . $tentative('opens'),
            $south && $first->month <= 6 => 'it usually opens in June or July',
            in_array('not-yet', $states, true) => "it usually isn't open yet then",
            default => 'its season is usually over by then',
        };
        if (count($outside) === $n) {
            return ['Closed on ' . self::whole($n) . ": {$why}.", $dates];
        }

        // Days of the week, or dates, it doesn't run in season.
        $hours = LiftHours::forSlug($slug);
        $nights = NightSkiing::forSlug($slug);
        $in = array_diff($dates, $outside);
        $idle = array_values(array_filter($in, fn ($d) => LiftHours::runsOn($hours, Carbon::parse($d), $resort->state) === false && !NightSkiing::closeFor($nights, $hours, Carbon::parse($d), $resort->state)));
        $maybe = array_values(array_filter($in, fn ($d) => LiftHours::mayOpen($hours, Carbon::parse($d), $resort->state)));
        $shut = array_merge($outside, $idle);
        sort($shut);
        $members = !empty($hours['members']);
        $usual = $hours && !empty($hours['days']) ? ': it usually runs ' . NightSkiing::daysText($hours['days']) : '';

        $say = [];
        if ($outside) {
            $say[] = 'Closed ' . self::days($outside) . ": {$why}.";
        }
        if ($idle) {
            $say[] = ($members ? 'Members only ' : 'Closed ') . (count($idle) === $n ? 'on ' . self::whole($n) : self::days($idle)) . ($members ? '' : $usual) . '.';
        }
        if ($maybe) {
            $say[] = (!empty($hours['days']) ? 'It usually runs ' . NightSkiing::daysText($hours['days']) . ', and may open ' : 'May open ') . self::days($maybe) . ' for the holiday: check first.';
        }
        if (count($shut) === $n) {
            return [implode(' ', $say), $shut];
        }
        // From April (October in the south), an opening day alone says little, and a hill still waiting for one less.
        $late = !$closes && SeasonStatus::lateOn(Carbon::parse(end($dates))->month, $south);
        if ($late && ($opens || $waiting || $running || !empty($season['open']))) {
            $say[] = "Whether it's still open then: not known. We haven't found its last day, so check before you book.";
            return [implode(' ', $say), $shut, 'late'];
        }
        if ($waiting) {
            $say[] = (empty($planned['opens']) ? "It hadn't opened" : 'It had closed for now') . ' as of ' . self::day($season['waiting']) . ', with no day given. Check before you book.' . ($closes ? ' Planned last day: ' . self::day($closes) . '.' : '');
            return [implode(' ', $say), $shut, 'waiting'];
        }
        if (!$closes && !$opens && empty($season['open']) && !$running) {
            $say[] = 'Its season dates: not known. Check before you book.';
            return [implode(' ', $say), $shut, $late ? 'late' : null];
        }
        if (!$say) {
            $say[] = 'Should be open' . ($n === 1 ? '' : ' ' . self::whole($n)) . '.';
        }
        if ($opens && $opens > $today && $opens <= $dates[0]) {
            $say[] = 'Planned opening day: ' . self::day($opens) . $tentative('opens') . '.';
        }
        if (!($closes && $closes < end($dates))) {
            $say[] = $closes ? 'Planned last day: ' . self::day($closes) . $tentative('closes') . '.' : 'Its last day: not known.';
        }
        return [implode(' ', $say), $shut];
    }

    /** The pass season a trip falls in, or null when we don't have that one's passes yet. */
    public static function passSeason(string $from, string $to): ?array
    {
        $season = Passes::current(Carbon::parse("{$from} 12:00", Passes::TIME_ZONE));
        return $season && $from >= $season['starts'] && $to <= $season['ends'] ? $season : null;
    }

    /**
     * Each of the visitor's passes at a resort on a trip's dates: 'texts' (one a pass that includes it, or one
     * line when none does), 'off' (dates none of them covers) and 'on' (one of them includes the resort).
     * From the season file the trip falls in, which can be a later one than today's.
     */
    public static function passes(string $slug, ?string $state, array $dates, array $shut, array $passIds): array
    {
        $at = Carbon::parse($dates[0] . ' 12:00', Passes::TIME_ZONE);
        if (!self::passSeason($dates[0], end($dates))) {
            return ['texts' => ["Not known yet: we don't have the passes for that season."], 'off' => [], 'on' => false];
        }
        $texts = [];
        $names = [];
        $off = null;
        $open = array_values(array_diff($dates, $shut));
        foreach ($passIds as $id) {
            $found = Passes::product($id, $at);
            if (!$found) {
                continue;
            }
            $names[] = $name = $found['product']['name'];
            $access = $found['pass']['resorts'][$slug]['access'][$id] ?? null;
            if (!$access) {
                continue;
            }
            $black = array_values(array_filter($dates, fn ($d) => (bool) array_filter($access['blackouts'] ?? [], fn ($r) => $r[0] <= $d && $d <= $r[1])));
            $invalid = array_values(array_diff(Passes::offDates($access, $dates[0], end($dates), $state), $black));
            $not = array_merge($black, $invalid);
            $off = $off === null ? $not : array_values(array_intersect($off, $not));
            $texts[] = "{$name}: " . self::covers($access, $dates, $open, $black, $invalid);
        }
        if (!$names) {
            return ['texts' => [], 'off' => [], 'on' => false];
        }
        if (!$texts) {
            return ['texts' => ['Not on your ' . ResortHub::listWords($names, 'or') . '.'], 'off' => $dates, 'on' => false];
        }
        sort($off);
        return ['texts' => $texts, 'off' => $off, 'on' => true];
    }

    /** What one pass does on the trip's days: "covers all 4 days.", "covers Feb 16–17. Blacked out Feb 14–15." */
    protected static function covers(array $access, array $dates, array $open, array $black, array $invalid): string
    {
        $n = count($dates);
        $good = array_values(array_diff($open, $black, $invalid));
        $limit = is_numeric($access['days'] ?? null) ? (int) $access['days'] : null;
        $say = [];
        if (!$open) {
            $say[] = 'includes it, but it should be closed then';
        } elseif (!$good) {
            $say[] = count($black) === $n ? 'blacked out on ' . self::whole($n) : (count($invalid) === $n ? 'not valid on ' . self::whole($n) : 'covers none of the days it should be open');
        } elseif ($limit !== null && $limit < count($good)) {
            $say[] = "covers {$limit} " . ($limit === 1 ? 'day' : 'days') . ' here' . (count($good) < $n ? ', on ' . self::days($good) : '');
        } else {
            $say[] = 'covers ' . (count($good) === $n ? self::whole($n) : self::days($good));
        }
        if ($open && $black && count($black) < $n) {
            $say[] = 'Blacked out ' . self::days($black);
        }
        if ($open && $invalid && count($invalid) < $n) {
            $say[] = 'Not valid ' . self::days($invalid);
        }
        if ($good) {
            $say[] = !empty($access['reservations']) ? 'Reservations needed' : null;
            $say[] = !empty($access['restrictions']) ? rtrim($access['restrictions'], '.') : null;
            $say[] = !$black && !empty($access['blackoutsUnstated']) ? "Its website doesn't say whether it has blackout dates" : null;
        }
        return implode('. ', array_filter($say)) . '.';
    }

    /** "Likely busy Feb 13–15 (Presidents’ Day weekend).", or that we know of no holiday. */
    protected static function crowds(array $dates, ?string $state): string
    {
        $by = [];
        foreach ($dates as $d) {
            if ($holiday = Holidays::on($d, $state)) {
                $by[$holiday][] = $d;
            }
        }
        return $by ? implode(' ', array_map(fn ($name, $days) => 'Likely busy ' . (count($days) === count($dates) ? (count($days) === 1 ? 'that day' : 'every day') : self::days($days)) . " ({$name}).", array_keys($by), $by))
            : 'No holiday we know of on these days.';
    }

    /** Night skiing on the trip's own nights: "Until 9 PM Feb 14–16. None Feb 17." */
    protected static function night(string $slug, ?string $state, array $dates, array $shut): string
    {
        $entry = NightSkiing::forSlug($slug);
        $hours = LiftHours::forSlug($slug);
        $nights = array_values(array_diff($dates, $shut));
        if (!$nights) {
            return 'None: it should be closed.';
        }
        $by = [];
        $none = [];
        foreach ($nights as $d) {
            $close = NightSkiing::closeFor($entry, $hours, Carbon::parse($d), $state);
            $close ? $by[$close['label']][] = $d : $none[] = $d;
        }
        if (!$by) {
            if (!empty($entry['partial'])) {
                return 'None posted yet for these nights.';
            }
            return $entry ? 'None on these nights.' : (isset(NightSkiing::all()['none'][$slug]) ? 'None that we could find.' : 'Not known.');
        }
        $every = count($by) === 1 && !$none;
        $say = array_map(fn ($label, $on) => "Until {$label}" . ($every ? (count($dates) === 1 ? ' that night' : (count($on) === count($dates) ? ' every night' : ' ' . self::days($on))) : ' ' . self::days($on)), array_keys($by), $by);
        if ($none) {
            $say[] = (!empty($entry['partial']) ? 'None posted yet ' : 'None ') . self::days($none);
        }
        return implode('. ', $say) . '.';
    }
}
