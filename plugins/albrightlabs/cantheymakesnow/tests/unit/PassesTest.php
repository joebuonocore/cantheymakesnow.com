<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use Carbon\Carbon;

require_once __DIR__ . '/../../classes/Passes.php';

/**
 * Season passes (Passes): the curated season files are valid, and the
 * lookups and labels the pages use give the right answers.
 */
class PassesTest extends TestCase
{
    protected function tearDown(): void
    {
        Passes::useSeasons(null);
    }

    private function fixture(): array
    {
        return [
            'season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-06-30',
            'passes' => [
                ['id' => 'indy', 'name' => 'Indy Pass', 'operator' => 'Indy', 'url' => 'https://example.com/indy', 'checkedOn' => '2026-12-18',
                    'products' => [['id' => 'indy', 'name' => 'Indy Pass', 'url' => 'https://example.com/indy']],
                    'resorts' => [['slug' => 'small-hill', 'name' => 'Small Hill', 'state' => 'VT', 'access' => ['indy' => ['days' => 2, 'blackouts' => [['2027-02-13', '2027-02-14']]]]]]],
                ['id' => 'ikon', 'name' => 'Ikon Pass', 'operator' => 'Alterra', 'url' => 'https://example.com/ikon', 'checkedOn' => '2026-12-17',
                    'products' => [
                        ['id' => 'ikon', 'name' => 'Ikon Pass', 'url' => 'https://example.com/ikon'],
                        ['id' => 'ikon-base', 'name' => 'Ikon Base Pass', 'url' => 'https://example.com/base', 'onSaleNow' => true, 'onSaleUntil' => '2026-12-19'],
                    ],
                    'resorts' => [['slug' => 'big-peak', 'name' => 'Big Peak', 'state' => 'VT', 'access' => [
                        'ikon' => ['days' => 'unlimited', 'blackouts' => []],
                        'ikon-base' => ['days' => 'unlimited', 'blackouts' => [['2027-01-16', '2027-01-17'], ['2026-12-26', '2026-12-31']], 'reservations' => true],
                    ]]]],
            ],
        ];
    }

    public function testSeasonFilesAreValid()
    {
        $files = glob(__DIR__ . '/../../data/passes/*.json');
        $this->assertNotEmpty($files, 'There is at least one season of pass data');
        $seeds = array_column(array_merge(...array_map(fn ($f) => json_decode(file_get_contents($f), true), glob(__DIR__ . '/../../updates/seeds/resorts*.json'))), null, 'slug');
        foreach ($files as $file) {
            $season = json_decode(file_get_contents($file), true);
            $this->assertIsArray($season, basename($file) . ' parses');
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}$/', $season['season']);
            foreach ($season['passes'] as $pass) {
                $this->assertContains($pass['id'], Passes::ORDER, "{$pass['id']} is a pass the site knows");
                $this->assertNotEmpty($pass['url']);
                $this->assertNotFalse(strtotime($pass['checkedOn']));
                $products = array_column($pass['products'], null, 'id');
                foreach ($products as $id => $product) {
                    $this->assertNotEmpty($product['url'], "{$id} has a source page");
                    $this->assertNotEmpty($product['name']);
                }
                $slugs = [];
                foreach ($pass['resorts'] as $resort) {
                    $where = "{$pass['id']}: {$resort['slug']}";
                    $this->assertArrayHasKey($resort['slug'], $seeds, "{$where} is a resort we track");
                    $this->assertSame($seeds[$resort['slug']]['state'], $resort['state'], "{$where} is in the right state");
                    $this->assertNotContains($resort['slug'], $slugs, "{$where} is listed once");
                    $slugs[] = $resort['slug'];
                    $this->assertNotEmpty($resort['access'], "{$where} has access on some product");
                    foreach ($resort['access'] as $productId => $access) {
                        $this->assertArrayHasKey($productId, $products, "{$where} names a product the pass has");
                        $days = $access['days'] ?? null;
                        $this->assertTrue($days === 'unlimited' || (is_int($days) && $days > 0), "{$where} {$productId}: days are 'unlimited' or a number");
                        foreach ($access['blackouts'] ?? [] as $range) {
                            $this->assertCount(2, $range);
                            foreach ($range as $date) {
                                $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $date);
                                $this->assertTrue($date >= $season['starts'] && $date <= $season['ends'], "{$where} {$productId}: {$date} is in the season");
                            }
                            $this->assertLessThanOrEqual($range[1], $range[0], "{$where} {$productId}: a range starts before it ends");
                        }
                    }
                }
            }
        }
    }

    public function testResortsGetTheirPassesInOrderWithLabels()
    {
        Passes::useSeasons([$this->fixture()]);
        $now = Carbon::parse('2026-12-28 12:00', 'America/New_York');

        $entries = Passes::forResort('big-peak', $now);
        $this->assertSame(['ikon'], array_map(fn ($e) => $e['pass']['id'], $entries));
        $base = $entries[0]['products'][1]['access'];
        $this->assertSame('Unlimited', $base['daysLabel']);
        // Sorted by date; the holiday week is under way, so it's both "now" and "next".
        $this->assertSame(['Dec 26–31', 'Jan 16–17'], array_column($base['upcoming'], 'label'));
        $this->assertTrue($base['upcoming'][0]['now'] && $base['upcoming'][0]['next']);
        $this->assertFalse($base['upcoming'][1]['next']);
        // Once the dates are past, the page says so rather than "None".
        $later = Passes::forResort('big-peak', Carbon::parse('2027-03-01'))[0]['products'][1]['access'];
        $this->assertSame([], $later['upcoming']);
        $this->assertTrue($later['hadBlackouts']);

        // Ikon comes before Indy (display order), whatever order the file has.
        $this->assertSame(['ikon', 'indy'], array_keys(Passes::current($now)['passes']));
        $this->assertSame('2 days', Passes::forResort('small-hill', $now)[0]['products'][0]['access']['daysLabel']);
        $this->assertSame([], Passes::forResort('no-such-resort', $now));
    }

    public function testChoicesAndProductLookups()
    {
        Passes::useSeasons([$this->fixture()]);
        $now = Carbon::parse('2026-12-18');
        // Grouped by pass in display order, named by family.
        $this->assertSame([['id' => 'ikon', 'name' => 'Ikon', 'products' => [['id' => 'ikon', 'name' => 'Ikon Pass'], ['id' => 'ikon-base', 'name' => 'Ikon Base Pass']]],
            ['id' => 'indy', 'name' => 'Indy', 'products' => [['id' => 'indy', 'name' => 'Indy Pass']]]], Passes::choices($now));
        $this->assertSame('Ikon Base Pass', Passes::product('ikon-base', $now)['product']['name']);
        $this->assertNull(Passes::product('nope', $now));
        $this->assertSame(['big-peak' => [['2027-01-16', '2027-01-17'], ['2026-12-26', '2026-12-31']]], Passes::productAccess('ikon-base', $now));
    }

    public function testBlackoutsAndSaleDates()
    {
        Passes::useSeasons([$this->fixture()]);
        $season = Passes::current(Carbon::parse('2026-12-18'));
        $this->assertTrue(Passes::blackedOut('ikon-base', 'big-peak', '2026-12-26', $season));
        $this->assertTrue(Passes::blackedOut('ikon-base', 'big-peak', '2026-12-31', $season));
        $this->assertFalse(Passes::blackedOut('ikon-base', 'big-peak', '2027-01-01', $season));
        $this->assertFalse(Passes::blackedOut('ikon', 'big-peak', '2026-12-26', $season));

        $upcoming = Passes::upcomingBlackouts('big-peak', Carbon::parse('2027-01-02 12:00', 'America/New_York'));
        $this->assertSame(['Jan 16–17'], array_column($upcoming, 'label'));

        $base = $season['passes']['ikon']['products']['ikon-base'];
        $this->assertTrue(Passes::isOnSale($base, Carbon::parse('2026-12-19 22:00', 'America/New_York')));
        $this->assertFalse(Passes::isOnSale($base, Carbon::parse('2026-12-20 08:00', 'America/New_York')));
    }

    public function testWeekendRunsAreShortened()
    {
        // Indy-style: the holidays, then every weekend from Jan 9 to Mar 7 with two holiday Mondays.
        $ranges = [['2026-12-19', '2027-01-03'], ['2027-01-09', '2027-01-10'], ['2027-01-16', '2027-01-18'], ['2027-01-23', '2027-01-24'], ['2027-01-30', '2027-01-31'],
            ['2027-02-06', '2027-02-07'], ['2027-02-13', '2027-02-15'], ['2027-02-20', '2027-02-21'], ['2027-02-27', '2027-02-28'], ['2027-03-06', '2027-03-07']];
        $this->assertSame(['Dec 19–Jan 3', 'weekends Jan 9–Mar 7 (plus Jan 18 and Feb 15)'], array_column(Passes::chunks($ranges), 'label'));
        // Saturdays only; and two weekends in a row aren't a run.
        $this->assertSame(['Saturdays Jan 9–23'], array_column(Passes::chunks([['2027-01-09', '2027-01-09'], ['2027-01-16', '2027-01-16'], ['2027-01-23', '2027-01-23']]), 'label'));
        $this->assertSame(['Jan 9–10', 'Jan 16–17'], array_column(Passes::chunks([['2027-01-09', '2027-01-10'], ['2027-01-16', '2027-01-17']]), 'label'));
    }

    public function testSeasonStrips()
    {
        $season = ['season' => '2026-27'];
        $this->assertSame(['2026-11-01', '2027-04-30'], Passes::stripWindow($season));
        // 181 days: Nov 1 is 0%, Dec 26 is 55 days in.
        $strip = Passes::strip([['2026-11-27', '2026-11-28'], ['2026-12-26', '2026-12-31'], ['2027-06-01', '2027-06-02']], $season, '2026-12-19');
        $this->assertCount(2, $strip['segments'], 'Ranges outside Nov–Apr are left out');
        $this->assertTrue($strip['segments'][0]['past']);
        $this->assertFalse($strip['segments'][1]['past']);
        $this->assertSame(round(55 / 181 * 100, 3), $strip['segments'][1]['left']);
        $this->assertSame(round(6 / 181 * 100, 3), $strip['segments'][1]['width']);
        $this->assertSame(['Nov', 'Dec', 'Jan', 'Feb', 'Mar', 'Apr'], array_column($strip['months'], 'label'));
        $this->assertSame('Blackout dates: Nov 27–28 and Dec 26–31', $strip['label']);
        $this->assertNull(Passes::strip([], $season, '2027-06-10')['today']);

        // A whole product: runs of days with the same share of resorts blacked out.
        Passes::useSeasons([$this->fixture()]);
        $weights = Passes::productWeights('ikon-base', Carbon::parse('2026-12-18'));
        $this->assertSame(1.0, $weights['2026-12-26']);
        $segments = Passes::strip([], $season, null, $weights)['segments'];
        $this->assertSame(['Dec 26–31', 'Jan 16–17'], array_column($segments, 'label'));
    }

    public function testSeveralPassesTogether()
    {
        $fixture = $this->fixture();
        $fixture['passes'][0]['products'][] = ['id' => 'indy-plus', 'name' => 'Indy+ Pass', 'url' => 'https://example.com/indy'];
        $fixture['passes'][0]['products'][] = ['id' => 'indy-base', 'name' => 'Indy Base Pass', 'url' => 'https://example.com/indy'];
        // Big Peak is on the Indy Pass too, blacked out Dec 28 to Jan 2.
        $fixture['passes'][0]['resorts'][] = ['slug' => 'big-peak', 'name' => 'Big Peak', 'state' => 'VT', 'access' => ['indy' => ['days' => 2, 'blackouts' => [['2026-12-28', '2027-01-02']]]]];
        Passes::useSeasons([$fixture]);
        $now = Carbon::parse('2026-12-18 12:00', 'America/New_York');

        // Only the days every covering pass is blacked out count.
        $both = Passes::combinedAccess(['ikon-base', 'indy'], $now);
        $this->assertSame(['ikon-base', 'indy'], $both['big-peak']['products']);
        $this->assertSame([['2026-12-28', '2026-12-31']], $both['big-peak']['blackouts']);
        $this->assertSame(['products' => ['indy'], 'blackouts' => [['2027-02-13', '2027-02-14']]], $both['small-hill']);
        // A covering pass with no blackouts leaves none.
        $this->assertSame([], Passes::combinedAccess(['ikon-base', 'ikon'], $now)['big-peak']['blackouts']);
        // One pass is the same as its own access.
        $this->assertSame([['2026-12-26', '2026-12-31'], ['2027-01-16', '2027-01-17']], Passes::combinedAccess(['ikon-base'], $now)['big-peak']['blackouts']);

        $this->assertSame([['2026-12-30', '2027-01-01'], ['2027-01-03', '2027-01-03']], Passes::packDays(['2027-01-03', '2026-12-31', '2026-12-30', '2027-01-01']));

        // A comma list from a query: known products only, no repeats, at most four.
        $this->assertSame(['ikon-base', 'indy'], Passes::parseProducts('ikon-base,nope,indy,ikon-base,Bad Id', $now));
        $this->assertSame([], Passes::parseProducts(null, $now));
        $this->assertSame([], Passes::parseProducts(['ikon'], $now));
        $this->assertSame(['ikon', 'ikon-base', 'indy', 'indy-plus'], Passes::parseProducts('ikon,ikon-base,indy,ikon,indy-plus,indy-base', $now));
    }

    public function testLabelsAndTheQuotableSentence()
    {
        $this->assertSame('Dec 26–31', Passes::rangeLabel(['2026-12-26', '2026-12-31']));
        $this->assertSame('Dec 30–Jan 2', Passes::rangeLabel(['2026-12-30', '2027-01-02']));
        $this->assertSame('Feb 14', Passes::rangeLabel(['2027-02-14', '2027-02-14']));
        $this->assertSame('Dec 26–31, Jan 16–17 and Feb 13–14', Passes::rangesText([['2026-12-26', '2026-12-31'], ['2027-01-16', '2027-01-17'], ['2027-02-13', '2027-02-14']]));

        Passes::useSeasons([$this->fixture()]);
        $now = Carbon::parse('2026-12-18 12:00', 'America/New_York');
        $this->assertSame(
            'For the 2026–27 season, Big Peak is on the Ikon Pass (unlimited days and no blackout dates) and the Ikon Base Pass (unlimited days; blackout dates Dec 26–31 and Jan 16–17 and reservations required). Check the pass websites before you buy; we last checked them on Dec 17, 2026.',
            Passes::sentence('big-peak', 'Big Peak', $now)
        );
        $this->assertSame("For the 2026–27 season, Other Hill isn't on the Epic, Ikon, Indy or Mountain Collective passes.", Passes::sentence('other-hill', 'Other Hill', $now));
    }
}
