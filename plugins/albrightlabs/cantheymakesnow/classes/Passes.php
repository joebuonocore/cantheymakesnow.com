<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;

/**
 * Season passes (Epic, Ikon, Indy, Mountain Collective, and the regional ones
 * sold in the Alps, Japan, Australia, New Zealand and North America): which products
 * cover each resort, for how many days, and the blackout dates. A pass shows
 * wherever it covers a resort (countries()), so the country switch needs no list.
 *
 * (A pass's 'intro' replaces its page's first sentence, where its products cover different resorts;
 * 'untracked' names ones we have no page for; 'short' is its short name, where "Snow" alone won't do.)
 *
 * The data is curated by hand from the pass websites, one file per
 * season in data/passes/ (e.g. 2026-27.json), refreshed each spring when
 * the next season's passes go on sale and checked again in the fall.
 * Each pass and product records the page it came from and when we
 * checked it; the site always shows that date and links to the source.
 *
 * Season file (its window runs on through October when the passes include Australia's and New
 * Zealand's following winter): { season, starts, ends, passes: [ { id, name, operator,
 * url, checkedOn, products: [ { id, name, url, price, priceRisesOn,
 * onSaleUntil, onSaleNow, notes } ], variants: [string], resorts: [ {
 * slug, name, state, source, access: { productId: { days, reservations,
 * blackouts: [[start, end]], restrictions, note } } } ] } ] }. A resort's
 * slug is ours; the names of resorts on a pass that we don't track are in the pass's
 * "untracked". Prices are in the pass's own currency (USD, CAD, JPY, AUD, NZD, EUR, CHF).
 * "season" on a pass sold for the southern winter is its year ("2027"). An access entry with
 * "blackoutsUnstated" comes from a page that doesn't say whether there are blackout dates;
 * "sharedDays" on a product is one allowance across all its resorts with a day limit.
 * "offDays" (["sat", "sun"]) are weekdays it doesn't cover there, "partDay" means only part of
 * the day (afternoons, evenings); both also say so in "restrictions". "usable" ([from, to]) are
 * the only dates it works there; "minDays", the fewest days of a day-count pass that include it. "pool": its days are
 * shared with the product's other resorts of the same pool (the planner counts them once).
 */
class Passes
{
    /** Whether a pass's short name already says what it is ("Südtirol Skipass", "SunnyCard"), so "passes" after it reads twice. Not Cardrona. */
    public static function namesItself(string $name): bool
    {
        return (bool) preg_match('/pass|card(?!rona)|joker|ticket/i', $name);
    }

    /** Display order: these four, then the regional passes as the file lists them. */
    const ORDER = ['epic', 'ikon', 'indy', 'mountain-collective'];

    /** Dates are calendar days at the resorts; Eastern time decides "today" on the site. */
    const TIME_ZONE = 'America/New_York';

    protected static ?array $seasons = null;

    /** How many passes we compare besides the four in ORDER. */
    public static function regionalCount(): int
    {
        return count(array_diff(array_keys(self::current()['passes'] ?? []), self::ORDER));
    }

    /** Every season file, oldest first. */
    public static function seasons(): array
    {
        if (self::$seasons === null) {
            $seasons = [];
            foreach (glob(dirname(__DIR__) . '/data/passes/*.json') ?: [] as $file) {
                $season = json_decode((string) file_get_contents($file), true);
                if (is_array($season) && isset($season['season'], $season['passes'])) {
                    $seasons[] = self::withChecks(self::prepare($season));
                }
            }
            usort($seasons, fn ($a, $b) => strcmp($a['starts'], $b['starts']));
            self::$seasons = $seasons;
        }
        return self::$seasons;
    }

    /** Tests: use these seasons instead of the files (null goes back to the files). */
    public static function useSeasons(?array $seasons): void
    {
        self::$seasons = $seasons === null ? null : array_map([self::class, 'prepare'], $seasons);
    }

    /** Passes in display order, with each product and resort keyed by id or slug. */
    protected static function prepare(array $season): array
    {
        $passes = [];
        foreach ($season['passes'] as $pass) {
            $pass['products'] = array_column($pass['products'] ?? [], null, 'id');
            $pass['resorts'] = array_column($pass['resorts'] ?? [], null, 'slug');
            $pass['variants'] = $pass['variants'] ?? [];
            $passes[$pass['id']] = $pass;
        }
        uksort($passes, fn ($a, $b) => self::rank($a) <=> self::rank($b));
        $season['passes'] = $passes;
        return $season;
    }

    /**
     * A pass's checkedOn moves forward to the last day the weekly check
     * (PassCheck) found its published data unchanged.
     */
    protected static function withChecks(array $season): array
    {
        foreach (PassCheck::verifiedDates($season['season']) as $passId => $date) {
            if (isset($season['passes'][$passId]) && $date > ($season['passes'][$passId]['checkedOn'] ?? '')) {
                $season['passes'][$passId]['checkedOn'] = $date;
            }
        }
        return $season;
    }

    protected static function rank(string $id): int
    {
        $i = array_search($id, self::ORDER, true);
        return $i === false ? count(self::ORDER) : $i;
    }

    public static function today(?Carbon $now = null): string
    {
        return ($now ?? Carbon::now())->copy()->setTimezone(self::TIME_ZONE)->toDateString();
    }

    /**
     * The season people ski on now: the one whose dates include today, else
     * the next to start, else the latest. Null when there are no files.
     */
    public static function current(?Carbon $now = null): ?array
    {
        $today = self::today($now);
        $seasons = self::seasons();
        foreach ($seasons as $season) {
            if ($season['starts'] <= $today && $today <= $season['ends']) {
                return $season;
            }
        }
        foreach ($seasons as $season) {
            if ($season['starts'] > $today) {
                return $season;
            }
        }
        return $seasons ? end($seasons) : null;
    }

    /** "2026–27", or "2027" for a pass sold for the southern winter and at an Australian or New Zealand resort. */
    public static function seasonText(?array $season, ?string $state = null, ?array $pass = null): ?string
    {
        if (!$season) {
            return null;
        }
        $south = $state && in_array(\AlbrightLabs\CanTheyMakeSnow\Models\Resort::countryOf($state), ['AU', 'NZ'], true);
        return $pass['season'] ?? ($south ? '20' . substr($season['season'], -2) : str_replace('-', '–', $season['season']));
    }

    /** The newest season with a product on sale now, for prices (null when none is on sale). */
    public static function onSale(?Carbon $now = null): ?array
    {
        foreach (array_reverse(self::seasons()) as $season) {
            foreach ($season['passes'] as $pass) {
                foreach ($pass['products'] as $product) {
                    if (self::isOnSale($product, $now)) {
                        return $season;
                    }
                }
            }
        }
        return null;
    }

    /** On sale when we checked, and its published last day (if any) hasn't passed. */
    public static function isOnSale(array $product, ?Carbon $now = null): bool
    {
        return !empty($product['onSaleNow']) && (empty($product['onSaleUntil']) || $product['onSaleUntil'] >= self::today($now));
    }

    /**
     * The price to show for a product: the on-sale price while it's on sale, else the last
     * price listed this season (lastPrice, researched and sourced). For day-count products
     * (Epic Day Pass) with prices by number of days, $days picks the right one.
     * Returns ['amount', 'currency', 'kind' (sale|last), 'from' (a starting price, not the
     * price for $days), 'floor' (an earlier official price: the final one was higher),
     * 'until' (sale end), 'asOf' (when last listed), 'source'], or null.
     */
    public static function displayPrice(array $product, ?int $days = null, ?Carbon $now = null): ?array
    {
        $onSale = self::isOnSale($product, $now) && !empty($product['price']['adult']);
        $price = $onSale ? $product['price'] : ($product['lastPrice'] ?? null);
        if (empty($price['adult'])) {
            return null;
        }
        $amount = (float) $price['adult'];
        $from = !empty($price['from']);
        if ($days !== null && !empty($price['byDays'])) {
            $counts = array_map('intval', array_keys($price['byDays']));
            $n = min(max($days, 1), max($counts));
            if (isset($price['byDays'][(string) $n])) {
                $amount = (float) $price['byDays'][(string) $n];
                $from = false;
            }
        }
        return [
            'amount' => $amount,
            'currency' => $price['currency'] ?? 'USD',
            'kind' => $onSale ? 'sale' : 'last',
            'from' => $from,
            'floor' => !$onSale && !empty($price['floor']),
            'until' => $onSale ? ($product['onSaleUntil'] ?? null) : null,
            'asOf' => $onSale ? null : ($price['asOf'] ?? null),
            'source' => $onSale ? ($product['url'] ?? null) : ($price['source'] ?? null),
        ];
    }

    public static function pass(string $id, ?array $season = null): ?array
    {
        $season = $season ?? self::current();
        return $season['passes'][$id] ?? null;
    }

    /** The countries whose resorts a pass covers, or one of its products, as the country switch has them ("us jp"). */
    public static function countries(array $pass, ?string $product = null): string
    {
        $resorts = array_filter($pass['resorts'] ?? [], fn ($r) => $product === null || isset($r['access'][$product]));
        $codes = array_unique(array_map(fn ($r) => strtolower(\AlbrightLabs\CanTheyMakeSnow\Models\Resort::countryOf($r['state'] ?? null)), array_values($resorts)));
        return implode(' ', array_values(array_intersect(['us', 'ca', 'at', 'ch', 'fr', 'it', 'jp', 'au', 'nz'], $codes)));
    }

    /**
     * Every product of this season for a "your pass" picker, grouped by
     * pass in display order: [ ['id', 'name' (family, "Ikon"), 'in' (countries()),
     * 'products' => [ ['id', 'name'] ] ] ].
     */
    public static function choices(?Carbon $now = null): array
    {
        $out = [];
        foreach (self::current($now)['passes'] ?? [] as $pass) {
            $out[] = [
                'id' => $pass['id'],
                'name' => $pass['short'] ?? preg_replace('/ Pass$/', '', $pass['name']),
                'in' => self::countries($pass),
                'products' => array_values(array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name']], $pass['products'])),
            ];
        }
        return $out;
    }

    /** A product and its pass by product id this season: ['pass' => pass, 'product' => product], or null. */
    public static function product(?string $productId, ?Carbon $now = null): ?array
    {
        foreach (self::current($now)['passes'] ?? [] as $pass) {
            if ($productId !== null && isset($pass['products'][$productId])) {
                return ['pass' => $pass, 'product' => $pass['products'][$productId]];
            }
        }
        return null;
    }

    /** Slug => blackout ranges for every resort a product covers. */
    public static function productAccess(string $productId, ?Carbon $now = null): array
    {
        $found = self::product($productId, $now);
        $out = [];
        foreach ($found['pass']['resorts'] ?? [] as $slug => $resort) {
            if (isset($resort['access'][$productId])) {
                $out[$slug] = $resort['access'][$productId]['blackouts'] ?? [];
            }
        }
        return $out;
    }

    /** The most passes a visitor can save ("your passes"). */
    const MAX_SAVED = 4;

    /**
     * A comma list of product ids from a query (?pass=ikon,indy-base): the
     * ones this season has, without repeats, at most MAX_SAVED, in order.
     */
    public static function parseProducts($csv, ?Carbon $now = null): array
    {
        $ids = [];
        foreach (explode(',', is_string($csv) ? $csv : '') as $id) {
            $id = trim($id);
            if ($id !== '' && preg_match('/^[a-z0-9-]{1,60}$/', $id) && !in_array($id, $ids, true) && self::product($id, $now)) {
                $ids[] = $id;
            }
        }
        return array_slice($ids, 0, self::MAX_SAVED);
    }

    /**
     * Several products together (a visitor's passes): slug => ['products' =>
     * the ids covering that resort, 'blackouts' => the ranges when every one
     * of them is blacked out or not valid there, 'notValid' => the dates among
     * them that no blackout is behind (a midweek pass's weekends)]. One covering
     * product with no blackouts leaves none, since that pass still gets you in.
     */
    public static function combinedAccess(array $productIds, ?Carbon $now = null): array
    {
        $covering = [];
        // The weekdays a midweek pass leaves out count too, as far ahead as our forecasts go.
        $today = self::today($now);
        $ahead = Carbon::parse($today)->addDays(21)->toDateString();
        foreach ($productIds as $id) {
            $resorts = self::product($id, $now)['pass']['resorts'] ?? [];
            foreach (self::productAccess($id, $now) as $slug => $ranges) {
                $covering[$slug][$id] = array_merge($ranges, array_map(fn ($d) => [$d, $d, 1], self::offDates($resorts[$slug]['access'][$id], $today, $ahead)));
            }
        }
        $out = [];
        foreach ($covering as $slug => $byProduct) {
            $days = null;
            foreach ($byProduct as $ranges) {
                $set = [];
                foreach ($ranges as $r) {
                    for ($d = Carbon::parse($r[0]); $d->lte(Carbon::parse($r[1])); $d->addDay()) {
                        // True when it's only a day the pass isn't valid.
                        $set[$d->toDateString()] = ($set[$d->toDateString()] ?? true) && !empty($r[2]);
                    }
                }
                $days = $days === null ? $set : array_combine($both = array_keys(array_intersect_key($days, $set)), array_map(fn ($d) => $days[$d] && $set[$d], $both));
            }
            $out[$slug] = ['products' => array_keys($byProduct), 'blackouts' => self::packDays(array_keys($days ?? [])), 'notValid' => array_keys(array_filter($days ?? []))];
        }
        return $out;
    }

    /** The dates (Y-m-d) from one day to another an access entry doesn't cover: weekdays ("offDays"), outside its "usable" dates, or (with $state) out of season there. */
    public static function offDates(array $access, string $from, string $to, ?string $state = null): array
    {
        $out = [];
        [$first, $last] = $access['usable'] ?? [null, null];
        // Winter there: June to October in the south, October to June in the north.
        $south = Hemisphere::southern($state);
        $summer = fn (Carbon $d) => $state !== null && ($south ? $d->month < 6 || $d->month > 10 : $d->month >= 7 && $d->month <= 9);
        if (!empty($access['offDays']) || $first || $state !== null) {
            for ($d = Carbon::parse($from); $d->toDateString() <= $to; $d->addDay()) {
                $date = $d->toDateString();
                if (in_array(NightSkiing::DAYS[$d->dayOfWeek], $access['offDays'] ?? [], true) || ($first && ($date < $first || $date > $last)) || $summer($d)) {
                    $out[] = $date;
                }
            }
        }
        return $out;
    }

    /** Dates (Y-m-d) packed into [from, to] ranges of consecutive days. */
    public static function packDays(array $dates): array
    {
        sort($dates);
        $ranges = [];
        foreach ($dates as $date) {
            $last = count($ranges) - 1;
            if ($last >= 0 && Carbon::parse($ranges[$last][1])->addDay()->toDateString() === $date) {
                $ranges[$last][1] = $date;
            } else {
                $ranges[] = [$date, $date];
            }
        }
        return $ranges;
    }

    /** Slugs of the resorts a pass covers (any of its products). */
    public static function resortSlugs(string $passId, ?array $season = null): array
    {
        return array_keys(self::pass($passId, $season)['resorts'] ?? []);
    }

    /**
     * The passes covering a resort, in display order: [ ['pass' => pass
     * (without its resort list), 'products' => [ ['product' => product,
     * 'access' => access + days label, blackout labels] ] ] ].
     */
    public static function forResort(string $slug, ?Carbon $now = null, ?array $season = null): array
    {
        $season = $season ?? self::current($now);
        $today = self::today($now);
        $out = [];
        foreach ($season['passes'] ?? [] as $pass) {
            $resort = $pass['resorts'][$slug] ?? null;
            if (!$resort) {
                continue;
            }
            $products = [];
            foreach ($pass['products'] as $id => $product) {
                if (isset($resort['access'][$id])) {
                    $products[] = ['product' => $product, 'access' => self::describe($resort['access'][$id], $today)];
                }
            }
            if ($products) {
                $out[] = ['pass' => array_diff_key($pass, ['resorts' => 1]), 'products' => $products, 'source' => $resort['source'] ?? $pass['url']];
            }
        }
        return $out;
    }

    /** True when a product's blackout dates at a resort include this date (Y-m-d). */
    public static function blackedOut(string $productId, string $slug, string $date, ?array $season = null): bool
    {
        $season = $season ?? self::current();
        foreach ($season['passes'] ?? [] as $pass) {
            $access = $pass['resorts'][$slug]['access'][$productId] ?? null;
            foreach ($access['blackouts'] ?? [] as [$start, $end]) {
                if ($start <= $date && $date <= $end) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * A resort's blackout dates still to come (or under way) this season,
     * across every product: [ ['product' => name, 'range' => [start, end],
     * 'label' => 'Dec 26–31', 'now' => bool] ], soonest first.
     */
    public static function upcomingBlackouts(string $slug, ?Carbon $now = null, ?array $season = null): array
    {
        $today = self::today($now);
        $out = [];
        foreach (self::forResort($slug, $now, $season) as $entry) {
            foreach ($entry['products'] as $p) {
                foreach ($p['access']['blackouts'] as $range) {
                    if ($range[1] >= $today) {
                        $out[] = ['product' => $p['product']['name'], 'range' => $range, 'label' => self::rangeLabel($range), 'now' => $range[0] <= $today];
                    }
                }
            }
        }
        usort($out, fn ($a, $b) => strcmp($a['range'][0], $b['range'][0]) ?: strcmp($a['product'], $b['product']));
        return $out;
    }

    /**
     * An access entry with labels for the page: 'daysLabel' ('Unlimited',
     * '7 days'); 'upcoming', the blackout dates still to come as display
     * chunks (runs of weekends shortened, see chunks()), each with 'now' and
     * 'next'; 'hadBlackouts' for a product whose dates have all passed; and 'unstated' when
     * the pass's website doesn't say whether there are any.
     */
    public static function describe(array $access, string $today): array
    {
        $days = $access['days'] ?? null;
        // daysText, when the file has it, says it better ("1 to 7 days", chosen at purchase).
        $access['daysLabel'] = $access['daysText'] ?? ($days === 'unlimited' ? 'Unlimited' : (is_numeric($days) ? $days . ' ' . ((int) $days === 1 ? 'day' : 'days') : null));
        $ranges = $access['blackouts'] ?? [];
        usort($ranges, fn ($a, $b) => strcmp($a[0], $b[0]));
        $access['blackouts'] = $ranges;
        $access['upcoming'] = self::chunks(array_values(array_filter($ranges, fn ($r) => $r[1] >= $today)), $today);
        $access['hadBlackouts'] = (bool) $ranges;
        $access['unstated'] = !$ranges && !empty($access['blackoutsUnstated']);
        return $access;
    }

    /**
     * Blackout ranges as display chunks: ['label', 'from', 'to', 'now',
     * 'next']. Three or more weekends in a row (each starting on a Saturday,
     * a week apart) become one chunk, "weekends Jan 9–Mar 7 (plus Jan 18 and
     * Feb 15)", naming any extra days; likewise "Saturdays …".
     */
    public static function chunks(array $ranges, ?string $today = null): array
    {
        $day = fn ($d) => Carbon::parse($d);
        $weekendish = function ($r) use ($day) {
            $a = $day($r[0]);
            return $a->isSaturday() && $a->diffInDays($day($r[1])) <= 2;
        };
        $out = [];
        $n = count($ranges);
        for ($i = 0; $i < $n; $i++) {
            $j = $i;
            if ($weekendish($ranges[$i])) {
                while ($j + 1 < $n && $weekendish($ranges[$j + 1]) && $day($ranges[$j][0])->diffInDays($day($ranges[$j + 1][0])) == 7) {
                    $j++;
                }
            }
            if ($j - $i >= 2) {
                $run = array_slice($ranges, $i, $j - $i + 1);
                $saturdays = !array_filter($run, fn ($r) => $r[0] !== $r[1]);
                $extras = [];
                foreach ($run as $r) {
                    for ($d = $day($r[0]); $d->lte($day($r[1])); $d->addDay()) {
                        if (!$d->isSaturday() && !($d->isSunday() && !$saturdays)) {
                            $extras[] = $d->format('M j');
                        }
                    }
                }
                $main = ($saturdays ? 'Saturdays ' : 'weekends ') . self::rangeLabel([$run[0][0], end($run)[1]]);
                $extra = $extras ? '(plus ' . self::listText($extras, ', ') . ')' : null;
                $chunk = ['label' => $main . ($extra ? ' ' . $extra : ''), 'main' => $main, 'extra' => $extra, 'from' => $run[0][0], 'to' => end($run)[1], 'ranges' => $run];
                $i = $j;
            } else {
                $chunk = ['label' => self::rangeLabel($ranges[$i]), 'main' => self::rangeLabel($ranges[$i]), 'extra' => null, 'from' => $ranges[$i][0], 'to' => $ranges[$i][1], 'ranges' => [$ranges[$i]]];
            }
            $chunk['now'] = $today !== null && (bool) array_filter($chunk['ranges'], fn ($r) => $r[0] <= $today && $today <= $r[1]);
            $chunk['next'] = !$out;
            unset($chunk['ranges']);
            $out[] = $chunk;
        }
        return $out;
    }

    /**
     * The window a season strip shows: Nov 1 to Apr 30 of the season
     * ("2026-27" → 2026-11-01 to 2027-04-30), when nearly every blackout falls; or Jun 1 to
     * Oct 31 when every date is in the southern winter that follows ($dates: Y-m-d).
     */
    public static function stripWindow(array $season, array $dates = []): array
    {
        $year = (int) substr($season['season'], 0, 4);
        if ($dates && min($dates) >= sprintf('%d-06-01', $year + 1)) {
            return [sprintf('%d-06-01', $year + 1), sprintf('%d-10-31', $year + 1)];
        }
        return [sprintf('%d-11-01', $year), sprintf('%d-04-30', $year + 1)];
    }

    /**
     * A season strip for a set of blackout ranges: each range as a segment
     * placed in % of the window (left, width) with its label and whether
     * it's past; the month ticks; and where today falls (null outside the
     * window). With $weights (date => 0..1, for a whole product) segments
     * are runs of days with the same share of resorts blacked out.
     */
    public static function strip(array $ranges, array $season, ?string $today = null, ?array $weights = null, ?int $of = null): array
    {
        [$from, $to] = self::stripWindow($season, $weights !== null ? array_keys($weights) : array_column($ranges, 0));
        $start = Carbon::parse($from);
        $days = $start->diffInDays(Carbon::parse($to)) + 1;
        $pos = fn (string $date) => round(max(0, min($days, $start->diffInDays(Carbon::parse($date), false))) / $days * 100, 3);
        $segments = [];
        if ($weights !== null) {
            ksort($weights);
            $run = null;
            foreach ($weights as $date => $w) {
                if ($date < $from || $date > $to) {
                    continue;
                }
                $w = round($w, 4);
                if ($run && $run['w'] === $w && Carbon::parse($run['to'])->addDay()->toDateString() === $date) {
                    $run['to'] = $date;
                    continue;
                }
                if ($run) {
                    $segments[] = $run;
                }
                $run = ['from' => $date, 'to' => $date, 'w' => $w];
            }
            if ($run) {
                $segments[] = $run;
            }
            $segments = array_map(fn ($r) => ['range' => [$r['from'], $r['to']], 'weight' => $r['w']], $segments);
        } else {
            $segments = array_map(fn ($r) => ['range' => $r, 'weight' => 1.0], $ranges);
        }
        $out = [];
        foreach ($segments as $seg) {
            [$a, $b] = $seg['range'];
            if ($b < $from || $a > $to) {
                continue;
            }
            $left = $pos($a);
            $out[] = [
                'left' => $left,
                'width' => max(0.6, round($pos(Carbon::parse($b)->addDay()->toDateString()) - $left, 3)),
                'label' => self::rangeLabel([$a, $b]),
                'past' => $today !== null && $b < $today,
                'weight' => round($seg['weight'], 2),
                // How many of the product's resorts (weighted strips), for the hover tip.
                'note' => $weights !== null && $of ? (($n = (int) round($seg['weight'] * $of)) >= $of ? "at all {$of} resorts" : "at {$n} of {$of} resorts") : null,
            ];
        }
        $months = [];
        for ($m = $start->copy(); $m->lte(Carbon::parse($to)); $m->addMonth()) {
            $months[] = ['label' => $m->format('M'), 'left' => $pos($m->toDateString())];
        }
        return [
            // The window (first day, number of days), so the hover tip can name the day under the pointer.
            'from' => $from,
            'days' => $days,
            'segments' => $out,
            'months' => $months,
            'today' => $today !== null && $today >= $from && $today <= $to ? $pos($today) : null,
            // For screen readers and the tooltip.
            'label' => $out ? 'Blackout dates: ' . self::listText(array_column($out, 'label'), ', ') : 'No blackout dates',
        ];
    }

    /** A product's season strip, each day shaded by the share of its resorts blacked out. */
    public static function productStrip(string $productId, ?Carbon $now = null): ?array
    {
        $season = self::current($now);
        return $season ? self::strip([], $season, self::today($now), self::productWeights($productId, $now), count(self::productAccess($productId, $now))) : null;
    }

    /**
     * Date => share of a product's resorts blacked out that day (0..1), for
     * a product-wide strip; only days with any blackout.
     */
    public static function productWeights(string $productId, ?Carbon $now = null): array
    {
        $access = self::productAccess($productId, $now);
        $total = count($access);
        $counts = [];
        foreach ($access as $ranges) {
            $seen = [];
            foreach ($ranges as [$a, $b]) {
                for ($d = Carbon::parse($a); $d->lte(Carbon::parse($b)); $d->addDay()) {
                    $seen[$d->toDateString()] = true;
                }
            }
            foreach (array_keys($seen) as $date) {
                $counts[$date] = ($counts[$date] ?? 0) + 1;
            }
        }
        return $total ? array_map(fn ($c) => (float) ($c / $total), $counts) : [];
    }

    /** "Dec 26–31", "Dec 30–Jan 2", or "Feb 14" for one day. */
    public static function rangeLabel(array $range): string
    {
        $a = Carbon::parse($range[0]);
        $b = Carbon::parse($range[1]);
        if ($a->isSameDay($b)) {
            return $a->format('M j');
        }
        return $a->format('M j') . '–' . ($a->month === $b->month ? $b->format('j') : $b->format('M j'));
    }

    /** "Dec 26–31, Jan 16–17 and Feb 13–14" (weekend runs shortened, as on the page). */
    public static function rangesText(array $ranges): string
    {
        usort($ranges, fn ($a, $b) => strcmp($a[0], $b[0]));
        return self::listText(array_column(self::chunks($ranges), 'label'), ', ');
    }

    /**
     * One plain sentence for a resort's quick answers (and the FAQ data):
     * which passes include it this season, days and blackout dates. Null
     * when there's no pass data at all.
     */
    public static function sentence(string $slug, string $name, ?Carbon $now = null, ?string $state = null): ?string
    {
        $season = self::current($now);
        if (!$season) {
            return null;
        }
        $entries = self::forResort($slug, $now, $season);
        $label = self::seasonText($season, $state);
        if (!$entries) {
            return "For the {$label} season, {$name} isn't on any of the season passes we compare (Epic, Ikon, Indy, Mountain Collective and regional passes).";
        }
        $parts = [];
        foreach ($entries as $entry) {
            foreach ($entry['products'] as $p) {
                $a = $p['access'];
                $bits = array_values(array_filter([
                    $a['daysLabel'] ? strtolower($a['daysLabel']) . ($a['daysLabel'] === 'Unlimited' ? ' days' : '') : null,
                    !empty($a['restrictions']) ? preg_replace_callback('/^(?:At|Collect|Consecutive|Daytime|Exchange|From|Midweek|Night|No|Not|Only|Physical|Semi-private|Skiers|Surcharge|Swap|The|Valid)\b/', fn ($m) => lcfirst($m[0]), rtrim($a['restrictions'], '.')) : null,
                    $a['blackouts'] ? 'blackout dates ' . self::rangesText($a['blackouts']) : ($a['unstated'] ? null : 'no blackout dates'),
                    !empty($a['reservations']) ? 'reservations required' : null,
                ]));
                $parts[] = 'the ' . $p['product']['name'] . ' (' . implode('; ', $bits) . ')';
            }
        }
        return "For the {$label} season, {$name} is on " . self::listText($parts, ', ') . '. Check the pass websites before you buy; we last checked them on '
            . Carbon::parse(min(array_map(fn ($e) => $e['pass']['checkedOn'], $entries)))->format('M j, Y') . '.';
    }

    /** "a, b and c" (or with another separator: "a; b and c"). */
    protected static function listText(array $items, string $separator): string
    {
        $last = array_pop($items);
        return $items ? implode($separator, $items) . ' and ' . $last : (string) $last;
    }
}
