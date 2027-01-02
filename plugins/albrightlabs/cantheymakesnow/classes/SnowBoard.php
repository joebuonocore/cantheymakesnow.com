<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * The forecast boards, from what the last lookup, alerts run or
 * ctms:refresh-resorts stored on each resort: resorts ranked by new snow
 * expected at the base over the next 24, 48 or 72 hours (build), by hours
 * they can make snow in the next 48 (snowmaking), and every resort in a
 * state (stateResorts).
 */
class SnowBoard
{
    const WINDOWS = [24, 48, 72];
    const DEFAULT_HOURS = 48;

    /**
     * Resorts not checked within this many hours are left out rather than
     * ranked on an old forecast.
     */
    const FRESH_HOURS = 6;

    /**
     * Less than this is a trace, not snow worth listing.
     */
    const MIN_IN = 0.1;

    const MAX_COMPARE = 4;

    /**
     * Returns ['rows' => ranked rows (see row()), 'hours' => default window,
     * 'checked' => resorts with a fresh forecast, 'updatedAt' => ?Carbon (the
     * oldest of those forecasts) and 'updatedLabel' ("25 minutes ago")].
     */
    public static function build(?Carbon $now = null, string|array|null $state = null): array
    {
        return self::board($now, $state, fn ($rows) => self::rank($rows, self::DEFAULT_HOURS));
    }

    /**
     * Resorts that can make snow in the next 48 hours, most hours first.
     * Same shape as build().
     */
    public static function snowmaking(?Carbon $now = null, string|array|null $state = null): array
    {
        return self::board($now, $state, fn ($rows) => self::rankSnowmaking($rows));
    }

    /**
     * Up to MAX_COMPARE resorts by slug, in the order given, as rows with
     * 'slug', 'fresh', 'natural' (makes no snow), 'today' (Y-m-d there) and
     * 'daily' (the week, by date: week()) added. Unknown slugs are dropped.
     */
    public static function compare(array $slugs, ?Carbon $now = null): array
    {
        $now = $now ?: Carbon::now('UTC');
        // (A few more than we show, in case some aren't ours.)
        $slugs = array_slice(array_values(array_unique(array_filter($slugs, fn ($s) => is_string($s) && preg_match('/^[a-z0-9-]+$/', $s)))), 0, self::MAX_COMPARE * 3);
        if (!$slugs) {
            return [];
        }
        $resorts = Resort::isEnabled()->whereIn('slug', $slugs)->get()->keyBy('slug');
        $cutoff = $now->copy()->subHours(self::FRESH_HOURS)->timestamp;
        $ratings = $resorts->isEmpty() ? [] : DayRatings::all();
        $rows = [];
        foreach ($slugs as $slug) {
            if (($resort = $resorts->get($slug)) && count($rows) < self::MAX_COMPARE) {
                $fresh = $resort->last_checked_at && $resort->last_checked_at->timestamp >= $cutoff;
                $today = $now->copy()->setTimezone($resort->time_zone ?: 'America/New_York')->toDateString();
                $natural = SnowmakingFacts::natural($slug);
                $rows[] = self::row(self::attributes($resort), $now) + ['fresh' => $fresh, 'natural' => $natural, 'today' => $today,
                    'daily' => $fresh ? self::week($resort, $today, $natural, $now, $ratings) : []];
            }
        }
        return $rows;
    }

    /**
     * A resort's days from its own today on, by date: its "Should I go?" rating (null without one), label, score,
     * early and check (DayRatings), evening (open only then), over (that day's lifts are done), snow (new, in inches, as rated: to ski that
     * day; the calendar day's without a rating) and smHours (cold enough to make snow; null where it makes none).
     */
    protected static function week(Resort $resort, string $today, bool $natural, Carbon $now, array $ratings): array
    {
        $kept = is_array($resort->last_verdict) ? $resort->last_verdict : null;
        $own = array_column($kept['days'] ?? [], null, 'date');
        // (Looked up a moment ago, and not in the shared ratings yet: its own.)
        $ratings += [$resort->slug => ['zone' => $resort->time_zone ?: 'America/New_York',
            'days' => array_map(fn ($d) => [$d['rating'], (int) ($d['score'] ?? DayVerdict::SCORES[$d['rating']] ?? 0), !empty($d['early']), DayVerdict::unsure($d), $d['new'] ?? null], $own)]];
        $rated = array_column(DayRatings::days($resort->slug, $now, $ratings), null, 'date');
        $daily = array_filter(array_column($resort->last_daily ?: [], null, 'date'), fn ($d) => $d['date'] >= $today);
        $dates = array_unique([...array_keys($daily), ...array_keys($rated)]);
        sort($dates);
        $week = [];
        foreach ($dates as $date) {
            $d = $rated[$date] ?? null;
            $rating = $d['rating'] ?? DayVerdict::ratingOn($kept, $date);
            $week[$date] = [
                'rating' => $rating, 'label' => DayVerdict::RATINGS[$rating] ?? null, 'score' => $d['score'] ?? DayVerdict::SCORES[$rating] ?? null,
                'early' => $d['early'] ?? false, 'check' => $d['check'] ?? false, 'evening' => in_array('evening', $own[$date]['kinds'] ?? [], true),
                'over' => !$rating && DayVerdict::over($kept, $date), 'snow' => $d['new'] ?? $daily[$date]['snowIn'] ?? null, 'smHours' => $natural ? null : $daily[$date]['smHours'] ?? null,
            ];
        }
        return $week;
    }

    /** What makes one of compare()'s days better than another: DayVerdict::rank(), as in "Best day" and the trip planner. */
    public static function dayRank(array $cell): array
    {
        return DayVerdict::rank($cell['score'], $cell['evening'] ? ['evening'] : [], $cell['snow']);
    }

    /**
     * The compare table's days: each date any resort has, with each
     * resort's day (or null) and the slugs of the best that day to highlight:
     * by rating, then new snow (dayRank), more than one when they're level
     * and none when they all are (or there's only one). Never one rated Poor,
     * closed that day or that may not open. Seven days at most, leaving out
     * one whose lifts are done at all of them.
     */
    public static function compareDays(array $rows): array
    {
        $days = [];
        foreach ($rows as $row) {
            foreach ($row['daily'] ?? [] as $date => $cell) {
                $days[$date] ??= ['date' => $date, 'cells' => array_fill_keys(array_column($rows, 'slug'), null), 'best' => []];
                $days[$date]['cells'][$row['slug']] = $cell;
            }
        }
        ksort($days);
        $days = array_slice(array_filter($days, fn ($day) => array_filter($day['cells'], fn ($c) => $c && !$c['over'])), 0, DayVerdict::DAYS);
        foreach ($days as &$day) {
            $good = array_map([self::class, 'dayRank'], array_filter($day['cells'], fn ($c) => $c && $c['score'] > 0 && !$c['check']));
            $best = array_keys(array_filter($good, fn ($rank) => $rank == max($good)));
            $day['best'] = count($best) < count(array_filter($day['cells'])) ? $best : [];
        }
        return array_values($days);
    }

    /**
     * Every enabled resort in a state, by name, as rows with 'fresh' set
     * when its stored forecast is recent enough to show.
     */
    public static function stateResorts(string|array $state, ?Carbon $now = null): array
    {
        $now = $now ?: Carbon::now('UTC');
        $cutoff = $now->copy()->subHours(self::FRESH_HOURS)->timestamp;
        return self::inStates(Resort::isEnabled(), $state)->orderBy('name')->get()
            ->map(fn (Resort $resort) => self::row(self::attributes($resort), $now) + [
                'fresh' => $resort->last_checked_at && $resort->last_checked_at->timestamp >= $cutoff,
            ])
            ->all();
    }

    /**
     * Rows (with 'fresh', like stateResorts()) for these slugs, keyed by
     * slug, for the season pass pages. Unknown or disabled slugs are left out.
     */
    public static function forSlugs(array $slugs, ?Carbon $now = null): array
    {
        $now = $now ?: Carbon::now('UTC');
        $cutoff = $now->copy()->subHours(self::FRESH_HOURS)->timestamp;
        return Resort::isEnabled()->whereIn('slug', $slugs)->orderBy('name')->get()
            ->mapWithKeys(fn (Resort $resort) => [$resort->slug => self::row(self::attributes($resort), $now) + [
                'slug' => $resort->slug,
                'fresh' => $resort->last_checked_at && $resort->last_checked_at->timestamp >= $cutoff,
            ]])
            ->all();
    }

    /**
     * The most-checked resorts, as rows with 'fresh' like stateResorts().
     */
    public static function popular(int $limit, ?Carbon $now = null, string|array|null $state = null): array
    {
        $now = $now ?: Carbon::now('UTC');
        $cutoff = $now->copy()->subHours(self::FRESH_HOURS)->timestamp;
        return self::inStates(Resort::isEnabled(), $state)->popular()->limit($limit)->get()
            ->map(fn (Resort $resort) => self::row(self::attributes($resort), $now) + [
                'fresh' => $resort->last_checked_at && $resort->last_checked_at->timestamp >= $cutoff,
            ])
            ->all();
    }

    /**
     * One dated sentence or two summing up the board (a state's, or every
     * resort's), for the top of the snow forecast and state pages, written
     * to be quoted as is: how many resorts can make snow right now and
     * where the most new snow is coming in the next 48 hours.
     */
    public static function summary(string|array|null $state = null, ?Carbon $now = null, ?string $label = null): ?string
    {
        $now = $now ?: Carbon::now('UTC');
        $board = self::board($now, $state, fn ($rows) => $rows);
        $total = self::inStates(Resort::isEnabled(), $state)->count();
        $codes = (array) $state;
        // Name each resort's state unless the summary covers one state only.
        $oneState = count($codes) === 1;
        // Too few current forecasts (NOAA trouble) to speak for the whole state or country.
        if (!$board['checked'] || $board['checked'] * 2 < $total) {
            return null;
        }
        // The time most of these resorts keep (a region spans zones; so do a few states).
        $zone = self::zone($codes);
        $local = $now->copy()->setTimezone($zone);
        // A region names itself ("Northeast ski resorts") rather than listing its states.
        $where = trim(($label ?: ($codes ? Resort::statesName($codes) : '')) . ' ski resorts');
        $making = count(array_filter($board['rows'], fn ($row) => in_array($row['tier'], ['ideal', 'great', 'marginal'], true)));

        $text = 'As of ' . $local->format('g:i A T') . ' on ' . $local->format('M j, Y') . ", {$making} of the {$board['checked']} {$where} with a current forecast can make snow right now";
        $text .= $board['checked'] < $total ? " ({$total} tracked)." : '.';
        if ($total === 1 && $oneState) {
            $text = 'As of ' . $local->format('g:i A T') . ' on ' . $local->format('M j, Y') . ", {$board['rows'][0]['name']}, the one ski resort we track in " . Resort::statesName($codes) . ', ' . ($making ? 'can' : "can't") . ' make snow right now.';
        }
        $snowy = array_slice(array_filter(self::rank($board['rows'], 48), fn ($row) => ($row['totals'][48] ?? 0) >= self::MIN_IN), 0, 3);
        if ($snowy) {
            $names = array_map(fn ($row) => $row['name'] . ($oneState ? '' : ', ' . Resort::stateLabel($row['state'])) . ' (' . Units::snow($row['totals'][48], 'f') . ', ' . Units::snow($row['totals'][48], 'c') . ')', $snowy);
            $last = array_pop($names);
            $text .= $total === 1 && $oneState ? ' New snow in the next 48 hours: ' . Units::snow($snowy[0]['totals'][48], 'f') . ' (' . Units::snow($snowy[0]['totals'][48], 'c') . ').' : ' Most new snow in the next 48 hours: ' . ($names ? implode(', ', $names) . " and {$last}" : $last) . '.';
        } else {
            $text .= ' No measurable new snow is forecast in the next 48 hours.';
        }
        return $text;
    }

    /** The time zone most resorts in these states keep. */
    public static function zone(string|array|null $codes): string
    {
        return $codes ? (self::inStates(Resort::isEnabled(), $codes)->whereNotNull('time_zone')
            ->selectRaw('time_zone, COUNT(*) AS n')->groupBy('time_zone')->orderByDesc('n')->orderBy('time_zone')
            ->value('time_zone') ?: 'America/New_York') : 'America/New_York';
    }

    /** How old the shared rows may be when a page is waiting for them. */
    const STALE_SECONDS = 300;
    /** What attributes() reads: not each resort's stored week, outlook and profile. */
    const COLUMNS = ['id', 'slug', 'name', 'state', 'time_zone', 'last_checked_at', 'last_tier', 'last_snow_24h_in', 'last_snow_48h_in', 'last_snow_72h_in', 'last_storm_start', 'last_storm_end',
        'last_sm_hours_48', 'last_sm_great_hours_48', 'last_sm_coldest_wb', 'last_sm_next_start', 'last_verdict'];

    /** This request's rows, so a page with several lists works them out once. */
    protected static ?\WeakMap $rows = null;

    /**
     * Every resort checked in the last FRESH_HOURS as ['row' => row(), 'at' => when it was checked].
     * Most of a board's work, and a page has several boards: worked out once a request, and shared
     * by everyone for a minute. After that the next visitor still gets it at once (up to
     * STALE_SECONDS old) and it's worked out again once their page is sent, by one request at a time.
     */
    protected static function fresh(Carbon $now): array
    {
        $make = fn () => Resort::isEnabled()->where('last_checked_at', '>=', $now->copy()->subHours(self::FRESH_HOURS))->get(self::COLUMNS)
            ->map(fn (Resort $r) => ['row' => self::row(self::attributes($r), $now), 'at' => $r->last_checked_at->getTimestamp()])->all();
        $testing = app()->runningUnitTests();
        if (app()->runningInConsole() && !$testing) {
            return $make();
        }
        self::$rows ??= new \WeakMap();
        $minute = $now->format('YmdHi');
        $mine = self::$rows[request()] ?? [];
        if (!isset($mine[$minute])) {
            $mine[$minute] = $testing ? $make() : Cache::flexible('board-rows', [60, self::STALE_SECONDS], $make, ['seconds' => 60]); // (The lock runs out, should a worker be stopped half-way.) // One name: a file cache never clears old ones.
            self::$rows[request()] = $mine;
        }
        return $mine[$minute];
    }

    protected static function board(?Carbon $now, string|array|null $state, callable $rank): array
    {
        $states = array_filter((array) $state);
        $fresh = self::fresh($now ?: Carbon::now('UTC'));
        if ($states) {
            $fresh = array_filter($fresh, fn ($r) => in_array($r['row']['state'], $states, true));
        }
        $updatedAt = $fresh ? Carbon::createFromTimestampUTC(min(array_column($fresh, 'at'))) : null;
        return [
            'rows' => $rank(array_column($fresh, 'row')),
            'hours' => self::DEFAULT_HOURS,
            'checked' => count($fresh),
            'updatedAt' => $updatedAt,
            'updatedLabel' => $updatedAt ? $updatedAt->diffForHumans() : null,
        ];
    }

    /**
     * Limit a resort query to one state ('VT'), several (['NY', 'VT']) or,
     * for null or an empty list, none.
     */
    public static function inStates($query, string|array|null $state)
    {
        if (is_array($state)) {
            return $state ? $query->whereIn('state', $state) : $query;
        }
        return $state ? $query->where('state', $state) : $query;
    }

    protected static function attributes(Resort $resort): array
    {
        $natural = SnowmakingFacts::natural($resort->slug);
        return [
            'name' => $resort->name,
            'slug' => $resort->slug,
            'state' => $resort->state,
            'url' => $resort->url,
            'tier' => $natural ? null : $resort->last_tier,
            'totals' => [24 => $resort->last_snow_24h_in, 48 => $resort->last_snow_48h_in, 72 => $resort->last_snow_72h_in],
            'stormStart' => $resort->last_storm_start,
            'stormEnd' => $resort->last_storm_end,
            'timeZone' => $resort->time_zone,
            'smHours' => $natural ? 0 : $resort->last_sm_hours_48,
            'smGreatHours' => $resort->last_sm_great_hours_48,
            'smColdest' => $resort->last_sm_coldest_wb,
            'smNextStart' => $natural ? null : $resort->last_sm_next_start,
            'closed' => DayVerdict::notOpen(is_array($resort->last_verdict) ? $resort->last_verdict : null),
        ];
    }

    /**
     * One resort as a row: totals as floats (null where NOAA's forecast
     * doesn't reach) and when its biggest storm falls, in local time.
     */
    public static function row(array $resort, Carbon $now): array
    {
        $totals = [];
        foreach (self::WINDOWS as $hours) {
            $value = $resort['totals'][$hours] ?? null;
            $totals[$hours] = $value === null ? null : (float) $value;
        }

        $hours = $resort['smHours'] ?? null;
        return [
            'name' => $resort['name'],
            'slug' => $resort['slug'] ?? null,
            'state' => $resort['state'],
            'url' => $resort['url'],
            'tier' => $resort['tier'] ?? null,
            // Closed for the season, or not open yet.
            'closed' => $resort['closed'] ?? false,
            'totals' => $totals,
            'when' => self::when($resort['stormStart'] ?? null, $resort['stormEnd'] ?? null, $resort['timeZone'] ?? null, $now),
            'snowmaking' => [
                'hours' => $hours === null ? null : (int) $hours,
                'greatHours' => (int) ($resort['smGreatHours'] ?? 0),
                'coldestWetBulbC' => isset($resort['smColdest']) ? (float) $resort['smColdest'] : null,
                'starts' => $hours ? self::startLabel($resort['smNextStart'] ?? null, $resort['timeZone'] ?? null, $now, $resort['tier'] ?? null) : null,
            ],
        ];
    }

    /**
     * Best snow conditions right now: resorts with new snow due in the next
     * 24 hours or able to make snow now. Most new snow first, then the
     * better snowmaking tier now, then most snowmaking hours, then by name.
     */
    public static function best(?Carbon $now = null, string|array|null $state = null): array
    {
        return self::board($now, $state, fn ($rows) => self::rankBest($rows));
    }

    public static function rankBest(array $rows): array
    {
        $tierScore = fn ($row) => ['ideal' => 3, 'great' => 2, 'marginal' => 1][$row['tier'] ?? ''] ?? 0;
        // Conditions to ski on: only resorts open for the season.
        $rows = array_values(array_filter($rows, fn ($row) => empty($row['closed']) && (($row['totals'][24] ?? 0) >= self::MIN_IN || $tierScore($row) > 0)));
        usort($rows, fn ($a, $b) => [$b['totals'][24] ?? 0, $tierScore($b), $b['snowmaking']['hours'] ?? 0, $a['name']]
            <=> [$a['totals'][24] ?? 0, $tierScore($a), $a['snowmaking']['hours'] ?? 0, $b['name']]);
        return $rows;
    }

    /**
     * Rows that can make snow in the next 48 hours: most hours first, then
     * most great hours, then the coldest, then by name.
     */
    public static function rankSnowmaking(array $rows): array
    {
        // Resorts that make no snow at all (natural snow only) aren't ranked for snowmaking.
        $rows = array_values(array_filter($rows, fn ($row) => ($row['snowmaking']['hours'] ?? 0) > 0
            && !(SnowmakingFacts::forSlug($row['slug'] ?? null)['none'] ?? false)));
        usort($rows, fn ($a, $b) => [$b['snowmaking']['hours'], $b['snowmaking']['greatHours'], $a['snowmaking']['coldestWetBulbC'] ?? 99, $a['name']]
            <=> [$a['snowmaking']['hours'], $a['snowmaking']['greatHours'], $b['snowmaking']['coldestWetBulbC'] ?? 99, $b['name']]);
        return $rows;
    }

    /**
     * When snowmaking starts, in local time, to follow "Starts": "tonight
     * 9 PM", "Wed 3 PM". 'now' when it already can, by the answer shown beside it ($tier, from
     * the last check): between a window's start and the next check, nothing.
     */
    public static function startLabel(?Carbon $start, ?string $timeZone, Carbon $now, ?string $tier): ?string
    {
        if (!$start || !$timeZone) {
            return null;
        }
        if ($start->timestamp <= $now->timestamp) {
            return in_array($tier, ['ideal', 'great', 'marginal'], true) ? 'now' : null;
        }
        return (new WeatherService())->relativeTime($start->copy()->setTimezone($timeZone), $now->copy()->setTimezone($timeZone));
    }

    /**
     * Rows with snow in any window, most snow in $hours first, then by name.
     * Rows with only a trace in $hours stay in the list (another window may
     * show them) and the page hides them.
     */
    public static function rank(array $rows, int $hours): array
    {
        $rows = array_values(array_filter($rows, fn ($row) => max(array_map('floatval', $row['totals'])) >= self::MIN_IN));
        usort($rows, fn ($a, $b) => [$b['totals'][$hours] ?? 0, $a['name']] <=> [$a['totals'][$hours] ?? 0, $b['name']]);
        return $rows;
    }

    /**
     * "Tonight 9 PM – 6 AM", "Wed 12 AM – 12 PM", "Now until tomorrow 3 PM",
     * or null when there's no storm still to come.
     */
    public static function when(?Carbon $start, ?Carbon $end, ?string $timeZone, Carbon $now): ?string
    {
        if (!$start || !$end || !$timeZone || $end->timestamp <= $now->timestamp) {
            return null;
        }
        $weather = new WeatherService();
        $local = $now->copy()->setTimezone($timeZone);
        $localStart = $start->copy()->setTimezone($timeZone);
        $localEnd = $end->copy()->setTimezone($timeZone);
        if ($start->timestamp <= $now->timestamp) {
            // In the morning, "8 AM" alone would read as today's: tomorrow's is named.
            return 'Now until ' . $weather->relativeTime($localEnd, $local, $localEnd->isSameDay($local) || $local->hour >= 12);
        }
        // Ending the same day it starts: the day is already in the start label.
        $endLabel = $localEnd->isSameDay($localStart) ? $localEnd->format('g A') : $weather->relativeTime($localEnd, $local, true);
        return ucfirst($weather->relativeTime($localStart, $local)) . ' – ' . $endLabel;
    }
}
