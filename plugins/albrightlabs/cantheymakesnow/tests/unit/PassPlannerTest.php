<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\PassPlanner;

require_once __DIR__ . '/../../classes/Passes.php';
require_once __DIR__ . '/../../classes/PassPlanner.php';

class PassPlannerTest extends TestCase
{
    private Carbon $now;

    protected function setUp(): void
    {
        $this->now = Carbon::parse('2026-12-20 12:00', 'America/New_York');
        $price = fn ($usd, $extra = []) => ['adult' => $usd, 'currency' => 'USD', 'from' => false, 'asOf' => '2026-12-01', 'source' => 'https://example.com'] + $extra;
        $access = fn ($days, $blackouts = [], $reservations = false) => ['days' => $days, 'blackouts' => $blackouts, 'reservations' => $reservations, 'restrictions' => null, 'note' => null];
        Passes::useSeasons([[
            'season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-06-30',
            'passes' => [
                ['id' => 'big', 'name' => 'Big Pass', 'operator' => 'Big Co', 'url' => 'https://example.com/big', 'checkedOn' => '2026-12-18',
                    'products' => [
                        ['id' => 'big-full', 'name' => 'Big Full', 'url' => 'https://example.com/full', 'lastPrice' => $price(1500)],
                        ['id' => 'big-base', 'name' => 'Big Base', 'url' => 'https://example.com/base', 'lastPrice' => $price(1000)],
                        ['id' => 'big-session', 'name' => 'Big Session 2-Day', 'url' => 'https://example.com/s', 'totalDays' => 2, 'lastPrice' => $price(300)],
                    ],
                    'resorts' => [
                        ['slug' => 'alpha', 'name' => 'Alpha', 'state' => 'VT', 'source' => 'x', 'access' => [
                            'big-full' => $access('unlimited'), 'big-base' => $access('unlimited', [['2026-12-26', '2026-12-31']]), 'big-session' => $access(2)]],
                        ['slug' => 'bravo', 'name' => 'Bravo', 'state' => 'VT', 'source' => 'x', 'access' => [
                            'big-full' => $access(7, [], true), 'big-base' => $access(5), 'big-session' => $access(2)]],
                    ]],
                ['id' => 'small', 'name' => 'Small Pass', 'operator' => 'Small Co', 'url' => 'https://example.com/small', 'checkedOn' => '2026-12-18',
                    'products' => [
                        ['id' => 'small', 'name' => 'Small', 'url' => 'https://example.com/small', 'lastPrice' => $price(400)],
                        ['id' => 'small-day', 'name' => 'Small Day', 'url' => 'https://example.com/day', 'totalDays' => 7,
                            'lastPrice' => $price(100, ['from' => true, 'byDays' => ['1' => 100, '2' => 190, '3' => 270]])],
                    ],
                    'resorts' => [
                        ['slug' => 'charlie', 'name' => 'Charlie', 'state' => 'NH', 'source' => 'x', 'access' => ['small' => $access(2), 'small-day' => $access(7)]],
                    ]],
            ],
        ]]);
    }

    protected function tearDown(): void
    {
        Passes::useSeasons(null);
    }

    private function rows(string $plan): array
    {
        return array_map(fn ($r) => $r + ['name' => ucfirst($r['slug']), 'state' => 'VT', 'url' => '/resorts/' . $r['slug']], PassPlanner::parse($plan));
    }

    public function testPricesCompareOnlyInTheirOwnCurrency()
    {
        $product = fn (string $id, float $adult, string $currency) => ['id' => $id, 'name' => ucfirst($id), 'url' => 'https://example.com/' . $id, 'lastPrice' => ['adult' => $adult, 'currency' => $currency, 'from' => false, 'asOf' => '2026-12-01', 'source' => 'https://example.com']];
        $pass = fn (array $product, array $slugs) => ['id' => $product['id'], 'name' => $product['name'], 'operator' => 'x', 'url' => 'https://example.com', 'checkedOn' => '2026-12-27', 'products' => [$product],
            'resorts' => array_map(fn ($s) => ['slug' => $s, 'name' => $s, 'state' => 'NA', 'source' => 'x', 'access' => [$product['id'] => ['days' => 'unlimited', 'blackouts' => []]]], $slugs)];
        $season = ['season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-06-30'];
        $rows = array_map(fn ($r) => ['state' => 'NA'] + $r, $this->rows('yama:3,kawa:2'));
        // ¥77,800 isn't "more" than $1,500: the yen pass, sold there, comes first.
        Passes::useSeasons([$season + ['passes' => [$pass($product('world', 1500, 'USD'), ['yama', 'kawa']), $pass($product('valley', 77800, 'JPY'), ['yama', 'kawa'])]]]);
        $plan = PassPlanner::evaluate($rows, $this->now);
        $this->assertSame(['valley', 'world'], array_column($plan['results'], 'id'));
        $this->assertSame([2, 'JPY', 'JPY'], [$plan['currencies'], PassPlanner::homeCurrency($rows), $plan['results'][0]['price']['currency']]);
        // The same in the Alps: euros, or francs in Switzerland; the US and Canada stay in dollars.
        $this->assertSame(['EUR', 'EUR', 'EUR', 'CHF', 'USD', 'USD'], array_map(fn ($s) => PassPlanner::homeCurrency([['state' => $s, 'days' => 5]]), ['AT-7', 'FR-73', 'IT-BZ', 'CH-VS', 'BC', 'VT']));
        // Two passes together: both in yen, never a yen price added to a dollar one.
        Passes::useSeasons([$season + ['passes' => [$pass($product('one', 40000, 'JPY'), ['yama']), $pass($product('two', 30000, 'JPY'), ['kawa']), $pass($product('three', 100, 'USD'), ['kawa'])]]]);
        $pair = PassPlanner::evaluate($rows, $this->now)['pair'];
        $this->assertSame([['one', 'two'], 70000.0, 'JPY'], [array_column($pair['products'], 'id'), $pair['cost'], $pair['currency']]);
    }

    public function testAfternoonAndMidweekPassesAreNeverTheCheapestForWholeDays()
    {
        $product = fn (string $id, float $adult) => ['id' => $id, 'name' => $id, 'url' => 'x', 'lastPrice' => ['adult' => $adult, 'currency' => 'USD', 'from' => false, 'asOf' => '2026-12-01', 'source' => 'x']];
        $access = fn (array $more = []) => ['days' => 'unlimited', 'blackouts' => []] + $more;
        Passes::useSeasons([['season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-06-30', 'passes' => [['id' => 'p', 'name' => 'P', 'operator' => 'P', 'url' => 'x', 'checkedOn' => '2026-12-27',
            'products' => [$product('whole', 900), $product('afternoon', 300), $product('midweek', 500)],
            'resorts' => [['slug' => 'alpha', 'name' => 'Alpha', 'state' => 'VT', 'source' => 'x', 'access' => ['whole' => $access(),
                'afternoon' => $access(['partDay' => true, 'restrictions' => 'From noon']), 'midweek' => $access(['offDays' => ['sat', 'sun'], 'restrictions' => 'Monday to Friday'])]]]]]]]);
        $by = fn (string $plan) => array_map(fn ($r) => [$r['id'], $r['covered'], $r['limited']], PassPlanner::evaluate($this->rows($plan), $this->now)['results']);
        // No dates: each covers the days, but only the whole-day pass can lead.
        $this->assertSame([['whole', 3, false], ['afternoon', 3, true], ['midweek', 3, true]], $by('alpha:3'));
        // Friday to Sunday: the midweek pass covers Friday, and says why not the rest.
        $this->assertSame([['whole', 3, false], ['afternoon', 3, true], ['midweek', 1, false]], $by('alpha:3@2027-01-08..2027-01-10'));
        $rows = PassPlanner::evaluate($this->rows('alpha:3@2027-01-08..2027-01-10'), $this->now)['results'];
        $this->assertSame('Jan 9–10', $rows[2]['rows']['alpha']['notValid']);
        // Tuesday to Thursday: it covers them all, at the best price.
        $this->assertSame('midweek', $by('alpha:3@2027-01-05..2027-01-07')[0][0]);
    }

    public function testAPairNeverCountsMoreThanAProductsDayTotal()
    {
        // Session: 2 days in all at Alpha and Bravo; the other pass has only Charlie.
        $product = fn (string $id, array $more = []) => ['id' => $id, 'name' => $id, 'url' => 'x', 'lastPrice' => ['adult' => 100, 'currency' => 'USD', 'from' => false, 'asOf' => '2026-12-01', 'source' => 'x']] + $more;
        $resort = fn (string $slug, string $id) => ['slug' => $slug, 'name' => $slug, 'state' => 'VT', 'source' => 'x', 'access' => [$id => ['days' => 2, 'blackouts' => []]]];
        $pass = fn (array $product, array $resorts) => ['id' => $product['id'], 'name' => $product['id'], 'operator' => 'x', 'url' => 'x', 'checkedOn' => '2026-12-27', 'products' => [$product], 'resorts' => $resorts];
        Passes::useSeasons([['season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-06-30', 'passes' => [
            $pass($product('session', ['totalDays' => 2]), [$resort('alpha', 'session'), $resort('bravo', 'session')]),
            $pass($product('other'), [$resort('charlie', 'other')]),
        ]]]);
        $this->assertNull(PassPlanner::evaluate($this->rows('alpha:2,bravo:2,charlie:1'), $this->now)['pair'], '3 of 5 days');
        $this->assertNotNull(PassPlanner::evaluate($this->rows('alpha:2,charlie:1'), $this->now)['pair'], 'All 3 days');
    }

    public function testDaysSharedAcrossResortsCountOnce()
    {
        // 4 days in all at Alpha and Bravo, unlimited at Charlie (Power Pass Core).
        $access = fn ($days) => ['core' => ['days' => $days, 'blackouts' => [], 'blackoutsUnstated' => true]];
        Passes::useSeasons([['season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-06-30', 'passes' => [['id' => 'p', 'name' => 'P', 'operator' => 'P', 'url' => 'x', 'checkedOn' => '2026-12-27',
            'products' => [['id' => 'core', 'name' => 'Core', 'url' => 'x', 'sharedDays' => 4]],
            'resorts' => [['slug' => 'alpha', 'name' => 'A', 'state' => 'CO', 'access' => $access(4)], ['slug' => 'bravo', 'name' => 'B', 'state' => 'CO', 'access' => $access(4)], ['slug' => 'charlie', 'name' => 'C', 'state' => 'CO', 'access' => $access('unlimited')]]]]]]);
        $core = PassPlanner::evaluate($this->rows('alpha:3@2026-12-27..2026-12-29,bravo:3,charlie:5'), $this->now)['results'][0];
        $this->assertSame([9, 3, 1, 5], [$core['covered'], $core['rows']['alpha']['covered'], $core['rows']['bravo']['covered'], $core['rows']['charlie']['covered']]);
        $this->assertSame(["It isn't clear from its website whether it has blackout dates", '4 days in total across its resorts with a day limit'], $core['caveats']);
    }

    public function testParsesThePlanAndDropsBadParts()
    {
        $rows = PassPlanner::parse('alpha:3@2026-12-27..2026-12-29,bravo:2,bad slug:3,alpha:9,charlie:0,delta:4@2026-02-30..2026-03-01,echo:2@2027-08-01..2027-08-02');
        $this->assertSame([
            ['slug' => 'alpha', 'days' => 3, 'from' => '2026-12-27', 'to' => '2026-12-29'],
            ['slug' => 'bravo', 'days' => 2, 'from' => null, 'to' => null],
            ['slug' => 'delta', 'days' => 4, 'from' => null, 'to' => null],
            ['slug' => 'echo', 'days' => 2, 'from' => null, 'to' => null],
        ], $rows, 'Days come from the dates; invalid or out-of-season dates are dropped; one row per resort');
        $this->assertSame('alpha:3@2026-12-27..2026-12-29,bravo:2', PassPlanner::serialize(array_slice($rows, 0, 2)));
    }

    public function testTheFormBecomesAShortPlan()
    {
        $plan = PassPlanner::fromForm(['r' => ['alpha', 'bravo', 'charlie'], 'd' => ['4', '2', '3'], 'f' => ['2026-12-27', '', ''], 't' => ['', '', ''], 'remove' => 'bravo', 'add' => 'delta', 'add_days' => '5']);
        $this->assertSame('alpha:4@2026-12-27..2026-12-30,charlie:3,delta:5', $plan);
    }

    public function testDayLimitsBlackoutsAndRanking()
    {
        // 3 holiday days at Alpha (blacked out on Big Base) and 6 at Bravo (5-day limit on Big Base).
        $plan = PassPlanner::evaluate($this->rows('alpha:3@2026-12-27..2026-12-29,bravo:6'), $this->now);
        $this->assertSame(9, $plan['plannedDays']);
        $this->assertSame(9, $plan['coverableDays']);
        $byId = array_column($plan['results'], null, 'id');

        $this->assertSame('big-full', $plan['results'][0]['id'], 'The only product covering every day comes first');
        $this->assertTrue($byId['big-full']['coversAll']);
        $this->assertSame(167.0, $byId['big-full']['perDay'], '$1,500 over 9 days');
        $this->assertSame(['Reservations needed at some resorts'], $byId['big-full']['caveats']);

        $base = $byId['big-base'];
        $this->assertFalse($base['coversAll']);
        $this->assertSame(5, $base['covered'], 'Alpha blacked out all 3 days; Bravo capped at 5 of 6');
        $this->assertSame('Dec 27–29', $base['rows']['alpha']['blackedOut']);
        $this->assertSame(5, $base['rows']['bravo']['limit']);

        $session = $byId['big-session'];
        $this->assertSame(2, $session['covered'], 'A 2-day product covers 2 days in total');
        $this->assertSame(['2 days in total across its resorts'], $session['caveats']);
    }

    public function testThePriceForDayCountProductsAndPairs()
    {
        // Charlie is on Small only; Alpha only on Big: no one product covers both, a pair does.
        $plan = PassPlanner::evaluate($this->rows('alpha:2,charlie:3'), $this->now);
        $byId = array_column($plan['results'], null, 'id');
        $this->assertSame(270.0, $byId['small-day']['price']['amount'], 'Small Day priced for the 3 days it covers');
        $this->assertFalse($byId['small-day']['price']['from']);
        $this->assertSame(2, $byId['small']['covered'], 'Small: 2 days at Charlie');
        $this->assertNotNull($plan['pair']);
        $pair = array_column($plan['pair']['products'], 'id');
        sort($pair);
        $this->assertSame(['big-session', 'small-day'], $pair, 'The cheapest pair covering all 5 days');
        $this->assertSame(570.0, $plan['pair']['cost']);
    }

    public function testDisplayPriceIsTheSalePriceWhileOnSale()
    {
        $product = ['url' => 'https://example.com', 'onSaleNow' => true, 'onSaleUntil' => '2027-01-05', 'price' => ['adult' => 999, 'currency' => 'USD'],
            'lastPrice' => ['adult' => 1100, 'currency' => 'USD', 'asOf' => '2026-12-01']];
        $price = Passes::displayPrice($product, null, $this->now);
        $this->assertSame(['sale', 999.0, '2027-01-05'], [$price['kind'], $price['amount'], $price['until']]);
        $product['onSaleUntil'] = '2026-12-19';
        $price = Passes::displayPrice($product, null, $this->now);
        $this->assertSame(['last', 1100.0, '2026-12-01'], [$price['kind'], $price['amount'], $price['asOf']]);
        $this->assertNull(Passes::displayPrice(['onSaleNow' => false], null, $this->now));
    }

    public function testResortsNoPassCoversAreNamed()
    {
        $plan = PassPlanner::evaluate($this->rows('alpha:2,zulu:3'), $this->now);
        $this->assertSame(2, $plan['coverableDays']);
        $this->assertSame(['zulu'], array_column($plan['uncovered'], 'slug'));
        $this->assertTrue($plan['results'][0]['coversAll'], 'Covers every day a pass can');
    }

    public function testAnEarlierPriceIsAFloorNotACostPerDay()
    {
        $product = ['url' => 'https://example.com', 'onSaleNow' => false,
            'lastPrice' => ['adult' => 458, 'currency' => 'USD', 'from' => true, 'floor' => true, 'asOf' => '2026-09-01', 'byDays' => ['1' => 100, '2' => 190]]];
        $price = Passes::displayPrice($product, 2, $this->now);
        $this->assertSame([190.0, true], [$price['amount'], $price['floor']], 'The 2-day price, still a floor');

        // A floor-priced product ranks after an exactly priced one covering as much, and never in a pair.
        Passes::useSeasons([[
            'season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-06-30',
            'passes' => [['id' => 'p', 'name' => 'P Pass', 'operator' => 'P', 'url' => 'https://example.com', 'checkedOn' => '2026-12-18',
                'products' => [
                    ['id' => 'cheap-floor', 'name' => 'Cheap Floor', 'url' => 'x', 'lastPrice' => ['adult' => 100, 'currency' => 'USD', 'from' => true, 'floor' => true, 'asOf' => '2026-09-01']],
                    ['id' => 'exact', 'name' => 'Exact', 'url' => 'x', 'lastPrice' => ['adult' => 900, 'currency' => 'USD', 'from' => false, 'asOf' => '2026-12-01']],
                ],
                'resorts' => [['slug' => 'alpha', 'name' => 'Alpha', 'state' => 'VT', 'source' => 'x', 'access' => [
                    'cheap-floor' => ['days' => 'unlimited', 'blackouts' => []], 'exact' => ['days' => 'unlimited', 'blackouts' => []]]]]]],
        ]]);
        $plan = PassPlanner::evaluate($this->rows('alpha:3'), $this->now);
        $this->assertSame(['exact', 'cheap-floor'], array_column($plan['results'], 'id'));
        $this->assertNull($plan['results'][1]['perDay']);
    }

    public function testDaysSharedByAGroupOfResortsCountOnce()
    {
        $access = fn ($days, $pool = null) => ['days' => $days, 'blackouts' => [], 'reservations' => false, 'restrictions' => null, 'note' => null] + ($pool ? ['pool' => $pool] : []);
        Passes::useSeasons([['season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-06-30', 'passes' => [
            ['id' => 'p', 'name' => 'P Pass', 'operator' => 'P', 'url' => 'https://example.com', 'checkedOn' => '2026-12-18',
                'products' => [['id' => 'p', 'name' => 'P', 'url' => 'https://example.com', 'lastPrice' => ['adult' => 900, 'currency' => 'USD', 'from' => false, 'asOf' => '2026-12-01', 'source' => 'x']]],
                'resorts' => [
                    ['slug' => 'alpha', 'name' => 'Alpha', 'state' => 'CO', 'source' => 'x', 'access' => ['p' => $access(7, 'ab')]],
                    ['slug' => 'bravo', 'name' => 'Bravo', 'state' => 'CO', 'source' => 'x', 'access' => ['p' => $access(7, 'ab')]],
                    ['slug' => 'charlie', 'name' => 'Charlie', 'state' => 'CO', 'source' => 'x', 'access' => ['p' => $access(7)]],
                ]],
        ]]]);
        $p = PassPlanner::evaluate($this->rows('alpha:4,bravo:5,charlie:2'), $this->now)['results'][0];
        $this->assertSame([9, false, '7 days in total at Alpha and Bravo'], [$p['covered'], $p['coversAll'], $p['caveatText']]);
        $this->assertTrue(PassPlanner::evaluate($this->rows('alpha:4,bravo:3'), $this->now)['results'][0]['coversAll']);
    }

    /** Every limit the notes call shared or combined is one the planner counts. */
    public function testSharedLimitsInTheNotesAreInTheData()
    {
        Passes::useSeasons(null);
        foreach (Passes::seasons() as $season) {
            foreach ($season['passes'] as $pass) {
                foreach ($pass['resorts'] as $slug => $r) {
                    foreach ($r['access'] as $pid => $a) {
                        $product = $pass['products'][$pid];
                        if (is_int($a['days'] ?? null) && empty($product['totalDays']) && empty($product['sharedDays'])
                            && preg_match('/days (total|combined|shared)|total days combined|good at all \d+/', $a['note'] ?? '')) {
                            $this->assertNotEmpty($a['pool'] ?? null, "{$pid} at {$slug}: {$a['note']}");
                        }
                    }
                }
            }
        }
        $session = Passes::seasons();
        $niseko = reset($session)['passes']['ikon']['resorts']['niseko-united']['access'];
        $this->assertSame([2, 3, 4], [$niseko['ikon-session-2']['days'], $niseko['ikon-session-3']['days'], $niseko['ikon-session-4']['days']]);
    }

    /** A small season: products with prices, and access by resort. */
    private function season(array $products, array $resorts): void
    {
        $price = fn ($p) => $p === null ? [] : ['lastPrice' => (is_array($p) ? $p : ['adult' => $p]) + ['currency' => 'USD', 'from' => false, 'asOf' => '2026-12-01', 'source' => 'x']];
        Passes::useSeasons([['season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-10-31', 'passes' => array_map(fn ($id) => ['id' => $id, 'name' => ucfirst($id), 'operator' => $id, 'url' => 'https://example.com', 'checkedOn' => '2026-12-18',
            'products' => [['id' => $id, 'name' => ucfirst($id), 'url' => 'https://example.com'] + $price($products[$id]['price'] ?? null) + array_diff_key($products[$id], ['price' => 1])],
            'resorts' => array_values(array_filter(array_map(fn ($slug) => isset($resorts[$slug][$id]) ? ['slug' => $slug, 'name' => ucfirst($slug), 'state' => 'CO', 'source' => 'x',
                'access' => [$id => $resorts[$slug][$id] + ['blackouts' => [], 'reservations' => false, 'restrictions' => null, 'note' => null]]] : null, array_keys($resorts)))),
        ], array_keys($products))]]);
    }

    public function testTwoPassesShareOutTheirSharedDays()
    {
        $this->season(['big' => ['price' => 1500], 'small' => ['price' => 700]], [
            'alpha' => ['big' => ['days' => 7, 'pool' => 'ab'], 'small' => ['days' => 2, 'pool' => 'ab']],
            'bravo' => ['big' => ['days' => 7, 'pool' => 'ab'], 'small' => ['days' => 2, 'pool' => 'ab']],
        ]);
        foreach (['alpha:5,bravo:4', 'alpha:4,bravo:5', 'alpha:8,bravo:1'] as $plan) {
            $pair = PassPlanner::evaluate($this->rows($plan), $this->now)['pair'];
            $this->assertSame([9, 2200.0], [$pair['covered'], (float) $pair['cost']], $plan);
        }
        $this->assertNull(PassPlanner::evaluate($this->rows('alpha:5,bravo:5'), $this->now)['pair'], '10 days, and they have 9');
    }

    public function testALowerStartingPriceIsMentioned()
    {
        $this->season(['set' => ['price' => 720], 'day' => ['price' => ['adult' => 115, 'from' => true, 'floor' => true]]], ['alpha' => ['set' => ['days' => 'unlimited'], 'day' => ['days' => 7]]]);
        $plan = PassPlanner::evaluate($this->rows('alpha:1'), $this->now);
        $this->assertSame(['set', 'day'], [$plan['results'][0]['id'], $plan['maybe']['id']]);
    }

    public function testADayPassIsPricedForTheFewestDaysThatIncludeTheResort()
    {
        $this->season(['day' => ['totalDays' => 7, 'price' => ['adult' => 147, 'from' => true, 'byDays' => ['1' => 147, '2' => 274, '4' => 481]]]], ['alpha' => ['day' => ['days' => 7, 'minDays' => 4]], 'bravo' => ['day' => ['days' => 7]]]);
        $p = PassPlanner::evaluate($this->rows('alpha:2'), $this->now)['results'][0];
        $this->assertEquals([481, 'Priced for 4 days, the shortest that includes Alpha'], [$p['price']['amount'], $p['caveatText']]);
        $this->assertEquals(274, PassPlanner::evaluate($this->rows('bravo:2'), $this->now)['results'][0]['price']['amount']);
    }

    public function testDatesOutsideAPassesOwnAreNotCovered()
    {
        $this->season(['p' => ['price' => 900]], ['alpha' => ['p' => ['days' => 'unlimited', 'usable' => ['2026-12-12', '2027-03-28']]]]);
        $covered = fn (string $plan) => PassPlanner::evaluate($this->rows($plan), $this->now)['results'][0]['covered'] ?? 0;
        $this->assertSame([0, 1, 2], [$covered('alpha:2@2027-04-03..2027-04-04'), $covered('alpha:2@2027-03-28..2027-03-29'), $covered('alpha:2@2027-03-20..2027-03-21')]);
    }

    public function testOnAPassButNotOnThoseDatesIsSaid()
    {
        $this->season(['p' => ['price' => 900]], ['alpha' => ['p' => ['days' => 'unlimited', 'usable' => ['2026-12-12', '2027-03-28']]]]);
        $plan = PassPlanner::evaluate($this->rows('alpha:2@2027-04-03..2027-04-04,bravo:1'), $this->now);
        $this->assertSame([['alpha'], ['bravo']], [array_column($plan['offDates'], 'slug'), array_column($plan['uncovered'], 'slug')]);
    }

    public function testNoPassCoversAResortInItsSummer()
    {
        $this->season(['p' => ['price' => 900]], ['alpha' => ['p' => ['days' => 7]]]);
        $days = function (string $state, string $plan) {
            $rows = array_map(fn ($r) => ['state' => $state] + $r, $this->rows($plan));
            return PassPlanner::evaluate($rows, $this->now)['results'][0]['covered'] ?? 0;
        };
        $this->assertSame([0, 3], [$days('NW', 'alpha:3@2027-01-10..2027-01-12'), $days('NW', 'alpha:3@2027-07-10..2027-07-12')], 'New South Wales');
        $this->assertSame([3, 0], [$days('VT', 'alpha:3@2027-01-10..2027-01-12'), $days('VT', 'alpha:3@2027-07-10..2027-07-12')], 'Vermont');
    }

    public function testNoPassCoversDaysTheResortIsClosed()
    {
        $this->season(['p' => ['price' => 900]], ['alpha' => ['p' => ['days' => 'unlimited']]]);
        \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::use(['resorts' => ['alpha' => ['opens' => '2026-12-12', 'closes' => '2027-04-11', 'source' => 'x']]]);
        \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(['resorts' => ['alpha' => ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'except' => ['2027-01-01'], 'source' => 'x']]]);
        try {
            $p = PassPlanner::evaluate($this->rows('alpha:4@2027-04-10..2027-04-13'), $this->now);
            $this->assertSame([2, 'Apr 12–13'], [$p['results'][0]['covered'], $p['results'][0]['rows']['alpha']['shut']]);
            $this->assertTrue($p['results'][0]['coversAll'], 'Every day a pass can');
            $gone = PassPlanner::evaluate($this->rows('alpha:2@2027-04-20..2027-04-21'), $this->now);
            $this->assertSame([[], [], [], ['alpha']], [$gone['results'], $gone['uncovered'], $gone['offDates'], array_column($gone['shut'], 'slug')]);
            $this->assertSame(1, PassPlanner::evaluate($this->rows('alpha:2@2026-12-31..2027-01-01'), $this->now)['results'][0]['covered']);
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::use(null);
            \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(null);
        }
    }

    public function testNoPassCoversADayOfTheWeekTheResortIsShut()
    {
        $this->season(['p' => ['price' => 900]], ['alpha' => ['p' => ['days' => 'unlimited']]]);
        $hours = ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'days' => ['mon', 'thu', 'fri', 'sat', 'sun'], 'source' => 'x'];
        $plan = fn (string $dates) => PassPlanner::evaluate($this->rows($dates), $this->now);
        try {
            \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::use(['resorts' => ['alpha' => ['opens' => null, 'closes' => null, 'waiting' => $this->now->toDateString(), 'source' => 'x']]]);
            \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(['resorts' => ['alpha' => $hours]]);
            // Feb 2 and 3 are a Tuesday and a Wednesday.
            $this->assertSame([[], ['alpha'], []], [$plan('alpha:2@2027-02-02..2027-02-03')['results'], array_column($plan('alpha:2@2027-02-02..2027-02-03')['shut'], 'slug'), $plan('alpha:2@2027-02-02..2027-02-03')['uncovered']]);
            $this->assertSame(2, $plan('alpha:4@2027-02-01..2027-02-04')['results'][0]['covered']);
            // On a private club's members' days, the pass's own rules decide.
            \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(['resorts' => ['alpha' => ['members' => true] + $hours]]);
            $this->assertSame(2, $plan('alpha:2@2027-02-02..2027-02-03')['results'][0]['covered']);
            // Waiting for snow: said for a trip within days, not for one in February.
            $soon = $this->now->copy()->addDay()->toDateString();
            $this->assertSame([['alpha'], []], [array_column($plan("alpha:1@{$soon}..{$soon}")['waiting'], 'slug'), $plan('alpha:1@2027-02-04..2027-02-04')['waiting']]);
            $this->assertFalse($plan("alpha:1@{$soon}..{$soon}")['waiting'][0]['paused']);
            // Opened, and closed again: "closed for now", not "isn't open yet". And one not running this winter is closed every day.
            \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::use(['resorts' => ['alpha' => ['opens' => $this->now->copy()->subDays(9)->toDateString(), 'closes' => null, 'waiting' => $this->now->toDateString(), 'source' => 'x']]]);
            $this->assertTrue($plan("alpha:1@{$soon}..{$soon}")['waiting'][0]['paused']);
            \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::use(['resorts' => ['alpha' => ['opens' => null, 'closes' => null, 'off' => $this->now->toDateString(), 'source' => 'x']]]);
            $this->assertSame([['alpha'], []], [array_column($plan('alpha:2@2027-02-05..2027-02-06')['shut'], 'slug'), $plan('alpha:2@2027-02-05..2027-02-06')['results']]);
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::use(null);
            \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(null);
        }
    }

    public function testAPrivateClubsMembersDaysNeedNoLiftTickets()
    {
        $this->season(['p' => ['price' => 900]], ['alpha' => ['p' => ['days' => 2, 'blackouts' => [], 'offDays' => ['sat', 'sun']]]]);
        \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(['resorts' => ['alpha' => ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'days' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'members' => true, 'source' => 'x']]]);
        try {
            $off = fn (string $plan) => array_column(PassPlanner::evaluate($this->rows($plan), $this->now)['offDates'], 'membersOnly', 'slug');
            $this->assertSame(['alpha' => true], $off('alpha:2@2027-01-23..2027-01-24'));
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(null);
        }
    }

    public function testAnEveningOnlyDayIsAnOpenDay()
    {
        $this->season(['p' => ['price' => 900]], ['alpha' => ['p' => ['days' => 'unlimited']]]);
        \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(['resorts' => ['alpha' => ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'days' => ['fri', 'sat', 'sun'], 'source' => 'x']]]);
        \AlbrightLabs\CanTheyMakeSnow\Classes\NightSkiing::use(['resorts' => ['alpha' => ['schedule' => [], 'extra' => [['from' => '2027-01-13', 'to' => '2027-01-13', 'close' => '21:00']], 'source' => 'x']]]);
        try {
            $shut = fn (string $day) => array_column(PassPlanner::evaluate($this->rows("alpha:1@{$day}..{$day}"), $this->now)['shut'], 'slug');
            $this->assertSame([[], ['alpha']], [$shut('2027-01-13'), $shut('2027-01-14')]);
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(null);
            \AlbrightLabs\CanTheyMakeSnow\Classes\NightSkiing::use(null);
        }
    }
}
