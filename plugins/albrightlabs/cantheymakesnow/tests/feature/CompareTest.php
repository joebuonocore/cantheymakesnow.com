<?php

use Carbon\Carbon;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\SkiCulture;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

require_once __DIR__ . '/SiteTestCase.php';

/** /compare as a page: its order, its columns, what it says when it doesn't know, and the links that change it. */
class CompareTest extends SiteTestCase
{
    protected Carbon $now;

    public function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2027-01-08 15:00', 'UTC'); // Friday, 10 AM in Vermont
        Carbon::setTestNow($this->now);
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();
        LiftHours::use(null);
        SkiCulture::use(null);
        SnowmakingFacts::use(null);
        Passes::useSeasons(null);
        parent::tearDown();
    }

    /** A resort checked an hour ago, rated on Friday, Saturday and Sunday (each a rating, or "good?" for one that may not be open). */
    protected function rated(string $slug, array $ratings, array $more = []): Resort
    {
        $resort = $this->resort($slug, $more['lon'] ?? -72.78);
        $scores = ['powder' => 3, 'good' => 2, 'fair' => 1, 'poor' => 0, 'closed' => -1];
        $days = $daily = [];
        foreach ($ratings as $i => $rating) {
            $date = $this->now->copy()->addDays($i)->toDateString();
            $name = rtrim($rating, '?');
            $days[] = ['date' => $date, 'rating' => $name, 'score' => $scores[$name], 'kinds' => $name !== $rating ? ['unopened'] : ($name === 'closed' ? ['season'] : []), 'new' => 0.0, 'early' => false];
            $daily[] = ['date' => $date, 'label' => 'X', 'snowIn' => 0.0, 'smHours' => 12];
        }
        $resort->newQuery()->whereKey($resort->id)->update(array_diff_key($more, ['lon' => 1]) + ['last_checked_at' => $this->now->copy()->subHour(), 'time_zone' => 'America/New_York',
            'last_tier' => 'great', 'last_snow_24h_in' => 1.0, 'last_snow_48h_in' => 2.0, 'last_sm_hours_48' => 30, 'last_verdict' => json_encode(['days' => $days]), 'last_daily' => json_encode($daily)]);
        return $resort->refresh();
    }

    /** The page's own words: not its menus of every resort, scripts, map, header or footer. Every space a plain one. */
    protected function text(string $html): string
    {
        $main = preg_replace('#<footer.*#s', '', substr($html, strpos($html, '<main')));
        $main = preg_replace(['#<(script|style|template|select)\b.*?</\1>#s', '#<section class="screen__map.*?</section>#s', '/<[^>]+>/'], ['', '', ' '], $main);
        return trim(preg_replace(['/[\s\x{00A0}]+/u', '/ ([.,)])/', '/\( /'], [' ', '$1', '('], html_entity_decode($main, ENT_QUOTES)));
    }

    public function testThePageLeadsWithTheBestDayThenTheWeekTheMountainsAndNow()
    {
        $peak = $this->rated('test-peak', ['fair', 'good', 'poor'], ['base_elev_ft' => 1000, 'summit_elev_ft' => 3000,
            'profile' => json_encode(['stats' => ['runCount' => 10, 'runKm' => 20, 'runs' => ['easy' => 4, 'expert' => 6], 'liftCount' => 3, 'lifts' => ['chair_lift' => 2, 'magic_carpet' => 1]], 'skiArea' => ['checked' => '2026-12-01']])]);
        $this->rated('test-ridge', ['poor', 'fair', 'good?'], ['lon' => -72.9]);
        LiftHours::use(['resorts' => ['test-peak' => ['weekday' => ['open' => '08:30', 'close' => '16:00'], 'weekend' => ['open' => '08:00', 'close' => '16:00'], 'source' => 'https://example.com/hours']]]);
        SkiCulture::use(['resorts' => ['test-peak' => ['overnight' => ['lot' => 'no', 'detail' => 'Cars are towed.', 'source' => 'https://example.com', 'checked' => '2026-12-30']]]]);
        \DB::table(LiftStatus::TABLE)->insert(['resort_id' => $peak->id, 'source' => 'test', 'lifts' => json_encode([['n' => 'A', 's' => 'open'], ['n' => 'B', 's' => 'closed']]), 'trails' => '[]',
            'lifts_open' => 1, 'lifts_total' => 2, 'trails_open' => 7, 'trails_total' => 10, 'fetched_at' => $this->now->copy()->subMinutes(20), 'reported_at' => $this->now->copy()->subMinutes(20)]);

        $html = $this->get('/compare?r=test-peak,test-ridge')->assertStatus(200)->getContent();
        $text = $this->text($html);
        $order = array_map(fn ($s) => strpos($text, $s), ['Resort 1', 'The week ahead', 'Best day: tomorrow at Test-peak, rated Good.', 'The mountains', 'Now and the next 48 hours']);
        $this->assertNotContains(false, $order, $text);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
        // The best each day: Fair over Poor, Good over Fair, and never one that may not be open.
        $this->assertSame([['test-peak'], ['test-peak'], []], array_map(function ($row) {
            preg_match_all('/data-slug="([a-z-]+)" class="is-best"/', $row, $m);
            return $m[1];
        }, array_slice(explode('<tr data-date=', $html), 1)));
        foreach (['1 of 2 lifts 7 of 10 trails at 9:40 AM', '8:30 AM to 4 PM', 'Vertical 2,000 ft (610 m) Not known', 'Summit 3,000 ft (914 m) Not known', 'Trails 10 12 mi (20 km) in all Not known', 'Beginner 4 · 40%', 'Expert 6 · 60%',
            'Lifts 3 2 chairlifts, 1 surface lift Not known', 'Night skiing Not known Not known', 'Train or bus Not known Not known', 'Sleeping in the lot No Not known'] as $said) {
            $this->assertStringContainsString($said, $text);
        }
        // Nobody knows about uphill skiing at either: no row.
        $this->assertStringNotContainsString('Uphill', $text);
        // Without the visitor's own pass and place the page says nothing about them: the browser fills those in.
        $this->assertStringContainsString('<td data-compare-pass="test-peak"></td>', $html);
        $this->assertStringContainsString('<td data-compare-near="test-ridge"></td>', $html);
    }

    public function testAColumnCanBeRemovedAndTheRestPlanned()
    {
        foreach (['test-peak', 'test-ridge', 'test-knob'] as $i => $slug) {
            $this->rated($slug, ['good'], ['lon' => -72.7 - $i / 10]);
        }
        $page = $this->get('/compare?r=test-peak,test-ridge,test-knob')->assertStatus(200);
        foreach (['test-ridge,test-knob' => 'Test-peak', 'test-peak,test-knob' => 'Test-ridge', 'test-peak,test-ridge' => 'Test-knob'] as $rest => $name) {
            $this->assertMatchesRegularExpression('#href="[^"]*/compare\?r=' . $rest . '" rel="nofollow" title="Remove ' . $name . '"#', $page->getContent());
        }
        $page->assertSee('/passes/planner?plan=test-peak:2,test-ridge:2,test-knob:2"', false)->assertSee('data-compare-add', false);
        // Alone, removing it leaves the empty page; and search engines keep one page whatever is compared.
        $this->get('/compare?r=test-peak')->assertSee('/compare" rel="nofollow" title="Remove Test-peak"', false)
            ->assertSee('<link rel="canonical" href="https://cantheymakesnow.com/compare" />', false)
            ->assertSee('<title>Compare Ski Resorts: Snow Forecast &amp; Snowmaking Side by Side | Can They Make Snow?</title>', false);
    }

    public function testUnknownResortsAreLeftOutAndCounted()
    {
        $this->rated('test-peak', ['good']);
        $text = $this->text($this->get('/compare?r=nowhere,test-peak,%3Cscript%3E,also-nowhere,still-nowhere')->assertStatus(200)->assertDontSee('nowhere')->getContent());
        $this->assertStringContainsString("4 resorts in this link aren't shown: we compare up to four, and only ones we track.", $text);
        $this->assertStringContainsString('Best day: today at Test-peak, rated Good.', $text);
        $text = $this->text($this->get('/compare?r=nowhere')->assertStatus(200)->getContent());
        $this->assertStringContainsString("1 resort in this link isn't shown", $text);
        $this->assertStringContainsString('Choose resorts above, or start with one of these', $text);
        $this->assertStringNotContainsString('The mountains', $text);
        foreach (['/compare', '/compare?r=', '/compare?r[][]=test-peak', '/compare?r[]='] as $empty) {
            $this->get($empty)->assertStatus(200)->assertDontSee('this link')->assertSee('data-compare-yours', false);
        }
    }

    public function testClosedStaleAndNaturalSnowResorts()
    {
        $this->rated('shut-hill', ['closed', 'closed']);
        $stale = $this->rated('stale-hill', ['powder'], ['lon' => -72.9]);
        $stale->newQuery()->whereKey($stale->id)->update(['last_checked_at' => $this->now->copy()->subDay()]);
        $this->rated('natural-hill', ['poor'], ['lon' => -73.0]);
        SnowmakingFacts::use(['resorts' => ['natural-hill' => ['none' => true, 'sources' => ['https://example.com']]]]);

        $text = $this->text($this->get('/compare?r=shut-hill,stale-hill')->assertStatus(200)->getContent());
        $this->assertStringContainsString("Shut-hill isn't due to be open in the week ahead. Stale-hill has no rating right now, so we can't say for it.", $text);
        $this->assertStringContainsString('Not checked recently', $text);
        $this->assertStringNotContainsString('Powder', $text, 'an old rating is never shown');
        $text = $this->text($this->get('/compare?r=stale-hill')->assertStatus(200)->getContent());
        $this->assertStringContainsString("No ratings right now: its forecast hasn't been checked in the last few hours.", $text);

        $html = $this->get('/compare?r=natural-hill,shut-hill')->assertStatus(200)->getContent();
        $text = $this->text($html);
        $this->assertStringContainsString('No good day in the week ahead: nothing here is rated better than Poor.', $text);
        $this->assertStringContainsString('Can they make snow now? NO natural snow only YES', $text);
        $this->assertStringContainsString('Snowmaking coverage None: natural snow only', $text);
        $this->assertStringNotContainsString('12 h', $text, 'no cold hours where there are no snow guns, or on a closed day');
    }

    public function testResortsInDifferentTimeZonesAndThePassesForTheBrowser()
    {
        $this->rated('test-peak', ['good', 'fair']);
        $japan = $this->rated('test-yama', ['fair', 'fair', 'good'], ['lon' => 140.6, 'state' => 'HK', 'lat' => 42.8]);
        $japan->newQuery()->whereKey($japan->id)->update(['time_zone' => 'Asia/Tokyo']);
        Passes::useSeasons([['season' => '2026-27', 'label' => '2026–27', 'starts' => '2026-07-01', 'ends' => '2027-06-30', 'passes' => [[
            'id' => 'test', 'name' => 'Test Pass', 'url' => 'https://example.com', 'checkedOn' => '2026-12-01', 'products' => [['id' => 'test-full', 'name' => 'Test Full Pass']],
            'resorts' => [['slug' => 'test-peak', 'name' => 'Test-peak', 'access' => ['test-full' => ['days' => 5, 'blackouts' => [['2027-01-09', '2027-01-10']]]]]],
        ]]]]);
        Carbon::setTestNow($this->now = Carbon::parse('2027-01-08 16:00', 'UTC')); // Saturday, 1 AM in Japan
        $html = $this->get('/compare?r=test-peak,test-yama')->assertStatus(200)->getContent();
        $text = $this->text($html);
        $this->assertStringContainsString('Best day: Friday at Test-peak, rated Good. Sunday at Test-yama is rated the same.', $text, 'by weekday: today is not the same day at both');
        $this->assertStringContainsString('Already Saturday there', $text);
        $this->assertStringContainsString('Sat, Jan 9 there', $text);
        preg_match('#<script type="application/json" id="compareFacts">(.*?)</script>#s', $html, $m);
        $facts = json_decode($m[1], true);
        $this->assertSame(['name' => 'Test Full Pass', 'days' => '5 days', 'unstated' => false, 'ranges' => [['2027-01-09', '2027-01-10']]], $facts['test-peak']['passes']['test-full']);
        $this->assertSame([[], 140.6], [$facts['test-yama']['passes'], $facts['test-yama']['lon']]);
    }
}
