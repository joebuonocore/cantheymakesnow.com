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
}
