<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Snow awards, one page per completed month (/season/awards/2027-01), from the daily rollup of the
 * hourly forecast log (resort_days): the best in North America, Europe, Japan, and Australia and New
 * Zealand, each in its own season (SeasonWeek::COUNTRIES), and in each of their regions. A resort
 * counts when nearly every day of the month was logged, so one added halfway can't win or lose by it.
 * Every winner has a badge for its own site (/season/awards/2027-01/{slug}/{award}.svg).
 */
class SeasonAwards
{
    /** The first month with every resort logged. */
    const FIRST_MONTH = '2027-01';
    /** The share of the month's days a resort needs, each with SeasonHistory::INDEX_MIN_HOURS logged. */
    const MIN_SHARE = 0.9;
    /** A part of the world needs this many such resorts to have awards. */
    const MIN_RESORTS = 10;
    const TOP = 5;

    /** Tests, and the preview on a developer's machine: another first month. */
    public static ?string $first = null;

    /** The awards, in page order. 'guns': only resorts that make snow. 'low': the lowest value wins. */
    const AWARDS = [
        'snow' => ['title' => 'Most new snow', 'sub' => 'at the base, all month'],
        'day' => ['title' => 'Biggest snow day', 'sub' => 'at the base, in one day'],
        'powder' => ['title' => 'Most powder days', 'sub' => 'days with 6 inches (15 cm) or more'],
        'weekend' => ['title' => 'Snowiest weekends', 'sub' => 'new snow on Saturdays and Sundays'],
        'snowmaking' => ['title' => 'Best snowmaking', 'sub' => 'hours cold enough for great snow', 'guns' => true],
        'cold' => ['title' => 'Coldest mountain', 'sub' => 'the lowest wet-bulb at the base or summit', 'low' => true],
    ];

    /** Months with a page, newest first: month ('2027-01'), label ("January 2027"), url, preview. */
    public static function months(?Carbon $now = null): array
    {
        $now = ($now ?: Carbon::now('UTC'))->copy()->utc();
        $local = app()->environment('local');
        $first = self::$first ?? ($local ? '2026-12' : self::FIRST_MONTH);
        $months = [];
        for ($m = Carbon::parse($first . '-01', 'UTC'); $m->lt($now); $m->addMonth()) {
            // The last places' month (Alaska's) and its rollup are over by the evening of the 1st in Europe.
            $done = $m->copy()->addMonth()->addHours(18)->lte($now);
            if ($done || $local) {
                $months[] = self::describe($m->format('Y-m')) + ['preview' => !$done];
            }
        }
        return array_reverse($months);
    }

    /** Months whose page has something on it (the sitemap, /season and IndexNow), newest first. */
    public static function published(?Carbon $now = null): array
    {
        return array_values(array_filter(self::months($now), fn ($m) => (bool) self::data($m['month'], $now)));
    }

    public static function describe(string $month): array
    {
        return ['month' => $month, 'label' => Carbon::parse($month . '-01')->format('F Y'), 'url' => rtrim(url('/'), '/') . '/season/awards/' . $month];
    }

    /**
     * Everything the page shows, or null for a month without one:
     *  month (months()), prev and next (describe() or null), days (in the month),
     *  countries: [code, in, adjective, group, cc, resorts (that count), awards: [key, title, sub, rows, ties],
     *  regions: [name, url, resorts, snow (row), snowmaking (row)]],
     * where a row is name, slug, state, url, value, date, coldest.
     */
    public static function data(string $month, ?Carbon $now = null): ?array
    {
        $months = array_column(self::months($now), null, 'month');
        if (!isset($months[$month])) {
            return null;
        }
        $data = Cache::remember(SeasonHistory::cacheKey('awards:' . $month), 86400, function () use ($month, $months) {
            $start = Carbon::parse($month . '-01');
            $days = $start->daysInMonth;
            // (A preview of a month that isn't over needs its share of the days so far.)
            $need = (int) ceil(self::MIN_SHARE * ($months[$month]['preview'] ? max(1, min($days, (int) Carbon::now('UTC')->day - 1)) : $days));
            $countries = [];
            foreach (SeasonWeek::COUNTRIES as $code => $c) {
                if (!in_array($start->month, Hemisphere::months($c['south']), true)) {
                    continue;
                }
                $rows = array_values(array_filter(self::resortMonth($start, $code), fn ($r) => $r['days'] >= $need));
                if (count($rows) < self::MIN_RESORTS) {
                    continue;
                }
                $awards = [];
                foreach (self::AWARDS as $key => $award) {
                    if ($ranked = self::rank($rows, $key)) {
                        $awards[] = ['key' => $key, 'title' => $award['title'], 'sub' => $award['sub'], 'rows' => array_slice($ranked, 0, self::TOP),
                            'ties' => count(array_filter($ranked, fn ($r) => $r['value'] == $ranked[0]['value']))];
                    }
                }
                $regions = [];
                foreach (Resort::groupsFor($code) as $region) {
                    $in = array_values(array_filter($rows, fn ($r) => in_array($r['state'], $region['codes'], true)));
                    // (A region of one or two is no contest.)
                    if (count($in) >= 3) {
                        $regions[] = ['name' => $region['name'], 'url' => $region['url'], 'resorts' => count($in), 'snow' => self::rank($in, 'snow')[0] ?? null, 'snowmaking' => self::rank($in, 'snowmaking')[0] ?? null];
                    }
                }
                usort($regions, fn ($a, $b) => [$b['snow']['value'] ?? 0, $a['name']] <=> [$a['snow']['value'] ?? 0, $b['name']]); // the snowiest first
                $countries[] = ['code' => $code, 'in' => $code === 'NA' ? 'the US and Canada' : trim(preg_replace('/^ in /', '', $c['in'])), 'adjective' => $c['adjective'], 'group' => $c['group'],
                    'cc' => ['NA' => null, 'EU' => 'eu', 'JP' => 'jp', 'ANZ' => 'nz'][$code] ?? null, 'resorts' => count($rows), 'awards' => $awards, 'regions' => $regions];
            }
            return ['days' => $days, 'need' => $need, 'countries' => $countries];
        });
        if (!$data['countries']) {
            return null;
        }
        $step = fn (int $by) => ($other = Carbon::parse($month . '-01')->addMonths($by)->format('Y-m')) && isset($months[$other]) ? $months[$other] : null;
        return $data + ['month' => $months[$month], 'prev' => $step(-1), 'next' => $step(1)];
    }

    /**
     * Rows with a value for an award, best first, ties by the colder, then by name.
     */
    protected static function rank(array $rows, string $key): array
    {
        $award = self::AWARDS[$key];
        $low = !empty($award['low']);
        $rows = array_values(array_filter($rows, fn ($r) => $low ? $r[$key] !== null : $r[$key] > 0 && !(!empty($award['guns']) && $r['natural'])));
        // (Powder days tie easily: the snowier month first.)
        $then = fn ($r) => $key === 'powder' ? -$r['snow'] : ($r['cold'] ?? 99);
        usort($rows, fn ($a, $b) => [$low ? $a[$key] : -$a[$key], $then($a), $a['name']] <=> [$low ? $b[$key] : -$b[$key], $then($b), $b['name']]);
        return array_map(fn ($r) => ['name' => $r['name'], 'slug' => $r['slug'], 'state' => $r['state'], 'url' => $r['url'], 'value' => $r[$key],
            'date' => ['day' => $r['dayDate'], 'cold' => $r['coldDate']][$key] ?? null, 'coldest' => $r['cold'], 'snow' => $r['snow']], $rows);
    }

    /** Per enabled resort: full days logged, and what each award goes by. */
    protected static function resortMonth(Carbon $start, string $country): array
    {
        $found = DB::table(SeasonHistory::DAYS_TABLE . ' as d')
            ->join('albrightlabs_cantheymakesnow_resorts as r', 'r.id', '=', 'd.resort_id')
            ->where('r.is_enabled', true)
            ->whereIn('r.state', Resort::countryCodes($country))
            ->where('d.hours_logged', '>=', SeasonHistory::INDEX_MIN_HOURS)
            ->whereBetween('d.date', [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()])
            ->orderBy('d.date')
            ->get(['r.id', 'r.name', 'r.state', 'r.slug', 'd.date', 'd.great_hours', 'd.snow_in', 'd.coldest_wb']);
        $natural = array_flip(SnowmakingFacts::naturalSlugs());
        $out = [];
        foreach ($found as $row) {
            $r = $out[$row->id] ?? ['name' => $row->name, 'slug' => $row->slug, 'state' => $row->state, 'url' => Resort::urlFor($row->slug), 'natural' => isset($natural[$row->slug]),
                'days' => 0, 'snow' => 0.0, 'day' => 0.0, 'dayDate' => null, 'powder' => 0, 'weekend' => 0.0, 'snowmaking' => 0, 'cold' => null, 'coldDate' => null];
            $date = Carbon::parse($row->date)->toDateString();
            $snow = (float) $row->snow_in;
            $r['days']++;
            $r['snow'] = round($r['snow'] + $snow, 1);
            $r['powder'] += $snow >= DayVerdict::POWDER_IN ? 1 : 0;
            $r['weekend'] = round($r['weekend'] + (Carbon::parse($date)->isWeekend() ? $snow : 0), 1);
            $r['snowmaking'] += (int) $row->great_hours;
            if ($snow > $r['day']) {
                [$r['day'], $r['dayDate']] = [round($snow, 1), $date];
            }
            if ($row->coldest_wb !== null && ($r['cold'] === null || (float) $row->coldest_wb < $r['cold'])) {
                [$r['cold'], $r['coldDate']] = [(float) $row->coldest_wb, $date];
            }
            $out[$row->id] = $r;
        }
        return array_values($out);
    }

    /**
     * Every award won in a month, for the badges: [slug => ['name', 'state', 'badges' => [key => "Most new
     * snow, the US and Canada"]]], a region's as "snow-northeast". A resort's overall win covers its region's.
     */
    public static function winners(array $data): array
    {
        $out = [];
        $add = function (?array $row, string $key, string $title, string $where) use (&$out) {
            if ($row) {
                $out[$row['slug']] ??= ['name' => $row['name'], 'state' => $row['state'], 'badges' => []];
                $out[$row['slug']]['badges'][$key] = ['title' => $title, 'where' => $where];
            }
        };
        foreach ($data['countries'] as $c) {
            $overall = [];
            foreach ($c['awards'] as $award) {
                $add($award['rows'][0], $award['key'], $award['title'], ucfirst($c['in']));
                $overall[$award['key']] = $award['rows'][0]['slug'];
            }
            foreach ($c['regions'] as $region) {
                foreach (['snow', 'snowmaking'] as $key) {
                    if ($region[$key] && ($overall[$key] ?? null) !== $region[$key]['slug']) {
                        $add($region[$key], $key . '-' . basename($region['url']), self::AWARDS[$key]['title'], $region['name']);
                    }
                }
            }
        }
        uasort($out, fn ($a, $b) => $a['name'] <=> $b['name']);
        return $out;
    }

    /** A winner's badge as SVG, or null for one nobody won. */
    public static function badge(string $month, string $slug, string $award, ?Carbon $now = null): ?string
    {
        $data = self::data($month, $now);
        $winner = $data ? self::winners($data)[$slug] ?? null : null;
        $badge = $winner['badges'][$award] ?? null;
        if (!$badge) {
            return null;
        }
        $e = fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        // About 0.56 of the type size a letter, in the 196 px beside the flake.
        $fit = fn (string $s, int $max) => max(9, min($max, (int) floor(196 / (max(1, mb_strlen($s)) * 0.56))));
        $where = $badge['where'] . ', ' . $data['month']['label'];
        $flake = implode('', array_map(fn ($a) => "<g transform=\"rotate({$a})\"><path d=\"M0 0V-23M0 -15l-6 -5M0 -15l6 -5\"/></g>", range(0, 300, 60)));
        $label = $e("{$winner['name']}: {$badge['title']}, {$where}. Can They Make Snow?");
        return '<svg xmlns="http://www.w3.org/2000/svg" width="280" height="96" viewBox="0 0 280 96" role="img" aria-label="' . $label . '"><title>' . $label . '</title>'
            . '<rect width="280" height="96" rx="12" fill="#15263d"/><g transform="translate(38 48)" fill="none" stroke="#7db8f5" stroke-width="3" stroke-linecap="round">' . $flake . '</g>'
            . '<g font-family="system-ui, -apple-system, Segoe UI, Roboto, Helvetica, Arial, sans-serif" fill="#fff"><text x="74" y="28" font-size="' . $fit($badge['title'], 17) . '" font-weight="700">' . $e($badge['title']) . '</text>'
            . '<text x="74" y="48" font-size="' . $fit($winner['name'], 14) . '">' . $e($winner['name']) . '</text>'
            . '<text x="74" y="65" font-size="' . $fit($where, 12) . '" fill="#b9cbe0">' . $e($where) . '</text>'
            . '<text x="74" y="83" font-size="11" fill="#7db8f5">cantheymakesnow.com</text></g></svg>';
    }
}
