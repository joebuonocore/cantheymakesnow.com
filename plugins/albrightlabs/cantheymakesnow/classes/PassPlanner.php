<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * The pass planner (/passes/planner): the resorts someone will ski, how many days at each
 * and (optionally) when, against every season pass product this season. For each product:
 * the days it covers (its day limit at each resort, minus planned dates it's blacked out,
 * capped by a product-wide total such as the Ikon Session Pass's), what to watch for
 * (reservations, restrictions, shared day pools), its price and the cost per ski day.
 * Products covering every day come first, cheapest first. When none does, the cheapest
 * pair that does is offered too.
 */
class PassPlanner
{
    const MAX_ROWS = 8;
    const MAX_DAYS = 60;
    const SHOW = 8;

    /**
     * Rows from ?plan=killington-resort:5,stowe-mountain-resort:3@2026-12-27..2026-12-29.
     * Dates must fall in the season and give the days; anything else is dropped.
     * Returns [['slug', 'days', 'from', 'to']].
     */
    public static function parse(string $plan, ?array $season = null): array
    {
        $season = $season ?? Passes::current();
        $rows = [];
        foreach (array_slice(explode(',', $plan), 0, self::MAX_ROWS * 2) as $part) {
            if (!preg_match('/^([a-z0-9-]{1,80}):(\d{1,2})(?:@(\d{4}-\d{2}-\d{2})\.\.(\d{4}-\d{2}-\d{2}))?$/', trim($part), $m)) {
                continue;
            }
            [$slug, $days, $from, $to] = [$m[1], (int) $m[2], $m[3] ?? null, $m[4] ?? null];
            if ($from !== null) {
                $valid = fn ($d) => strtotime($d) !== false && date('Y-m-d', strtotime($d)) === $d && (!$season || ($season['starts'] <= $d && $d <= $season['ends']));
                if (!$valid($from) || !$valid($to) || $to < $from || (strtotime($to) - strtotime($from)) / 86400 >= self::MAX_DAYS) {
                    $from = $to = null;
                } else {
                    $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
                }
            }
            if ($days < 1 || isset($rows[$slug])) {
                continue;
            }
            $rows[$slug] = ['slug' => $slug, 'days' => min($days, self::MAX_DAYS), 'from' => $from, 'to' => $to];
            if (count($rows) >= self::MAX_ROWS) {
                break;
            }
        }
        return array_values($rows);
    }

    /**
     * The planner form's fields as a ?plan= value: the rows (r[], d[] days, f[] and t[] dates),
     * less one removed (remove), plus one added (add, add_days). A start date alone means
     * that many days from it.
     */
    public static function fromForm(array $input): string
    {
        $text = fn ($v) => is_string($v) || is_numeric($v) ? trim((string) $v) : '';
        $list = fn ($key) => array_values(array_map($text, is_array($input[$key] ?? null) ? $input[$key] : []));
        [$slugs, $days, $froms, $tos] = [$list('r'), $list('d'), $list('f'), $list('t')];
        if ($text($input['add'] ?? '') !== '') {
            $slugs[] = $text($input['add']);
            $days[] = $text($input['add_days'] ?? '') ?: '2';
            $froms[] = '';
            $tos[] = '';
        }
        $parts = [];
        foreach ($slugs as $i => $slug) {
            if ($slug === $text($input['remove'] ?? '') || !preg_match('/^[a-z0-9-]{1,80}$/', $slug)) {
                continue;
            }
            $n = max(1, min(self::MAX_DAYS, (int) ($days[$i] ?? 1)));
            $from = $froms[$i] ?? '';
            $to = $tos[$i] ?? '';
            $date = fn ($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
            [$from, $to] = [$date($from), $date($to)];
            if ($from !== '' && ($to === '' || $to < $from)) {
                $to = date('Y-m-d', strtotime($from) + ($n - 1) * 86400);
            }
            $parts[] = $slug . ':' . $n . ($from !== '' ? "@{$from}..{$to}" : '');
        }
        return implode(',', $parts);
    }

    /** The plan back as a ?plan= value. */
    public static function serialize(array $rows): string
    {
        return implode(',', array_map(fn ($r) => $r['slug'] . ':' . $r['days'] . ($r['from'] ? '@' . $r['from'] . '..' . $r['to'] : ''), $rows));
    }

    /**
     * $rows: parse() rows with name, state and url added (resorts we track).
     * Returns:
     *  plannedDays, coverableDays (days at resorts some product covers),
     *  results: up to SHOW products, ranked (see row()),
     *  more: how many other products cover part of the plan,
     *  pair: the cheapest two products covering every coverable day, when no one product does,
     *  uncovered: rows no product covers.
     */
    public static function evaluate(array $rows, ?Carbon $now = null, ?array $season = null): array
    {
        $season = $season ?? Passes::current($now);
        $planned = array_sum(array_column($rows, 'days'));
        $products = [];
        $order = 0;
        foreach ($season['passes'] ?? [] as $pass) {
            foreach ($pass['products'] as $pid => $product) {
                $order++;
                $result = self::product($pass, $pid, $product, $rows, $now);
                if ($result['covered'] > 0) {
                    $products[] = $result + ['order' => $order];
                }
            }
        }
        $coverableBySlug = [];
        foreach ($rows as $r) {
            $coverableBySlug[$r['slug']] = 0;
            foreach ($products as $p) {
                $coverableBySlug[$r['slug']] = max($coverableBySlug[$r['slug']], $p['rows'][$r['slug']]['usable']);
            }
        }
        $coverable = array_sum($coverableBySlug);
        foreach ($products as &$p) {
            $p['coversAll'] = $p['covered'] >= $coverable;
        }
        unset($p);
        usort($products, fn ($a, $b) => [
            $b['coversAll'], $a['coversAll'] ? 0 : -$a['covered'], self::exact($a) ? 0 : ($a['price'] ? 1 : 2), $a['price']['amount'] ?? 0, count($a['caveats']), $a['order'],
        ] <=> [
            $a['coversAll'], $b['coversAll'] ? 0 : -$b['covered'], self::exact($b) ? 0 : ($b['price'] ? 1 : 2), $b['price']['amount'] ?? 0, count($b['caveats']), $b['order'],
        ]);

        $pair = null;
        if ($products && !$products[0]['coversAll']) {
            $pair = self::bestPair($products, $rows, $coverable);
        }
        return [
            'plannedDays' => $planned,
            'coverableDays' => $coverable,
            'results' => array_slice($products, 0, self::SHOW),
            'more' => max(0, count($products) - self::SHOW),
            'pair' => $pair,
            'uncovered' => array_values(array_filter($rows, fn ($r) => !$coverableBySlug[$r['slug']])),
        ];
    }

    /**
     * One product against the plan: rows (per resort: planned, usable, limit, blackedOut
     * dates, notes), covered (days in total), caveats, price, perDay.
     */
    protected static function product(array $pass, string $pid, array $product, array $rows, ?Carbon $now): array
    {
        $out = [];
        $caveats = [];
        foreach ($rows as $r) {
            $access = $pass['resorts'][$r['slug']]['access'][$pid] ?? null;
            if (!$access) {
                $out[$r['slug']] = ['planned' => $r['days'], 'usable' => 0, 'covered' => 0, 'limit' => null, 'blackedOut' => [], 'notes' => [], 'on' => false];
                continue;
            }
            $limit = ($access['days'] ?? null) === 'unlimited' ? PHP_INT_MAX : (int) ($access['days'] ?? 0);
            $blacked = [];
            if ($r['from']) {
                for ($d = strtotime($r['from']); $d <= strtotime($r['to']); $d += 86400) {
                    $date = date('Y-m-d', $d);
                    foreach ($access['blackouts'] ?? [] as [$start, $end]) {
                        if ($start <= $date && $date <= $end) {
                            $blacked[] = $date;
                            break;
                        }
                    }
                }
            }
            $usable = $r['days'] - count($blacked);
            $notes = array_values(array_filter([
                !empty($access['reservations']) ? 'Reservations needed' : null,
                $access['restrictions'] ?? null,
                $access['note'] ?? null,
            ]));
            $out[$r['slug']] = [
                'planned' => $r['days'],
                'usable' => $usable,
                'covered' => min($usable, $limit),
                'limit' => $limit === PHP_INT_MAX ? null : $limit,
                'blackedOut' => $blacked ? Passes::rangesText(Passes::packDays($blacked)) : null,
                'blackedOutDays' => count($blacked),
                'notes' => $notes,
                'on' => true,
            ];
            if (!empty($access['reservations'])) {
                $caveats['reservations'] = 'Reservations needed at some resorts';
            }
            if ($access['restrictions'] ?? null) {
                $caveats['restrictions'] = 'Restrictions at some resorts';
            }
        }
        $covered = array_sum(array_column($out, 'covered'));
        $total = isset($product['totalDays']) ? (int) $product['totalDays'] : null;
        if ($total !== null && $covered > $total) {
            $covered = $total;
            $caveats['total'] = "{$total} days in total across its resorts";
        }
        $price = Passes::displayPrice($product, $covered ?: null, $now);
        return [
            'id' => $pid,
            'name' => $product['name'],
            'passId' => $pass['id'],
            'passName' => $pass['name'],
            'notes' => $product['notes'] ?? null,
            'rows' => $out,
            'covered' => $covered,
            'total' => $total,
            'caveats' => array_values($caveats),
            'price' => $price,
            'perDay' => $price && !$price['from'] && !$price['floor'] && $covered ? round($price['amount'] / $covered) : null,
        ];
    }

    /** A price we can rank and add up: listed for these days, not a floor or a "from" price. */
    protected static function exact(array $product): bool
    {
        return $product['price'] && !$product['price']['from'] && !$product['price']['floor'];
    }

    /** The cheapest two priced products that together cover every coverable day, or null. */
    protected static function bestPair(array $products, array $rows, int $coverable): ?array
    {
        $priced = array_values(array_filter($products, fn ($p) => self::exact($p) && $p['price']['currency'] === 'USD'));
        $best = null;
        for ($i = 0; $i < count($priced); $i++) {
            for ($j = $i + 1; $j < count($priced); $j++) {
                [$a, $b] = [$priced[$i], $priced[$j]];
                $covered = 0;
                foreach ($rows as $r) {
                    $ra = $a['rows'][$r['slug']];
                    $rb = $b['rows'][$r['slug']];
                    $covered += min(max($ra['usable'], $rb['usable']), $ra['covered'] + $rb['covered']);
                }
                // Two products with day totals (Session passes) can't cover more than both totals.
                if ($a['total'] !== null && $b['total'] !== null) {
                    $covered = min($covered, $a['total'] + $b['total']);
                }
                if ($covered < $coverable) {
                    continue;
                }
                $cost = $a['price']['amount'] + $b['price']['amount'];
                if (!$best || $cost < $best['cost']) {
                    $best = ['products' => [$a, $b], 'cost' => $cost, 'perDay' => round($cost / $coverable), 'covered' => $covered];
                }
            }
        }
        return $best;
    }

    /** Rows with the resort's name, state and url, dropping slugs we don't track. */
    public static function withResorts(array $rows): array
    {
        $found = Resort::isEnabled()->whereIn('slug', array_column($rows, 'slug'))->get(['slug', 'name', 'state'])->keyBy('slug');
        $out = [];
        foreach ($rows as $r) {
            if ($resort = $found->get($r['slug'])) {
                $out[] = $r + ['name' => $resort->name, 'state' => $resort->state, 'url' => $resort->url];
            }
        }
        return $out;
    }
}
