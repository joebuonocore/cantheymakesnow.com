<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Snow awards, one page per completed month (/season/awards/2027-01), from the daily rollup of the
 * hourly forecast log (resort_days): the best in North America, Europe, Japan, and Australia and New
 * Zealand, each in its own season (SeasonWeek::COUNTRIES), and in each of their regions. A resort
 * counts when nearly every day of the month was logged, so one added halfway can't win or lose by it.
 * A month is settled once (ctms:season-awards, the evening after it ends) and kept in TABLE: a badge on
 * a resort's site stays true whatever we correct later, and no page has to work a month out.
 * Every winner has a badge for its own site (/season/awards/2027-01/{slug}/{award}.svg).
 */
class SeasonAwards
{
    const TABLE = 'albrightlabs_cantheymakesnow_season_awards';
    /** The first month with every resort logged. */
    const FIRST_MONTH = '2027-01';
    /** The share of the month's days a resort needs, each with SeasonHistory::INDEX_MIN_HOURS logged. */
    const MIN_SHARE = 0.9;
    /** A part of the world needs this many such resorts to have awards. */
    const MIN_RESORTS = 10;
    const TOP = 5;

    /** The awards, in page order. 'guns': only resorts we know make snow (SnowmakingFacts). 'low': the lowest value wins. */
    const AWARDS = [
        'snow' => ['title' => 'Most new snow', 'sub' => 'at the base, all month'],
        'day' => ['title' => 'Biggest snow day', 'sub' => 'at the base, in one day'],
        'powder' => ['title' => 'Most powder days', 'sub' => 'days with 6 inches (15 cm) or more'],
        'weekend' => ['title' => 'Snowiest weekends', 'sub' => 'new snow on Saturdays and Sundays'],
        'snowmaking' => ['title' => 'Best snowmaking weather', 'sub' => 'share of hours cold enough for great snow', 'guns' => true],
        'cold' => ['title' => 'Coldest mountain', 'sub' => 'the lowest wet-bulb at the base or summit', 'low' => true],
    ];

    /** Completed months from the first, newest first ('2027-01'), whether settled yet or not. */
    public static function due(?Carbon $now = null): array
    {
        $now = ($now ?: Carbon::now('UTC'))->copy()->utc();
        $months = [];
        // The last places' month (Alaska's) and its rollup are over by the evening of the 1st in Europe.
        for ($m = Carbon::parse(self::FIRST_MONTH . '-01', 'UTC'); $m->copy()->addMonth()->addHours(18)->lte($now); $m->addMonth()) {
            $months[] = $m->format('Y-m');
        }
        return array_reverse($months);
    }

    /** Work out and keep every completed month that isn't kept yet. Returns the months added. */
    public static function settle(?Carbon $now = null): array
    {
        $added = [];
        foreach (array_diff(self::due($now), DB::table(self::TABLE)->pluck('month')->all()) as $month) {
            $data = self::workOut($month);
            if ($data['countries'] && DB::table(self::TABLE)->insertOrIgnore(['month' => $month, 'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), 'created_at' => Carbon::now('UTC')])) {
                $added[] = $month;
            }
        }
        return $added;
    }

    /** Months with a page, newest first: month ('2027-01'), label ("January 2027"), url. */
    public static function published(): array
    {
        return array_map([self::class, 'describe'], once(fn () => DB::table(self::TABLE)->orderByDesc('month')->pluck('month')->all()));
    }

    public static function describe(string $month): array
    {
        return ['month' => $month, 'label' => Carbon::parse($month . '-01')->format('F Y'), 'url' => rtrim(url('/'), '/') . '/season/awards/' . $month];
    }

    /**
     * Everything the page shows, or null for a month without one: month (describe()), prev and next
     * (describe() or null), and what workOut() gives, each row and region with its url. $preview: a month
     * that isn't settled, worked out now (the page asks for it on a developer's machine only).
     */
    public static function data(string $month, bool $preview = false): ?array
    {
        $kept = DB::table(self::TABLE)->where('month', $month)->value('data');
        $data = $kept !== null ? json_decode($kept, true) : ($preview ? self::workOut($month) : null);
        if (empty($data['countries'])) {
            return null;
        }
        $link = fn (?array $row) => $row ? $row + ['url' => Resort::urlFor($row['slug'])] : null;
        foreach ($data['countries'] as &$c) {
            foreach ($c['awards'] as &$award) {
                $award['rows'] = array_map($link, $award['rows']);
            }
            unset($award);
            foreach ($c['regions'] as &$region) {
                $region = ['url' => Resort::urlFor($region['slug']), 'snow' => $link($region['snow']), 'snowmaking' => $link($region['snowmaking'])] + $region;
            }
            unset($region);
        }
        unset($c);
        $months = array_reverse(array_column(self::published(), 'month'));
        $at = array_search($month, $months, true);
        return $data + ['month' => self::describe($month), 'preview' => $kept === null,
            'prev' => $at ? self::describe($months[$at - 1]) : null, 'next' => $at !== false && isset($months[$at + 1]) ? self::describe($months[$at + 1]) : null];
    }

    /**
     * A month from the log: days (in the month), need (full days a resort had to have), and countries:
     *  [code, in, group, resorts (that count), awards: [key, title, sub, rows, ties],
     *   regions: [name, slug, resorts, guns (how many we know make snow), snow and snowmaking (row or null, with ties)]],
     * where a row is name, slug, state, value, date, snow.
     */
    protected static function workOut(string $month): array
    {
        $start = Carbon::parse($month . '-01');
        $days = $start->daysInMonth;
        // (A preview of a month that isn't over needs its share of the days so far.)
        $soFar = $start->isSameMonth(Carbon::now('UTC')) ? max(1, (int) Carbon::now('UTC')->day - 1) : $days;
        $need = (int) ceil(self::MIN_SHARE * $soFar);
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
                    $awards[] = ['key' => $key, 'title' => $award['title'], 'sub' => $award['sub'], 'rows' => array_slice($ranked, 0, self::TOP), 'ties' => $ranked[0]['ties']];
                }
            }
            $regions = [];
            foreach (Resort::groupsFor($code) as $region) {
                $in = array_values(array_filter($rows, fn ($r) => in_array($r['state'], $region['codes'], true)));
                // (A region of one or two is no contest.)
                if (count($in) >= 3) {
                    $regions[] = ['name' => $region['name'], 'slug' => basename($region['url']), 'resorts' => count($in), 'guns' => count(array_filter($in, fn ($r) => $r['guns'])), 'snow' => self::rank($in, 'snow')[0] ?? null, 'snowmaking' => self::rank($in, 'snowmaking')[0] ?? null];
                }
            }
            usort($regions, fn ($a, $b) => [$b['snow']['value'] ?? 0, $a['name']] <=> [$a['snow']['value'] ?? 0, $b['name']]); // the snowiest first
            $countries[] = ['code' => $code, 'in' => $code === 'NA' ? 'the US and Canada' : trim(preg_replace('/^ in /', '', $c['in'])), 'group' => $c['group'], 'resorts' => count($rows), 'awards' => $awards, 'regions' => $regions];
        }
        return ['days' => $days, 'need' => $need, 'countries' => $countries];
    }

    /** Rows with a value for an award, best first, ties by the colder (powder days: the snowier month), then by name. 'ties': how many share the first's value. */
    protected static function rank(array $rows, string $key): array
    {
        $award = self::AWARDS[$key];
        $low = !empty($award['low']);
        $rows = array_values(array_filter($rows, fn ($r) => $low ? $r[$key] !== null : $r[$key] > 0 && (empty($award['guns']) || $r['guns'])));
        $then = fn ($r) => $key === 'powder' ? -$r['snow'] : ($r['cold'] ?? 99);
        usort($rows, fn ($a, $b) => [$low ? $a[$key] : -$a[$key], $then($a), $a['name']] <=> [$low ? $b[$key] : -$b[$key], $then($b), $b['name']]);
        $ties = $rows ? count(array_filter($rows, fn ($r) => $r[$key] == $rows[0][$key])) : 0;
        return array_map(fn ($r) => ['name' => $r['name'], 'slug' => $r['slug'], 'state' => $r['state'], 'value' => $r[$key],
            'date' => ['day' => $r['dayDate'], 'cold' => $r['coldDate']][$key] ?? null, 'snow' => $r['snow'], 'ties' => $ties], $rows);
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
            ->get(['r.id', 'r.name', 'r.state', 'r.slug', 'd.date', 'd.great_hours', 'd.hours_logged', 'd.snow_in', 'd.coldest_wb']);
        // Saturdays and Sundays, by date (one lookup for 1,500 resorts' rows).
        $weekend = [];
        for ($d = $start->copy(); $d->month === $start->month; $d->addDay()) {
            $weekend[$d->toDateString()] = $d->isWeekend();
        }
        $out = [];
        foreach ($found as $row) {
            $out[$row->id] ??= ['name' => $row->name, 'slug' => $row->slug, 'state' => $row->state, 'days' => 0, 'snow' => 0.0, 'day' => 0.0, 'dayDate' => null,
                'powder' => 0, 'weekend' => 0.0, 'great' => 0, 'hours' => 0, 'cold' => null, 'coldDate' => null];
            $r = &$out[$row->id];
            $date = substr((string) $row->date, 0, 10);
            $snow = (float) $row->snow_in;
            $r['days']++;
            $r['snow'] += $snow;
            $r['powder'] += $snow >= DayVerdict::POWDER_IN ? 1 : 0;
            $r['weekend'] += $weekend[$date] ? $snow : 0;
            $r['great'] += (int) $row->great_hours;
            $r['hours'] += (int) $row->hours_logged;
            if ($snow > $r['day']) {
                [$r['day'], $r['dayDate']] = [$snow, $date];
            }
            if ($row->coldest_wb !== null && ($r['cold'] === null || (float) $row->coldest_wb < $r['cold'])) {
                [$r['cold'], $r['coldDate']] = [(float) $row->coldest_wb, $date];
            }
            unset($r);
        }
        // Rounded once, at the end. Snowmaking weather as a share of the hours logged, so neither a missing day nor the clock change counts.
        return array_values(array_map(function ($r) {
            return ['snow' => round($r['snow'], 1), 'day' => round($r['day'], 1), 'weekend' => round($r['weekend'], 1), 'snowmaking' => $r['hours'] ? round(100 * $r['great'] / $r['hours'], 1) : 0.0,
                'guns' => SnowmakingFacts::makesSnow($r['slug'])] + $r;
        }, $out));
    }

    /**
     * Every award won in a month, for the badges: [slug => ['name', 'state', 'badges' => [key => ['title',
     * 'where']]]], a region's key as "snow-northeast". A resort's overall win covers its region's.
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
                        $add($region[$key], $key . '-' . $region['slug'], self::AWARDS[$key]['title'], $region['name']);
                    }
                }
            }
        }
        uasort($out, fn ($a, $b) => strcasecmp(\Str::ascii($a['name']), \Str::ascii($b['name'])));
        return $out;
    }

    /** A winner's badge as SVG, or null for one nobody won. */
    public static function badge(string $month, string $slug, string $award, bool $preview = false): ?string
    {
        $data = self::data($month, $preview);
        $winner = $data ? self::winners($data)[$slug] ?? null : null;
        $badge = $winner['badges'][$award] ?? null;
        if (!$badge) {
            return null;
        }
        $e = fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        // About 0.56 of the type size a letter, in the 238 px beside the flake.
        $fit = fn (string $s, int $max) => max(8, min($max, (int) floor(238 / (max(1, mb_strlen($s)) * 0.56))));
        $where = $badge['where'] . ', ' . $data['month']['label'];
        $flake = implode('', array_map(fn ($a) => "<g transform=\"rotate({$a})\"><path d=\"M0 0V-23M0 -15l-6 -5M0 -15l6 -5\"/></g>", range(0, 300, 60)));
        $label = $e("{$winner['name']}: {$badge['title']}, {$where}, from Can They Make Snow?'s forecast log");
        return '<svg xmlns="http://www.w3.org/2000/svg" width="320" height="96" viewBox="0 0 320 96" role="img" aria-label="' . $label . '"><title>' . $label . '</title>'
            . '<rect width="320" height="96" rx="12" fill="#15263d"/><g transform="translate(38 48)" fill="none" stroke="#7db8f5" stroke-width="3" stroke-linecap="round">' . $flake . '</g>'
            . '<g font-family="system-ui, -apple-system, Segoe UI, Roboto, Helvetica, Arial, sans-serif" fill="#fff"><text x="74" y="28" font-size="' . $fit($badge['title'], 17) . '" font-weight="700">' . $e($badge['title']) . '</text>'
            . '<text x="74" y="48" font-size="' . $fit($winner['name'], 14) . '">' . $e($winner['name']) . '</text>'
            . '<text x="74" y="65" font-size="' . $fit($where, 12) . '" fill="#b9cbe0">' . $e($where) . '</text>'
            . '<text x="74" y="83" font-size="11" fill="#7db8f5">cantheymakesnow.com forecast log</text></g></svg>';
    }
}
