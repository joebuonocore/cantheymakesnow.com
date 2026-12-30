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
        $rows = array_map(fn ($r) => $r + ['shut' => self::shutDates($r), 'waiting' => self::waiting($r, $now ?? Carbon::now())], $rows);
        $products = [];
        $on = []; // slugs some pass includes, whatever the dates
        $order = 0;
        foreach ($season['passes'] ?? [] as $pass) {
            foreach ($pass['products'] as $pid => $product) {
                $order++;
                $result = self::product($pass, $pid, $product, $rows, $now);
                $on += array_filter(array_column(array_map(fn ($slug, $r) => [$slug, $r['on']], array_keys($result['rows']), $result['rows']), 1, 0));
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
        // Prices only compare in the same currency: the one of the country you'll ski in comes first.
        $home = self::homeCurrency($rows);
        $away = fn ($p) => $p['price'] && $p['price']['currency'] !== $home ? $p['price']['currency'] : '';
        // Everything covered first (whole days before afternoons or midweek only), then the most days; then by price.
        $rank = fn ($p) => [
            $p['coversAll'] ? 0 : 1, $p['coversAll'] ? 0 : -$p['covered'], $p['limited'] ? 1 : 0, self::exact($p) ? 0 : ($p['price'] ? 1 : 2),
            $away($p), $p['price']['amount'] ?? 0, count($p['caveats']), $p['order'],
        ];
        usort($products, fn ($a, $b) => $rank($a) <=> $rank($b));

        $pair = null;
        if ($products && (!$products[0]['coversAll'] || $products[0]['limited'])) {
            $pair = self::bestPair($products, $rows, $coverable, $home);
        }
        return [
            'plannedDays' => $planned,
            'coverableDays' => $coverable,
            'results' => array_slice($products, 0, self::SHOW),
            'more' => max(0, count($products) - self::SHOW),
            'pair' => $pair,
            // Covers it all from a lower starting price than the cheapest set one: it may cost less.
            'maybe' => self::maybeLess($products),
            // More than one currency among the priced results: the page says they aren't converted.
            'currencies' => count(array_unique(array_filter(array_map(fn ($p) => $p['price']['currency'] ?? null, array_slice($products, 0, self::SHOW))))),
            'uncovered' => array_values(array_filter($rows, fn ($r) => empty($on[$r['slug']]) && (!$r['shut'] || count($r['shut']) < $r['days']))),
            // Closed on some of the plan's dates, by its own season.
            'shut' => array_values(array_map(fn ($r) => $r + ['onPass' => !empty($on[$r['slug']])], array_filter($rows, fn ($r) => $r['shut']))),
            // Waiting for snow with no opening day given, when the trip is soon enough for that to matter.
            // ('waitingSure': the notice is still believed; after that it's only "can't confirm", as on the resort's page.)
            // ('paused': it opened, and closed again.)
            'waiting' => array_values(array_map(fn ($r) => $r + ['paused' => !empty(SeasonStatus::planned($r['slug'])['opens']), 'waitingSure' => ($now ?? Carbon::now())->toDateString() <= Carbon::parse($r['waiting'])->addDays(SeasonStatus::WAITING_DAYS)->toDateString()], array_filter($rows, fn ($r) => $r['waiting']))),
            // On a pass, but not on the plan's dates (blacked out, or outside the pass's own).
            'offDates' => array_values(array_filter(array_map(fn ($r) => $r + ['membersOnly' => self::membersOnly($r)], $rows), fn ($r) => !empty($on[$r['slug']]) && !$coverableBySlug[$r['slug']] && count($r['shut']) < $r['days'])),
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
        $limited = false;
        // One allowance across every resort with a day limit (Power Pass Select's 12 days).
        $shared = isset($product['sharedDays']) ? (int) $product['sharedDays'] : null;
        // One allowance for a group of its resorts ("pool": 7 days across the four Aspen mountains): days left, and who shares it.
        $pools = [];
        $least = []; // resorts only a day pass of so many days includes
        foreach ($rows as $r) {
            $shut = $r['shut'] ?? [];
            $access = $pass['resorts'][$r['slug']]['access'][$pid] ?? null;
            if (!$access) {
                $out[$r['slug']] = ['planned' => $r['days'], 'usable' => 0, 'covered' => 0, 'own' => 0, 'pool' => null, 'poolDays' => 0, 'limit' => null, 'blackedOut' => [], 'notes' => [], 'on' => false];
                continue;
            }
            $limit = ($access['days'] ?? null) === 'unlimited' ? PHP_INT_MAX : (int) ($access['days'] ?? 0);
            $blacked = $invalid = [];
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
                // Dates it isn't valid: weekdays it leaves out, outside its own dates, or out of season there.
                $invalid = Passes::offDates($access, $r['from'], $r['to'], $r['state'] ?? null);
                // Days the resort itself plans to be closed come first: they're nobody's.
                $invalid = array_values(array_diff($invalid, $shut));
                $blacked = array_values(array_diff($blacked, $invalid, $shut));
            }
            $usable = $r['days'] - count($blacked) - count($invalid) - count($shut);
            $covered = $own = min($usable, $limit);
            if ($shared !== null && $limit !== PHP_INT_MAX) {
                if ($covered > $shared) {
                    $covered = $shared;
                    $caveats['total'] = "{$product['sharedDays']} days in total across its resorts with a day limit";
                }
                $shared -= $covered;
            }
            $pool = $access['pool'] ?? null;
            if ($pool) {
                $pools[$pool] ??= ['days' => $limit, 'left' => $limit, 'names' => []];
                $pools[$pool]['names'][] = $r['name'] ?? $r['slug'];
                if ($covered > $pools[$pool]['left']) {
                    $covered = $pools[$pool]['left'];
                    $caveats["pool:{$pool}"] = "{$pools[$pool]['days']} days in total at " . ResortHub::listWords($pools[$pool]['names']);
                }
                $pools[$pool]['left'] -= $covered;
            }
            // Only part of the day, or not every day of the week with no dates to check: never "the cheapest".
            if ($covered > 0 && (!empty($access['partDay']) || (!$r['from'] && !empty($access['offDays'])))) {
                $limited = true;
            }
            if ($covered > 0 && !empty($access['minDays'])) {
                $least[$r['name'] ?? $r['slug']] = (int) $access['minDays'];
            }
            $notes = array_values(array_filter([
                !empty($access['reservations']) ? 'Reservations needed' : null,
                $access['restrictions'] ?? null,
                $access['note'] ?? null,
            ]));
            $out[$r['slug']] = [
                'planned' => $r['days'],
                'usable' => $usable,
                'covered' => $covered,
                // For two passes together: its days here before sharing, and what they're shared through.
                'own' => $own,
                'pool' => $pool ?? ($shared !== null && $limit !== PHP_INT_MAX ? '*' : null),
                'poolDays' => $pool ? $limit : (int) ($product['sharedDays'] ?? 0),
                'limit' => $limit === PHP_INT_MAX ? null : $limit,
                'blackedOut' => $blacked ? Passes::rangesText(Passes::packDays($blacked)) : null,
                'notValid' => $invalid ? Passes::rangesText(Passes::packDays($invalid)) : null,
                'shut' => $shut ? Passes::rangesText(Passes::packDays($shut)) : null,
                'blackedOutDays' => count($blacked) + count($invalid),
                'notes' => $notes,
                'on' => true,
            ];
            if (!empty($access['reservations'])) {
                $caveats['reservations'] = 'Reservations needed at some resorts';
            }
            if ($access['restrictions'] ?? null) {
                $caveats['restrictions'] = 'Restrictions at some resorts';
            }
            if ($r['from'] && !empty($access['blackoutsUnstated'])) {
                $caveats['unstated'] = "It isn't clear from its website whether it has blackout dates";
            }
        }
        $covered = array_sum(array_column($out, 'covered'));
        $total = isset($product['totalDays']) ? (int) $product['totalDays'] : null;
        if ($total !== null && $covered > $total) {
            $covered = $total;
            $caveats['total'] = "{$total} days in total across its resorts";
        }
        // Priced for the days it covers, or the fewest that include those resorts.
        $days = $least ? max($covered, max($least)) : $covered;
        if ($days > $covered) {
            $caveats['least'] = "Priced for {$days} days, the shortest that includes " . ResortHub::listWords(array_keys($least));
        }
        $price = Passes::displayPrice($product, $days ?: null, $now);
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
            // What the resorts' rows on the page don't already say.
            'caveatText' => implode('. ', array_filter($caveats, fn ($k) => in_array($k, ['total', 'unstated', 'least'], true) || str_starts_with($k, 'pool:'), ARRAY_FILTER_USE_KEY)),
            'limited' => $limited,
            'price' => $price,
            'perDay' => $price && !$price['from'] && !$price['floor'] && $covered ? round($price['amount'] / $covered) : null,
        ];
    }

    /** The product that covers everything from a lower starting price than the first one's set price, or null. */
    protected static function maybeLess(array $products): ?array
    {
        $first = $products[0] ?? null;
        if (!$first || !$first['coversAll'] || $first['limited'] || !self::exact($first)) {
            return null;
        }
        $lower = array_filter($products, fn ($p) => $p['coversAll'] && !$p['limited'] && $p['price'] && !self::exact($p)
            && $p['price']['currency'] === $first['price']['currency'] && $p['price']['amount'] < $first['price']['amount']);
        usort($lower, fn ($a, $b) => $a['price']['amount'] <=> $b['price']['amount']);
        return $lower[0] ?? null;
    }

    /** The dates in a row's trip its resort plans to be closed: before it opens, after it closes, or a day (of the week, or a date) it doesn't run. */
    protected static function shutDates(array $r): array
    {
        if (empty($r['from'])) {
            return [];
        }
        $planned = SeasonStatus::planned($r['slug']);
        $hours = LiftHours::forSlug($r['slug']);
        $state = $r['state'] ?? null;
        $out = [];
        for ($d = Carbon::parse($r['from']); $d->toDateString() <= $r['to']; $d->addDay()) {
            $date = $d->toDateString();
            $season = SeasonStatus::thisWinter($planned, $d, Hemisphere::southern($state));
            // (On a private club's members' days the pass's own rules decide.)
            $shut = empty($hours['members']) ? LiftHours::runsOn($hours, $d, $state) === false && !NightSkiing::closeFor(NightSkiing::forSlug($r['slug']), $hours, $d, $state) : in_array($date, $hours['except'] ?? [], true);
            if (!empty($season['off']) || (!empty($season['opens']) && $date < $season['opens']) || (!empty($season['closes']) && $date > $season['closes']) || $shut) {
                $out[] = $date;
            }
        }
        return $out;
    }

    /** The day its resort last said it had no opening day, for a trip soon enough for that to matter; or null. */
    protected static function waiting(array $r, Carbon $now): ?string
    {
        $planned = SeasonStatus::planned($r['slug']);
        if (empty($r['from']) || empty($planned['waiting'])) {
            return null;
        }
        $until = Carbon::parse($planned['waiting'])->addDays(SeasonStatus::WAITING_DAYS)->toDateString();
        $on = SeasonStatus::on(['planned' => $planned, 'feed' => null, 'now' => $now->toDateString()], Carbon::parse($r['from']));
        // (Past those days it's "no word yet", for a trip in the next two weeks: by later on it may well have opened.)
        return ($r['from'] <= $until && ($on['state'] ?? null) === 'not-yet') || (!empty($on['check']) && $r['from'] <= $now->copy()->addDays(14)->toDateString()) ? $planned['waiting'] : null;
    }

    /** Whether every day of a row's trip is a members' day at a private club: no lift tickets either. */
    protected static function membersOnly(array $r): bool
    {
        $hours = LiftHours::forSlug($r['slug']);
        if (empty($r['from']) || empty($hours['members'])) {
            return false;
        }
        for ($d = Carbon::parse($r['from']); $d->toDateString() <= $r['to']; $d->addDay()) {
            if (LiftHours::runsOn($hours, $d, $r['state'] ?? null) !== false) {
                return false;
            }
        }
        return true;
    }

    /** A price we can rank and add up: listed for these days, not a floor or a "from" price. */
    protected static function exact(array $product): bool
    {
        return $product['price'] && !$product['price']['from'] && !$product['price']['floor'];
    }

    /** The currency of the country most of the plan's days are in: yen in Japan, euros in Austria, France and Italy, francs in Switzerland; US dollars in the US and Canada, where the big passes are sold. */
    public static function homeCurrency(array $rows): string
    {
        $days = [];
        foreach ($rows as $r) {
            $currency = ['JP' => 'JPY', 'AU' => 'AUD', 'NZ' => 'NZD', 'AT' => 'EUR', 'FR' => 'EUR', 'IT' => 'EUR', 'CH' => 'CHF'][Resort::countryOf($r['state'] ?? null)] ?? 'USD';
            $days[$currency] = ($days[$currency] ?? 0) + (int) ($r['days'] ?? 1);
        }
        arsort($days);
        return array_key_first($days) ?? 'USD';
    }

    /**
     * The cheapest two priced products that together cover every coverable day, or null. Both in
     * one currency: $home if two such passes do it, else another.
     */
    protected static function bestPair(array $products, array $rows, int $coverable, string $home = 'USD'): ?array
    {
        $exact = array_filter($products, fn ($p) => self::exact($p) && !$p['limited']);
        foreach (array_unique(array_merge([$home], array_map(fn ($p) => $p['price']['currency'], $exact))) as $currency) {
            if ($pair = self::pairIn(array_values(array_filter($exact, fn ($p) => $p['price']['currency'] === $currency)), $rows, $coverable)) {
                return $pair + ['currency' => $currency];
            }
        }
        return null;
    }

    protected static function pairIn(array $priced, array $rows, int $coverable): ?array
    {
        $best = null;
        for ($i = 0; $i < count($priced); $i++) {
            for ($j = $i + 1; $j < count($priced); $j++) {
                [$a, $b] = [$priced[$i], $priced[$j]];
                // Two versions of one pass (Ikon and Ikon Base) don't add up: nobody holds both.
                if ($a['passId'] === $b['passId']) {
                    continue;
                }
                // At best, before any sharing: not worth working out.
                $most = array_sum(array_map(fn ($r) => min(max($a['rows'][$r['slug']]['usable'], $b['rows'][$r['slug']]['usable']), $a['rows'][$r['slug']]['own'] + $b['rows'][$r['slug']]['own']), $rows));
                if ($most < $coverable || ($covered = self::together($a, $b, $rows)) < $coverable) {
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

    /**
     * The most days of the plan two products cover between them. Each has its days at a resort, days
     * shared by a group of resorts, and perhaps a day total, so which pass is used where matters:
     * Ikon's 7 Aspen days and Mountain Collective's 2 cover 5 at one mountain and 4 at another.
     * A maximum flow: product, its shared days, resort, plan.
     */
    protected static function together(array $a, array $b, array $rows): int
    {
        $cap = [];
        $all = array_sum(array_column($rows, 'days'));
        foreach (['a' => $a, 'b' => $b] as $k => $p) {
            $cap['start'][$k] = min($all, $p['total'] ?? $all);
            foreach ($rows as $r) {
                $row = $p['rows'][$r['slug']];
                $from = $k;
                if ($row['pool'] !== null) {
                    $from = "{$k}:{$row['pool']}";
                    $cap[$k][$from] = min($all, $row['poolDays']);
                }
                $cap[$from]["r:{$r['slug']}"] = $row['own'];
            }
        }
        foreach ($rows as $r) {
            $cap["r:{$r['slug']}"]['end'] = max($a['rows'][$r['slug']]['usable'], $b['rows'][$r['slug']]['usable']);
        }
        for ($flow = 0; ; $flow += $push) {
            // The next way through with room left, shortest first.
            $via = ['start' => null];
            for ($queue = ['start']; $queue && !isset($via['end']); ) {
                $at = array_shift($queue);
                foreach ($cap[$at] ?? [] as $to => $left) {
                    if ($left > 0 && !array_key_exists($to, $via)) {
                        $via[$to] = $at;
                        $queue[] = $to;
                    }
                }
            }
            if (!isset($via['end'])) {
                return $flow;
            }
            $push = PHP_INT_MAX;
            for ($to = 'end'; $via[$to] !== null; $to = $via[$to]) {
                $push = min($push, $cap[$via[$to]][$to]);
            }
            for ($to = 'end'; $via[$to] !== null; $to = $via[$to]) {
                $cap[$via[$to]][$to] -= $push;
                $cap[$to][$via[$to]] = ($cap[$to][$via[$to]] ?? 0) + $push;
            }
        }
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
