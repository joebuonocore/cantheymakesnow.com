<?php

use AlbrightLabs\CanTheyMakeSnow\Classes\DayRatings;
use AlbrightLabs\CanTheyMakeSnow\Classes\NextDay;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortLists;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use Carbon\Carbon;

require_once __DIR__ . '/SiteTestCase.php';

/** The rating beside each resort in lists, boards and tables, and what the list pages give lists.js to sort and filter by. */
class ListsTest extends SiteTestCase
{
    public function tearDown(): void
    {
        ResortLists::$kept = null;
        Passes::useSeasons(null);
        $this->travelBack();
        parent::tearDown();
    }

    /** Three hills in Vermont and one in Japan, rated as given: [date => rating, or [rating, more]]. */
    protected function rated(array $hills, int $hoursAgo = 1): void
    {
        foreach ($hills as $slug => $days) {
            $verdict = ['days' => array_map(fn ($date, $d) => ['date' => $date, 'rating' => is_array($d) ? $d[0] : $d, 'score' => 1] + (is_array($d) ? $d[1] : []), array_keys($days), $days)];
            Resort::where('slug', $slug)->toBase()->update(['last_checked_at' => Carbon::now('UTC')->subHours($hoursAgo), 'time_zone' => 'America/New_York', 'last_verdict' => json_encode($verdict)]);
        }
    }

    public function testThePillIsTheNextDayByTheResortsOwnClock()
    {
        $day = fn (string $rating, bool $early = false, bool $check = false) => [$rating, 1, $early, $check, null];
        $days = ['2027-01-08' => $day('poor'), '2027-01-09' => $day('good'), '2027-01-10' => $day('powder', true, true)];
        $row = fn (string $zone, array $days) => ['name' => 'X', 'state' => 'VT', 'lat' => 1.0, 'lon' => 1.0, 'zone' => $zone, 'days' => $days];
        $ratings = ['vermont' => $row('America/New_York', $days), 'maine' => $row('America/New_York', $days), 'japan' => $row('Asia/Tokyo', $days),
            'later' => $row('America/New_York', ['2027-01-10' => $day('powder', true, true)]), 'over' => $row('America/New_York', ['2027-01-07' => $day('good')])];
        $drawn = [];
        $now = Carbon::parse('2027-01-08 22:00', 'America/New_York')->utc(); // Saturday noon in Japan
        $next = new NextDay($ratings, $now, function ($d) use (&$drawn) {
            $drawn[] = $d;
            return "{$d['short']} {$d['rating']}" . ($d['early'] ? ' early' : '') . ($d['check'] ? '?' : '');
        });
        $this->assertSame(['Fri poor', 'Fri poor', 'Sat good', 'Sun powder early?', '', ''], array_map([$next, 'of'], ['vermont', 'maine', 'japan', 'later', 'over', 'nowhere']));
        $this->assertCount(3, $drawn, 'each kind is drawn once');
        // The same day as everywhere else has it.
        foreach ($ratings as $slug => $r) {
            $this->assertSame(DayRatings::next($slug, $now, $ratings)['rating'] ?? '', explode(' ', $next->of($slug))[1] ?? '', $slug);
        }
        // After midnight, the day before is gone.
        $this->assertSame('Sat good', (new NextDay($ratings, $now->copy()->addHours(3), fn ($d) => "{$d['short']} {$d['rating']}"))->of('vermont'));
    }

    public function testEveryListBoardAndTableShowsIt()
    {
        $this->travelTo(Carbon::parse('2027-01-08 20:00', 'America/New_York'));
        Resort::query()->update(['is_enabled' => false]);
        foreach (['killington-resort', 'okemo-mountain-resort', 'stowe-mountain-resort'] as $slug) {
            Resort::where('slug', $slug)->update(['is_enabled' => true, 'last_tier' => 'great', 'last_snow_24h_in' => 3, 'last_snow_48h_in' => 4, 'last_snow_72h_in' => 5, 'last_sm_hours_48' => 20, 'last_sm_coldest_wb' => -8]);
        }
        $this->assertSame(3, Resort::isEnabled()->count());
        $this->rated(['killington-resort' => ['2027-01-09' => 'good'], 'okemo-mountain-resort' => ['2027-01-09' => ['fair', ['kinds' => ['unopened']]]]]);
        $this->rated(['stowe-mountain-resort' => ['2027-01-09' => 'powder']], 30); // too long ago to say
        $beside = function (string $path, string $slug) {
            $page = $this->get($path)->assertStatus(200)->getContent();
            // Up to the end of its cell or row.
            preg_match_all('#href="[^"]*/resorts/' . $slug . '"[^>]*>(.*?)(?:</th>|</li>)#s', $page, $m);
            return array_map(fn ($html) => trim(preg_replace('/\s+/', ' ', strip_tags($html))), array_filter($m[1], fn ($html) => str_contains($html, 'verdict-pill')));
        };
        foreach (['/open-now', '/most-snowmaking', '/snow-forecast', '/snowmaking-forecast', '/resorts/vermont', '/resorts/northeast', '/passes/ikon'] as $path) {
            $this->assertStringContainsString('Sat Good', implode('|', $beside($path, 'killington-resort')), $path);
            $this->assertSame([], $beside($path, 'stowe-mountain-resort'), "{$path}: nothing for an old forecast");
            $page = $this->get($path)->getContent();
            $this->assertSame(1, substr_count($page, 'class="rating-note"'), "{$path} explains it once");
            $this->assertMatchesRegularExpression('#class="rating-note">.*?/how-it-works\#rating-a-day"#', $page, $path);
        }
        $this->assertStringContainsString('Sat Fair?', implode('|', $beside('/open-now', 'okemo-mountain-resort')), 'a day it may not be open is marked');
    }

    /** lists.js sorts by data-at, filters by data-on and puts the groups together by data-part. */
    public function testListRowsSayWhereTheyAreAndWhichPassesCoverThem()
    {
        Passes::useSeasons([['season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-06-30', 'passes' => [
            ['id' => 'p', 'name' => 'P', 'operator' => 'P', 'url' => 'x', 'products' => [['id' => 'p-full'], ['id' => 'p-day']], 'resorts' => [['slug' => 'test-peak', 'access' => ['p-full' => [], 'p-day' => []]]]],
            ['id' => 'q', 'name' => 'Q', 'operator' => 'Q', 'url' => 'x', 'products' => [['id' => 'q']], 'resorts' => [['slug' => 'test-peak', 'access' => ['q' => []]]]],
        ]]]);
        $this->travelTo(Carbon::parse('2027-01-08 12:00', 'America/New_York'));
        $this->resort('test-peak');
        ResortLists::$kept = $facts = ResortLists::facts();
        $this->assertSame(['44.53,-72.78', 'p-full p-day q'], [$facts['test-peak']['at'], $facts['test-peak']['on']]);
        $this->assertSame('', $facts['killington-resort']['on']);

        foreach (ResortLists::pages() as $url => $name) {
            $path = parse_url($url, PHP_URL_PATH);
            $page = $this->get($path)->assertStatus(200)->getContent();
            $topic = explode('/', $path)[1];
            $this->assertSame(1, substr_count($page, 'data-near-bar="' . $topic . '"'), $path);
            // Every row of every group: a place, and its group a part; a group that leaves its rows' state out says it.
            preg_match_all('#<section class="list-card resort-list__group"([^>]*)>(.*?)</section>#s', $page, $groups, PREG_SET_ORDER);
            $this->assertNotEmpty($groups, $path);
            $parts = [];
            foreach ($groups as [, $attributes, $html]) {
                $this->assertMatchesRegularExpression('/data-part="([a-z-]+)"/', $attributes, $path);
                preg_match('/data-part="([a-z-]+)"/', $attributes, $m);
                $parts[$m[1]] = true;
                $rows = preg_match_all('#<(tr|li)[^>]*>(?:<th scope="row">)?<a href="[^"]*/resorts/#', $html);
                $this->assertGreaterThan(0, $rows, $path);
                $this->assertSame($rows, preg_match_all('#<(tr|li) data-at="-?\d+(\.\d+)?,-?\d+(\.\d+)?"#', $html), $path);
                $this->assertTrue(str_contains($attributes, 'data-st="') || str_contains($html, 'top-list__state'), "{$path}: each row's state is known");
            }
            $this->assertSame(['overnight-parking' => ['yes', 'ask-first', 'winter-camping', 'not-allowed'], 'uphill-skiing' => ['yes', 'not-allowed'], 'most-snowmaking' => ['yes', 'no-snowmaking']][$topic] ?? ['yes'], array_keys($parts), $path);
        }
        $open = $this->get('/open-now')->getContent();
        $this->assertStringContainsString('<tr data-at="44.53,-72.78" data-on="p-full p-day q" data-off>', $open, "one we can't confirm is open isn't among the nearest open");
    }

    public function testAWayOnFromTheLostSkiAreasAndTheWidget()
    {
        \DB::table(\AlbrightLabs\CanTheyMakeSnow\Classes\LostSkiAreas::TABLE)->delete();
        foreach (['VT' => 3, 'RI' => 1, 'IA' => 1] as $state => $n) {
            for ($i = 1; $i <= $n; $i++) {
                \DB::table(\AlbrightLabs\CanTheyMakeSnow\Classes\LostSkiAreas::TABLE)->insert(['openskimap_id' => "{$state}{$i}", 'name' => "Old {$state} {$i}", 'slug' => strtolower("old-{$state}-{$i}"), 'state' => $state, 'lat' => 44, 'lon' => -72,
                    'skimap_id' => '1', 'lift_count' => 0, 'run_count' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $tracked = Resort::isEnabled()->where('state', 'VT')->count();
        $page = html_entity_decode(preg_replace('/\s+/', ' ', strip_tags($html = $this->get('/lost-ski-areas')->assertStatus(200)->getContent())));
        $this->assertStringContainsString("Vermont 3 · {$tracked} resorts in Vermont now", $page);
        $this->assertStringContainsString('/open-now#nearest"', $html);
        $this->assertMatchesRegularExpression('#Old RI 1\s*</dd>#', $html, 'none tracked there, no link');
        $this->get('/embed')->assertStatus(200)->assertSee('If you want a forecast, each resort has its own page.')->assertSee('Add a snowmaking widget to your site');
        $this->get('/features')->assertStatus(200)->assertSee('The next seven ski days')->assertDontSee('next three ski days');
    }
}
