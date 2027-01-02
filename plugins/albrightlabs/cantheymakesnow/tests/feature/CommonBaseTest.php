<?php

use AlbrightLabs\CanTheyMakeSnow\Classes\DayRatings;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHistory;

require_once __DIR__ . '/SiteTestCase.php';

/** What the parts of releases 1 to 4 share: kept ratings, DayRatings, the scripts' helpers, and no visit log. */
class CommonBaseTest extends SiteTestCase
{
    public function testTheVisitLogStaysOffAndItsCookieIsDropped()
    {
        $this->assertFalse((bool) \Dashboard\Models\DashboardSetting::instance()->traffic_stats_enabled);
        $cookie = fn ($r) => collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === 'oc_clid');
        $this->assertNull($cookie($this->get('/compare')->assertStatus(200)));
        $dropped = $cookie($this->withUnencryptedCookie('oc_clid', 'old')->get('/compare')->assertStatus(200));
        $this->assertNotNull($dropped);
        $this->assertTrue($dropped->isCleared());
    }

    public function testEachDaysRatingIsKeptWithItsForecast()
    {
        $day = ['smHours' => 3, 'greatHours' => 1, 'coldestWb' => -5.0, 'snowIn' => 1.0, 'highC' => -2.0, 'lowC' => -9.0, 'hoursCovered' => 24];
        $rows = ResortHistory::snapshotRows(7, ['timeZone' => 'America/New_York', 'daily' => [['date' => '2027-01-02'] + $day, ['date' => '2027-01-03'] + $day],
            'resort' => ['verdict' => ['days' => [['date' => '2027-01-03', 'rating' => 'good', 'score' => 2]]]]], \Carbon\Carbon::parse('2027-01-02 15:00', 'UTC'));
        $this->assertSame([[null, null], ['good', 2]], array_map(fn ($r) => [$r['rating'], $r['score']], $rows));
        // And through the table, from a page view.
        $this->resort('test-peak');
        $this->get('/resorts/test-peak')->assertStatus(200);
        $this->assertGreaterThan(2, \DB::table(ResortHistory::SNAPSHOTS)->whereNotNull('rating')->count());
    }

    public function testDayRatingsReadWhatIsStored()
    {
        $now = \Carbon\Carbon::parse('2027-01-09 03:00', 'UTC'); // Friday evening in New York
        \Carbon\Carbon::setTestNow($now);
        $resort = $this->resort('test-peak');
        $old = $this->resort('old-peak', -72.9);
        $days = [['date' => '2027-01-07', 'rating' => 'poor', 'score' => 0], ['date' => '2027-01-08', 'rating' => 'good', 'score' => 2, 'kinds' => ['snow'], 'new' => 3.0],
            ['date' => '2027-01-09', 'rating' => 'powder', 'score' => 3, 'kinds' => ['unopened']], ['date' => '2027-01-10', 'rating' => 'fair', 'score' => 1, 'early' => true]];
        foreach ([[$resort, 1], [$old, 30]] as [$r, $hours]) {
            $r->newQuery()->whereKey($r->id)->update(['last_checked_at' => $now->copy()->subHours($hours), 'time_zone' => 'America/New_York', 'last_verdict' => json_encode(['days' => $days])]);
        }
        $all = DayRatings::all();
        $this->assertSame(['test-peak'], array_keys($all), 'one checked over a day ago has nothing to say');
        $got = DayRatings::days('test-peak', $now, $all);
        $this->assertSame([['Today', 'Good', false, false], ['Tomorrow', 'Powder day', true, false], ['Sunday', 'Fair', false, true]], array_map(fn ($d) => [$d['name'], $d['label'], $d['check'], $d['early']], $got));
        $this->assertSame('2027-01-08', DayRatings::next('test-peak', $now, $all)['date']);
        $this->assertNull(DayRatings::next('nowhere', $now, $all));
        \Carbon\Carbon::setTestNow();
    }

    public function testEveryPartIsLoadedOnce()
    {
        $theme = dirname(__DIR__, 5) . '/themes/site';
        $layout = file_get_contents("{$theme}/layouts/default.htm");
        foreach (['js', 'css'] as $kind) {
            foreach (glob("{$theme}/assets/{$kind}/parts/*.{$kind}") as $file) {
                $this->assertSame(1, substr_count($layout, "assets/{$kind}/parts/" . basename($file)), $file);
            }
        }
    }

    public function testEveryStyleRuleIsWhole()
    {
        // Half a rule left behind makes a browser drop the next one, silently.
        foreach ([...glob(dirname(__DIR__, 5) . '/themes/site/assets/css/*.css'), ...glob(dirname(__DIR__, 5) . '/themes/site/assets/css/parts/*.css')] as $file) {
            $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents($file));
            $this->assertSame(substr_count($css, '{'), substr_count($css, '}'), basename($file));
            $this->assertDoesNotMatchRegularExpression('/\}\s*[a-z-]+\s*:[^{};]*;/', $css, basename($file) . ': a line outside any rule');
        }
    }
}
