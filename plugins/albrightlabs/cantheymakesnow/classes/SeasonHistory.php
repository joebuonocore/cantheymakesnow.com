<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * The season so far, from the hourly log (ResortHour): weekly snowmaking
 * hours and new snow for a resort's page, and the early-season snowmaking
 * watch across all resorts. Each logged hour holds the shortest-range
 * forecast for it, so this is close to what happened, but still forecast.
 */
class SeasonHistory
{
    const TABLE = 'albrightlabs_cantheymakesnow_resort_hours';
    const DAYS_TABLE = 'albrightlabs_cantheymakesnow_resort_days';
    const CACHE_SECONDS = 3600;

    /**
     * "Great" snowmaking: a wet-bulb below this (°C), as in WeatherService::snowmakingTier().
     */
    const GREAT_C = -4.0;

    /**
     * The hourly log started on this date; the pages say history begins here.
     */
    const LOG_STARTED = '2026-11-10';

    /**
     * The season starts on 1 October (of this year from July on, else last year); in the
     * southern hemisphere on 1 April (Hemisphere::seasonStart).
     */
    public static function seasonStart(Carbon $now, bool $south = false): Carbon
    {
        return Hemisphere::seasonStart($now, $south);
    }

    /** Ids of the southern-hemisphere resorts, which the northern season's lists leave out. */
    public static function southernIds(): array
    {
        return Resort::whereIn('state', Hemisphere::southernCodes())->pluck('id')->all();
    }

    /**
     * Logged hours grouped into local weeks (Monday to Sunday), oldest first.
     * $rows: ['hour' => Carbon (UTC), 'base' => ?float, 'summit' => ?float, 'snow' => ?float].
     * Each week: start ('Y-m-d'), label ('Nov 10'), smHours (either zone below
     * the snowmaking line), greatHours, snowIn and hoursLogged (coverage).
     */
    public static function weekly(array $rows, string $timeZone): array
    {
        $weeks = [];
        foreach ($rows as $row) {
            $monday = $row['hour']->copy()->setTimezone($timeZone)->startOfWeek(Carbon::MONDAY);
            $key = $monday->format('Y-m-d');
            $weeks[$key] ??= ['start' => $key, 'label' => $monday->format('M j'), 'smHours' => 0, 'greatHours' => 0, 'snowIn' => 0.0, 'hoursLogged' => 0];
            $coldest = self::coldest($row['base'], $row['summit']);
            $weeks[$key]['hoursLogged']++;
            if ($coldest !== null && $coldest < WeatherService::SNOWMAKING_THRESHOLD_C) {
                $weeks[$key]['smHours']++;
            }
            if ($coldest !== null && $coldest < self::GREAT_C) {
                $weeks[$key]['greatHours']++;
            }
            $weeks[$key]['snowIn'] += (float) ($row['snow'] ?? 0);
        }
        ksort($weeks);
        return array_values(array_map(fn ($w) => ['snowIn' => round($w['snowIn'], 1)] + $w, $weeks));
    }

    /**
     * The resort's season so far: ['weeks' => weekly(), 'totals' =>
     * [smHours, greatHours, snowIn, hoursLogged], 'since' => 'Y-m-d' (its
     * first logged hour, local), 'starts' => when the log begins if it hasn't, 'stats' => seasonStats() as stored by
     * ctms:rollup, 'days' => its rolled-up days (date, smHours, snowIn,
     * hoursLogged) for the calendar].
     */
    public static function forResort(Resort $resort, ?Carbon $now = null): array
    {
        $now = $now ?: Carbon::now('UTC');
        return Cache::remember(self::cacheKey("resort:{$resort->id}"), self::CACHE_SECONDS, function () use ($resort, $now) {
            $south = Hemisphere::southern($resort->state);
            $rows = DB::table(self::TABLE)
                ->where('resort_id', $resort->id)
                ->whereBetween('hour', [self::seasonStart($now, $south), $now])
                ->orderBy('hour')
                ->get(['hour', 'base_wet_bulb', 'summit_wet_bulb', 'snow_in'])
                ->map(fn ($r) => [
                    'hour' => Carbon::parse($r->hour, 'UTC'),
                    'base' => $r->base_wet_bulb === null ? null : (float) $r->base_wet_bulb,
                    'summit' => $r->summit_wet_bulb === null ? null : (float) $r->summit_wet_bulb,
                    'snow' => $r->snow_in === null ? null : (float) $r->snow_in,
                ])->all();
            $timeZone = $resort->time_zone ?: 'America/New_York';
            $weeks = self::weekly($rows, $timeZone);
            $stats = $resort->season_stats ?: null;
            $days = DB::table(self::DAYS_TABLE)
                ->where('resort_id', $resort->id)
                ->where('date', '>=', self::seasonStart($now, $south)->toDateString())
                ->orderBy('date')
                ->get(['date', 'sm_hours', 'snow_in', 'hours_logged'])
                ->keyBy(fn ($d) => Carbon::parse($d->date)->toDateString());
            // Every date from the first logged day to the last, so the calendar shows gaps as gaps.
            $calendar = [];
            if ($days->isNotEmpty()) {
                for ($date = Carbon::parse($days->keys()->first()); $date->toDateString() <= $days->keys()->last(); $date->addDay()) {
                    $d = $days[$date->toDateString()] ?? null;
                    $calendar[] = ['date' => $date->toDateString(), 'smHours' => (int) ($d->sm_hours ?? 0), 'snowIn' => (float) ($d->snow_in ?? 0), 'hoursLogged' => (int) ($d->hours_logged ?? 0)];
                }
            }
            // array_merge, not +: on lists that would drop the first week, and its bar would run off the chart.
            $max = fn ($key) => max(array_merge([1], array_column($weeks, $key)));
            return [
                'weeks' => array_map(fn ($w) => $w + [
                    'smPct' => round($w['smHours'] / $max('smHours') * 100),
                    'snowPct' => round($w['snowIn'] / max(1.0, $max('snowIn')) * 100),
                ], $weeks),
                'totals' => [
                    'smHours' => array_sum(array_column($weeks, 'smHours')),
                    'greatHours' => array_sum(array_column($weeks, 'greatHours')),
                    'snowIn' => round(array_sum(array_column($weeks, 'snowIn')), 1),
                    'hoursLogged' => array_sum(array_column($weeks, 'hoursLogged')),
                ],
                // When the season's log begins, if that's still to come (the south's, from December).
                'starts' => ($start = self::seasonStart($now, $south))->gt($now) ? $start->toDateString() : null,
                'since' => $stats ? Carbon::parse($stats['since'])->setTimezone($timeZone)->toDateString() : ($rows ? $rows[0]['hour']->copy()->setTimezone($timeZone)->toDateString() : self::LOG_STARTED),
                'stats' => $stats,
                'days' => $calendar,
            ];
        });
    }

    /**
     * Early-season snowmaking watch: every enabled resort with its
     * snowmaking hours so far this season (from the log) and forecast for
     * the next 7 days (from its stored outlook), most combined first.
     */
    public static function watch(?Carbon $now = null): array
    {
        $now = $now ?: Carbon::now('UTC');
        return Cache::remember(self::cacheKey('watch'), self::CACHE_SECONDS, function () use ($now) {
            // Each hemisphere from its own season start; the south only in its season (April to November).
            $south = in_array($now->month, Hemisphere::SOUTH_MONTHS, true);
            $logged = fn (bool $s) => DB::table(self::TABLE)
                ->selectRaw('resort_id,
                    SUM(CASE WHEN LEAST(base_wet_bulb, COALESCE(summit_wet_bulb, base_wet_bulb)) < ? THEN 1 ELSE 0 END) AS sm_hours,
                    SUM(CASE WHEN LEAST(base_wet_bulb, COALESCE(summit_wet_bulb, base_wet_bulb)) < ? THEN 1 ELSE 0 END) AS great_hours,
                    COALESCE(SUM(snow_in), 0) AS snow_in', [WeatherService::SNOWMAKING_THRESHOLD_C, self::GREAT_C])
                ->whereBetween('hour', [self::seasonStart($now, $s), $now])
                ->whereIn('resort_id', Resort::isEnabled()->{$s ? 'whereIn' : 'whereNotIn'}('state', Hemisphere::southernCodes())->pluck('id'))
                ->groupBy('resort_id')
                ->get()->keyBy('resort_id')->all();
            $logged = $logged(false) + ($south ? $logged(true) : []);
            $resorts = Resort::isEnabled()->whereNotIn('slug', SnowmakingFacts::naturalSlugs() ?: [''])->when(!$south, fn ($q) => $q->whereNotIn('state', Hemisphere::southernCodes()))->get()->map(fn (Resort $r) => [
                'name' => $r->name,
                'state' => $r->state,
                'url' => $r->url,
                'soFar' => (int) ($logged[$r->id]->sm_hours ?? 0),
                'greatSoFar' => (int) ($logged[$r->id]->great_hours ?? 0),
                'snowSoFar' => round((float) ($logged[$r->id]->snow_in ?? 0), 1),
                'next7' => array_sum(array_column($r->last_daily ?: [], 'smHours')),
            ])->all();
            return self::rankWatch($resorts);
        });
    }

    /**
     * A resort day counts toward the national index once this many of its
     * hours are logged, so a half-logged day doesn't read as "no snowmaking".
     */
    const INDEX_MIN_HOURS = 20;

    /**
     * Season-share rankings need this many logged hours, so a resort with
     * a few days of history can't top the table on a lucky start.
     */
    const SHARE_MIN_HOURS = 72;

    /**
     * The national snowmaking index for the season page: for each finished
     * day (New York time) since the log began, how many resorts with a
     * mostly logged day could make snow for at least an hour.
     * ['days' => [date, label, resorts, making, pct], 'latest' => the last
     * day plus its top resort (name, state, url, smHours), or null].
     */
    public static function index(?Carbon $now = null, string|array|null $state = null): array
    {
        $now = $now ?: Carbon::now('UTC');
        $key = $state ? 'index:' . implode(',', (array) $state) : 'index';
        return Cache::remember(self::cacheKey($key), self::CACHE_SECONDS, function () use ($now, $state) {
            $yesterday = $now->copy()->setTimezone('America/New_York')->subDay()->toDateString();
            // One country's index (the country switch): only its resorts' days, from its own
            // season's start. Every resort: the northern season's.
            $south = Hemisphere::allSouthern($state);
            $ids = $state ? SnowBoard::inStates(Resort::query(), $state)->pluck('id')->all() : null;
            $skip = $state ? [] : self::southernIds();
            // Resorts with no snow guns count among the resorts, never among those that could make snow.
            $natural = Resort::whereIn('slug', SnowmakingFacts::naturalSlugs() ?: [''])->pluck('id')->map(fn ($id) => (int) $id)->all() ?: [0];
            $days = DB::table(self::DAYS_TABLE)
                ->selectRaw('date, COUNT(*) AS resorts, SUM(CASE WHEN sm_hours > 0 AND resort_id NOT IN (' . implode(',', $natural) . ') THEN 1 ELSE 0 END) AS making')
                ->when($ids !== null, fn ($q) => $q->whereIn('resort_id', $ids ?: [0]))
                ->when($skip, fn ($q) => $q->whereNotIn('resort_id', $skip))
                ->where('hours_logged', '>=', self::INDEX_MIN_HOURS)
                ->whereBetween('date', [max(self::LOG_STARTED, self::seasonStart($now, $south)->toDateString()), $yesterday])
                ->groupBy('date')
                ->orderBy('date')
                ->get()
                ->map(fn ($d) => [
                    'date' => Carbon::parse($d->date)->toDateString(),
                    'label' => Carbon::parse($d->date)->format('M j'),
                    'resorts' => (int) $d->resorts,
                    'making' => (int) $d->making,
                    'pct' => $d->resorts ? (int) round($d->making / $d->resorts * 100) : 0,
                ])->all();

            $latest = $days ? end($days) : null;
            if ($latest) {
                $top = DB::table(self::DAYS_TABLE . ' as d')
                    ->join('albrightlabs_cantheymakesnow_resorts as r', 'r.id', '=', 'd.resort_id')
                    ->where('d.date', $latest['date'])->where('r.is_enabled', true)
                    ->when($ids !== null, fn ($q) => $q->whereIn('r.id', $ids ?: [0]))
                    ->when($skip, fn ($q) => $q->whereNotIn('r.id', $skip))
                    ->whereNotIn('r.id', $natural)
                    ->orderByDesc('d.sm_hours')->orderByDesc('d.great_hours')->orderBy('r.name')
                    ->first(['r.name', 'r.state', 'r.slug', 'd.sm_hours']);
                $latest['top'] = $top && $top->sm_hours > 0
                    ? ['name' => $top->name, 'state' => $top->state, 'url' => Resort::urlFor($top->slug), 'smHours' => (int) $top->sm_hours]
                    : null;
            }
            return ['days' => $days, 'latest' => $latest];
        });
    }

    /**
     * Leaderboards for the season page (every resort) or a state page.
     * Each board is a list of up to $limit rows: name, state, url, value
     * and, where it helps, detail. Week and month rank by snowmaking hours
     * or new snow (everyone has those days logged); the season ranks
     * snowmaking by share of logged hours, since resorts joined the log on
     * different dates, and new snow by total, noting a later start.
     */
    public static function leaders(string|array|null $state = null, int $limit = 10, ?Carbon $now = null): array
    {
        $now = $now ?: Carbon::now('UTC');
        $key = $state ? implode(',', (array) $state) : 'all';
        return Cache::remember(self::cacheKey("leaders:{$key}:{$limit}"), self::CACHE_SECONDS, function () use ($state, $limit, $now) {
            $resorts = SnowBoard::inStates(Resort::isEnabled(), $state)
                ->when(!$state, fn ($q) => $q->whereNotIn('state', Hemisphere::southernCodes()))
                ->get(['id', 'name', 'slug', 'state', 'season_stats'])->keyBy('id');
            $row = fn (Resort $r, $value, $detail = null) => ['name' => $r->name, 'state' => $r->state, 'url' => $r->url, 'value' => $value, 'detail' => $detail];

            $local = $now->copy()->setTimezone('America/New_York');
            // Snowmaking hours or new snow (inches) per resort since a date, most first.
            $natural = SnowmakingFacts::naturalSlugs();
            $guns = $resorts->reject(fn (Resort $r) => in_array($r->slug, $natural, true));
            $sumSince = function (string $column, string $from, float $min) use ($resorts, $guns, $row, $limit) {
                return DB::table(self::DAYS_TABLE)
                    ->selectRaw("resort_id, SUM({$column}) AS total")
                    ->whereIn('resort_id', ($column === 'sm_hours' ? $guns : $resorts)->keys())
                    ->where('date', '>=', $from)
                    ->groupBy('resort_id')->havingRaw("SUM({$column}) >= " . (float) $min) // a literal: SQLite won't compare a sum with a bound string
                    ->orderByDesc('total')->limit($limit)->get()
                    ->map(fn ($d) => $row($resorts[$d->resort_id], $column === 'sm_hours' ? (int) $d->total : round((float) $d->total, 1)))->all();
            };
            $weekStart = $local->copy()->subDays(6)->toDateString();
            $monthStart = $local->copy()->startOfMonth()->toDateString();

            $stats = $resorts->filter(fn (Resort $r) => !empty($r->season_stats));
            $top = fn ($filtered, callable $key, bool $desc, callable $make) => $filtered
                ->sort(fn ($a, $b) => $desc
                    ? [$key($b->season_stats), $a->name] <=> [$key($a->season_stats), $b->name]
                    : [$key($a->season_stats), $a->name] <=> [$key($b->season_stats), $b->name])
                ->take($limit)->map($make)->values()->all();

            return [
                'week' => $sumSince('sm_hours', $weekStart, 1),
                'month' => $sumSince('sm_hours', $monthStart, 1),
                'snowWeek' => $sumSince('snow_in', $weekStart, 0.1),
                'snowMonth' => $sumSince('snow_in', $monthStart, 0.1),
                // Season totals: a resort whose log began after the first season's start says so (detail = its first day).
                'snowSeason' => $top(
                    $stats->filter(fn ($r) => ($r->season_stats['snowIn'] ?? 0) >= 0.1),
                    fn ($s) => $s['snowIn'], true,
                    fn ($r) => $row($r, $r->season_stats['snowIn'], Carbon::parse($r->season_stats['since'])->toDateString() > self::LOG_STARTED ? $r->season_stats['since'] : null)
                ),
                'share' => $top(
                    $stats->filter(fn ($r) => $guns->has($r->id) && $r->season_stats['hoursLogged'] >= self::SHARE_MIN_HOURS && $r->season_stats['smHours'] > 0),
                    fn ($s) => $s['smShare'], true,
                    fn ($r) => $row($r, $r->season_stats['smShare'], $r->season_stats['smHours'])
                ),
                'window' => $top(
                    $stats->filter(fn ($r) => $guns->has($r->id) && $r->season_stats['longestWindow']),
                    fn ($s) => $s['longestWindow']['hours'], true,
                    fn ($r) => $row($r, $r->season_stats['longestWindow']['hours'], $r->season_stats['longestWindow']['start'])
                ),
                'coldest' => $top(
                    $stats->filter(fn ($r) => $r->season_stats['coldest']),
                    fn ($s) => $s['coldest']['wetBulbC'], false,
                    fn ($r) => $row($r, $r->season_stats['coldest']['wetBulbC'], $r->season_stats['coldest']['at'])
                ),
                'snowiest' => $top(
                    $stats->filter(fn ($r) => $r->season_stats['snowiestDay']),
                    fn ($s) => $s['snowiestDay']['snowIn'], true,
                    fn ($r) => $row($r, $r->season_stats['snowiestDay']['snowIn'], $r->season_stats['snowiestDay']['date'])
                ),
            ];
        });
    }

    /**
     * Most snowmaking hours so far plus forecast first, then so far, then by name.
     */
    public static function rankWatch(array $resorts): array
    {
        foreach ($resorts as &$r) {
            $r['total'] = $r['soFar'] + $r['next7'];
        }
        usort($resorts, fn ($a, $b) => [$b['total'], $b['soFar'], $a['name']] <=> [$a['total'], $a['soFar'], $b['name']]);
        return $resorts;
    }

    /**
     * Logged hours rolled up into local days (the resort_days table), by
     * date: sm_hours and great_hours (either zone), coldest_wb (°C, the
     * colder zone), snow_in and hours_logged. Same $rows as weekly().
     */
    public static function days(array $rows, string $timeZone): array
    {
        $days = [];
        foreach ($rows as $row) {
            $date = $row['hour']->copy()->setTimezone($timeZone)->toDateString();
            $days[$date] ??= ['date' => $date, 'sm_hours' => 0, 'great_hours' => 0, 'coldest_wb' => null, 'snow_in' => 0.0, 'hours_logged' => 0];
            $d = &$days[$date];
            $coldest = self::coldest($row['base'], $row['summit']);
            $d['hours_logged']++;
            $d['sm_hours'] += $coldest !== null && $coldest < WeatherService::SNOWMAKING_THRESHOLD_C ? 1 : 0;
            $d['great_hours'] += $coldest !== null && $coldest < self::GREAT_C ? 1 : 0;
            if ($coldest !== null && ($d['coldest_wb'] === null || $coldest < $d['coldest_wb'])) {
                $d['coldest_wb'] = round($coldest, 2);
            }
            $d['snow_in'] += (float) ($row['snow'] ?? 0);
            unset($d);
        }
        ksort($days);
        return array_map(fn ($d) => ['snow_in' => round($d['snow_in'], 2)] + $d, $days);
    }

    /**
     * A resort's season bests from its logged hours (oldest first), stored
     * as resorts.season_stats by ctms:rollup. Times are ISO 8601 in UTC,
     * dates are local; null when the season has nothing to show yet.
     * - since: first logged hour; hoursLogged, smHours, greatHours, smShare (% of logged hours)
     * - bestDay: most snowmaking hours (ties: more great hours, then colder)
     * - longestWindow: most consecutive snowmaking hours; a gap in the log ends a run
     * - firstSnowmaking, coldest (wet-bulb and when), snowIn and snowiestDay
     */
    public static function seasonStats(array $rows, string $timeZone): ?array
    {
        if (!$rows) {
            return null;
        }
        $iso = fn (Carbon $t) => $t->copy()->utc()->toIso8601String();
        $longest = null;
        $run = null;
        $prev = null;
        $first = null;
        $coldest = null;
        foreach ($rows as $row) {
            $wb = self::coldest($row['base'], $row['summit']);
            $t = $row['hour'];
            if ($wb !== null && ($coldest === null || $wb < $coldest['wetBulbC'])) {
                $coldest = ['wetBulbC' => round($wb, 2), 'at' => $iso($t)];
            }
            $snowing = $wb !== null && $wb < WeatherService::SNOWMAKING_THRESHOLD_C;
            if ($snowing) {
                $first ??= $iso($t);
                $continues = $run && $prev && $t->timestamp - $prev->timestamp === 3600;
                $run = $continues ? ['start' => $run['start'], 'end' => $t, 'hours' => $run['hours'] + 1] : ['start' => $t, 'end' => $t, 'hours' => 1];
                if (!$longest || $run['hours'] > $longest['hours']) {
                    $longest = $run;
                }
            } else {
                $run = null;
            }
            $prev = $t;
        }

        $days = array_values(self::days($rows, $timeZone));
        $total = fn ($key) => array_sum(array_column($days, $key));
        $best = null;
        foreach ($days as $d) {
            $rank = [$d['sm_hours'], $d['great_hours'], -($d['coldest_wb'] ?? 99)];
            if ($d['sm_hours'] > 0 && (!$best || $rank > $best['rank'])) {
                $best = ['rank' => $rank, 'date' => $d['date'], 'smHours' => $d['sm_hours'], 'greatHours' => $d['great_hours'], 'coldestWb' => $d['coldest_wb']];
            }
        }
        $snowiest = null;
        foreach ($days as $d) {
            if ($d['snow_in'] >= 0.1 && (!$snowiest || $d['snow_in'] > $snowiest['snowIn'])) {
                $snowiest = ['date' => $d['date'], 'snowIn' => round($d['snow_in'], 1)];
            }
        }

        $hoursLogged = $total('hours_logged');
        return [
            'since' => $iso($rows[0]['hour']),
            'hoursLogged' => $hoursLogged,
            'smHours' => $total('sm_hours'),
            'greatHours' => $total('great_hours'),
            'smShare' => $hoursLogged ? round($total('sm_hours') / $hoursLogged * 100, 1) : 0.0,
            'bestDay' => $best ? array_diff_key($best, ['rank' => 1]) : null,
            'longestWindow' => $longest ? ['hours' => $longest['hours'], 'start' => $iso($longest['start']), 'end' => $iso($longest['end']->copy()->addHour())] : null,
            'firstSnowmaking' => $first,
            'coldest' => $coldest,
            'snowIn' => round($total('snow_in'), 1),
            'snowiestDay' => $snowiest,
        ];
    }

    /**
     * Season caches are keyed by the last rollup (ctms:rollup bumps
     * VERSION_KEY), so pages pick up new totals as soon as it finishes
     * instead of up to an hour later. Old entries simply expire.
     */
    const VERSION_KEY = 'ctms:season:version';

    public static function cacheKey(string $name): string
    {
        return 'ctms:season:' . Cache::get(self::VERSION_KEY, 0) . ':' . $name;
    }

    public static function bumpCacheVersion(): void
    {
        Cache::forever(self::VERSION_KEY, microtime(true));
    }

    protected static function coldest(?float $base, ?float $summit): ?float
    {
        if ($base === null) {
            return $summit;
        }
        return $summit === null ? $base : min($base, $summit);
    }
}
