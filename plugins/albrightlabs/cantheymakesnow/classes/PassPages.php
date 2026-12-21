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
        return $season ? str_replace('-', '–', $season['season']) : null;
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
                    'resorts' => count($covered),
                    'unlimited' => $unlimited,
                    'limited' => count($covered) - $unlimited,
                    'withBlackouts' => count(array_filter($covered, fn ($r) => !empty($r['access'][$pid]['blackouts']))),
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
                $cells = [];
                $covered = $unlimited = $withBlackouts = 0;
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

    /**
     * "Best on your passes" (passes/best.json): the resorts on any of the
     * given products with a current forecast, most new snow in 48 hours
     * first, then most snowmaking hours; with each one's country, which of
     * the products cover it, and the blackout dates touching the next 7 days
     * (days when every covering product is blacked out). Takes one id or a
     * list (Passes::parseProducts); null when none is a product this season.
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
        $rows = array_values(array_filter(SnowBoard::forSlugs(array_keys($access), $now), fn ($r) => $r['fresh']));
        // Where each resort on the passes is, for within(): checked or not.
        $points = Resort::isEnabled()->whereIn('slug', array_keys($access))->get(['slug', 'lat', 'lon'])
            ->mapWithKeys(fn ($r) => [$r->slug => [(float) $r->lat, (float) $r->lon]])->all();
        $lifts = LiftStatus::openBySlug(array_column($rows, 'slug'), $now);
        usort($rows, fn ($a, $b) => [($b['totals'][48] ?? 0), ($b['snowmaking']['hours'] ?? 0), $a['name']] <=> [($a['totals'][48] ?? 0), ($a['snowmaking']['hours'] ?? 0), $b['name']]);
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $soon = array_values(array_filter($access[$row['slug']]['blackouts'], fn ($r) => $r[1] >= $today && $r[0] <= $weekEnd));
            $out[] = [
                'name' => $row['name'],
                'state' => $row['state'],
                'country' => strtolower(Resort::countryOf($row['state'])),
                'url' => $row['url'],
                'canMakeSnow' => in_array($row['tier'], ['ideal', 'great', 'marginal'], true),
                'snow48' => $row['totals'][48],
                'snow48Label' => $row['totals'][48] === null ? null : ['f' => Units::snow($row['totals'][48], 'f'), 'c' => Units::snow($row['totals'][48], 'c')],
                'smHours' => $row['snowmaking']['hours'],
                'blackedOutSoon' => array_map(fn ($r) => Passes::rangeLabel($r) . ($r[0] <= $today ? ' (now)' : ''), $soon),
                'on' => array_map(fn ($id) => $names[$id], $access[$row['slug']]['products']),
                // Live lift status, where the resort publishes it: {open, total}.
                'lifts' => $lifts[$row['slug']] ?? null,
                'slug' => $row['slug'],
            ];
        }
        $first = Passes::product($ids[0], $now);
        return [
            'products' => array_map(fn ($id) => ['id' => $id, 'name' => $names[$id]], $ids),
            // The first product and its pass, as before (one saved pass).
            'product' => ['id' => $ids[0], 'name' => $names[$ids[0]]],
            'pass' => ['id' => $first['pass']['id'], 'name' => $first['pass']['name'], 'url' => url('passes/' . $first['pass']['id'])],
            'resortCount' => count($access),
            'rows' => $out,
            'points' => $points,
        ];
    }

    /**
     * best() as sent to the browser: the top $limit rows, or with a starting point and a
     * distance, the top $limit within $radiusMi of it, each with its distance in miles
     * (rounded), and how many of the pass resorts are within it ('withinCount').
     * The resorts' coordinates and slugs stay on the server.
     */
    public static function within(array $best, ?float $lat = null, ?float $lon = null, int $radiusMi = 0, int $limit = 15): array
    {
        $rows = $best['rows'];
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
        }
        $best['rows'] = array_map(fn ($r) => array_diff_key($r, ['slug' => 1]), array_slice($rows, 0, $limit));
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
                    $key = $pid . '|' . json_encode($ranges);
                    $sets[$key] ??= ['product' => $pid, 'ranges' => $ranges, 'text' => $ranges ? ucfirst(Passes::rangesText($ranges)) : null, 'resorts' => []];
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
        uasort($groups, fn ($a, $b) => strcmp(($a['country'] === 'US' ? '0' : '1') . $a['name'], ($b['country'] === 'US' ? '0' : '1') . $b['name']));

        // Blackout dates by product: each set of dates with its resorts (most resorts first), then how many have none.
        $blackouts = [];
        foreach ($pass['products'] as $pid => $product) {
            $withDates = array_values(array_filter($sets, fn ($s) => $s['product'] === $pid && $s['ranges']));
            if (!$withDates) {
                continue;
            }
            usort($withDates, fn ($a, $b) => count($b['resorts']) <=> count($a['resorts']) ?: strcmp($a['ranges'][0][0], $b['ranges'][0][0]));
            $none = array_values(array_filter($sets, fn ($s) => $s['product'] === $pid && !$s['ranges']));
            $blackouts[] = ['product' => $product, 'sets' => $withDates, 'none' => $none ? count($none[0]['resorts']) : 0];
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
        foreach ($pass['resorts'] as $slug => $resort) {
            foreach ($resort['access'] as $pid => $access) {
                if (!empty($access['blackouts'])) {
                    $blackoutMap[$pid][$slug] = $access['blackouts'];
                }
            }
        }
        return [
            'season' => self::seasonLabel($season),
            'starts' => $season['starts'],
            'ends' => $season['ends'],
            'blackoutMap' => $blackoutMap,
            'pass' => array_diff_key($pass, ['resorts' => 1, 'products' => 1]),
            'products' => $products,
            'selected' => $selected,
            'groups' => array_values($groups),
            'blackouts' => $blackouts,
            'slugs' => array_keys($rows),
            'resortCount' => count($pass['resorts']),
            'us' => $countries['US'] ?? 0,
            'ca' => $countries['CA'] ?? 0,
        ];
    }
}
