<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use Carbon\Carbon;

/**
 * The data behind the season pass pages: /passes (the passes side by
 * side, and "check a date") and /passes/{pass} (its products, resorts
 * with live conditions, and blackout dates). Data from Passes.
 */
class PassPages
{
    /** "2026-27" → "2026–27". */
    public static function seasonLabel(?array $season): ?string
    {
        return Passes::seasonText($season);
    }

    /**
     * /passes: each pass with its products and how many resorts each
     * covers (unlimited or limited days, with blackout dates, with
     * reservations). Checking a date is on each pass page.
     */
    public static function overview(array $query = [], ?Carbon $now = null): array
    {
        $season = Passes::current($now);
        if (!$season) {
            return ['season' => null, 'passes' => []];
        }
        $passes = [];
        foreach ($season['passes'] as $id => $pass) {
            $products = [];
            foreach ($pass['products'] as $pid => $product) {
                $covered = array_filter($pass['resorts'], fn ($r) => isset($r['access'][$pid]));
                $unlimited = count(array_filter($covered, fn ($r) => ($r['access'][$pid]['days'] ?? null) === 'unlimited'));
                $products[] = ['onSale' => Passes::isOnSale($product, $now)] + $product + [
                    // Where this one is good: a family can cover Japan while its day pass doesn't.
                    'in' => Passes::countries($pass, $pid),
                    'resorts' => count($covered),
                    'unlimited' => $unlimited,
                    'limited' => count($covered) - $unlimited,
                    'withBlackouts' => count(array_filter($covered, fn ($r) => !empty($r['access'][$pid]['blackouts']))),
                    'unstated' => count(array_filter($covered, fn ($r) => !empty($r['access'][$pid]['blackoutsUnstated']))),
                    'withReservations' => count(array_filter($covered, fn ($r) => !empty($r['access'][$pid]['reservations']))),
                ];
            }
            $countries = array_count_values(array_map(fn ($r) => Resort::countryOf($r['state']), $pass['resorts']));
            $passes[] = array_diff_key($pass, ['resorts' => 1, 'products' => 1]) + [
                'products' => array_values(array_filter($products, fn ($p, $i) => self::isMain($p['resorts'], $i), ARRAY_FILTER_USE_BOTH)),
                'localProducts' => array_values(array_filter($products, fn ($p, $i) => !self::isMain($p['resorts'], $i), ARRAY_FILTER_USE_BOTH)),
                'resortCount' => count($pass['resorts']),
                'us' => $countries['US'] ?? 0,
                'ca' => $countries['CA'] ?? 0,
                'jp' => $countries['JP'] ?? 0,
                'coverage' => self::coverage($countries),
                'in' => Passes::countries($pass),
                'pageUrl' => url('passes/' . $id),
            ];
        }
        return [
            'season' => self::seasonLabel($season),
            'starts' => $season['starts'],
            'ends' => $season['ends'],
            'passes' => $passes,
            // One date when every pass was checked the same day.
            'checkedOn' => count(array_unique(array_column($season['passes'], 'checkedOn'))) === 1 ? reset($season['passes'])['checkedOn'] : null,
            'onSale' => (bool) Passes::onSale($now),
        ];
    }

    /** Products for many resorts (or a pass's first) lead; local ones (under 5 resorts) fold away. */
    const MAIN_MIN_RESORTS = 5;

    protected static function isMain(int $resorts, int $index): bool
    {
        return $index === 0 || $resorts >= self::MAIN_MIN_RESORTS;
    }

    /** The most resorts the pass finder compares at once. */
    const FINDER_MAX = 10;

    /** Products shown as columns; the rest are counted below the grid. */
    const FINDER_COLUMNS = 8;

    /**
     * The pass finder (/passes?r=slug,slug): for the visitor's resorts, every
     * product that covers at least one, as columns sorted by how many of
     * them it covers (then unlimited days, then fewer blackouts). Each cell
     * holds that product's access at that resort (days, whether unlimited,
     * blackout dates still to come), or null.
     */
    public static function finder(array $slugs, ?Carbon $now = null): array
    {
        $season = Passes::current($now);
        $today = Passes::today($now);
        $found = Resort::isEnabled()->whereIn('slug', $slugs)->get()->keyBy('slug');
        $resorts = [];
        foreach ($slugs as $slug) {
            if ($r = $found->get($slug)) {
                $resorts[] = ['slug' => $slug, 'name' => $r->name, 'state' => $r->state, 'url' => $r->url];
            }
        }
        $columns = [];
        $order = 0;
        foreach ($season['passes'] ?? [] as $pass) {
            foreach ($pass['products'] as $pid => $product) {
                $order++;
                $cells = $off = [];
                $covered = $unlimited = $withBlackouts = $unstated = 0;
                foreach ($resorts as $r) {
                    $access = $pass['resorts'][$r['slug']]['access'][$pid] ?? null;
                    if (!$access) {
                        $cells[$r['slug']] = null;
                        continue;
                    }
                    $a = Passes::describe($access, $today);
                    $covered++;
                    $isUnlimited = ($access['days'] ?? null) === 'unlimited';
                    $unlimited += $isUnlimited ? 1 : 0;
                    $withBlackouts += $a['upcoming'] ? 1 : 0;
                    $unstated += $a['unstated'] ? 1 : 0;
                    $off = array_unique(array_merge($off, $access['offDays'] ?? []));
                    $cells[$r['slug']] = [
                        'days' => $a['daysLabel'] ?? 'Included',
                        'unlimited' => $isUnlimited,
                        'blackouts' => $a['upcoming'] ? implode(', ', array_column($a['upcoming'], 'label')) : null,
                        'notes' => implode(' ', array_filter([$a['restrictions'] ?? null, !empty($a['reservations']) ? 'Reservations needed.' : null])),
                    ];
                }
                if (!$covered) {
                    continue;
                }
                $columns[] = [
                    'id' => $pid,
                    'name' => $product['name'],
                    'passId' => $pass['id'],
                    'covered' => $covered,
                    'unlimited' => $unlimited,
                    'withBlackouts' => $withBlackouts,
                    'unstated' => $unstated,
                    // A pass for some days of the week isn't one with "no blackouts".
                    'weekdays' => !$off ? null : (count($off) === 2 && !array_diff($off, ['sat', 'sun']) ? 'weekdays only' : 'not every day of the week'),
                    'price' => Passes::isOnSale($product, $now) && !empty($product['price']) ? $product['price'] : null,
                    'onSaleUntil' => Passes::isOnSale($product, $now) ? ($product['onSaleUntil'] ?? null) : null,
                    'order' => $order,
                    'cells' => $cells,
                ];
            }
        }
        usort($columns, fn ($a, $b) => [$b['covered'], $b['unlimited'], $a['withBlackouts'], $a['order']] <=> [$a['covered'], $a['unlimited'], $b['withBlackouts'], $b['order']]);
        // Every product covering each resort (not only the columns shown), so the page can
        // say how many of them the visitor's own passes cover.
        foreach ($resorts as &$r) {
            $r['all'] = array_values(array_map(fn ($c) => $c['id'], array_filter($columns, fn ($c) => $c['cells'][$r['slug']] !== null)));
        }
        unset($r);
        return [
            'season' => self::seasonLabel($season),
            'resorts' => $resorts,
            'columns' => array_slice($columns, 0, self::FINDER_COLUMNS),
            'more' => max(0, count($columns) - self::FINDER_COLUMNS),
            'uncovered' => array_values(array_filter($resorts, fn ($r) => !array_filter($columns, fn ($c) => $c['cells'][$r['slug']] !== null))),
        ];
    }

    /** The pass card's windows, in hours (168: the next 7 days). */
    const WINDOWS = [24, 48, 72, 168];

    /**
     * "Best on your passes" (passes/best.json): the resorts on any of the
     * given products with a current forecast, each with its new snow and
     * snowmaking hours for every window (WINDOWS; within() ranks by one), its
     * "Should I go?" days, its country, which of the products cover it, and
     * the blackout dates touching the next 7 days (days when every covering
     * product is blacked out). Takes one id or a list (Passes::parseProducts);
     * null when none is a product this season.
     */
    public static function best($productIds, int $limit = 15, ?Carbon $now = null): ?array
    {
        $ids = array_values(array_filter((array) $productIds, fn ($id) => is_string($id) && Passes::product($id, $now)));
        if (!$ids) {
            return null;
        }
        $names = [];
        foreach ($ids as $id) {
            $names[$id] = Passes::product($id, $now)['product']['name'];
        }
        $access = Passes::combinedAccess($ids, $now);
        $today = Passes::today($now);
        $weekEnd = Carbon::parse($today)->addDays(6)->toDateString();
        $all = SnowBoard::forSlugs(array_keys($access), $now);
        $rows = array_values(array_filter($all, fn ($r) => $r['fresh']));
        $notIn = [];
        foreach (array_filter($all, fn ($r) => !$r['fresh']) as $r) {
            $notIn[$r['slug']] = strtolower(Resort::countryOf($r['state']));
        }
        // Where each resort on the passes is, for within(): checked or not.
        $points = Resort::isEnabled()->whereIn('slug', array_keys($access))->get(['slug', 'lat', 'lon'])
            ->mapWithKeys(fn ($r) => [$r->slug => [(float) $r->lat, (float) $r->lon]])->all();
        $lifts = LiftStatus::openBySlug(array_column($rows, 'slug'), $now);
        $extra = Resort::isEnabled()->whereIn('slug', array_column($rows, 'slug'))
            ->get(['slug', 'time_zone', 'last_sm_hours_24', 'last_sm_hours_72', 'last_daily', 'last_outlook', 'last_verdict'])->keyBy('slug');
        usort($rows, fn ($a, $b) => [($b['totals'][48] ?? 0), ($b['snowmaking']['hours'] ?? 0), $a['name']] <=> [($a['totals'][48] ?? 0), ($a['snowmaking']['hours'] ?? 0), $b['name']]);
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $off = $access[$row['slug']]['notValid'];
            // (Without the days the pass simply isn't valid: a midweek pass's weekend isn't a blackout.)
            $dates = [];
            foreach ($access[$row['slug']]['blackouts'] as [$a, $b]) {
                for ($d = Carbon::parse(max($a, $today)); $d->toDateString() <= $b && $off; $d->addDay()) {
                    $dates[] = $d->toDateString();
                }
            }
            $soon = array_values(array_filter($off ? Passes::packDays(array_diff($dates, $off)) : $access[$row['slug']]['blackouts'], fn ($r) => $r[1] >= $today && $r[0] <= $weekEnd));
            // Its days, each marked when every covering product is blacked out (so not a good day for these passes).
            $windows = self::windows($row, $extra[$row['slug']] ?? null, $now ?? Carbon::now('UTC'));
            $windows['days'] = array_map(fn ($d) => $d + ['blackedOut' => (bool) array_filter($access[$row['slug']]['blackouts'], fn ($r) => $r[0] <= $d['date'] && $d['date'] <= $r[1]), 'notValid' => in_array($d['date'], $off, true)], $windows['days']);
            $windows['goodDays'] = count(array_filter($windows['days'], fn ($d) => !$d['blackedOut'] && !$d['check'] && in_array($d['rating'], ['good', 'powder'], true)));
            $out[] = [
                'name' => $row['name'],
                'state' => $row['state'],
                'country' => strtolower(Resort::countryOf($row['state'])),
                'url' => $row['url'],
                'natural' => SnowmakingFacts::natural($row['slug']),
                'canMakeSnow' => in_array($row['tier'], ['ideal', 'great', 'marginal'], true),
                'snow48' => $row['totals'][48],
                'snow48Label' => $row['totals'][48] === null ? null : ['f' => Units::snow($row['totals'][48], 'f'), 'c' => Units::snow($row['totals'][48], 'c')],
                'smHours' => $row['snowmaking']['hours'],
                'blackedOutSoon' => array_map(fn ($r) => Passes::rangeLabel($r) . ($r[0] <= $today ? ' (now)' : ''), $soon),
                'on' => array_map(fn ($id) => $names[$id], $access[$row['slug']]['products']),
                // Live lift status, where the resort publishes it: {open, total}.
                'lifts' => $lifts[$row['slug']] ?? null,
                'slug' => $row['slug'],
            ] + $windows;
        }
        $first = Passes::product($ids[0], $now);
        return [
            'products' => array_map(fn ($id) => ['id' => $id, 'name' => $names[$id]], $ids),
            // The first product and its pass, as before (one saved pass).
            'product' => ['id' => $ids[0], 'name' => $names[$ids[0]]],
            'pass' => ['id' => $first['pass']['id'], 'name' => $first['pass']['name'], 'url' => url('passes/' . $first['pass']['id'])],
            'resortCount' => count($access),
            'rows' => $out,
            // Resorts on the passes whose forecast isn't in (a release's first hour, an outage), and their countries, for within().
            'notIn' => $notIn,
            'points' => $points,
        ];
    }

    /**
     * A row's figures for every window: 'windows' => [hours => [snow, snowLabel, sm, rough]]
     * (24, 48 and 72 h; 168, the next 7 days: the forecast's daily snow, with the weather
     * models' median for days it gives no amount, marked rough, and the week's snowmaking
     * hours), 'days' (its "Should I go?" days still ahead) and 'goodDays' (Good or better in
     * the next 7 days).
     */
    protected static function windows(array $row, ?Resort $resort, Carbon $now): array
    {
        $tz = ($resort ? $resort->time_zone : null) ?: 'America/New_York';
        $today = $now->copy()->setTimezone($tz)->startOfDay();
        $label = fn (?float $in) => $in === null ? null : ['f' => Units::snow($in, 'f'), 'c' => Units::snow($in, 'c')];
        $sm = [24 => $resort?->last_sm_hours_24, 48 => $row['snowmaking']['hours'], 72 => $resort?->last_sm_hours_72];
        $out = [];
        foreach ([24, 48, 72] as $h) {
            $snow = $row['totals'][$h];
            // NOAA's snow amounts often stop a few hours short of 72: the 48-hour total, as "at least".
            $partial = $snow === null && $h === 72 && $row['totals'][48] !== null;
            $snow = $partial ? $row['totals'][48] : $snow;
            $out[$h] = ['snow' => $snow, 'snowLabel' => $label($snow), 'sm' => $sm[$h] === null ? null : (int) $sm[$h], 'rough' => false, 'partial' => $partial];
        }
        // The week: the forecast's own amount for each of the next 7 days, and the models' median
        // where it gives none (NOAA's often stop after about 3 days: null there).
        $daily = is_array($resort?->last_daily) ? $resort->last_daily : [];
        $given = array_column(array_filter($daily, fn ($d) => ($d['snowIn'] ?? null) !== null && $d['date'] >= $today->toDateString() && $d['date'] < $today->copy()->addDays(7)->toDateString()), 'snowIn', 'date');
        $later = array_filter($given, fn ($in, $date) => $in > 0 && $date >= $today->copy()->addDays(3)->toDateString(), ARRAY_FILTER_USE_BOTH);
        $models = 0.0;
        foreach ((is_array($resort?->last_outlook) ? $resort->last_outlook : []) as $date => $day) {
            if ($date >= $today->toDateString() && $date < $today->copy()->addDays(7)->toDateString() && !isset($given[$date])) {
                $models += (float) ($day['median'] ?? 0);
            }
        }
        $sum = $given ? array_sum($given) : ($row['totals'][72] ?? $row['totals'][48] ?? $row['totals'][24]);
        // Never less than the 72 hours, whose last hours can fall on a day with no total of its own.
        $week = $sum === null && !$models ? null : round(max((float) $sum + $models, (float) ($row['totals'][72] ?? 0)), 1);
        $weekSm = array_sum(array_map(fn ($d) => (int) ($d['smHours'] ?? 0), array_filter($daily, fn ($d) => ($d['date'] ?? '') >= $today->toDateString())));
        $out[168] = ['snow' => $week, 'snowLabel' => $label($week), 'sm' => $daily ? $weekSm : null, 'rough' => $models > 0 || $later, 'partial' => false];
        $verdict = Embed::verdict(is_array($resort?->last_verdict) ? $resort->last_verdict : null, $today->toDateString());
        $days = array_map(fn ($d) => ['date' => $d['date'], 'name' => $d['name'], 'short' => $d['short'], 'rating' => $d['rating'], 'ratingLabel' => $d['ratingLabel'], 'early' => $d['early'], 'check' => $d['check']], $verdict['days'] ?? []);
        return ['windows' => $out, 'days' => $days, 'goodDays' => count(array_filter($days, fn ($d) => in_array($d['rating'], ['good', 'powder'], true) && !$d['check']))];
    }

    /**
     * best() as sent to the browser, for one window (WINDOWS; 48 by default): ranked by that
     * window's new snow, then (the week) good days, then snowmaking hours, with 'snow',
     * 'snowLabel', 'smHours', 'rough' and the window's 'days' on each row. The top $limit, or
     * with a starting point and a distance, the top $limit within $radiusMi of it, each with
     * its distance in miles (rounded), and how many of the pass resorts are within it
     * ('withinCount'). With $minutes (DriveTimes::bySlug: drive minutes by slug), each row
     * also has its drive time, and $maxMinutes (if set) replaces the distance in miles.
     * The resorts' coordinates and slugs stay on the server.
     */
    public static function within(array $best, ?float $lat = null, ?float $lon = null, int $radiusMi = 0, int $limit = 15, int $window = 48, ?array $minutes = null, int $maxMinutes = 0): array
    {
        $window = in_array($window, self::WINDOWS, true) ? $window : 48;
        $best['window'] = $window;
        // How many of a resort's days the window covers: today (or tomorrow after 2 PM) on.
        $dayCount = [24 => 1, 48 => 2, 72 => 3, 168 => 7][$window];
        $rows = array_map(function ($r) use ($window, $dayCount) {
            $w = $r['windows'][$window] ?? ['snow' => null, 'snowLabel' => null, 'sm' => null, 'rough' => false];
            unset($r['windows']);
            $r['snow'] = $w['snow'];
            $r['snowLabel'] = $w['snowLabel'];
            $r['smHours'] = $w['sm'];
            $r['rough'] = $w['rough'];
            $r['partial'] = $w['partial'] ?? false;
            $r['days'] = array_slice($r['days'] ?? [], 0, $dayCount);
            return $r;
        }, $best['rows']);
        // Closed for the season through the whole window: left out (and counted, below, so the
        // card can say they're closed rather than that none have a forecast).
        // (Fewer days than the window has: on the backup forecast the days after its opening aren't rated. It isn't closed on those.)
        $isOpen = fn ($r) => count($r['days']) < max(1, min(5, $dayCount - 1)) || array_filter($r['days'], fn ($d) => ($d['rating'] ?? null) !== 'closed');
        $closedRows = array_values(array_filter($rows, fn ($r) => !$isOpen($r)));
        $rows = array_values(array_filter($rows, $isOpen));
        // One that's blacked out on every day shown goes last: it isn't the best on their pass, whatever falls.
        $usable = fn ($r) => !$r['days'] || (bool) array_filter($r['days'], fn ($d) => empty($d['blackedOut']));
        usort($rows, fn ($a, $b) => [$usable($b), $b['snow'] ?? 0, $window === 168 ? $b['goodDays'] ?? 0 : 0, $b['smHours'] ?? 0, $a['name']]
            <=> [$usable($a), $a['snow'] ?? 0, $window === 168 ? $a['goodDays'] ?? 0 : 0, $a['smHours'] ?? 0, $b['name']]);
        $points = $best['points'] ?? [];
        unset($best['points']);
        if ($lat !== null && $lon !== null) {
            $miles = array_map(fn ($p) => AreaAlerts::distanceMi($lat, $lon, $p[0], $p[1]), $points);
            $rows = array_values(array_filter(array_map(
                fn ($r) => isset($miles[$r['slug']]) ? $r + ['distanceMi' => (int) round($miles[$r['slug']])] : null,
                $rows
            ), fn ($r) => $r && (!$radiusMi || $r['distanceMi'] <= $radiusMi)));
            $best['radiusMi'] = $radiusMi;
            $best['withinCount'] = $radiusMi ? count(array_filter($miles, fn ($m) => $m <= $radiusMi)) : count($miles);
            if ($minutes !== null) {
                // Drive time: resorts more than 6 hours away have none, so they're out of any limit.
                $rows = array_values(array_filter(
                    array_map(fn ($r) => $r + ['driveMinutes' => $minutes[$r['slug']] ?? null], $rows),
                    fn ($r) => !$maxMinutes || ($r['driveMinutes'] !== null && $r['driveMinutes'] <= $maxMinutes)
                ));
                $best['maxMinutes'] = $maxMinutes;
                if ($maxMinutes) {
                    $best['withinCount'] = count(array_filter(array_keys($points), fn ($s) => isset($minutes[$s]) && $minutes[$s] <= $maxMinutes));
                }
            }
            $reach = fn ($r) => isset($miles[$r['slug']]) && (!$radiusMi || $miles[$r['slug']] <= $radiusMi)
                && ($minutes === null || !$maxMinutes || (isset($minutes[$r['slug']]) && $minutes[$r['slug']] <= $maxMinutes));
            $closedRows = array_values(array_filter($closedRows, $reach));
            $best['notIn'] = array_filter($best['notIn'] ?? [], fn ($slug) => $reach(['slug' => $slug]), ARRAY_FILTER_USE_KEY);
        }
        $best['notIn'] = array_values(array_unique($best['notIn'] ?? []));
        $best['closedCount'] = count($closedRows);
        $best['closedOf'] = $best['withinCount'] ?? count($points);
        $best['closedSouth'] = $closedRows && !array_filter($closedRows, fn ($r) => !in_array($r['country'] ?? '', ['au', 'nz'], true));
        // The top ones for each choice of the country switch, which the browser applies: a busy storm
        // elsewhere mustn't push a whole country off the card.
        $kept = [];
        $rows = array_filter($rows, function ($r) use (&$kept, $limit) {
            $choice = in_array($r['country'] ?? '', ['au', 'nz'], true) ? 'anz' : ($r['country'] ?? '');
            return ($kept[$choice] = ($kept[$choice] ?? 0) + 1) <= $limit;
        });
        $best['rows'] = array_values(array_map(fn ($r) => array_diff_key($r, ['slug' => 1]), $rows));
        return $best;
    }

    /**
     * /passes/{id}: the pass, its products, its resorts grouped by state or
     * province (US first) with each product's access and the live row from
     * SnowBoard, and the blackout dates grouped by identical sets of dates.
     * Null for a pass the season doesn't have.
     */
    public static function pass(?string $id, array $query = [], ?Carbon $now = null): ?array
    {
        $season = Passes::current($now);
        $pass = $id ? ($season['passes'][$id] ?? null) : null;
        if (!$pass) {
            return null;
        }
        $today = Passes::today($now);
        $rows = SnowBoard::forSlugs(array_keys($pass['resorts']), $now);
        $lifts = LiftStatus::openBySlug(array_keys($pass['resorts']), $now);
        $groups = [];
        $sets = [];
        foreach ($pass['resorts'] as $slug => $resort) {
            $access = [];
            foreach ($pass['products'] as $pid => $product) {
                if (isset($resort['access'][$pid])) {
                    $access[$pid] = Passes::describe($resort['access'][$pid], $today);
                    $ranges = $access[$pid]['blackouts'];
                    $key = $pid . '|' . ($access[$pid]['unstated'] ? 'unstated' : json_encode($ranges));
                    $sets[$key] ??= ['product' => $pid, 'ranges' => $ranges, 'text' => $ranges ? ucfirst(Passes::rangesText($ranges)) : null, 'unstated' => $access[$pid]['unstated'], 'resorts' => []];
                    $sets[$key]['resorts'][] = ['name' => $resort['name'], 'url' => isset($rows[$slug]) ? $rows[$slug]['url'] : null];
                }
            }
            $code = $resort['state'];
            $groups[$code] ??= ['code' => $code, 'name' => Resort::SUBDIVISION_NAMES[$code] ?? $code, 'country' => Resort::countryOf($code), 'resorts' => []];
            $groups[$code]['resorts'][] = [
                'slug' => $slug,
                'name' => $resort['name'],
                'state' => $code,
                'url' => $rows[$slug]['url'] ?? null,
                'row' => $rows[$slug] ?? null,
                'lifts' => $lifts[$slug] ?? null,
                'access' => $access,
                'products' => implode(' ', array_keys($access)),
            ];
        }
        foreach ($groups as &$group) {
            usort($group['resorts'], fn ($a, $b) => strcmp($a['name'], $b['name']));
            // The products any of its resorts have, to hide the heading when none match.
            $group['products'] = array_values(array_unique(array_merge(...array_map(fn ($r) => array_keys($r['access']), $group['resorts']))));
        }
        unset($group);
        uasort($groups, fn ($a, $b) => [Resort::countryRank($a['country']), $a['name']] <=> [Resort::countryRank($b['country']), $b['name']]);

        // Blackout dates by product: each set of dates with its resorts (most resorts first), then how many have none.
        $blackouts = [];
        foreach ($pass['products'] as $pid => $product) {
            $withDates = array_values(array_filter($sets, fn ($s) => $s['product'] === $pid && $s['ranges']));
            if (!$withDates) {
                continue;
            }
            usort($withDates, fn ($a, $b) => count($b['resorts']) <=> count($a['resorts']) ?: strcmp($a['ranges'][0][0], $b['ranges'][0][0]));
            $none = array_values(array_filter($sets, fn ($s) => $s['product'] === $pid && !$s['ranges'] && !$s['unstated']));
            $unstated = array_values(array_filter($sets, fn ($s) => $s['product'] === $pid && $s['unstated']));
            $blackouts[] = ['product' => $product, 'sets' => $withDates, 'none' => $none ? count($none[0]['resorts']) : 0, 'unstated' => $unstated ? count($unstated[0]['resorts']) : 0];
        }

        $selected = is_string($query['product'] ?? null) && isset($pass['products'][$query['product']]) ? $query['product'] : array_key_first($pass['products']);
        $products = [];
        foreach (array_values($pass['products']) as $i => $product) {
            $count = count(array_filter($pass['resorts'], fn ($r) => isset($r['access'][$product['id']])));
            $products[] = $product + ['resorts' => $count, 'main' => self::isMain($count, $i)];
        }
        $countries = array_count_values(array_map(fn ($r) => Resort::countryOf($r['state']), $pass['resorts']));
        // Product => slug => blackout ranges, for the date picker (site.js).
        $blackoutMap = [];
        $dateRules = ['unstated' => [], 'off' => [], 'out' => []];
        foreach ($pass['resorts'] as $slug => $resort) {
            foreach ($resort['access'] as $pid => $access) {
                if (empty($access['blackouts']) && !empty($access['blackoutsUnstated'])) {
                    $dateRules['unstated'][$pid][] = $slug;
                }
                if (!empty($access['offDays'])) {
                    $dateRules['off'][$pid][$slug] = $access['offDays'];
                }
                if ($usable = $access['usable'] ?? null) {
                    $dateRules['out'][$pid][$slug] = [[$season['starts'], Carbon::parse($usable[0])->subDay()->toDateString()], [Carbon::parse($usable[1])->addDay()->toDateString(), $season['ends']]];
                }
                if (!empty($access['blackouts'])) {
                    $blackoutMap[$pid][$slug] = $access['blackouts'];
                }
            }
        }
        return [
            'season' => Passes::seasonText($season, null, $pass),
            'starts' => $season['starts'],
            'ends' => $season['ends'],
            'blackoutMap' => $blackoutMap,
            // For the date picker too: slugs whose dates aren't stated, weekdays left out, and dates it isn't valid.
            'dateRules' => $dateRules,
            'pass' => array_diff_key($pass, ['resorts' => 1, 'products' => 1]),
            'products' => $products,
            'selected' => $selected,
            'groups' => array_values($groups),
            'blackouts' => $blackouts,
            'slugs' => array_keys($rows),
            'resortCount' => count($pass['resorts']),
            'us' => $countries['US'] ?? 0,
            'ca' => $countries['CA'] ?? 0,
            'jp' => $countries['JP'] ?? 0,
            'coverage' => self::coverage($countries),
        ];
    }

    /** "12 US, 3 Canadian and 8 Japanese" from a count per country, in the listing order. */
    public static function coverage(array $countries): string
    {
        $adjectives = ['US' => 'US', 'CA' => 'Canadian', 'AT' => 'Austrian', 'CH' => 'Swiss', 'FR' => 'French', 'IT' => 'Italian', 'JP' => 'Japanese', 'AU' => 'Australian', 'NZ' => 'New Zealand'];
        $parts = [];
        foreach ($adjectives as $code => $adjective) {
            if (!empty($countries[$code])) {
                $parts[] = $countries[$code] . ' ' . $adjective;
            }
        }
        $last = array_pop($parts);
        return $parts ? implode(', ', $parts) . ' and ' . $last : (string) $last;
    }
}
