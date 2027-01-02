<?php

use AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use Carbon\Carbon;

require_once __DIR__ . '/SiteTestCase.php';

/** "Your hills and your settings": the widget data's extra keys, one place to set up, the menu, and the starting point offered after a search. */
class SetupTest extends SiteTestCase
{
    /** What embed.js and other sites' pages read: never fewer, never renamed. */
    const WIDGET_KEYS = ['slug', 'lat', 'lon', 'snow48In', 'name', 'state', 'stateLabel', 'url', 'source', 'fresh', 'checkedAt', 'answer', 'natural', 'tier', 'wetBulb', 'snow48', 'snowmakingHours48', 'snowmakingStarts', 'daily', 'verdict'];

    public function tearDown(): void
    {
        Passes::useSeasons(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function passes(): void
    {
        $at = [['slug' => 'test-peak', 'name' => 'Test-peak', 'state' => 'VT', 'source' => 'https://example.com/test-peak', 'access' => [
            // Blacked out today and tomorrow, and a holiday too far ahead to matter this week.
            'big' => ['days' => 5, 'blackouts' => [['2027-01-02', '2027-01-09'], ['2027-02-13', '2027-02-15']]],
            'mid' => ['days' => 'unlimited', 'offDays' => ['sat', 'sun']],
            'hush' => ['days' => null, 'blackoutsUnstated' => true],
        ]]];
        Passes::useSeasons([['season' => '2026-27', 'starts' => '2026-10-01', 'ends' => '2027-05-31', 'passes' => [[
            'id' => 'big', 'name' => 'Big Pass', 'operator' => 'X', 'url' => 'https://example.com', 'checkedOn' => '2026-12-18',
            'products' => [['id' => 'big', 'name' => 'Big Pass'], ['id' => 'mid', 'name' => 'Big Midweek Pass'], ['id' => 'hush', 'name' => 'Big Hush Pass'], ['id' => 'other', 'name' => 'Big Other Pass']],
            'resorts' => $at]]]]);
    }

    public function testTheWidgetsDataKeepsItsKeysAndSaysMore()
    {
        Carbon::setTestNow(Carbon::parse('2027-01-08 15:00', 'America/New_York')); // a Friday
        $this->passes();
        $peak = $this->resort('test-peak');
        $peak->time_zone = 'America/New_York';
        $peak->last_checked_at = now();
        $peak->forceSave();
        \DB::table(LiftStatus::TABLE)->insert(['resort_id' => $peak->id, 'source' => 'vail', 'lifts_open' => 14, 'lifts_total' => 22, 'lifts' => '[]', 'trails' => '[]', 'reported_at' => now('UTC')->subMinutes(20), 'fetched_at' => now('UTC')->subMinutes(5)]);
        $r = $this->get('/embed/test-peak.json')->assertStatus(200)->assertHeader('Access-Control-Allow-Origin', '*')->assertHeader('Cache-Control', 'max-age=900, public');
        $data = $r->json();
        $this->assertSame(array_merge(self::WIDGET_KEYS, ['today', 'lifts', 'passes']), array_keys($data), 'keys are added at the end, none changed');
        $this->assertSame(['word' => '14 of 22 lifts', 'kind' => 'running', 'hours' => null], $data['today']);
        $this->assertSame(['open' => 14, 'total' => 22], $data['lifts']);
        // Only the products good here, with the next seven days each is no use.
        $this->assertSame(['big', 'mid', 'hush'], array_keys($data['passes']));
        $this->assertSame(['name' => 'Big Pass', 'days' => '5 days', 'unstated' => false, 'blackedOut' => ['2027-01-08', '2027-01-09'], 'notValid' => []], $data['passes']['big']);
        $this->assertSame(['name' => 'Big Midweek Pass', 'days' => 'Unlimited', 'unstated' => false, 'blackedOut' => [], 'notValid' => ['2027-01-09', '2027-01-10']], $data['passes']['mid']);
        $this->assertSame([null, true], [$data['passes']['hush']['days'], $data['passes']['hush']['unstated']]);
    }

    public function testAResortWithNothingKnownStillAnswers()
    {
        Passes::useSeasons([]);
        $this->resort('test-peak');
        $r = $this->get('/embed/test-peak.json')->assertStatus(200);
        $data = $r->json();
        $this->assertNull($data['today']['word']);
        $this->assertNull($data['lifts']);
        // An object even when empty, so a product can always be looked up in it.
        $this->assertStringContainsString('"passes":{}', $r->getContent());
        $this->get('/embed/nowhere.json')->assertStatus(404);
    }

    public function testYesterdaysFactsSayNothingAboutToday()
    {
        $row = ['name' => 'Test Peak', 'state' => 'VT', 'url' => 'x', 'timeZone' => 'America/New_York', 'facts' => ['date' => '2027-01-08', 'word' => 'Yes', 'kind' => 'open', 'hours' => '9 AM to 4 PM']];
        $embed = fn (string $at) => \AlbrightLabs\CanTheyMakeSnow\Classes\Embed::data($row, Carbon::parse($at, 'America/New_York'))['today'];
        $this->assertSame(['word' => 'Yes', 'kind' => 'open', 'hours' => '9 AM to 4 PM'], $embed('2027-01-08 23:50'));
        $this->assertNull($embed('2027-01-09 00:10'));
    }

    public function testOnePlaceToSetUp()
    {
        $home = $this->get('/')->assertStatus(200)->getContent();
        $this->assertSame(1, substr_count($home, 'data-setup data-placement="home"'));
        // It replaces the pass prompt there, and there's one pass picker in it and one in the pass card.
        $this->assertStringNotContainsString('Have a season pass?', $home);
        $this->assertSame(2, substr_count($home, 'data-pass-choice'));
        $mine = $this->get('/my-resorts')->assertStatus(200)->getContent();
        $this->assertSame(1, substr_count($mine, 'data-setup>'));
        $this->assertStringNotContainsString('data-pass-prompt-hide', $mine);
        // A place typed here is never part of an address: the field has no name.
        preg_match('/<input[^>]*id="setupFrom"[^>]*>/', $mine, $m);
        $this->assertStringNotContainsString(' name=', $m[0]);
        // The boards keep their short prompt, and have no second set of controls.
        foreach (['/snow-forecast', '/snowmaking-forecast'] as $path) {
            $board = $this->get($path)->assertStatus(200)->getContent();
            $this->assertStringContainsString('Have a season pass?', $board);
            $this->assertStringNotContainsString('data-setup', $board);
        }
    }

    public function testTheSetupsDistancesAreTheOnesTheScriptsKnow()
    {
        $js = file_get_contents(dirname(__DIR__, 5) . '/themes/site/assets/js/site.js');
        preg_match('/NEAR_RADII = \[([\d, ]+)\]/', $js, $m);
        preg_match('#data-setup-far>(.*?)</select>#s', $this->get('/my-resorts')->getContent(), $select);
        preg_match_all('/data-mi="(\d+)"/', $select[1], $miles);
        $this->assertSame(array_map('intval', explode(',', $m[1])), array_map('intval', $miles[1]));
        foreach ([1, 2, 3, 4, 5, 6] as $h) {
            $this->assertStringContainsString("value=\"h{$h}\"", $select[1]);
        }
    }

    public function testTheMenu()
    {
        $this->resort('test-peak');
        $menu = function (string $path) {
            preg_match('#<nav class="site-header__nav".*?</nav>#s', $this->get($path)->assertStatus(200)->getContent(), $m);
            preg_match_all('#<a(?<extra> class="site-header__nav-extra")?\s*href="(?<url>[^"]+)"(?<here> aria-current="page")?>(?<name>[^<]+)</a>#', $m[0], $links, PREG_SET_ORDER);
            return $links;
        };
        $names = fn ($links, $extra) => array_values(array_map(fn ($l) => $l['name'], array_filter($links, fn ($l) => ($l['extra'] !== '') === $extra)));
        $links = $menu('/passes');
        $this->assertSame(['Snow forecast', 'Snowmaking', 'Trip planner', 'Compare', 'Ski resorts', 'Passes', 'My resorts', 'Alerts'], $names($links, false));
        $this->assertSame('Will it snow?', $names($links, true)[0]);
        $here = fn ($path) => array_values(array_map(fn ($l) => $l['name'], array_filter($menu($path), fn ($l) => $l['here'] !== '')));
        $this->assertSame(['Passes'], $here('/passes'));
        $this->assertSame(['Passes'], $here('/passes/ikon'));
        $this->assertSame(['Passes'], $here('/passes/planner'));
        $this->assertSame(['My resorts'], $here('/my-resorts'));
        $this->assertSame(['Will it snow?'], $here('/will-it-snow'));
        $this->assertSame(['Ski resorts'], $here('/resorts/test-peak'));
        $this->assertSame([], $here('/'));
        // Still one tap away on a computer.
        $this->assertMatchesRegularExpression('#<footer.*href="[^"]*/will-it-snow"#s', $this->get('/passes')->getContent());
    }

    public function testThePassFinderOffersItsPlaceAsTheStartingPoint()
    {
        $this->resort('test-peak');
        $this->passes();
        // A point NOAA names.
        $page = $this->get('/passes?lat=44.5&lon=-72.7&radius=100')->assertStatus(200)->getContent();
        $this->assertMatchesRegularExpression('/data-offer-near data-label="Stowe, VT" data-lat="44.5" data-lon="-72.7" hidden/', $page);
        // Nothing looked up, nothing offered.
        $this->assertStringNotContainsString('data-offer-near', $this->get('/passes?r=test-peak')->assertStatus(200)->getContent());
        $this->assertStringNotContainsString('data-offer-near', $this->get('/passes')->assertStatus(200)->getContent());
    }
}
