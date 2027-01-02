<?php

use Carbon\Carbon;
use AlbrightLabs\CanTheyMakeSnow\Classes\GettingThere;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours;
use AlbrightLabs\CanTheyMakeSnow\Classes\NightSkiing;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\PassPlanner;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus;
use AlbrightLabs\CanTheyMakeSnow\Classes\SkiCulture;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

require_once __DIR__ . '/SiteTestCase.php';

/** /trip-planner: must-haves, what fits when nothing does, the answer above the list, and the ways on from it. */
class TripPlannerPageTest extends SiteTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        // Friday morning in Vermont.
        Carbon::setTestNow(Carbon::parse('2027-01-08 09:00', 'America/New_York'));
        Resort::query()->update(['is_enabled' => false]);
        foreach ([LiftHours::class, NightSkiing::class, GettingThere::class, SeasonStatus::class, SkiCulture::class] as $class) {
            $class::use(['resorts' => []]);
        }
        Passes::useSeasons([['season' => '2026-27', 'starts' => '2026-11-01', 'ends' => '2027-05-31', 'passes' => []]]);
    }

    public function tearDown(): void
    {
        foreach ([LiftHours::class, NightSkiing::class, GettingThere::class, SeasonStatus::class, SkiCulture::class] as $class) {
            $class::use(null);
        }
        Passes::useSeasons(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A resort with a forecast: $ratings from today on. */
    private function hill(string $slug, array $ratings, ?int $vertical = 1000, array $more = []): Resort
    {
        $scores = ['closed' => -1, 'poor' => 0, 'fair' => 1, 'good' => 2, 'powder' => 3];
        $r = $this->resort($slug, $more['lon'] ?? -72.78);
        $dates = array_map(fn ($i) => Carbon::parse('2027-01-08')->addDays($i)->toDateString(), range(0, 6));
        $r->newQuery()->whereKey($r->id)->update($more + ['time_zone' => 'America/New_York', 'base_elev_ft' => $vertical ? 1000 : null, 'summit_elev_ft' => $vertical ? 1000 + $vertical : null, 'last_checked_at' => Carbon::now('UTC'),
            'last_daily' => json_encode(array_map(fn ($d) => ['date' => $d, 'label' => 'x', 'smHours' => 5, 'snowIn' => 1.0], $dates)),
            'last_verdict' => json_encode(['days' => array_map(fn ($d, $i) => ['date' => $d, 'rating' => $x = $ratings[$i] ?? end($ratings), 'score' => $scores[$x], 'early' => false, 'reason' => null, 'kinds' => []], $dates, array_keys($dates))])]);
        return $r;
    }

    private function text(string $url): string
    {
        $html = $this->get($url)->assertStatus(200)->getContent();
        return html_entity_decode(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags(preg_replace('#<(script|style)\b.*?</\1>|<span class="u-[xc]">.*?</span>#s', '', $html))))), ENT_QUOTES);
    }

    /** The names on the list, in order. */
    private function names(string $url): array
    {
        preg_match_all('#data-rank="\d+".*?<a href="[^"]*">([^<]+)</a>#s', $this->get($url)->assertStatus(200)->getContent(), $m);
        return $m[1];
    }

    public function testMustHavesKeepTheResortsThatHaveThemAndCountTheRest()
    {
        $this->hill('lit-peak', ['good'], 1200);
        $this->hill('dark-peak', ['good'], 1200);
        $this->hill('silent-peak', ['good'], 1200);
        $this->hill('lit-bump', ['good'], 300);
        $sat = ['schedule' => [['days' => ['sat'], 'close' => '21:00']], 'extra' => [], 'season' => null, 'source' => 'https://example.com'];
        NightSkiing::use(['resorts' => ['lit-peak' => $sat, 'lit-bump' => $sat], 'none' => ['dark-peak' => ['source' => 'https://example.com']]]);
        $url = '/trip-planner?state=VT&from=2027-01-08&to=2027-01-10&has[]=night&vert=1000';
        $this->assertSame(['Lit-peak'], $this->names($url));
        $page = $this->text($url);
        $this->assertStringContainsString('Fri, Jan 8 to Sun, Jan 10. Must have: night skiing, 1,000 ft or more of vertical', $page);
        $this->assertStringContainsString("Left out: 2 that don't offer all of it and 1 we don't know about.", $page);
        $this->assertStringContainsString('1,200 ft vertical · 15 h of snowmaking · best day Fri', $page);
        $this->assertStringContainsString('Night skiing Sat until 9 PM', $page);
        $this->assertStringContainsString("Left out: 1 that doesn't offer it and 1 we don't know about.", $this->text('/trip-planner?state=VT&from=2027-01-08&to=2027-01-10&has[]=night'));
        $this->assertStringContainsString('Left out: 1 that is smaller.', $this->text('/trip-planner?state=VT&from=2027-01-08&to=2027-01-10&vert=1000'));
        // The form keeps them.
        $this->get($url)->assertSee('value="night" checked', false)->assertDontSee('value="train" checked', false)->assertSee('<option value="1000" data-ft="1000" data-m="300" selected>', false);
        $this->get('/trip-planner?state=VT')->assertSee('value="state" form="" autocomplete="off" class="form-check-input" checked', false)->assertDontSee('value="near" form="" autocomplete="off" class="form-check-input" checked', false);
        // On a Friday alone there's no night skiing: what would fit is offered, and does.
        $none = $this->get('/trip-planner?state=VT&from=2027-01-08&to=2027-01-08&has[]=night&vert=1000')->assertStatus(200)->assertSee('Nothing fits in Vermont')->getContent();
        $this->assertMatchesRegularExpression('#<a href="([^"]+)" rel="nofollow"><span class="tiles__name">Without night skiing</span> <span>3 resorts</span>#', $none);
        preg_match('#<a href="([^"]+)" rel="nofollow"><span class="tiles__name">Any of the next seven days</span> <span>1 resort</span>#', $none, $m);
        $this->assertSame(['Lit-peak'], $this->names(html_entity_decode($m[1])));
    }

    public function testTrainLotAndUphillInWords()
    {
        $this->hill('test-peak', ['good']);
        $this->hill('other-peak', ['good']);
        $from = ['source' => 'https://example.com/rules', 'checked' => '2027-01-05'];
        GettingThere::use(['resorts' => ['test-peak' => ['text' => 'Ethan Allen Express from New York to the village.', 'train' => 'near', 'source' => 'https://example.com']]]);
        SkiCulture::use(['resorts' => ['test-peak' => ['overnight' => ['lot' => 'yes', 'rv' => true] + $from, 'uphill' => ['allowed' => 'limited', 'pass' => true] + $from], 'other-peak' => ['overnight' => ['lot' => 'ask'] + $from]]]);
        $url = '/trip-planner?state=VT&has[]=uphill&has[]=train&has[]=lot';
        $page = $this->text($url);
        $this->assertSame(['Test-peak'], $this->names($url));
        $this->assertStringContainsString('Train, then a bus or shuttle · Overnight in the lot: RV or camper van · Uphill with limits', $page);
        $this->assertStringContainsString('Left out: 1 that says to ask first.', $page);
        $this->assertStringNotContainsString('We only know about', $page);
    }

    public function testRulesWeOnlyHaveForNorthAmericaAreNotUsedElsewhere()
    {
        $this->hill('test-alm', ['good'], 1000, ['state' => 'AT-7', 'lat' => 47.2, 'lon' => 11.4, 'time_zone' => 'Europe/Vienna']);
        $url = '/trip-planner?state=AT-7&has[]=lot&has[]=uphill';
        $this->assertSame(['Test-alm'], $this->names($url));
        $page = $this->text($url);
        $this->assertStringContainsString("We only know about sleeping in the lot and uphill skiing in the US and Canada, so this list doesn't go by those.", $page);
        $this->assertStringNotContainsString('Must have: sleeping', $page);
    }

    public function testTheAnswerComesFirst()
    {
        $this->hill('fair-peak', ['poor', 'fair', 'poor', 'poor', 'good']);
        $this->hill('poor-peak', ['poor', 'poor', 'poor', 'poor']);
        $url = '/trip-planner?state=VT&from=2027-01-08&to=2027-01-10';
        $page = $this->text($url);
        $this->assertStringContainsString('No day here is rated Good or better. The best is Saturday at Fair-peak, rated Fair. Tuesday, Jan 12 looks better: Good at Fair-peak. See all seven days →', $page);
        $week = $this->text('/trip-planner?state=VT&from=2027-01-08&to=2027-01-14');
        $this->assertStringContainsString('Best day: Tuesday at Fair-peak, rated Good. 1 of 2 resorts has a day rated Good or better.', $week);
        $this->assertStringContainsString('No day here is rated better than Poor.', $this->text('/trip-planner?state=VT&from=2027-01-08&to=2027-01-08'));
        $this->assertStringContainsString('Best on Tuesday: Fair-peak, rated Good. 1 of 2 resorts is rated Good or better.', $this->text('/trip-planner?state=VT&from=2027-01-12&to=2027-01-12'));
    }

    public function testAListWithBothCountriesHasAnAnswerForEach()
    {
        $this->hill('us-peak', ['fair']);
        $this->hill('mont-test', ['good'], 1000, ['state' => 'QC', 'lat' => 45.3, 'lon' => -72.6]);
        $page = $this->get('/trip-planner?lat=44.5&lon=-72.7&radius=100&near=Stowe')->assertStatus(200)->getContent();
        foreach (['both' => 'Mont-test', 'us' => 'No day here', 'ca' => 'Mont-test'] as $who => $says) {
            $this->assertMatchesRegularExpression('#data-trip-lead="' . $who . '">(?:(?!</p>).)*' . $says . '#s', $page);
        }
        $this->assertStringContainsString('country-filter', $page);
        // One country, one answer, and no menu for it.
        $this->assertStringNotContainsString('data-trip-lead', $this->get('/trip-planner?state=VT')->getContent());
    }

    public function testComparingAndThePassPlannerFromTheList()
    {
        foreach (['a-peak', 'b-peak', 'c-peak', 'd-peak', 'e-peak'] as $slug) {
            $this->hill($slug, ['good']);
        }
        $page = $this->get('/trip-planner?state=VT&from=2027-01-09&to=2027-01-10')->assertStatus(200)
            ->assertSee('/compare?r=a-peak,b-peak,c-peak,d-peak" data-trip-top>compare the top four</a>', false)
            ->assertSee('form="tripCompare" name="r[]" value="e-peak"', false)->getContent();
        preg_match('#/passes/planner\?plan=([^"]+)"#', $page, $m);
        $this->assertSame(['a-peak', 'b-peak', 'c-peak'], array_column($rows = PassPlanner::parse(html_entity_decode($m[1])), 'slug'));
        $this->assertSame(['slug' => 'a-peak', 'days' => 2, 'from' => '2027-01-09', 'to' => '2027-01-10'], $rows[0]);
        // Without scripts the ticks are a plain form.
        $this->get('/compare?r[]=a-peak&r[]=c-peak')->assertStatus(200)->assertSee('A-peak')->assertSee('C-peak');
        // One alone has nothing to compare with.
        Resort::whereIn('slug', ['b-peak', 'c-peak', 'd-peak', 'e-peak'])->update(['is_enabled' => false]);
        $this->get('/trip-planner?state=VT&from=2027-01-09&to=2027-01-10')->assertDontSee('data-trip-top>', false)->assertDontSee('name="r[]"', false)->assertSee('At A-peak.');
    }

    public function testNothingInRangeOffersTheDistanceThatFindsSome()
    {
        $this->hill('far-peak', ['good'], 1000, ['lat' => 46.5]); // about 138 miles north of Stowe
        $page = $this->get('/trip-planner?lat=44.5&lon=-72.78&radius=50')->assertStatus(200)->getContent();
        preg_match('#<a href="([^"]+)" rel="nofollow"><span class="tiles__name">Within .*?</span></span> <span>1 resort</span>|<a href="([^"]+)" rel="nofollow"><span class="tiles__name">Within#', $page, $m);
        $url = html_entity_decode($m[1] ?: $m[2]);
        $this->assertStringContainsString('radius=150', $url);
        $this->assertSame(['Far-peak'], $this->names($url));
        // Too far and too small: no one thing helps, so both go.
        $page = $this->text('/trip-planner?lat=44.5&lon=-72.78&radius=50&vert=2000');
        $this->assertMatchesRegularExpression('/What would fit Within 150 miles, without the must-haves 1 resort/', $page);
    }

    public function testOnceTodaysLiftsAreDoneItSaysSoAndPointsToTomorrow()
    {
        $this->hill('test-peak', ['good']);
        $r = Resort::where('slug', 'test-peak')->first();
        // As kept in the evening: the ratings start tomorrow.
        $r->newQuery()->whereKey($r->id)->update(['last_verdict' => json_encode(['days' => array_slice($r->last_verdict['days'], 1)])]);
        $page = $this->get('/trip-planner?state=VT&from=2027-01-08&to=2027-01-08')->assertStatus(200)->assertSee('The lifts are done for today at this resort.')->assertSee('trip-results__over">Over</span>', false)->getContent();
        $this->assertStringContainsString('?state=VT&amp;from=2027-01-09&amp;to=2027-01-09" rel="nofollow">See tomorrow', $page);
    }

    public function testAfterThreeTheDaysStartTomorrow()
    {
        $this->hill('test-peak', ['good']);
        $this->get('/trip-planner?state=VT')->assertSee('<option value="2027-01-08" selected>Today</option>', false);
        Carbon::setTestNow(Carbon::parse('2027-01-08 15:30', 'America/New_York'));
        $this->get('/trip-planner?state=VT')->assertSee('<option value="2027-01-09" selected>Tomorrow</option>', false)->assertSee('<option value="2027-01-11" selected>', false);
        // Today can still be picked.
        $this->get('/trip-planner?state=VT&from=2027-01-08&to=2027-01-08')->assertSee('<option value="2027-01-08" selected>Today</option>', false);
    }

    public function testAResortWithoutSnowmakingIsNeverGivenHoursOfIt()
    {
        $slug = \AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts::naturalSlugs()[0];
        Resort::where('slug', $slug)->delete(); // (seeded, switched off)
        $this->hill($slug, ['good']);
        $page = $this->text('/trip-planner?state=VT');
        $this->assertStringContainsString('vertical · natural snow only', $page);
        $this->assertStringNotContainsString('h of snowmaking', $page);
    }

    public function testWhateverIsInTheAddressThePageHolds()
    {
        $this->hill('test-peak', ['good']);
        foreach (['has=night', 'has[]=sauna', 'has[][]=night', 'has[a][b]=c', 'vert[]=500', 'vert=99999', 'vert=-1', 'has[]=' . str_repeat('x', 5000), 'from[]=x&to=zz', 'radius[]=5', 'pass[]=ikon'] as $query) {
            $this->get("/trip-planner?state=VT&{$query}")->assertStatus(200);
        }
    }
}
