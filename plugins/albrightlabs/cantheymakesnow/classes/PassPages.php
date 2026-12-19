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
     * reservations), and the "check a date" answer when the query names a
     * product and a date in the season (?product=ikon-base&date=2026-12-27).
     */
    public static function overview(array $query = [], ?Carbon $now = null): array
    {
        $season = Passes::current($now);
        if (!$season) {
            return ['season' => null, 'passes' => [], 'check' => null, 'choices' => []];
        }
        $passes = [];
        $choices = [];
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
                $choices[] = ['id' => $pid, 'name' => $product['name'], 'pass' => $pass['name']];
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
            'choices' => $choices,
            'check' => self::check($season, $query, $now),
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

    /**
     * "Check a date": which resorts a product is blacked out at on a date,
     * and which it's good at. Null unless the query names a known product
     * and a date within the season.
     */
    protected static function check(array $season, array $query, ?Carbon $now): ?array
    {
        $productId = is_string($query['product'] ?? null) ? $query['product'] : '';
        $date = is_string($query['date'] ?? null) ? $query['date'] : '';
        $pass = null;
        foreach ($season['passes'] as $p) {
            if (isset($p['products'][$productId])) {
                $pass = $p;
            }
        }
        if (!$pass || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $season['starts'] || $date > $season['ends']) {
            return $productId || $date ? ['error' => 'Choose a pass and a date in the ' . self::seasonLabel($season) . ' season.', 'product' => $productId, 'date' => $date] : null;
        }
        $urls = Resort::isEnabled()->pluck('slug')->flip();
        $out = [];
        $open = [];
        foreach ($pass['resorts'] as $slug => $resort) {
            $access = $resort['access'][$productId] ?? null;
            if (!$access) {
                continue;
            }
            $item = ['name' => $resort['name'], 'state' => $resort['state'], 'url' => isset($urls[$slug]) ? Resort::urlFor($slug) : null];
            $hit = null;
            foreach ($access['blackouts'] ?? [] as $range) {
                if ($range[0] <= $date && $date <= $range[1]) {
                    $hit = $range;
                }
            }
            if ($hit) {
                $out[$hit[0] . '|' . $hit[1]] ??= ['label' => Passes::rangeLabel($hit), 'from' => $hit[0], 'resorts' => []];
                $out[$hit[0] . '|' . $hit[1]]['resorts'][] = $item;
            } else {
                $open[] = $item;
            }
        }
        $byName = fn ($a, $b) => strcmp($a['name'], $b['name']);
        // Blacked-out resorts grouped by the blackout they're in (most resorts first), names A–Z.
        foreach ($out as &$group) {
            usort($group['resorts'], $byName);
        }
        unset($group);
        usort($out, fn ($a, $b) => count($b['resorts']) <=> count($a['resorts']) ?: strcmp($a['from'], $b['from']));
        usort($open, $byName);
        return [
            'product' => $productId,
            'productName' => $pass['products'][$productId]['name'],
            'date' => $date,
            'dateLabel' => Carbon::parse($date)->format('l, M j, Y'),
            'groups' => $out,
            'blackedOutCount' => array_sum(array_map(fn ($g) => count($g['resorts']), $out)),
            'open' => $open,
            'total' => array_sum(array_map(fn ($g) => count($g['resorts']), $out)) + count($open),
        ];
    }

    /**
     * "Best on your pass" (passes/best.json): a product's resorts with a
     * current forecast, most new snow in 48 hours first, then most
     * snowmaking hours; with each one's country, and its blackout dates
     * that touch the next 7 days. Null for an unknown product.
     */
    public static function best(?string $productId, int $limit = 15, ?Carbon $now = null): ?array
    {
        $found = Passes::product($productId, $now);
        if (!$found) {
            return null;
        }
        $access = Passes::productAccess($productId, $now);
        $today = Passes::today($now);
        $weekEnd = Carbon::parse($today)->addDays(6)->toDateString();
        $rows = array_values(array_filter(SnowBoard::forSlugs(array_keys($access), $now), fn ($r) => $r['fresh']));
        usort($rows, fn ($a, $b) => [($b['totals'][48] ?? 0), ($b['snowmaking']['hours'] ?? 0), $a['name']] <=> [($a['totals'][48] ?? 0), ($a['snowmaking']['hours'] ?? 0), $b['name']]);
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $soon = array_values(array_filter($access[$row['slug']], fn ($r) => $r[1] >= $today && $r[0] <= $weekEnd));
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
            ];
        }
        return [
            'product' => ['id' => $found['product']['id'], 'name' => $found['product']['name']],
            'pass' => ['id' => $found['pass']['id'], 'name' => $found['pass']['name'], 'url' => url('passes/' . $found['pass']['id'])],
            'resortCount' => count($access),
            'rows' => $out,
        ];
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
        return [
            'season' => self::seasonLabel($season),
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
