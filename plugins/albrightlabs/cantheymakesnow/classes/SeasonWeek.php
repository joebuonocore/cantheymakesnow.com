<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * "State of the season", one page per week (/season/week/2026-12-14): Monday to Sunday,
 * Eastern, from the daily rollup of the hourly log (resort_days). Only completed weeks,
 * from the first full week of the log, in the season months (October to May). A week's
 * numbers are final once it's over, so they're cached for a day at a time.
 */
class SeasonWeek
{
    const TOP = 10;
    /** The first full week of the log (it began Tuesday, Nov 10, 2026). */
    const FIRST_WEEK = '2026-11-16';

    /**
     * The countries with their own weeks: North America (the default, /season/week/{date}), Japan
     * (/season/week/{date}/japan), Europe (/europe) and Australia and New Zealand (from their first
     * full logged week in April), each in its own season months (Hemisphere) and time zone. 'in' for
     * headings, 'group' for what the page ranks (Resort::groupsFor).
     */
    const COUNTRIES = [
        'NA' => ['path' => '', 'adjective' => 'US and Canadian', 'in' => '', 'group' => 'region', 'groups' => 'regions', 'south' => false, 'timeZone' => 'America/New_York'],
        'JP' => ['path' => 'japan', 'adjective' => 'Japanese', 'in' => ' in Japan', 'group' => 'region', 'groups' => 'regions', 'south' => false, 'timeZone' => 'Asia/Tokyo'],
        'EU' => ['path' => 'europe', 'adjective' => 'European', 'in' => ' in Europe', 'group' => 'region', 'groups' => 'regions', 'south' => false, 'timeZone' => 'Europe/Zurich'],
        'ANZ' => ['path' => 'australia-new-zealand', 'adjective' => 'Australian and New Zealand', 'in' => ' in Australia and New Zealand', 'group' => 'state or region', 'groups' => 'states and regions', 'south' => true, 'timeZone' => 'Australia/Sydney'],
    ];

    /** The country for a URL segment ('japan'), or null for one we don't have. */
    public static function countryForPath(?string $path): ?string
    {
        foreach (self::COUNTRIES as $code => $c) {
            if ($c['path'] === (string) $path) {
                return $code;
            }
        }
        return null;
    }

    /** Completed weeks, newest first: start, end ('Y-m-d'), label ("Dec 14–20, 2026") and url. */
    public static function weeks(?Carbon $now = null, string $country = 'NA'): array
    {
        $country = isset(self::COUNTRIES[$country]) ? $country : 'NA';
        $c = self::COUNTRIES[$country];
        $now = ($now ?: Carbon::now('UTC'))->copy()->setTimezone($c['timeZone']);
        $months = Hemisphere::months($c['south']);
        // Only weeks the log has every day of, for this country's resorts (a page of zeros helps nobody).
        $logged = Cache::remember(SeasonHistory::cacheKey('week:range:' . $country), 3600, fn () => (array) DB::table(SeasonHistory::DAYS_TABLE . ' as d')
            ->join('albrightlabs_cantheymakesnow_resorts as r', 'r.id', '=', 'd.resort_id')
            ->whereIn('r.state', Resort::countryCodes($country))
            ->where('d.hours_logged', '>=', SeasonHistory::INDEX_MIN_HOURS)->selectRaw('MIN(d.date) AS a, MAX(d.date) AS b')->first());
        if (empty($logged['a'])) {
            return [];
        }
        $first = Carbon::parse($logged['a'])->toDateString();
        $last = Carbon::parse($logged['b'])->toDateString();
        $weeks = [];
        $start = Carbon::parse(self::FIRST_WEEK, $c['timeZone']);
        while ($start->copy()->addDays(7)->lte($now->copy()->startOfDay())) {
            if (in_array($start->month, $months, true) && $start->toDateString() >= $first && $start->copy()->addDays(6)->toDateString() <= $last) {
                $weeks[] = self::describe($start->toDateString(), $country);
            }
            $start->addWeek();
        }
        return array_reverse($weeks);
    }

    /** The newest completed week, or null. */
    public static function latest(?Carbon $now = null, string $country = 'NA'): ?array
    {
        return self::weeks($now, $country)[0] ?? null;
    }

    /** Every country's completed weeks, newest first within each (the sitemap and IndexNow). */
    public static function allWeeks(?Carbon $now = null): array
    {
        return array_merge(...array_map(fn ($c) => self::weeks($now, $c), array_keys(self::COUNTRIES)));
    }

    /** start, end, label, url and country for a week starting $start. */
    public static function describe(string $start, string $country = 'NA'): array
    {
        $path = self::COUNTRIES[$country]['path'] ?? '';
        $from = Carbon::parse($start);
        $to = $from->copy()->addDays(6);
        $label = $from->month === $to->month
            ? $from->format('M j') . '–' . $to->format('j, Y')
            : ($from->year === $to->year ? $from->format('M j') . '–' . $to->format('M j, Y') : $from->format('M j, Y') . '–' . $to->format('M j, Y'));
        return ['start' => $from->toDateString(), 'end' => $to->toDateString(), 'label' => $label, 'country' => $country, 'in' => self::COUNTRIES[$country]['in'] ?? '',
            'url' => rtrim(url('/'), '/') . '/season/week/' . $from->toDateString() . ($path ? '/' . $path : '')];
    }

    /** Is $start a completed week we have a page for? */
    public static function exists(string $start, ?Carbon $now = null, string $country = 'NA'): bool
    {
        return in_array($start, array_column(self::weeks($now, $country), 'start'), true);
    }

    /**
     * Everything the page shows, or null for a week without a page:
     *  week (describe()), prev and next (describe() or null),
     *  days: [date, label, resorts, making, pct] for the week's 7 days,
     *  logged (resorts with a day logged), any and most (resorts that could make snow on
     *  at least 1 and at least 4 days), anyPct, prevAny and prevLogged (the week before),
     *  avgPct (the average daily share) and prevAvgPct,
     *  regions: [name, resorts, avgSmHours, anyPct, top] for regions with resorts logged,
     *  boards: smHours, greatHours, snow (up to TOP rows: name, state, url, value),
     *  coldest: [name, state, url, value (°C), date] or null.
     */
    public static function data(string $start, ?Carbon $now = null, string $country = 'NA'): ?array
    {
        if (!self::exists($start, $now, $country)) {
            return null;
        }
        return Cache::remember(SeasonHistory::cacheKey('week:' . $country . ':' . $start), 86400, function () use ($start, $now, $country) {
            $week = self::describe($start, $country);
            $weeks = array_column(self::weeks($now, $country), null, 'start');
            $prevStart = Carbon::parse($start)->subWeek()->toDateString();
            $nextStart = Carbon::parse($start)->addWeek()->toDateString();

            $rows = self::resortWeek($week['start'], $week['end'], $country);
            $prev = isset($weeks[$prevStart]) ? self::resortWeek($prevStart, Carbon::parse($prevStart)->addDays(6)->toDateString(), $country) : null;
            $days = self::days($week['start'], $week['end'], $country);
            $prevDays = $prev !== null ? self::days($prevStart, Carbon::parse($prevStart)->addDays(6)->toDateString(), $country) : [];

            $any = count(array_filter($rows, fn ($r) => $r['making'] >= 1));
            $regions = [];
            foreach (Resort::groupsFor($country) as $region) {
                $in = array_values(array_filter($rows, fn ($r) => in_array($r['state'], $region['codes'], true)));
                if (!$in) {
                    continue;
                }
                $guns = array_filter($in, fn ($r) => !$r['natural']); // the average is of the resorts that make snow
                usort($in, fn ($a, $b) => [$b['smHours'], $a['name']] <=> [$a['smHours'], $b['name']]);
                $regions[] = [
                    'name' => $region['name'],
                    'url' => $region['url'],
                    'resorts' => count($in),
                    'avgSmHours' => $guns ? (int) round(array_sum(array_column($guns, 'smHours')) / count($guns)) : 0,
                    'anyPct' => (int) round(count(array_filter($in, fn ($r) => $r['making'] >= 1)) / count($in) * 100),
                    'top' => $in[0]['smHours'] > 0 ? $in[0] : null,
                ];
            }
            usort($regions, fn ($a, $b) => $b['avgSmHours'] <=> $a['avgSmHours']);

            // Ties (common: every hour of the week cold enough) are broken by the coldest wet-bulb,
            // and counted, so the page can say how many shared the top.
            $board = function (string $key, float $min) use ($rows) {
                $list = array_values(array_filter($rows, fn ($r) => $r[$key] > $min));
                usort($list, fn ($a, $b) => [$b[$key], $a['coldest'] ?? 99, $a['name']] <=> [$a[$key], $b['coldest'] ?? 99, $b['name']]);
                $top = $list[0][$key] ?? null;
                return [
                    'rows' => array_map(fn ($r) => ['name' => $r['name'], 'state' => $r['state'], 'url' => $r['url'], 'value' => $r[$key], 'coldest' => $r['coldest']], array_slice($list, 0, self::TOP)),
                    'ties' => $top === null ? 0 : count(array_filter($list, fn ($r) => $r[$key] == $top)),
                ];
            };
            $cold = array_values(array_filter($rows, fn ($r) => $r['coldest'] !== null));
            usort($cold, fn ($a, $b) => [$a['coldest'], $a['name']] <=> [$b['coldest'], $b['name']]);

            return [
                'week' => $week,
                'country' => $country,
                'adjective' => self::COUNTRIES[$country]['adjective'],
                'in' => self::COUNTRIES[$country]['in'],
                'group' => self::COUNTRIES[$country]['group'],
                'prev' => $weeks[$prevStart] ?? null,
                'next' => $weeks[$nextStart] ?? null,
                'days' => $days,
                'logged' => count($rows),
                'any' => $any,
                'anyPct' => $rows ? (int) round($any / count($rows) * 100) : 0,
                'most' => count(array_filter($rows, fn ($r) => $r['making'] >= 4)),
                'prevAny' => $prev === null ? null : count(array_filter($prev, fn ($r) => $r['making'] >= 1)),
                'prevLogged' => $prev === null ? null : count($prev),
                'avgPct' => $days ? (int) round(array_sum(array_column($days, 'pct')) / count($days)) : 0,
                'prevAvgPct' => $prevDays ? (int) round(array_sum(array_column($prevDays, 'pct')) / count($prevDays)) : null,
                'regions' => $regions,
                'boards' => [
                    'smHours' => $board('smHours', 0),
                    'greatHours' => $board('greatHours', 0),
                    'snow' => $board('snowIn', 0.05),
                ],
                'coldest' => $cold ? ['name' => $cold[0]['name'], 'state' => $cold[0]['state'], 'url' => $cold[0]['url'], 'value' => $cold[0]['coldest'], 'date' => $cold[0]['coldestDate']] : null,
            ];
        });
    }

    /** Per enabled resort with a day logged that week: totals and the coldest reading. */
    protected static function resortWeek(string $from, string $to, string $country = 'NA'): array
    {
        $rows = DB::table(SeasonHistory::DAYS_TABLE . ' as d')
            ->join('albrightlabs_cantheymakesnow_resorts as r', 'r.id', '=', 'd.resort_id')
            ->where('r.is_enabled', true)
            // One country's resorts (North America by default).
            ->whereIn('r.state', Resort::countryCodes($country))
            ->where('d.hours_logged', '>=', SeasonHistory::INDEX_MIN_HOURS)
            ->whereBetween('d.date', [$from, $to])
            ->get(['r.id', 'r.name', 'r.state', 'r.slug', 'd.date', 'd.sm_hours', 'd.great_hours', 'd.snow_in', 'd.coldest_wb']);
        $out = [];
        $natural = SnowmakingFacts::naturalSlugs();
        foreach ($rows as $row) {
            // No snow guns there: cold hours, but no snowmaking.
            if (in_array($row->slug, $natural, true)) {
                $row->sm_hours = $row->great_hours = 0;
            }
            $r = &$out[$row->id];
            $r ??= ['name' => $row->name, 'state' => $row->state, 'url' => Resort::urlFor($row->slug), 'smHours' => 0, 'greatHours' => 0, 'snowIn' => 0.0, 'making' => 0, 'coldest' => null, 'coldestDate' => null];
            $r['natural'] = in_array($row->slug, $natural, true);
            $r['smHours'] += (int) $row->sm_hours;
            $r['greatHours'] += (int) $row->great_hours;
            $r['snowIn'] = round($r['snowIn'] + (float) $row->snow_in, 1);
            $r['making'] += $row->sm_hours > 0 ? 1 : 0;
            if ($row->coldest_wb !== null && ($r['coldest'] === null || (float) $row->coldest_wb < $r['coldest'])) {
                $r['coldest'] = (float) $row->coldest_wb;
                $r['coldestDate'] = Carbon::parse($row->date)->toDateString();
            }
            unset($r);
        }
        return array_values($out);
    }

    /** The daily index for the week: how many resorts were logged and could make snow each day. */
    protected static function days(string $from, string $to, string $country = 'NA'): array
    {
        // Resorts with no snow guns count among the resorts, never among those that could make snow.
        $natural = SnowmakingFacts::naturalSlugs() ?: [''];
        $found = DB::table(SeasonHistory::DAYS_TABLE . ' as d')
            ->join('albrightlabs_cantheymakesnow_resorts as r', 'r.id', '=', 'd.resort_id')
            ->where('r.is_enabled', true)
            // One country's resorts (North America by default).
            ->whereIn('r.state', Resort::countryCodes($country))
            ->where('d.hours_logged', '>=', SeasonHistory::INDEX_MIN_HOURS)
            ->whereBetween('d.date', [$from, $to])
            ->selectRaw('d.date, COUNT(*) AS resorts, SUM(CASE WHEN d.sm_hours > 0 AND r.slug NOT IN (' . implode(',', array_fill(0, count($natural), '?')) . ') THEN 1 ELSE 0 END) AS making', $natural)
            ->groupBy('d.date')
            ->get()
            ->keyBy(fn ($d) => Carbon::parse($d->date)->toDateString());
        $days = [];
        for ($d = Carbon::parse($from); $d->lte(Carbon::parse($to)); $d->addDay()) {
            $row = $found[$d->toDateString()] ?? null;
            $days[] = [
                'date' => $d->toDateString(),
                'label' => $d->format('D'),
                'resorts' => $row ? (int) $row->resorts : 0,
                'making' => $row ? (int) $row->making : 0,
                'pct' => $row && $row->resorts ? (int) round($row->making / $row->resorts * 100) : 0,
            ];
        }
        return $days;
    }
}
