<?php

use Illuminate\Support\Facades\Http;
use AlbrightLabs\CanTheyMakeSnow\Classes\NoaaClient;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowReport;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Models\ResortHour;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscriber;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;

/**
 * Pages, routes and jobs, against an in-memory database and a fake NOAA.
 */
class SiteTest extends PluginTestCase
{
    protected $useTransactions = true;

    private bool $noaaUp = true;
    private int $noaaRequests = 0;

    /** The fake grid forecast's Last-Modified; change it to "publish" a new forecast. */
    private string $gridLastModified = 'Wed, 16 Dec 2026 06:30:12 GMT';

    /** Grid forecasts sent in full, and answered 304 (not modified). */
    private int $gridDownloads = 0;
    private int $gridNotModified = 0;

    private int $openMeteoRequests = 0;
    private int $openMeteoForecasts = 0;
    private int $metNorwayRequests = 0;
    private bool $openMeteoRefuses = false;
    private bool $openMeteoKeyWorks = true;
    private array $openMeteoUrls = [];

    public function createApplication()
    {
        $app = parent::createApplication();
        // These tests migrate and cache fake forecasts: never let them near real data.
        $config = $app['config'];
        if ($config['database.default'] !== 'sqlite' || $config['database.connections.sqlite.database'] !== ':memory:' || $config['cache.default'] !== 'array') {
            throw new RuntimeException('Tests must use the in-memory database and cache. Run them with php artisan plugin:test (after config:clear).');
        }
        return $app;
    }

    public function setUp(): void
    {
        parent::setUp();
        app('router')->getRoutes()->refreshNameLookups(); // the plugin's routes load after Laravel's own refresh
        config(['services.google_maps.server_key' => null, 'services.open_meteo.key' => null]);
        Http::preventStrayRequests();
        Http::fake(fn ($request) => $this->noaa($request->url(), $request->header('If-Modified-Since')[0] ?? null));
    }

    /** Points at longitude -100 get a grid whose data is malformed. */
    private function noaa(string $url, ?string $ifModifiedSince = null)
    {
        // MET Norway, the backup outside the US: hourly for two days, then every 6 hours; no snow amounts.
        if (str_contains($url, 'api.met.no')) {
            $this->metNorwayRequests++;
            $t0 = now()->startOfHour()->timestamp;
            $steps = array_map(fn ($h) => ['time' => gmdate('Y-m-d\TH:i:s\Z', $t0 + $h * 3600), 'data' => [
                'instant' => ['details' => ['air_temperature' => -8.0, 'relative_humidity' => 60.0, 'cloud_area_fraction' => 90.0, 'wind_speed' => 4.0]],
                $h < 48 ? 'next_1_hours' : 'next_6_hours' => ['summary' => ['symbol_code' => 'snow']],
            ]], array_merge(range(0, 47), range(48, 192, 6)));
            return Http::response(['geometry' => ['coordinates' => [0, 0, 700]], 'properties' => ['timeseries' => $steps]]);
        }
        // Open-Meteo (the model snow outlook): 2 inches a day from every model, unless NOAA is "down" too.
        if (str_contains($url, 'api.open-meteo.com')) {
            $this->openMeteoRequests++;
            $this->openMeteoUrls[] = $url;
            if (str_contains($url, 'customer-api') && !$this->openMeteoKeyWorks) {
                return Http::response(['error' => true, 'reason' => 'The supplied API key is invalid.'], 400);
            }
            if ($this->openMeteoRefuses) {
                return Http::response(['error' => true, 'reason' => 'Daily API request limit exceeded. Please try again tomorrow.'], 429, ['Retry-After' => '7933']);
            }
            if (!$this->noaaUp) {
                return Http::response('', 503);
            }
            if (str_contains($url, 'models=')) {
                $dates = array_map(fn ($i) => now()->addDays($i)->toDateString(), range(0, 9));
                $models = array_fill_keys(['snowfall_sum_gfs_seamless', 'snowfall_sum_ecmwf_ifs025', 'snowfall_sum_gem_seamless'], array_fill(0, 10, 5.08));
                $places = count(explode(',', urldecode(preg_match('/latitude=([^&]+)/', $url, $m) ? $m[1] : '')));
                $one = ['daily' => ['time' => $dates] + $models];
                return Http::response($places > 1 ? array_fill(0, $places, $one) : $one, 200, ['X-RateLimit-Cost' => sprintf('%.1f', $places)]);
            }
            // The full forecast (Canada): 8 days of -8 °C at 60% with snow in the first hours.
            $this->openMeteoForecasts++;
            $t0 = now()->subDay()->startOfDay()->timestamp;
            $n = 24 * 9;
            $hourly = ['time' => array_map(fn ($h) => $t0 + $h * 3600, range(0, $n - 1))]
                + array_fill_keys(['temperature_2m', 'apparent_temperature'], array_fill(0, $n, -8.0))
                + ['relative_humidity_2m' => array_fill(0, $n, 60), 'precipitation_probability' => array_fill(0, $n, 50), 'weather_code' => array_fill(0, $n, 71),
                   'cloud_cover' => array_fill(0, $n, 90), 'wind_speed_10m' => array_fill(0, $n, 15.0), 'wind_gusts_10m' => array_fill(0, $n, 30.0),
                   'snowfall' => array_map(fn ($h) => $h >= 24 && $h < 36 ? 0.5 : 0.0, range(0, $n - 1))];
            $daily = ['time' => array_map(fn ($d) => $t0 + $d * 86400, range(0, 8)), 'temperature_2m_max' => array_fill(0, 9, -5.0), 'temperature_2m_min' => array_fill(0, 9, -12.0),
                      'snowfall_sum' => array_fill(0, 9, 2.0), 'weather_code' => array_fill(0, 9, 71), 'precipitation_probability_max' => array_fill(0, 9, 60)];
            $elevation = preg_match('/elevation=(\d+)/', $url, $m) ? (float) $m[1] : 500.0;
            // The zone of the point asked about, as Open-Meteo answers: Canada, Japan, Australia or New Zealand.
            // Several points at once come back as a list, in the order asked.
            $lons = array_map('floatval', explode(',', urldecode(preg_match('/longitude=([^&]+)/', $url, $lon) ? $lon[1] : '0')));
            $answers = array_map(fn ($x) => [
                'timezone' => match (true) { $x > 165 => 'Pacific/Auckland', $x > 145 => 'Australia/Sydney', $x > 100 => 'Asia/Tokyo', $x > 0 => 'Europe/Vienna', default => 'America/Vancouver' },
                'utc_offset_seconds' => 0, 'elevation' => $elevation, 'hourly' => $hourly, 'daily' => $daily], $lons);
            return Http::response(count($answers) > 1 ? $answers : $answers[0], 200, ['X-RateLimit-Cost' => sprintf('%.1f', 3.2 * count($answers))]);
        }
        $this->noaaRequests++;
        if (!$this->noaaUp) {
            return Http::response('', 503);
        }
        if (str_contains($url, '/points/')) {
            return Http::response(['properties' => [
                'gridId' => 'BTV', 'gridX' => str_contains($url, ',-100') ? 13 : 1, 'gridY' => 1, 'timeZone' => 'America/New_York',
                'relativeLocation' => ['geometry' => ['coordinates' => [-72.7, 44.5]], 'properties' => ['city' => 'Stowe', 'state' => 'VT']],
            ]]);
        }
        if (preg_match('#/gridpoints/BTV/(\d+),1$#', $url, $m)) {
            if ($ifModifiedSince === $this->gridLastModified) {
                $this->gridNotModified++;
                return Http::response('', 304);
            }
            $this->gridDownloads++;
            $values = fn ($value) => [['validTime' => now()->subDay()->startOfHour()->toIso8601String() . '/P9D', 'value' => $value]];
            return Http::response(['properties' => [
                'updateTime' => now()->toIso8601String(),
                'elevation' => ['value' => 500],
                'temperature' => ['uom' => 'wmoUnit:degC', 'values' => $m[1] === '13' ? 'malformed' : $values(-8)],
                'relativeHumidity' => ['values' => $values(50)],
            ]], 200, ['Last-Modified' => $this->gridLastModified]);
        }
        return Http::response('', 404);
    }

    private function resort(string $slug, float $lon = -72.78): Resort
    {
        $resort = new Resort();
        $resort->fill(['name' => ucfirst($slug), 'slug' => $slug, 'state' => 'VT', 'lat' => 44.53, 'lon' => $lon, 'is_enabled' => true]);
        $resort->save();
        return $resort;
    }

    private function subscribe(Subscriber $subscriber, Resort $resort, $confirmedAt = null): Subscription
    {
        $subscription = new Subscription();
        $subscription->subscriber_id = $subscriber->id;
        $subscription->resort_id = $resort->id;
        $subscription->snowmaking = true;
        $subscription->confirmed_at = $confirmedAt;
        $subscription->save();
        return $subscription;
    }

    private function subscriber(array $attributes = []): Subscriber
    {
        $subscriber = new Subscriber();
        $subscriber->email = 'skier@example.test';
        foreach ($attributes as $key => $value) {
            $subscriber->$key = $value;
        }
        $subscriber->save();
        return $subscriber;
    }

    public function testResortPagesSurviveNoaaOutages()
    {
        $this->resort('test-peak');
        $this->get('/resorts/no-such-resort')->assertStatus(404);
        $this->get('/resorts/test-peak')->assertStatus(200)->assertSee('Can they make snow at Test-peak?');

        // Forecast no longer fresh: the saved one is shown, but not recorded as a new check.
        $checked = Resort::where('slug', 'test-peak')->value('last_checked_at');
        $this->noaaUp = false;
        $this->travel(1)->hours();
        $this->get('/resorts/test-peak')->assertStatus(200)->assertSee('Can they make snow at Test-peak?');
        $this->assertEquals($checked, Resort::where('slug', 'test-peak')->value('last_checked_at'));

        // Nothing saved to fall back on: temporary, not "gone".
        $this->travel(2)->days();
        $this->get('/resorts/test-peak')->assertStatus(503)->assertHeader('Retry-After', '600');
    }

    /** Page not found answers like the rest of the site, with the search box and the way on; the error page needs nothing from the database. */
    public function testPageNotFoundAndTheErrorPage()
    {
        $page = $this->get('/no-such-page')->assertStatus(404)->assertSee('Can we find that page?</span> <strong>No</strong>', false)->assertSee('Page not found.')->getContent();
        $this->assertStringContainsString('<form id="lookupForm"', $page);
        $this->assertStringContainsString('id="suggestions"', $page);
        foreach (['/snow-forecast', '/snowmaking-forecast', '/resorts', '/trip-planner'] as $path) {
            $this->get($path)->assertStatus(200);
            $this->assertMatchesRegularExpression('#<nav class="trail-sign".*?href="[^"]*' . $path . '"#s', $page);
        }

        \DB::enableQueryLog();
        \DB::flushQueryLog();
        $error = (new \Cms\Classes\Controller())->run('/error');
        $html = is_string($error) ? $error : $error->getContent();
        $this->assertStringContainsString('Can we show this page?</span> <strong>Not now</strong>', $html);
        $this->assertStringContainsString('class="trail-sign"', $html);
        $this->assertStringContainsString('<footer class="site-footer">', $html);
        $this->assertStringNotContainsString('footerStates', $html);
        $ours = array_filter(array_column(\DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'albrightlabs'));
        \DB::disableQueryLog();
        $this->assertSame([], array_values($ours));
    }

    /** The admin area is off: its addresses are missing pages like any other, and nothing gives away where its routes went. */
    public function testTheAdminAreaIsOff()
    {
        if (env('ADMIN_OPEN') === true) {
            $this->markTestSkipped('The admin area is open here (ADMIN_OPEN).');
        }
        foreach (['/admin', '/admin/backend/auth/signin', '/admin/backend/auth/restore', '/admin/albrightlabs/cantheymakesnow/subscribers', '/admin/service-worker.js', '/backend', '/off-'] as $path) {
            $this->get($path)->assertStatus(404)->assertSee('Page not found')->assertDontSee('name="login"', false);
        }
        $this->post('/admin/backend/auth/signin', ['login' => 'x', 'password' => 'x', 'postback' => 1])->assertStatus(404);
        $this->assertMatchesRegularExpression('/^off-[0-9a-f]{40}$/', config('backend.uri'));
        $this->get('/privacy')->assertOk()->assertDontSee(config('backend.uri'));
    }

    public function testNoaaFallsBackOnceThenWaitsToRetry()
    {
        $this->assertTrue((new NoaaClient())->points(44.53, -72.78)['ok']);
        $this->travel(25)->hours();
        $this->noaaUp = false;
        $this->noaaRequests = 0;

        $client = new NoaaClient();
        $this->assertSame('BTV', $client->points(44.53, -72.78)['data']['properties']['gridId']);
        $this->assertTrue($client->degraded);
        $this->assertTrue((new NoaaClient())->points(44.53, -72.78)['ok']);
        $this->assertSame(1, $this->noaaRequests, 'The second visitor does not wait for NOAA again');

        // Jobs always try, and never use an old forecast.
        $this->assertSame('unavailable', (new NoaaClient(false))->points(44.53, -72.78)['error']);
        $this->assertSame(2, $this->noaaRequests);

        $this->noaaUp = true;
        $this->travel(2)->minutes();
        $client = new NoaaClient();
        $this->assertTrue($client->points(44.53, -72.78)['ok']);
        $this->assertFalse($client->degraded);
    }

    public function testOneBadForecastDoesNotStopTheRefresh()
    {
        Resort::query()->update(['is_enabled' => false]);
        $this->resort('a-malformed', -100.0);
        $this->resort('b-fine');

        $this->assertSame(0, Artisan::call('ctms:refresh-resorts'));

        $this->assertNull(Resort::where('slug', 'a-malformed')->value('last_checked_at'));
        $this->assertNotNull(Resort::where('slug', 'b-fine')->value('last_checked_at'));
    }

    public function testRefreshRechecksEveryResortEachHourDownloadingOnlyWhatChanged()
    {
        Resort::query()->update(['is_enabled' => false]);
        $this->resort('test-peak');
        $this->travelTo(now()->startOfHour()->addMinutes(2));

        $this->assertSame(0, Artisan::call('ctms:refresh-resorts'));
        $first = Resort::where('slug', 'test-peak')->value('last_checked_at');
        $this->assertNotNull($first);
        $this->assertSame([1, 0], [$this->gridDownloads, $this->gridNotModified]);

        // Already checked this hour: skipped, NOAA untouched.
        $this->noaaRequests = 0;
        $this->travel(30)->minutes();
        Artisan::call('ctms:refresh-resorts');
        $this->assertSame(0, $this->noaaRequests);

        // Next hour: checked again; NOAA says the grid hasn't changed, so no download.
        $this->travel(30)->minutes();
        Artisan::call('ctms:refresh-resorts');
        $this->assertNotEquals($first, Resort::where('slug', 'test-peak')->value('last_checked_at'));
        $this->assertSame([1, 1], [$this->gridDownloads, $this->gridNotModified]);
        $this->assertTrue(ResortHour::where('hour', now()->utc()->startOfHour())->exists(), "This hour is logged from the kept forecast");
        $this->assertStringContainsString('(0 new NOAA forecasts, 1 unchanged)', Artisan::output());

        // NOAA publishes a new forecast: the next hour downloads it.
        $this->gridLastModified = 'Wed, 16 Dec 2026 12:30:00 GMT';
        $this->travel(1)->hours();
        Artisan::call('ctms:refresh-resorts');
        $this->assertSame([2, 1], [$this->gridDownloads, $this->gridNotModified]);
    }

    public function testRefreshStoresTheModelSnowOutlookAndThePageShowsItPastNoaa()
    {
        Resort::query()->update(['is_enabled' => false]);
        $this->resort('test-peak');

        Artisan::call('ctms:refresh-resorts');
        $this->assertStringContainsString('1 snow outlooks (Open-Meteo cost 1)', Artisan::output());
        $resort = Resort::where('slug', 'test-peak')->first();
        $this->assertCount(10, $resort->last_outlook);
        $this->assertEquals(2.0, $resort->last_outlook[now()->toDateString()]['median']);

        // Fresh for 6 hours: the next hour's run doesn't ask again.
        $this->openMeteoRequests = 0;
        $this->travel(1)->hours();
        Artisan::call('ctms:refresh-resorts');
        $this->assertSame(0, $this->openMeteoRequests);

        // The fake grid has no snowfall amounts, so the outlook starts today and runs to day 10.
        $this->get('/resorts/test-peak')->assertStatus(200)
            ->assertSee('Snow outlook')
            ->assertSee('Open-Meteo.com');
    }

    public function testEuropesBestKnownResortsLeadUntilVisitorsDecide()
    {
        foreach ([['abondance', 'FR-74', 0], ['chamonix-brevent-flegere', 'FR-74', 0], ['val-thorens', 'FR-73', 0], ['tiny-hill', 'FR-73', 900], ['zermatt', 'CH-VS', 0]] as [$slug, $state, $lookups]) {
            Resort::where('slug', $slug)->exists() || $this->resort($slug); // (the migrations add the real ones)
            Resort::where('slug', $slug)->update(['state' => $state, 'lookups' => $lookups]);
        }
        $order = fn (array $states) => array_column(\AlbrightLabs\CanTheyMakeSnow\Classes\SnowBoard::popular(5, null, $states), 'slug');
        $this->assertSame(['tiny-hill', 'chamonix-brevent-flegere', 'val-thorens', 'courchevel', 'val-disere'], $order(['FR-73', 'FR-74']));
        // The last region link each choice of the country switch shows has no dot after it.
        $last = array_filter(array_column(Resort::activeRegions(), 'last', 'slug'));
        $all = array_count_values(explode(' ', implode(' ', $last)));
        $this->assertSame([1, 1, 1], [$all['fr'], $all['ch'], $all['eu']]);
        $this->assertSame(1, max($all));
        foreach (\AlbrightLabs\CanTheyMakeSnow\Classes\Europe::WELL_KNOWN as $slug) {
            $this->assertStringContainsString('"slug": "' . $slug . '"', file_get_contents(dirname(__DIR__, 2) . '/updates/seeds/resorts-europe.json'), $slug);
        }
    }

    public function testWhereTheAreaEmailsSendPeople()
    {
        // Thursday, 4 PM. One hill opens on Saturday; two have given no opening day since Dec 28, one of them weekends only.
        $this->travelTo(\Carbon\Carbon::parse('2027-01-14 16:05', 'America/New_York'));
        $hours = ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'weekend' => null, 'source' => 'https://example.com'];
        $waiting = ['opens' => null, 'closes' => null, 'waiting' => '2026-12-28', 'source' => 'https://example.com'];
        \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::use(['resorts' => ['opens-saturday' => ['opens' => '2027-01-16', 'closes' => null, 'source' => 'https://example.com'], 'waiting-weekends' => $waiting, 'waiting-daily' => $waiting]]);
        \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(['resorts' => ['waiting-weekends' => ['days' => ['sat', 'sun']] + $hours, 'waiting-daily' => $hours]]);
        try {
            Resort::query()->update(['is_enabled' => false]); // only these
            foreach (['open-hill', 'opens-saturday', 'waiting-weekends', 'waiting-daily'] as $i => $slug) {
                $this->resort($slug, -72.78 + $i / 50);
            }
            $sub = new Subscription();
            $sub->subscriber_id = $this->subscriber(['confirmed_at' => now()])->id;
            [$sub->weekend, $sub->powder, $sub->powder_threshold_in, $sub->area_label, $sub->area_lat, $sub->area_lon, $sub->area_radius_mi, $sub->confirmed_at] = [true, true, 6, 'Hanover, NH', 44.53, -72.7, 100, now()];
            $sub->save();
            Artisan::call('ctms:refresh-resorts');
            $sent = [];
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($event) use (&$sent) {
                $sent[] = (string) $event->message->getHtmlBody();
            });
            Artisan::call('ctms:send-weekend');
            $named = fn (string $body) => array_values(array_filter(['Open-hill', 'Opens-saturday', 'Waiting-weekends', 'Waiting-daily'], fn ($n) => str_contains($body, $n)));
            $this->assertSame(['Open-hill', 'Opens-saturday'], $named($sent[0] ?? ''), 'the weekend email');
            // A storm over all four: only the one that's open is a powder day.
            Resort::whereIn('slug', ['open-hill', 'opens-saturday', 'waiting-weekends', 'waiting-daily'])->update(['last_storm_in' => 8, 'last_storm_start' => now()->addHours(5)->utc(), 'last_storm_end' => now()->addHours(20)->utc()]);
            Artisan::call('ctms:send-alerts', ['--force' => true]);
            $this->assertSame(['Open-hill'], $named($sent[1] ?? ''), 'powder near you');
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::use(null);
            \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(null);
        }
    }

    public function testNoForecastYetIsNotNoSnow()
    {
        Resort::query()->update(['last_checked_at' => null]);
        $soon = "Forecasts for these resorts aren't in yet.";
        foreach (['/', '/snow-forecast', '/snowmaking-forecast', '/resorts/tyrol'] as $url) {
            $page = html_entity_decode($this->get($url)->assertStatus(200)->getContent(), ENT_QUOTES);
            $this->assertStringContainsString($soon, $page, $url);
            $this->assertStringNotContainsString('No measurable snow is forecast at any', $page, $url);
            $this->assertDoesNotMatchRegularExpression('/resort open for the season has new snow due/', $page, $url);
            $this->assertStringNotContainsString('Too warm to make snow in the next 48 hours', $page, $url);
        }
    }

    public function testAnAreaAlertListsTheBiggestStorms()
    {
        $command = app(\AlbrightLabs\CanTheyMakeSnow\Console\SendAlerts::class);
        $command->setLaravel(app());
        $storm = fn (int $i) => ['totalIn' => 20 - $i / 10, 'start' => now()->addHours(5), 'end' => now()->addHours(20), 'resort' => ['name' => "Hill {$i}", 'slug' => "hill-{$i}", 'state' => 'AT-7', 'timeZone' => 'Europe/Vienna']];
        $storms = array_map($storm, range(1, 104));
        $sub = new Subscription();
        [$sub->area_label, $sub->area_radius_mi] = ['Zurich, Switzerland', 100];
        $lines = null;
        $compose = new \ReflectionMethod($command, 'composeArea');
        try {
            $weather = new \ReflectionProperty($command, 'weather');
            $weather->setValue($command, new \AlbrightLabs\CanTheyMakeSnow\Classes\WeatherService());
        } catch (\ReflectionException $e) {
        }
        [$item] = $compose->invoke($command, ['subscription' => $sub, 'area' => $storms, 'powder' => ['storm' => $storms[0], 'update' => false]], 'c', now());
        $this->assertCount(26, $item['lines']);
        $this->assertStringStartsWith('Hill 1, ', $item['lines'][0]);
        $this->assertSame('And 79 more resorts with enough snow coming: see the full forecast.', $item['lines'][25]);
    }

    public function testTownsWhereAlpineTripsStartCanBeTyped()
    {
        config(['services.google_maps.server_key' => 'test']);
        $at = ['Munich' => [48.14, 11.58, 'DE'], 'Vaduz' => [47.14, 9.52, 'LI'], 'Innsbruck' => [47.27, 11.39, 'AT'], 'Turin' => [45.07, 7.69, 'IT'], 'Berlin' => [52.52, 13.40, 'DE'], 'Prague' => [50.08, 14.44, 'CZ']];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($request) use ($at) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            [$lat, $lon, $country] = $at[$q['address'] ?? ''] ?? [0, 0, 'XX'];
            return Http::response(['status' => 'OK', 'results' => [['geometry' => ['location' => ['lat' => $lat, 'lng' => $lon]],
                'address_components' => [['types' => [($q['address'] ?? '') === 'Turin' ? 'administrative_area_level_3' : 'locality'], 'long_name' => $q['address'] ?? ''], ['types' => ['administrative_area_level_1'], 'short_name' => ['Munich' => 'BY'][$q['address'] ?? ''] ?? ($q['address'] ?? ''), 'long_name' => ['Munich' => 'Bavaria', 'Innsbruck' => 'Tyrol'][$q['address'] ?? ''] ?? ($q['address'] ?? '')], ['types' => ['country'], 'short_name' => $country, 'long_name' => ['DE' => 'Germany', 'LI' => 'Liechtenstein', 'AT' => 'Austria', 'IT' => 'Italy'][$country] ?? $country]]]]]);
        });
        $found = array_map(fn ($place) => \AlbrightLabs\CanTheyMakeSnow\Classes\AreaResolver::resolve($place, null, null), array_combine(array_keys($at), array_keys($at)));
        $this->assertSame([48.14, 11.58], [$found['Munich']['lat'], $found['Munich']['lon']]);
        $this->assertSame([47.14, 47.27], [$found['Vaduz']['lat'], $found['Innsbruck']['lat']]);
        $this->assertSame(['Munich, Germany', 'Vaduz, Liechtenstein', 'Innsbruck, Austria', 'Turin, Italy'], array_column([$found['Munich'], $found['Vaduz'], $found['Innsbruck'], $found['Turin']], 'label'));
        // Resorts by the other names people type.
        $report = new \AlbrightLabs\CanTheyMakeSnow\Classes\SnowReport();
        foreach (['Kitzbuehel' => 'kitzbuhel', 'Soelden' => 'solden', 'Sankt Anton' => 'st-anton', 'Les Deux Alpes' => 'les-2-alpes', 'Flims, Switzerland' => 'laax', 'Kitzbühel' => 'kitzbuhel'] as $typed => $slug) {
            $this->assertSame($slug, $report->matchResortName($typed)?->slug, $typed);
        }
        // A village suggests its resort, but typed out it's still a town.
        $this->assertNull($report->matchResortName('Briançon'));
        $list = array_column($this->get('/data/resorts.json')->assertStatus(200)->json(), 'also', 'slug');
        $this->assertSame([['Flims', 'Falera'], ['Briançon'], ['Kitzbuehel']], [$list['laax'], $list['serre-chevalier'], $list['kitzbuhel']]);
        $this->assertArrayHasKey('error', $found['Berlin'], 'too far north for the Alps');
        $this->assertArrayHasKey('error', $found['Prague']);
        // Three weeks after its last "no opening day yet", a hill is in no list of open resorts.
        $this->assertSame([], array_filter(\AlbrightLabs\CanTheyMakeSnow\Classes\SnowBoard::rankBest([['name' => 'x', 'closed' => true, 'totals' => [24 => 9.0], 'tier' => 'ideal', 'snowmaking' => ['hours' => 40]]])));
    }

    public function testExpiredCacheFilesAreCleared()
    {
        $dir = sys_get_temp_dir() . '/ctms-prune-' . getmypid();
        mkdir("{$dir}/ab/cd", 0777, true);
        [$old, $good, $other] = ["{$dir}/ab/cd/" . sha1('old'), "{$dir}/ab/cd/" . sha1('good'), "{$dir}/ab/notes.txt"];
        file_put_contents($old, (time() - 60) . 'i:1;');
        file_put_contents($good, (time() + 600) . 'i:1;');
        file_put_contents($other, '0000000001');
        Artisan::call('ctms:prune-cache', ['--path' => $dir]);
        $this->assertSame([false, true, true], [is_file($old), is_file($good), is_file($other)]);
        unlink($good);
        unlink($other);
        rmdir("{$dir}/ab/cd");
        rmdir("{$dir}/ab");
        rmdir($dir);
    }

    public function testPagesDontLoadWhatTheyDontShow()
    {
        $this->resort('test-peak');
        $this->get('/resorts/test-peak')->assertStatus(200);
        $queries = [];
        \DB::listen(function ($q) use (&$queries) { $queries[] = $q->sql; });
        $this->get('/resorts/test-peak')->assertStatus(200);
        $asked = fn (string $pattern) => count(preg_grep($pattern, $queries));
        // The towns people have looked up are the map's (/data/map-points.json), not every page's.
        $this->assertSame(0, $asked('/cantheymakesnow_locations/'));
        // Which states have resorts: once, for the footer, the regions and the directory together.
        $this->assertLessThanOrEqual(1, $asked('/select distinct .state./'));
        // The hourly log: written by the first view, not again by the next.
        $this->assertSame(0, $asked('/insert .*resort_hours/'));
        $this->assertLessThan(20, count($queries), implode("\n", $queries));
    }

    public function testTheBoardsReadOnlyWhatTheyShow()
    {
        // The shared rows load a few columns; every one a row is made from has to be among them.
        $board = \AlbrightLabs\CanTheyMakeSnow\Classes\SnowBoard::class;
        $resort = $this->resort('test-peak');
        $resort->newQuery()->whereKey($resort->id)->update(['last_checked_at' => now(), 'time_zone' => 'America/New_York', 'last_tier' => 'great', 'last_snow_24h_in' => 3.5, 'last_snow_48h_in' => 6, 'last_snow_72h_in' => 8,
            'last_storm_start' => now()->addHours(5), 'last_storm_end' => now()->addHours(15), 'last_sm_hours_48' => 20, 'last_sm_great_hours_48' => 9, 'last_sm_coldest_wb' => -7.5, 'last_sm_next_start' => now()->addHours(3),
            'last_verdict' => json_encode(['days' => [['date' => now()->toDateString(), 'rating' => 'good']]])]);
        $rows = function (array $columns) use ($board, $resort) {
            $attributes = new \ReflectionMethod($board, 'attributes');
            return $board::row($attributes->invoke(null, Resort::whereKey($resort->id)->first($columns)), \Carbon\Carbon::now('UTC')->startOfHour());
        };
        $this->assertSame($rows(['*']), $rows($board::COLUMNS));
        $this->assertFalse($rows($board::COLUMNS)['closed']);
        $resort->newQuery()->whereKey($resort->id)->update(['last_verdict' => json_encode(['days' => [['date' => now()->toDateString(), 'rating' => 'closed'], ['date' => now()->addDay()->toDateString(), 'rating' => 'closed']]])]);
        $this->assertTrue($rows(['*'])['closed']);
        $this->assertTrue($rows($board::COLUMNS)['closed'], 'Closed for the season keeps a resort off the best list');
        // The menus' resorts: their heights too, which the directory prints.
        $resort->newQuery()->whereKey($resort->id)->update(['base_elev_ft' => 1200, 'summit_elev_ft' => 3000]);
        $menu = collect((new \AlbrightLabs\CanTheyMakeSnow\Components\Locations())->resortsByState())->flatMap(fn ($g) => $g['resorts'])->firstWhere('slug', 'test-peak');
        $this->assertSame([1200, 3000, $resort->url], [(int) $menu->base_elev_ft, (int) $menu->summit_elev_ft, $menu->url]);
        $this->assertSame(['great', 3.5, 20], [$rows($board::COLUMNS)['tier'], $rows($board::COLUMNS)['totals'][24], $rows($board::COLUMNS)['snowmaking']['hours']]);
        // Kept for a minute, then handed out at once and worked out again after the page is sent.
        $made = 0;
        $get = function () use (&$made, $board) { return \Cache::flexible('test-rows', [60, $board::STALE_SECONDS], function () use (&$made) { return ++$made; }); };
        $this->assertSame([1, 1], [$get(), $get()]);
        $this->travel(90)->seconds();
        $this->assertSame([1, 1], [$get(), $made], 'The visitor gets the last one');
        \Illuminate\Support\defer()->invoke();
        $this->assertSame([2, 2], [$get(), $made]);
        $this->travelBack();
    }

    /** Resorts with a month (or more) in the daily log, for the snow awards: [slug, state, snow a day, great hours a day, coldest, days logged]. */
    private function monthOfDays(array $rows, string $month, ?callable $snowOn = null): void
    {
        foreach ($rows as [$slug, $state, $snow, $great, $cold, $days]) {
            $r = Resort::where('slug', $slug)->first() ?: (new Resort())->fill(['name' => $slug === 'm-and-m' ? 'M & M "Peak"' : ucfirst($slug), 'slug' => $slug, 'state' => $state, 'lat' => 44, 'lon' => -72]);
            $r->is_enabled = true;
            $r->state = $state;
            $r->save();
            foreach (range(1, $days) as $d) {
                \DB::table(\AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory::DAYS_TABLE)->insert(['resort_id' => $r->id, 'date' => sprintf('%s-%02d', $month, $d), 'sm_hours' => 24, 'great_hours' => $great,
                    'coldest_wb' => $d === 12 ? $cold : $cold + 3, 'snow_in' => $snowOn ? $snowOn($slug, $d, $snow) : $snow, 'hours_logged' => 24, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function testSnowAwardsAreSettledOnceAMonth()
    {
        $awards = \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonAwards::class;
        $first = fn (array $country) => array_map(fn ($a) => [$a['rows'][0]['slug'], $a['rows'][0]['value'], $a['ties']], array_column($country['awards'], null, 'key'));
        Resort::query()->update(['is_enabled' => false]);
        // Real slugs where what we know of their snowmaking matters: Stowe, Killington, Vail and Copper make snow, Mad River Glen's neighbours here are made up (nothing known).
        $facts = \AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts::class;
        $none = $facts::naturalSlugs()[0];
        $this->assertNotEmpty($facts::forSlug('vail'));
        // Known to make snow from a note alone (no figures to show): in the running all the same.
        $this->assertNull($facts::forSlug('shiga-kogen'));
        $this->assertSame([true, false, false], [$facts::makesSnow('shiga-kogen'), $facts::makesSnow($none), $facts::makesSnow('no-such-hill')]);
        $this->assertSame(count(array_filter(json_decode(file_get_contents(plugins_path('albrightlabs/cantheymakesnow/data/snowmaking.json')), true)['resorts'], fn ($f) => empty($f['none']))),
            count(array_filter(array_keys($facts::all()['resorts']), [$facts, 'makesSnow'])));
        $rows = [['big-snow', 'VT', 1.04, 10, -9.0, 31], ['new-hill', 'VT', 9.0, 24, -40.0, 27], ['vail', 'CO', 0.24, 24, -18.5, 31], ['copper-mountain', 'CO', 0.3, 24, -20.5, 28], ['m-and-m', 'CO', 0.44, 24, -22.0, 31],
            [$none, 'CO', 0.1, 24, -30.0, 31], ['killington-resort', 'VT', 0.5, 12, -12.0, 31]];
        foreach (range(1, 5) as $i) {
            $rows[] = ["filler-{$i}", 'NH', 0.04, $i, -5.0, 31];
        }
        $this->monthOfDays($rows, '2027-01', fn ($slug, $d, $snow) => $slug === 'big-snow' && $d === 9 ? 14 : $snow); // a storm on Saturday the 9th
        $at = fn (string $when) => \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($when, 'UTC'));
        try {
            // Not before the month is over everywhere.
            $at('2027-02-01 17:59');
            $this->assertSame([], $awards::settle());
            $this->get('/season/awards/2027-01')->assertStatus(404);
            $this->get('/season/awards')->assertRedirect('/season');
            $at('2027-02-01 18:55');
            Artisan::call('ctms:season-awards');
            $this->assertStringContainsString('2027-01', Artisan::output());
            $this->assertSame([], $awards::settle(), 'Once');
            \Illuminate\Support\Once::flush();
            foreach (['2026-12', 'nonsense', '2027-13'] as $no) {
                $this->get('/season/awards/' . $no)->assertStatus(404);
            }

            $data = $awards::data('2027-01');
            [$na] = $data['countries'];
            $won = $first($na);
            // 27 days logged isn't nearly a month (28 is): New Hill, the snowiest and coldest by far, isn't in the running.
            $this->assertSame([28, 11], [$data['need'], $na['resorts']]);
            // Added up first and rounded once: 30 days of 1.04 and 14 more.
            $this->assertSame(['big-snow', 45.2, 1], $won['snow']);
            $this->assertSame(['big-snow', 14.0, 1], $won['day']);
            $this->assertSame('2027-01-09', $na['awards'][1]['rows'][0]['date']);
            $this->assertSame(['big-snow', 1, 1], $won['powder']);
            $this->assertSame('big-snow', $won['weekend'][0]);
            // Every hour cold enough at four, but one has no snowmaking and we know nothing of M & M's: a tie of two, the colder first.
            $this->assertSame(['copper-mountain', 100.0, 2], $won['snowmaking']);
            $this->assertSame([$none, -30.0, 1], $won['cold']);
            $regions = array_column($na['regions'], null, 'name');
            $this->assertSame(['Northeast', 'Rocky Mountains'], array_keys($regions), 'The snowiest region first');
            $this->assertSame(['m-and-m', 'killington-resort', 2], [$regions['Rocky Mountains']['snow']['slug'], $regions['Northeast']['snowmaking']['slug'], $regions['Rocky Mountains']['snowmaking']['ties']]);
            $this->assertSame(['snow', 'day', 'powder', 'weekend'], array_keys($awards::winners($data)['big-snow']['badges']));

            $page = $this->get('/season/awards/2027-01')->assertStatus(200)->assertSee('11 resorts in the running')->assertSee('2 tied')->assertDontSee('New-hill')->assertDontSee('preview on this computer')->getContent();
            $this->get('/season/awards')->assertRedirect('/season/awards/2027-01');
            foreach (['/season', '/sitemap', '/sitemap.xml'] as $lists) {
                $this->get($lists)->assertSee('/season/awards/2027-01');
            }
            // The code to paste is a sound link and image, even with an ampersand and quotes in the name; so is the badge.
            $this->assertSame(1, preg_match('#<textarea id="badge-m-and-m-snow-rocky-mountains"[^>]*>(.*?)</textarea>#s', $page, $m));
            $code = simplexml_load_string(str_replace('">' . '</a>', '"/></a>', html_entity_decode($m[1], ENT_QUOTES)));
            $this->assertStringStartsWith('M & M "Peak": Most new snow, Rocky Mountains, January 2027', (string) $code->img['alt']);
            $svg = $this->get('/season/awards/2027-01/m-and-m/snow-rocky-mountains.svg')->assertStatus(200)->assertHeader('Content-Type', 'image/svg+xml')->getContent();
            $this->assertNotFalse(simplexml_load_string($svg));
            $this->get('/season/awards/2027-01/m-and-m/day.svg')->assertStatus(404);
            $this->get('/season/awards/2027-01/new-hill/snow.svg')->assertStatus(404);

            // Kept as it was: a winner no longer listed keeps its badge. And in June, only the south; each month links to its neighbours.
            Resort::where('slug', 'big-snow')->update(['is_enabled' => false]);
            $this->get('/season/awards/2027-01/big-snow/snow.svg')->assertStatus(200);
            $this->monthOfDays(array_map(fn ($i) => ["south-{$i}", 'NW', $i / 100, 5, -6.0, 30], range(1, 10)), '2027-06');
            $this->monthOfDays(array_slice($rows, 7), '2027-06');
            // A month in Japan, where the best of the snowmakers is one of those.
            $this->monthOfDays(array_merge([['shiga-kogen', 'NA', 0.5, 24, -20.0, 31], ['tsugaike-kogen', 'NA', 0.4, 20, -10.0, 31]], array_map(fn ($i) => ["japan-{$i}", $i < 5 ? 'NA' : 'HK', 0.2, 24, -19.0, 31], range(1, 9))), '2027-03');
            $at('2027-07-01 19:00');
            $this->assertSame(['2027-06', '2027-03'], $awards::settle(), 'Nothing logged in the other months here');
            \Illuminate\Support\Once::flush();
            $june = $awards::data('2027-06');
            $japan = $awards::data('2027-03')['countries'][0];
            $this->assertSame(['JP', ['shiga-kogen', 100.0, 1]], [$japan['code'], $first($japan)['snowmaking']]);
            $this->assertSame(['Chubu' => 'shiga-kogen', 'Hokkaido' => null], array_map(fn ($r) => $r['snowmaking']['slug'] ?? null, array_column($japan['regions'], null, 'name')));
            $this->get('/season/awards/2027-03')->assertStatus(200)->assertSee('Not known');
            $this->assertSame([['ANZ'], '2027-03', null], [array_column($june['countries'], 'code'), $june['prev']['month'], $june['next']]);
            $this->assertSame(['south-10', 3.0, 1], $first($june['countries'][0])['snow']);
            $this->assertSame('2027-03', $awards::data('2027-01')['next']['month']);
            $this->get('/season/awards/2027-06')->assertStatus(200)->assertSee('Australia and New Zealand');
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    /** In production October shows its own error page, with a 500, for an abort() in a plain route: they return their 404 or 429 themselves. */
    public function testRoutesAnswerNotFoundThemselves()
    {
        $this->assertSame(0, preg_match('/\\babort(_if|_unless)?\\(/', file_get_contents(plugins_path('albrightlabs/cantheymakesnow/routes.php'))));
        $this->get('/share.png?resort=no-such-hill')->assertStatus(404);
        $this->get('/season/awards/2027-01/no-such-hill/snow.svg')->assertStatus(404);
    }

    /** Resorts with a week's forecast and ratings: [slug, state, lat, lon, time zone, snow a day (null: no amount yet), rating a day]. */
    private function weekAhead(array $hills, int $days = 7): void
    {
        foreach ($hills as [$slug, $state, $lat, $lon, $tz, $snow, $rating]) {
            $r = (new Resort())->fill(['name' => ucfirst($slug), 'slug' => $slug, 'state' => $state, 'lat' => $lat, 'lon' => $lon, 'is_enabled' => true]);
            $r->save();
            $dates = array_map(fn ($i) => now($tz)->addDays($i)->toDateString(), range(0, $days - 1));
            $r->newQuery()->whereKey($r->id)->update(['time_zone' => $tz, 'last_checked_at' => now(),
                'last_daily' => json_encode(array_map(fn ($d) => ['date' => $d, 'smHours' => 10, 'snowIn' => $snow], $dates)),
                'last_verdict' => json_encode(['days' => array_map(fn ($d) => ['date' => $d, 'rating' => $rating], $dates)])]);
        }
    }

    /** The Thursday email's own sign-up: on four pages, for that email only, confirmed by email like the rest. */
    public function testTheWeekendEmailHasItsOwnSignUp()
    {
        Resort::query()->update(['is_enabled' => false]);
        foreach (['weekend-email-sample', 'weekend-previews'] as $key) {
            \Cache::forget($key);
        }
        try {
            \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2027-01-12 15:00', 'America/New_York')); // a Tuesday
            $this->weekAhead([['near-hill', 'VT', 43.0, -71.5, 'America/New_York', null, 'good'], ['bayern-berg', 'AT-7', 47.4, 11.3, 'Europe/Vienna', 2.0, 'powder'], ['blue-peak', 'NW', -36.5, 148.3, 'Australia/Sydney', 0.0, 'closed']]);
            foreach (['/' => 'home', '/snow-forecast' => 'snow', '/season' => 'season', '/trip-planner?state=VT' => 'trip'] as $url => $placement) {
                $page = $this->get($url)->assertStatus(200)->getContent();
                $this->assertSame(1, substr_count($page, '<section class="weekend-signup'), $url);
                $this->assertStringContainsString('data-placement="' . $placement . '"', $page);
                // With a real pick for each part of the world that has one, and the way to the sample.
                // The email's first picks, both days rated, the same table on every card.
                $this->assertMatchesRegularExpression('#data-pick="us">\s*<table class="weekend-table">.*?<caption>This weekend near Boston</caption>.*?/resorts/near-hill">Near-hill</a> <span>VT</span></th>(<td><span class="verdict-pill verdict-pill--sm" data-rating="good">.*?Good</span></td>){2}</tr>#s', $page);
                $this->assertMatchesRegularExpression('#data-pick="eu">\s*<table class="weekend-table">.*?<caption>This weekend near Munich</caption>.*?/resorts/bayern-berg">Bayern-berg</a> <span>Tyrol</span>#s', $page);
                $this->assertStringContainsString('data-has="us eu"', $page);
                $this->assertStringNotContainsString('data-pick="jp"', $page);
                $this->assertStringContainsString('/alerts#weekend-sample', $page);
                // An email must never end up in an address, whatever fails in the browser.
                $this->assertSame(0, preg_match('/<form(?![^>]*method="post")[^>]*class="alerts-form/', $page), $url);
            }
            // The trip planner's knows the place already, with the name its point goes with.
            $this->get('/trip-planner?near=Boston%2C+MA&lat=42.3601&lon=-71.0589&radius=200')->assertStatus(200)
                ->assertSee('data-placement="trip" data-point="Stowe, VT"', false)->assertSee('<input type="hidden" name="lat" value="42.36"><input type="hidden" name="lon" value="-71.06">', false); // (the tests' geocoder names every point that)

            // The sample on /alerts is the real email's text for Boston, with only the days it has numbers for.
            $this->get('/alerts')->assertStatus(200)->assertSee('id="weekend-sample"', false)->assertSee('Where to ski this weekend near Boston, MA: Near-hill')->assertSee('Jan 16 and 17, within 200 miles of Boston, MA.')->assertSee('<tr class="weekend-table__more">', false)->assertDontSee('no amount yet')->assertDontSee('n/a');
            // On Saturday evening its Saturday is over, not still to come.
            \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2027-01-16 18:00', 'America/New_York'));
            $hill = Resort::where('slug', 'near-hill')->first();
            $rest = array_values(array_filter($hill->last_verdict['days'], fn ($d) => $d['date'] > '2027-01-16'));
            Resort::whereKey($hill->id)->update(['last_checked_at' => now(), 'last_verdict' => json_encode(['days' => $rest]), 'last_daily' => json_encode(array_values(array_filter($hill->last_daily, fn ($d) => $d['date'] > '2027-01-16')))]);
            \Cache::forget('weekend-email-sample');
            $this->get('/alerts')->assertSee('<span class="visually-hidden">over</span>', false)->assertDontSee('no forecast yet');
            // On a Sunday they're for the next one, whose Sunday isn't forecast yet.
            \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2027-01-17 10:00', 'America/New_York'));
            Resort::query()->update(['is_enabled' => false]);
            $this->weekAhead([['sunday-hill', 'VT', 43.1, -71.6, 'America/New_York', null, 'fair']]);
            \Cache::forget('weekend-email-sample');
            \Cache::forget('weekend-previews');
            $this->get('/season')->assertSee('Next weekend near Boston')->assertSee('Fair</span></td><td><span aria-hidden="true">–</span><span class="visually-hidden">no forecast yet</span></td>', false);
            $this->get('/snow-forecast')->assertSee('Next weekend near Boston');
            $this->get('/alerts')->assertSee('Jan 23 and 24, within')->assertDontSee('n/a');
            // Nothing to pick from: no line, no sample and no link to one.
            Resort::query()->update(['last_checked_at' => null]);
            \Cache::forget('weekend-email-sample');
            \Cache::forget('weekend-previews');
            $this->get('/season')->assertStatus(200)->assertSee('every Thursday')->assertDontSee('data-pick="us"', false)->assertDontSee('#weekend-sample')->assertSee('data-has=""', false)->assertSee('In every email');
            $this->get('/alerts')->assertStatus(200)->assertDontSee('id="weekend-sample"', false);
        } finally {
            \Carbon\Carbon::setTestNow();
            \Cache::forget('weekend-email-sample');
            \Cache::forget('weekend-previews');
        }
    }

    /** What the card's button sends (site.js), in each state a visitor can be in. */
    public function testSigningUpForTheWeekendEmail()
    {
        Resort::query()->update(['is_enabled' => false]);
        $this->weekAhead([['near-hill', 'VT', 43.0, -71.5, 'America/New_York', 1.0, 'good'], ['far-hill', 'NW', -36.5, 148.3, 'Australia/Sydney', 0.0, 'good']]);
        $email = 'weekend-' . strtolower(\Str::random(5)) . '@example.com';
        $sent = [];
        // (The tests' mailer keeps mail in memory.)
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($e) use (&$sent) { $sent[] = $e->message->getTextBody(); });
        $mail = function () use (&$sent) { [$last, $sent] = [implode("\n---\n", $sent), []]; return $last; };
        $post = function (array $data) use ($email) {
            foreach (['', ':hour', ':day'] as $part) {
                \Illuminate\Support\Facades\RateLimiter::clear("ctms:subscribe{$part}:127.0.0.1");
            }
            \Illuminate\Support\Facades\RateLimiter::clear('ctms:mailto:' . sha1($data['email'] ?? $email));
            return $this->post('/season', $data + ['email' => $email, 'place' => '', 'lat' => '', 'lon' => '', 'radius' => 'auto', 'powder_threshold_in' => 6, 'powder' => 0, 'weekend' => 1, 'good_days' => '', 'passes' => '', 'website' => '', 'units' => 'f'],
                ['X-AJAX-HANDLER' => 'Alerts::onSubscribeArea', 'X-Requested-With' => 'XMLHttpRequest'])->assertStatus(200)->json();
        };
        $boston = ['lat' => '42.36', 'lon' => '-71.06'];
        $sub = fn () => Subscription::whereHas('subscriber', fn ($q) => $q->where('email', $email))->orderBy('id')->get()->last()?->fresh();
        $has = fn ($s) => [(bool) $s->weekend, (bool) $s->powder, (int) $s->area_radius_mi, (bool) $s->confirmed_at];

        // Nowhere near a resort: told so, and nothing kept. A little further than usual (Sydney): 300 miles.
        $this->assertSame([false, true], [($r = $post(['lat' => '25.76', 'lon' => '-80.19']))['ok'], str_contains($r['message'], 'No ski resort we track is within 300 miles')]);
        $this->assertNull($sub());
        $this->assertSame('', $mail());
        $this->assertTrue($post(['lat' => '-33.87', 'lon' => '151.21'])['ok']);
        $this->assertSame([true, false, 300, false], $has($sub()));
        $mail();

        // The usual: this email only, 200 miles, not on until it's confirmed.
        $this->assertStringContainsString("Check {$email}", $post($boston)['message']);
        $this->assertSame([true, false, 200, false], $has($sub()));
        $first = $mail();
        $this->assertStringContainsString('a Thursday email on where to ski this weekend', $first);
        $this->assertStringNotContainsString('powder', $first);
        // Then the page's other form, for powder: it adds to that, and a new email says so.
        $post($boston + ['weekend' => 0, 'powder' => 1, 'radius' => 200]);
        $this->assertSame([true, true, 200, false], $has($sub()));
        $second = $mail();
        $this->assertStringContainsString('powder', $second);
        $this->assertStringContainsString('Thursday email', $second);
        // The same again ("please try again in a few minutes"): still both.
        $post($boston + ['weekend' => 0, 'powder' => 1, 'radius' => 200]);
        $this->assertSame([true, true, 200, false], $has($sub()));
        // Ticked in the full form, then unticked there: that's their choice.
        $post($boston + ['weekend' => 1, 'powder' => 1, 'radius' => 200]);
        $post($boston + ['weekend' => 0, 'powder' => 1, 'radius' => 200]);
        $this->assertSame([false, true, 200, false], $has($sub()));
        // The card adds its email to that. And a request from days ago, renewed by the card, is a new one for the other form too.
        $post($boston);
        $this->assertSame([true, true, 200, false], $has($sub()));
        $this->travel(3)->days();
        $post($boston);
        $this->assertSame([true, false, 200, false], $has($sub()), 'Days later the card asks for its own email only');
        $post($boston + ['weekend' => 0, 'powder' => 1, 'radius' => 200]);
        $this->assertSame([true, true, 200, false], $has($sub()));
        $this->travelBack();
        $mail();

        // Someone who gets powder alerts there already: a link that adds the weekend email, and only that link does.
        $sub()->confirm();
        Subscription::whereKey($sub()->id)->update(['weekend' => false]);
        $this->assertTrue($post($boston)['ok']);
        $this->assertFalse((bool) $sub()->weekend, 'Not before the link is used');
        $this->assertMatchesRegularExpression('#a Thursday email on where to ski this weekend.*add=weekend#s', $mail());
        $path = fn (?string $add) => str_replace(url('/'), '', $sub()->confirmUrl($add));
        $this->get($path('weekend'))->assertStatus(200)->assertSee('also get a Thursday email on where to ski this weekend')->assertSee('stay on');
        $this->post($path(null) . '&add=weekend');
        $this->assertFalse((bool) $sub()->weekend, 'An unsigned "add" is refused');
        $this->post($path('weekend'))->assertRedirect();
        $this->assertSame([true, true, 200, true], $has($sub()));
        // The same link after stopping every email: it brings back that one email, and says no more than that.
        Subscription::whereKey($sub()->id)->update(['weekend' => false]);
        $sub()->subscriber->forceFill(['unsubscribed_at' => now()])->save();
        $this->get($path('weekend'))->assertSee('get a Thursday email on where to ski this weekend')->assertDontSee('stay on.')->assertSee('will stay off');
        $this->post($path('weekend'))->assertRedirect();
        $this->assertSame([true, false, 200, true], $has($sub()));
        $this->assertNull($sub()->subscriber->unsubscribed_at);

        // An older "add" link, used after stopping everything and then asking for powder there again: both, as the page says.
        $sub()->forceFill(['weekend' => false, 'powder' => true])->save();
        $sub()->subscriber->forceFill(['unsubscribed_at' => now()])->save();
        $post($boston + ['weekend' => 0, 'powder' => 1, 'radius' => 200]);
        $this->get($path('weekend'))->assertSee('powder (')->assertSee('and a Thursday email on where to ski this weekend');
        $this->assertFalse((bool) $sub()->weekend, 'Looking at the page changes nothing');
        $this->post($path('weekend'))->assertRedirect();
        $this->assertSame([true, true, 200, true], $has($sub()));

        // Powder they had, stopped along with everything before confirming another place: the card doesn't bring it back.
        $first = $sub()->id;
        $sub()->subscriber->forceFill(['unsubscribed_at' => now()])->save();
        $post(['lat' => '43.10', 'lon' => '-71.60', 'weekend' => 0, 'powder' => 1, 'radius' => 100]);
        $sub()->confirm();
        $this->assertNull(Subscription::find($first)->confirmed_at);
        $post($boston);
        $this->assertSame([true, false, 200, false], $has(Subscription::find($first)));
        $mail();

        // A point that came with a resort's name is called by it, never by words that don't lead there.
        $post(['email' => $other = 'named-' . $email, 'place' => 'Near-hill', 'lat' => '43.00', 'lon' => '-71.50']);
        $this->assertStringContainsString('of Near-hill, VT', $mail());
        $post(['email' => 'x' . $other, 'place' => 'Far-hill', 'lat' => '43.00', 'lon' => '-71.50']);
        $this->assertStringNotContainsString('Far-hill', $mail());

        // A visitor's own starting point: the nearest good weekend, or nothing at all; never kept in an address.
        $this->postJson('/weekend/picks.json', ['lat' => 43.21, 'lon' => -71.49])->assertStatus(200)->assertJsonPath('pick.when', fn ($when) => in_array($when, ['This weekend', 'Next weekend'], true))
            ->assertJsonPath('pick.rows', [['name' => 'Near-hill', 'state' => 'VT', 'sat' => 'good', 'sun' => 'good', 'url' => url('/resorts/near-hill')]]);
        $this->postJson('/weekend/picks.json', ['lat' => 25.76, 'lon' => -80.19])->assertStatus(200)->assertJsonPath('pick', null);
        $this->postJson('/weekend/picks.json', ['lat' => 'x', 'lon' => 200])->assertStatus(404);
        $this->get('/weekend/picks.json?lat=43.2&lon=-71.5')->assertStatus(404);
    }

    /** One set of facts: a resort's page, its state's page and the lists say the same thing. */
    public function testResortStateAndListPagesAgree()
    {
        $lists = \AlbrightLabs\CanTheyMakeSnow\Classes\ResortLists::class;
        $season = \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::class;
        $hours = \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::class;
        $night = \AlbrightLabs\CanTheyMakeSnow\Classes\NightSkiing::class;
        $there = \AlbrightLabs\CanTheyMakeSnow\Classes\GettingThere::class;
        Resort::query()->update(['is_enabled' => false]);
        $this->travelTo(\Carbon\Carbon::parse('2027-01-06 11:00', 'America/New_York')); // a Wednesday
        foreach (['open-hill' => -72.7, 'later-hill' => -72.6, 'mystery-hill' => -72.5] as $slug => $lon) {
            $this->resort($slug, $lon);
        }
        $season::use(['resorts' => ['open-hill' => ['opens' => '2026-12-05', 'closes' => '2027-04-04', 'source' => 'https://example.com'], 'later-hill' => ['opens' => '2027-01-09', 'closes' => '2027-03-14', 'source' => 'https://example.com']]]);
        $hours::use(['resorts' => ['open-hill' => ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'weekend' => null, 'season' => null, 'source' => 'https://example.com']]]);
        $night::use(['resorts' => ['open-hill' => ['schedule' => [['days' => ['fri', 'sat'], 'close' => '21:00']], 'extra' => [], 'season' => null, 'source' => 'https://example.com']], 'none' => []]);
        $there::use(['resorts' => ['open-hill' => ['text' => 'Trains stop at the lifts.', 'source' => 'https://example.com', 'train' => 'resort']]]);
        try {
            // The resort's page: the question, its answer and the same as FAQ data.
            $page = $this->get('/resorts/open-hill')->assertStatus(200)->getContent();
            foreach (['Is Open-hill open today?' => "It should be open: Open-hill's published season is Dec 5, 2026 to Apr 4, 2027.",
                'Does Open-hill have night skiing?' => 'Yes. Open-hill has night skiing Fri and Sat until 9 PM.', 'How do you get to Open-hill without a car?' => 'Trains stop at the lifts.'] as $q => $a) {
                $this->assertStringContainsString("<h3>{$q}</h3>", $page);
                $this->assertStringContainsString($a, html_entity_decode($page, ENT_QUOTES));
                $this->assertStringContainsString(json_encode($q), $page, 'FAQ data');
            }
            $this->assertStringContainsString('"openingHoursSpecification":[{"@type":"OpeningHoursSpecification","dayOfWeek":["Monday"', $page);
            $this->assertStringContainsString('/night-skiing">More night skiing in the US and Canada', $page);
            // One we know nothing about asks nothing.
            $this->get('/resorts/mystery-hill')->assertStatus(200)->assertDontSee('Is Mystery-hill open today?')->assertDontSee('Does Mystery-hill have night skiing?')->assertDontSee('openingHoursSpecification');

            // One that hasn't opened gives its hours only from the day it plans to; one waiting with no day gives none.
            $hours::use(['resorts' => ['later-hill' => ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'weekend' => null, 'season' => null, 'source' => 'https://example.com'], 'mystery-hill' => ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'weekend' => null, 'season' => null, 'source' => 'https://example.com']]]);
            $this->get('/resorts/later-hill')->assertStatus(200)->assertSee('"validFrom":"2027-01-09"', false);
            $this->get('/resorts/mystery-hill')->assertStatus(200)->assertDontSee('openingHoursSpecification');
            $hours::use(['resorts' => ['open-hill' => ['weekday' => ['open' => '09:00', 'close' => '16:00'], 'weekend' => null, 'season' => null, 'source' => 'https://example.com']]]);

            // Its state's page: the same words in the table, and the state's own answers.
            $state = $this->get('/resorts/vermont')->assertStatus(200)->assertSee('What ski resorts are open in Vermont right now?')->getContent();
            $this->assertMatchesRegularExpression('#open-hill">Open-hill</a></th>\s*<td>.{0,120}</td>\s*<td><span class="open-word" data-open="yes">Should\x{a0}be</span></td>\s*<td class="state-table__wrap">9 AM to 4 PM</td>\s*<td class="state-table__wrap">Fri and Sat until 9 PM</td>#u', $state);
            $this->assertMatchesRegularExpression('#later-hill">Later-hill</a></th>\s*<td>.{0,120}</td>\s*<td><span class="open-word" data-open="no">Opens Jan 9</span></td>\s*<td class="state-table__wrap"><span aria-hidden="true">–</span><span class="visually-hidden">not known</span></td>#', $state);
            $this->assertMatchesRegularExpression('#mystery-hill">Mystery-hill</a></th>\s*<td>.{0,120}</td>\s*<td><span aria-hidden="true">–</span><span class="visually-hidden">not known</span></td>#', $state);
            $this->assertStringContainsString('As of Jan 6, 2027, 1 of the 3 ski resorts we track in Vermont should be open. By published dates and ski reports: Open-hill. Not open yet: Later-hill (Jan 9). We can&#039;t confirm: Mystery-hill.', $state);
            $this->assertStringContainsString('By the closing days and lift hours that two of the 3 ski resorts we track in Vermont have posted, Open-hill runs latest, to Apr 4, 2027. Then Later-hill, to Mar 14, 2027.', $state);
            $this->assertStringContainsString('"@type":"FAQPage"', $state);

            // And the lists.
            $open = $this->get('/open-now')->assertStatus(200)->assertSee('1 of the 3 ski resorts we track in the US and Canada should be open today, by published dates and ski reports. 1 hasn')->getContent();
            $this->assertMatchesRegularExpression('#Opening soon.*?Sat, Jan 9</strong> <a href="[^"]*/resorts/later-hill">#s', $open);
            $this->assertMatchesRegularExpression('#open-hill">Open-hill</a></th><td><span class="open-word" data-open="yes">Should\x{a0}be</span></td><td>9\x{a0}AM to 4\x{a0}PM</td><td>Dec 5 to Apr 4</td>#u', $open);
            $this->get('/night-skiing')->assertStatus(200)->assertSee('Open-hill')->assertSee('Fri and Sat until 9 PM')->assertDontSee('Mystery-hill</a></th>', false);
            $this->get('/ski-by-train')->assertStatus(200)->assertSee('Train to the resort')->assertSee('Trains stop at the lifts.');

            // One that isn't running this winter hasn't "closed for the season".
            $season::use(['resorts' => ['open-hill' => ['opens' => '2026-12-05', 'closes' => '2027-04-04', 'source' => 'https://example.com'], 'later-hill' => ['opens' => null, 'closes' => null, 'off' => '2026-12-27', 'source' => 'https://example.com']]]);
            $this->get('/resorts/vermont')->assertSee('Not running this winter: Later-hill.')->assertDontSee('Closed for the season: Later-hill');
            $this->get('/open-now')->assertSee("1 isn't running this winter")->assertSee('Not this winter');
            // And nights of a hill that has closed say when they're on.
            $season::use(['resorts' => ['open-hill' => ['opens' => '2026-12-05', 'closes' => '2027-01-03', 'source' => 'https://example.com']]]);
            $this->get('/night-skiing')->assertSee('Fri and Sat until 9 PM, in season');
            $season::use(['resorts' => ['open-hill' => ['opens' => '2026-12-05', 'closes' => '2027-04-04', 'source' => 'https://example.com'], 'later-hill' => ['opens' => '2027-01-09', 'closes' => '2027-03-14', 'source' => 'https://example.com']]]);

            // In April the same address asks who's still open, latest to close first.
            $this->travelTo(\Carbon\Carbon::parse('2027-04-02 11:00', 'America/New_York'));
            $this->get('/open-now')->assertStatus(200)->assertSee('Which ski resorts are still open in the US and Canada?')->assertSee('Open, latest to close first')->assertSee('Open-hill')->assertDontSee('later-hill">Later-hill</a></th>', false);
        } finally {
            foreach ([$season, $hours, $night, $there] as $class) {
                $class::use(null);
            }
            $this->travelBack();
        }
    }

    /** The lists' addresses follow the resort's part of the world, wherever they're linked from. */
    public function testListsLinkToTheirOwnPartOfTheWorld()
    {
        $lists = \AlbrightLabs\CanTheyMakeSnow\Classes\ResortLists::class;
        $url = fn (string $topic, string $state) => ($l = $lists::link($topic, $state, 'x in {place}')) ? [parse_url($l['url'], PHP_URL_PATH), $l['name']] : null;
        $this->assertSame(['/open-now', 'x in the US and Canada'], $url('open-now', 'QC'));
        $this->assertSame(['/night-skiing/japan', 'x in Japan'], $url('night-skiing', 'HK'));
        $this->assertSame(['/ski-by-train/europe', 'x in the Alps and Pyrenees'], $url('ski-by-train', 'CH-VS'));
        $this->assertNull($url('night-skiing', 'CB'), 'New Zealand has no list of its own');
        // The footer has each part's own link, one shown at a time (data-for): every part of the world exactly once a list.
        foreach (array_count_values(array_merge(...array_map(fn ($l) => array_map(fn ($p) => $l['name'] . ' ' . $p, explode(' ', $l['for'])), $lists::footer()))) as $what => $n) {
            $this->assertSame(1, $n, $what);
        }
        // (Four lists in four parts of the world, and two that are only about the US and Canada.)
        $this->assertSame(18, array_sum(array_map(fn ($l) => count(explode(' ', $l['for'])), $lists::footer())));
        // Built again without a gap, and kept when that fails.
        \Illuminate\Support\Facades\Cache::put($lists::CACHE, ['old'], 60);
        \AlbrightLabs\CanTheyMakeSnow\Classes\GettingThere::use(['resorts' => 'broken']);
        try {
            $lists::warm();
            $this->fail('It should have thrown');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\GettingThere::use(null);
        }
        $this->assertSame(['old'], \Illuminate\Support\Facades\Cache::get($lists::CACHE));
        // And covered when the server is swamped, like the state pages.
        foreach (['/open-now', '/night-skiing/japan', '/ski-by-train/europe', '/most-snowmaking'] as $path) {
            $this->assertMatchesRegularExpression(\AlbrightLabs\CanTheyMakeSnow\Classes\PageCopies::PATHS, $path);
        }
    }

    /** The "which resorts" pages: one per part of the world that has enough to list, each at its own address and in the sitemap. */
    public function testWhichResortsPages()
    {
        $lists = \AlbrightLabs\CanTheyMakeSnow\Classes\ResortLists::class;
        $xml = $this->get('/sitemap.xml')->getContent();
        $lists::$kept = $lists::facts();
        try {
        foreach ($lists::TOPICS as $topic => $t) {
            foreach ($t['places'] as $place) {
                if (!$lists::has($topic, $place)) {
                    continue;
                }
                $path = parse_url($lists::url($topic, $place), PHP_URL_PATH);
                $page = $this->get($path)->assertStatus(200)->getContent();
                $this->assertGreaterThanOrEqual(20, preg_match_all('#<th scope="row"><a href="[^"]+/resorts/#', $page), $path);
                $this->assertStringContainsString('<link rel="canonical" href="https://cantheymakesnow.com' . $path . '"', $page);
                $this->assertStringContainsString($path . '</loc>', $xml);
                $this->assertStringNotContainsString('noindex', $page, $path);
            }
        }
        $this->get('/night-skiing/australia-new-zealand')->assertStatus(404);
        $this->get('/open-now/nowhere')->assertStatus(404);
        // Australia and New Zealand's "open now" is a page in their winter only.
        $this->travelTo(\Carbon\Carbon::parse('2027-01-10', 'UTC'));
        $this->get('/open-now/australia-new-zealand')->assertStatus(404);
        $this->travelTo(\Carbon\Carbon::parse('2027-07-10', 'UTC'));
        $lists::$kept = null;
        $this->get('/open-now/australia-new-zealand')->assertStatus(200)->assertSee('Thredbo');
        } finally {
            $lists::$kept = null;
            $this->travelBack();
        }
        // A live next step on the guides and on Page not found.
        foreach (['/snowmaking-guide', '/snowmaking-science', '/snowmaking-history', '/no-such-page'] as $path) {
            $this->get($path)->assertSee('class="popular-resorts"', false);
        }
    }

    /** Sleeping in the lot and uphill: the resort's page, its state's answer and the lists say the same, and only for the US and Canada. */
    public function testHouseRulesAreTheSameEverywhere()
    {
        $culture = \AlbrightLabs\CanTheyMakeSnow\Classes\SkiCulture::class;
        $lists = \AlbrightLabs\CanTheyMakeSnow\Classes\ResortLists::class;
        $in = Resort::isEnabled()->where('state', 'VT')->orderBy('name')->limit(4)->get(['slug', 'name'])->all();
        $this->assertCount(4, $in);
        [$rv, $no, $silent, $unread] = $in;
        $from = ['source' => 'https://hill.example/rules', 'checked' => \Carbon\Carbon::now()->toDateString()];
        $culture::use(['resorts' => [
            $rv->slug => ['overnight' => ['lot' => 'yes', 'rv' => true, 'booking' => true] + $from, 'uphill' => ['allowed' => 'limited', 'pass' => true] + $from],
            $no->slug => ['overnight' => ['lot' => 'no', 'detail' => 'Vehicles left overnight are towed.'] + $from, 'uphill' => ['allowed' => 'no'] + $from],
            $silent->slug => ['dogs' => ['allowed' => 'no'] + $from, 'uphill' => ['allowed' => 'limited', 'pass' => true, 'paused' => true] + $from],
        ]], ['checked' => $from['checked'], 'resorts' => [$unread->slug => [['name' => 'Old Mill Hostel', 'miles' => 4, 'url' => 'https://www.openstreetmap.org/node/1']]]]);
        $text = fn (string $path) => html_entity_decode(preg_replace('/\s+/', ' ', strip_tags($this->get($path)->assertStatus(200)->getContent())), ENT_QUOTES);
        try {
            $page = $text('/resorts/' . $rv->slug);
            $this->assertStringContainsString("Yes, in an RV or camper van, with a booking. The rule doesn't say you can sleep in an ordinary car, so ask first.", $page);
            $this->assertStringContainsString("Can you sleep in the parking lot at {$rv->name}? Yes. {$rv->name} lets you stay overnight in an RV or camper van, with a booking.", $page);
            $this->assertStringContainsString('Vehicles left overnight are towed.', $text('/resorts/' . $no->slug));
            $page = $text('/resorts/' . $silent->slug);
            $this->assertStringContainsString("We don't have a current rule we're sure of for sleeping in the lot. Ask the resort.", $page);
            $this->assertStringNotContainsString("Can you sleep in the parking lot at", $page);
            // With only a hostel from the map, the section is about that, and says nobody checked it.
            $page = $text('/resorts/' . $unread->slug);
            $this->assertStringContainsString('Hostels nearby', $page);
            $this->assertStringContainsString("On the map, not checked by us. Make sure it's open in winter.", $page);
            $this->assertStringNotContainsString('Parking, camping and house rules', preg_replace('/Parking, camping or house rules/', '', $page));

            $state = $text('/resorts/vermont');
            $this->assertStringContainsString("By their own rules: in an RV or camper van, {$rv->name}. Ask first about an ordinary car. {$no->name} says no. We don't have a rule we're sure of for ", $state);
            $page = $text('/overnight-parking');
            $this->assertStringContainsString('You can sleep in an RV or camper van 1 resort', $page);
            $this->assertStringContainsString('1 ski resort we track in the US and Canada says you can stay overnight in its parking lots.', $page);
            $this->assertStringContainsString('An RV or camper van (ask about cars)', $page);
            $this->assertStringContainsString("We don't have a rule we're sure of for ", $page);
            $page = $text('/uphill-skiing');
            $this->assertStringContainsString('Vermont 2 resorts', $page);
            // A suspended policy isn't counted as allowing it.
            $this->assertStringContainsString('1 ski resort we track in the US and Canada has a policy that allows uphill skiing, and one of them asks for a pass or ticket. One more had suspended it when we checked.', $page);
            $this->assertStringContainsString('Not allowed 1 resort', $page);
            // Not offered where they say nothing: the footer's links for Japan, and Japan's other lists.
            foreach ($lists::footer() as $link) {
                if (str_contains($link['url'], 'overnight-parking') || str_contains($link['url'], 'uphill-skiing')) {
                    $this->assertSame('NA', $link['for']);
                }
            }
            $this->assertEmpty(preg_grep('/overnight|uphill/', array_column($lists::page('night-skiing', 'japan')['more'], 'url')));
            $this->get('/overnight-parking/japan')->assertStatus(404);
        } finally {
            $culture::use(null);
        }
    }

    /** Addresses Google found that aren't pages: a region's code goes to the region. (Closed ski areas: testLostSkiAreaPages.) */
    public function testRegionCodesRedirect()
    {
        $this->get('/resorts/ch-vs')->assertStatus(301)->assertRedirect('/resorts/valais');
        $this->get('/resorts/it-42')->assertStatus(301)->assertRedirect('/resorts/liguria');
        $this->get('/resorts/vt')->assertStatus(301)->assertRedirect('/resorts/vermont');
        // Not a code, or a region with no resorts: still not found. The region's own page stays put.
        $this->get('/resorts/zz-99')->assertStatus(404);
        $this->get('/resorts/valais')->assertStatus(200);
    }

    public function testCopiesOfPagesCarryTheSiteThroughARush()
    {
        $copies = \AlbrightLabs\CanTheyMakeSnow\Classes\PageCopies::class;
        $this->resort('test-peak');
        try {
            // An ordinary day: every page is built, nothing says it's a copy.
            $copies::$pretend = 0.5;
            $built = $this->get('/resorts/test-peak')->assertStatus(200)->assertHeaderMissing('X-Page-Copy')->getContent();
            $this->get('/resorts/test-peak')->assertStatus(200)->assertHeaderMissing('X-Page-Copy');
            $this->get('/resorts/no-such-resort')->assertStatus(404);

            // Swamped: the copy, without building the page or starting a session; a page without one is still built.
            $copies::$pretend = 2.5;
            $queries = 0;
            \DB::listen(function () use (&$queries) { $queries++; });
            $copy = $this->get('/resorts/test-peak')->assertStatus(200)->assertHeader('X-Page-Copy')->assertCookieMissing('october_session');
            $this->assertSame($built, $copy->getContent());
            $this->assertSame(0, $queries);
            $this->get('/how-it-works')->assertStatus(200)->assertHeaderMissing('X-Page-Copy');
            $this->get('/resorts/no-such-resort')->assertStatus(404);

            // Overloaded: copies still, and a quick answer for the rest.
            $copies::$pretend = 6.0;
            $this->get('/resorts/test-peak')->assertStatus(200)->assertHeader('X-Page-Copy');
            $this->get('/snowmaking-guide')->assertStatus(503)->assertHeader('Retry-After', '30')->assertSee('very busy right now');
            // Only for an instant (the server's timed jobs starting): nobody is turned away.
            $copies::$pretendAgain = 1.5;
            $this->get('/snowmaking-guide')->assertStatus(200);
            $copies::$pretendAgain = null;
            // Nothing with a visitor's choices, an emailed link, data or a post is ever a copy, or turned away.
            $this->get('/compare?r=test-peak')->assertStatus(200)->assertHeaderMissing('X-Page-Copy');
            $this->get('/alerts/manage/nope')->assertHeaderMissing('X-Page-Copy');
            $this->assertNull($copies::key(\Illuminate\Http\Request::create('/resorts/test-peak', 'POST')));
            // Each country's version of a page has its own copy.
            $keys = array_map(fn ($u) => $copies::key(\Illuminate\Http\Request::create($u)), ['/', '/?cc=fr', '/?cc=eu', '/snow-forecast?cc=fr']);
            $this->assertCount(4, array_unique(array_filter($keys)));
            foreach (['/?lat=44.5&lon=-72.8', '/resorts/test-peak/terrain.json', '/alerts/manage/abc', '/trip-planner?near=Boston', '/?cc=fr&lat=45.9', '/?cc=zz', '/?cc=', '/admin'] as $url) {
                $this->assertNull($copies::key(\Illuminate\Http\Request::create($url)), $url);
            }
        } finally {
            $copies::$pretend = $copies::$pretendAgain = null;
        }
    }

    public function testCanadianResortsAreForecastByOpenMeteo()
    {
        Resort::query()->update(['is_enabled' => false]);
        $resort = new Resort();
        $resort->fill(['name' => 'Test Ridge', 'slug' => 'test-ridge', 'state' => 'BC', 'lat' => 50.11, 'lon' => -122.95, 'base_elev_ft' => 2214, 'summit_elev_ft' => 7494, 'summit_lat' => 50.06, 'summit_lon' => -122.89, 'is_enabled' => true]);
        $resort->save();
        $this->noaaRequests = 0;

        $this->get('/resorts/test-ridge')->assertStatus(200)
            ->assertSee('Can they make snow at Test Ridge?')
            ->assertSee('Open-Meteo forecast')
            ->assertSee('"addressCountry":"CA"', false)
            ->assertSee('href="' . url('/resorts/canada') . '">Canada</a>', false);
        $this->assertSame(0, $this->noaaRequests, 'NOAA is never asked about a Canadian resort');
        $this->assertSame(2, $this->openMeteoForecasts, 'One forecast for the base, one for the summit');
        $this->assertSame('CA', Resort::find($resort->id)->country);
        $this->assertNotNull(Resort::find($resort->id)->last_checked_at);

        // Its province and Canada pages, and the hourly job.
        $this->get('/resorts/british-columbia')->assertStatus(200)->assertSee('British Columbia ski resorts: snow and snowmaking forecast')->assertSee("Open-Meteo's hourly forecast", false);
        $this->get('/resorts/canada')->assertStatus(200)->assertSee('Canadian ski resorts: snow and snowmaking forecast');
        // An hour on: rechecked from the cached forecast (kept 3 hours), moved on to the new hour.
        $this->openMeteoForecasts = 0;
        $this->travel(1)->hours();
        $this->assertSame(0, Artisan::call('ctms:refresh-resorts'));
        $this->assertSame(0, $this->openMeteoForecasts);
        $this->assertTrue(Resort::find($resort->id)->last_checked_at->greaterThanOrEqualTo(now()->startOfHour()));
        // Past the cache: Open-Meteo is asked again, and the cost is logged.
        $this->travel(2)->hours();
        Artisan::call('ctms:refresh-resorts');
        $this->assertSame(1, $this->openMeteoForecasts, 'The base and the summit in one request');
        $this->assertStringContainsString('Open-Meteo forecasts cost 6.4', Artisan::output());
        $this->assertSame(0, $this->noaaRequests);
    }

    public function testEveryCountryCanBePlannedAndListed()
    {
        $page = $this->get('/trip-planner')->assertStatus(200);
        foreach (['Canada' => 'BC', 'Austria' => 'AT-7', 'Switzerland' => 'CH-VS', 'France' => 'FR-73', 'Italy' => 'IT-BZ', 'Japan' => 'NA', 'Australia' => 'NW'] as $country => $code) {
            $page->assertSee('<optgroup label="' . $country . '">', false)->assertSee('<option value="' . $code . '"', false);
        }
        $directory = $this->get('/resorts')->assertStatus(200);
        foreach (['Canada:', 'Austria:', 'Switzerland:', 'France:', 'Italy:', 'Japan:', 'Australia:'] as $label) {
            $directory->assertSee('>' . $label . '</span>', false);
        }
    }

    public function testJapaneseResortsAndTheirHours()
    {
        Resort::query()->update(['is_enabled' => false]);
        $resort = new Resort();
        $resort->fill(['name' => 'Test Ridge', 'slug' => 'test-ridge', 'state' => 'HK', 'lat' => 42.86, 'lon' => 140.70, 'base_elev_ft' => 843, 'summit_elev_ft' => 3881, 'summit_lat' => 42.87, 'summit_lon' => 140.66, 'time_zone' => 'Asia/Tokyo', 'is_enabled' => true]);
        $resort->save();
        $us = $this->resort('test-peak');
        \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(['resorts' => ['test-ridge' => ['weekday' => ['open' => '08:30', 'close' => '16:30'], 'weekend' => null, 'season' => ['from' => '2026-11-28', 'to' => '2027-05-06'], 'source' => 'https://example.com/hours']]]);
        \AlbrightLabs\CanTheyMakeSnow\Classes\NightSkiing::use(['resorts' => ['test-ridge' => ['schedule' => [['days' => ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], 'close' => '20:30']], 'extra' => [], 'season' => null, 'source' => 'https://example.com/night']]]);
        $this->noaaRequests = 0;
        try {
            $page = $this->get('/resorts/test-ridge')->assertStatus(200)
                // The prefecture's name, never its code, and no NOAA in the title (Open-Meteo forecasts Japan).
                ->assertSee('<title>Test Ridge Snow Forecast &amp; Snow Report, Hokkaido | Can They Make Snow?</title>', false)
                ->assertSee('Open-Meteo forecast')
                ->assertSee('"addressCountry":"JP"', false)
                ->assertSee('href="' . url('/resorts/japan') . '">Japan</a>', false)
                // Lift hours and night skiing in the sidebar, each linked to its source.
                ->assertSee('<dt>Lifts</dt><dd>8:30 AM to 4:30 PM', false)
                ->assertSee('Nov 28 to May 6')
                ->assertSee('<dt>Night skiing</dt><dd>Nightly until 8:30 PM', false)
                ->assertSee('https://example.com/night', false)
                ->getContent();
            $this->assertStringNotContainsString(', HK', $page);
            // Its questions lead to Japan's lists, not North America's.
            $this->assertStringContainsString('/night-skiing/japan">More night skiing in Japan', $page);
            $this->assertStringNotContainsString('/night-skiing">More', $page);
            $this->assertMatchesRegularExpression('/below −2°C \(28°F\)/u', $page, 'Metric first in the quick answers');
            $this->assertStringContainsString('wet-bulb at the base (257 m, 843 ft)', $page);
            $this->assertSame(0, $this->noaaRequests, 'NOAA is never asked about a Japanese resort');
            $this->assertSame('JP', Resort::find($resort->id)->country);

            // The prefecture and Japan pages.
            $this->get('/resorts/hokkaido')->assertStatus(200)->assertSee('Hokkaido ski resorts: snow and snowmaking forecast');
            $this->get('/resorts/japan')->assertStatus(200)->assertSee('Japanese ski resorts: snow and snowmaking forecast');
            // Browsing lists: Japan has its own version and its rows are marked; the default (North America) leaves it out.
            $home = $this->get('/')->assertStatus(200)->getContent();
            $this->assertStringNotContainsString('hero-brand__now" data-scope="jp"', $home, 'Fetched when Japan is chosen');
            $this->assertStringContainsString('<option value="jp">Japan</option>', $home);
            $japan = $this->get('/?cc=jp')->assertStatus(200)->assertSee('name="robots" content="noindex"', false)->getContent();
            $this->assertStringContainsString('hero-brand__now" data-scope="jp"', $japan);
            $this->assertStringNotContainsString('hero-brand__now" data-scope="us"', $japan);
            $board = $this->get('/snowmaking-forecast?cc=jp')->assertStatus(200)->getContent();
            $this->assertStringNotContainsString('snow-board__row" data-cc="us"', $board);
            // Every part of the page the script replaces is in both.
            preg_match_all('/data-swap="([a-z-]+)"/', $home, $a);
            preg_match_all('/data-swap="([a-z-]+)"/', $japan, $b);
            $this->assertSame($a[1], $b[1]);
            $this->assertNotEmpty($a[1]);
            $this->assertStringNotContainsString('hero-brand__now" data-scope="jp"', $this->get('/?cc=nowhere')->assertStatus(200)->getContent());
            $this->assertStringContainsString('Ski resorts in Japan', $home);
            $this->assertSame([$us->state], array_values(array_unique(array_column(\AlbrightLabs\CanTheyMakeSnow\Classes\SnowBoard::popular(10, null, Resort::countryCodes('NA')), 'state'))));
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(null);
            \AlbrightLabs\CanTheyMakeSnow\Classes\NightSkiing::use(null);
        }
    }

    public function testAustraliaAndNewZealandInTheirSummer()
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-26 10:00', 'America/New_York'));
        Resort::query()->update(['is_enabled' => false]);
        $au = new Resort();
        $au->fill(['name' => 'Test Gully', 'slug' => 'test-gully', 'state' => 'NW', 'lat' => -36.50, 'lon' => 148.30, 'base_elev_ft' => 4500, 'summit_elev_ft' => 6600, 'summit_lat' => -36.49, 'summit_lon' => 148.28, 'time_zone' => 'Australia/Sydney', 'is_enabled' => true]);
        $au->save();
        $nz = new Resort();
        $nz->fill(['name' => 'Test Basin', 'slug' => 'test-basin', 'state' => 'OT', 'lat' => -44.94, 'lon' => 168.74, 'time_zone' => 'Pacific/Auckland', 'is_enabled' => true]);
        $nz->save();
        $this->resort('test-peak');
        $this->noaaRequests = 0;
        try {
            // No published dates in December: their off-season, so every day is Closed, said once on top.
            $page = $this->get('/resorts/test-gully')->assertStatus(200)
                ->assertSee('<title>Test Gully Snow Forecast &amp; Snow Report, NSW | Can They Make Snow?</title>', false)
                ->assertSee('Open-Meteo forecast')
                ->assertSee('Closed for the season: usually opens in June or July')
                ->assertSee('href="' . url('/resorts/australia') . '">Australia</a>', false)
                ->getContent();
            $this->assertSame(['closed'], array_values(array_unique(array_column(Resort::find($au->id)->last_verdict['days'], 'rating'))));
            $this->assertStringContainsString('<strong>Closed for the season</strong> <span>Usually opens in June or July</span>', $page);
            $this->assertStringNotContainsString('where this comes from', $page, 'No source link for the usual season');
            $this->get('/resorts/test-basin')->assertStatus(200)->assertSee('Test Basin Snow Forecast &amp; Snow Report, Otago', false);
            // The trip planner says they're closed for the season, not that there are none.
            $this->get('/trip-planner?lat=-36.40&lon=148.60&radius=150')->assertStatus(200)
                ->assertSee('The one resort')
                ->assertSee('is closed for the season on these days')
                ->assertSee("Australia's and New Zealand's resorts ski from about June to early October.", false)
                ->assertDontSee('No resorts we track are')
                // It's already the 27th in Sydney, so that's Today there; New York's 26th isn't offered.
                ->assertSee('<option value="2026-12-27" selected>Today</option>', false)
                ->assertDontSee('value="2026-12-26"', false);
            $this->get('/trip-planner?state=NW')->assertStatus(200)->assertSee('<option value="2026-12-27" selected>Today</option>', false);
            // Before a place is picked, the days are marked for site.js to start from the visitor's own today.
            $form = $this->get('/trip-planner')->assertStatus(200)->assertSee('data-own-days', false)->getContent();
            $this->assertSame(0, $this->noaaRequests, 'NOAA is never asked about Australia or New Zealand');

            // Every place to pick a state or a resort lists them, in the default view too.
            $this->assertMatchesRegularExpression('#<optgroup label="Australia">\s*<option value="NW">New South Wales</option>\s*</optgroup>\s*<optgroup label="New Zealand">\s*<option value="OT">Otago</option>#', $form);
            foreach (['/compare', '/embed'] as $path) {
                $this->get($path)->assertStatus(200)
                    ->assertSee('<optgroup label="New South Wales" data-cc="au" data-cc-nav>', false)
                    ->assertSee('<optgroup label="Otago" data-cc="nz" data-cc-nav>', false);
            }
            $this->get('/resorts')->assertStatus(200)->assertSee('<label class="states-picker__state" data-cc="nz" data-cc-nav>', false);

            // Their state and region pages, and the country switch's own version on browsing pages.
            $this->get('/resorts/new-south-wales')->assertStatus(200);
            $this->get('/resorts/australia')->assertStatus(200)->assertSee('Australian ski resorts');
            $this->get('/resorts/new-zealand')->assertStatus(200)->assertSee('New Zealand ski resorts');
            $home = $this->get('/')->assertStatus(200)->getContent();
            $this->assertStringContainsString('<option value="anz">Australia and New Zealand</option>', $home);
            $this->assertStringContainsString('hero-brand__now" data-scope="anz"', $this->get('/?cc=anz')->assertStatus(200)->getContent());
            $this->assertStringContainsString('Ski resorts in Australia', $home);
            $this->assertStringContainsString('Ski resorts in New Zealand', $home);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function testOutsideTheUsForecastsOutliveADeployAndAnOutage()
    {
        Resort::query()->update(['is_enabled' => false]);
        $resort = new Resort();
        $resort->fill(['name' => 'Test Ridge', 'slug' => 'test-ridge', 'state' => 'BC', 'lat' => 50.11, 'lon' => -122.95, 'is_enabled' => true]);
        $resort->save();
        $this->get('/resorts/test-ridge')->assertStatus(200)->assertSee('Open-Meteo forecast');

        // A deploy clears the default cache; the resort's forecast is still there.
        \Illuminate\Support\Facades\Cache::flush();
        $this->openMeteoForecasts = 0;
        $this->get('/resorts/test-ridge')->assertStatus(200)->assertSee('Open-Meteo forecast');
        $this->assertSame(0, $this->openMeteoForecasts);

        // Open-Meteo down for a few hours: its last forecast. For more than twelve: MET Norway, with no snow amounts.
        $this->noaaUp = false;
        $this->travel(6)->hours();
        $this->get('/resorts/test-ridge')->assertStatus(200)->assertSee('Open-Meteo forecast');
        $this->assertSame(0, $this->metNorwayRequests);
        $this->travel(7)->hours();
        $page = $this->get('/resorts/test-ridge')->assertStatus(200)->assertSee('MET Norway forecast')->getContent();
        $this->assertStringNotContainsString('NOAA grid updated', $page);
        // It has no gusts, chance of rain or snow amounts, so no day is called good on it.
        $this->assertStringContainsString("we aren't rating days until ours is back", $page);
        $this->assertStringNotContainsString('id="should-i-go"', $page);
        $this->assertSame(1, $this->metNorwayRequests);
        $this->get('/resorts/test-ridge')->assertStatus(200);
        $this->assertSame(1, $this->metNorwayRequests, 'Not asked again on every page view');
        // The hourly job saves it too, with the snow amounts missing, not 0.
        Artisan::call('ctms:refresh-resorts');
        $saved = Resort::find($resort->id);
        $this->assertTrue($saved->last_checked_at->greaterThanOrEqualTo(now()->startOfHour()));
        $this->assertNull($saved->last_snow_48h_in);
        $this->assertGreaterThan(0, $saved->last_sm_hours_48);

        // Back up: Open-Meteo again.
        $this->noaaUp = true;
        $this->get('/resorts/test-ridge')->assertStatus(200)->assertSee('Open-Meteo forecast');
    }

    public function testARefusalFromOpenMeteoStopsTheAskingAndIsReported()
    {
        $budget = \AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoBudget::class;
        $this->travelTo(\Carbon\Carbon::parse('2026-12-27 16:50', 'UTC'));
        Resort::query()->update(['is_enabled' => false]);
        foreach (['test-ridge' => 50.11, 'north-ridge' => 51.2] as $slug => $lat) {
            (new Resort())->fill(['name' => ucwords(str_replace('-', ' ', $slug)), 'slug' => $slug, 'state' => 'BC', 'lat' => $lat, 'lon' => -122.95, 'is_enabled' => true])->save();
        }
        Artisan::call('ctms:refresh-resorts');
        $counted = $budget::spent();
        $this->assertGreaterThan(0, $counted);

        // Five hours on, the day's allowance is gone: asked once, then not again, and nothing is counted for it.
        $this->travel(5)->hours();
        $this->openMeteoRefuses = true;
        $this->openMeteoRequests = 0;
        config(['services.ctms.admin_email' => 'admin@example.test']);
        config(['mail.default' => 'array']);
        $sent = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($e) use (&$sent) { $sent[] = $e->message->getTextBody(); });
        Artisan::call('ctms:refresh-resorts');
        Artisan::call('ctms:refresh-resorts', ['--all' => true]);
        $this->assertSame(1, $this->openMeteoRequests);
        $this->assertTrue($budget::paused());
        $this->assertCount(1, $sent, 'One email, however many runs');
        $this->assertStringContainsString('our calls are used up for now (we had counted ' . round($counted) . ' today)', $sent[0]);
        $this->assertSame([$counted, (float) $budget::limit('day')], [$budget::refusedAt(), $budget::spent()]);
        $this->get('/resorts/test-ridge')->assertStatus(200)->assertSee('Open-Meteo forecast');

        // After the time it gave (past midnight UTC), it's asked again, from a new day's count.
        $this->openMeteoRefuses = false;
        $this->travel(3)->hours();
        $this->assertFalse($budget::paused());
        Artisan::call('ctms:refresh-resorts', ['--all' => true]);
        $this->assertGreaterThan(1, $this->openMeteoRequests);
        $this->assertLessThan(100, $budget::spent());
    }

    public function testThePaidPlanUsesTheKeyAndFallsBackWithoutIt()
    {
        $budget = \AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoBudget::class;
        $this->travelTo(\Carbon\Carbon::parse('2026-12-28 12:00', 'UTC'));
        Resort::query()->update(['is_enabled' => false]);
        (new Resort())->fill(['name' => 'Test Ridge', 'slug' => 'test-ridge', 'state' => 'BC', 'lat' => 50.11, 'lon' => -122.95, 'is_enabled' => true])->save();
        config(['services.open_meteo.key' => 'secret-key-123', 'services.ctms.admin_email' => 'admin@example.test', 'mail.default' => 'array']);
        $sent = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($e) use (&$sent) { $sent[] = $e->message->getSubject() . "\n" . $e->message->getTextBody(); });

        // Every request goes to the paid address with the key, and counts on the paid plan only.
        Artisan::call('ctms:refresh-resorts');
        $this->assertNotEmpty($this->openMeteoUrls);
        foreach ($this->openMeteoUrls as $url) {
            $this->assertStringStartsWith('https://customer-api.open-meteo.com/v1/forecast?', $url);
            $this->assertStringContainsString('apikey=secret-key-123', $url);
        }
        $this->assertSame([true, 0.0], [$budget::paid(), $budget::spent(null, false)]);
        $this->assertGreaterThan(0, $budget::spent());
        $this->assertSame($budget::spent(), $budget::spentInMonth(\Carbon\Carbon::now('UTC')));

        // Three hours on it's fetched again.
        $this->travel(3)->hours();
        $this->openMeteoForecasts = 0;
        Artisan::call('ctms:refresh-resorts');
        $this->assertGreaterThan(0, $this->openMeteoForecasts);

        // The key stops working: the same questions go to the free plan, without the key, and one email says so.
        $this->travel(3)->hours();
        $this->openMeteoKeyWorks = false;
        $this->openMeteoUrls = [];
        Artisan::call('ctms:refresh-resorts');
        Artisan::call('ctms:refresh-resorts', ['--all' => true]);
        $refused = array_filter($this->openMeteoUrls, fn ($u) => str_contains($u, 'customer-api'));
        $this->assertCount(1, $refused, 'Asked with the bad key once, not for every resort');
        foreach (array_diff($this->openMeteoUrls, $refused) as $url) {
            $this->assertStringNotContainsString('apikey', $url);
        }
        $this->assertFalse($budget::paid());
        $this->assertGreaterThan(0, $budget::spent(null, false));
        $page = $this->get('/resorts/test-ridge')->assertStatus(200)->assertSee('Open-Meteo forecast')->getContent();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Open-Meteo refused our key', $sent[0]);
        $this->assertStringNotContainsString('secret-key-123', $sent[0] . $page);

        // Tried again an hour later: back on the paid plan.
        $this->openMeteoKeyWorks = true;
        $this->travel(61)->minutes();
        $this->assertTrue($budget::paid());
    }

    public function testTheOpenMeteoCountSurvivesADeploy()
    {
        \AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoBudget::add(2.5);
        \AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoBudget::add(1.0);
        \Illuminate\Support\Facades\Cache::flush(); // what a deploy's cache:clear does
        $this->assertSame(3.5, \AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoBudget::spent());
    }

    public function testCountrySwitchVersionsOnBrowsingPagesOnly()
    {
        Resort::query()->update(['is_enabled' => false]);
        $this->resort('test-peak');
        $ca = new Resort();
        $ca->fill(['name' => 'Test Ridge', 'slug' => 'test-ridge', 'state' => 'BC', 'lat' => 50.11, 'lon' => -122.95, 'is_enabled' => true]);
        $ca->save();
        $this->get('/resorts/test-peak');
        $this->get('/resorts/test-ridge');

        // Browsing pages: rows tagged by country, and per-country versions of top lists and counts.
        $home = $this->get('/')->assertStatus(200)->getContent();
        $this->assertStringContainsString('data-scope="us"', $home);
        $this->assertStringContainsString('data-scope="ca"', $home);
        $this->assertMatchesRegularExpression('/data-scope="ca">\s*<strong>Yes<\/strong>, right now at 1 of 1 Canadian ski resorts/', $home);
        $this->assertStringContainsString('data-country-filter', $home);
        $board = $this->get('/snowmaking-forecast')->assertStatus(200)->getContent();
        $this->assertStringContainsString('data-cc="ca"', $board);
        $this->assertStringContainsString('data-cc="us"', $board);
        $this->get('/resorts')->assertStatus(200)->assertSee('class="directory__state" id="bc" data-cc="ca"', false);
        // (/early-season can't render under SQLite: its season query uses MySQL's LEAST().)
        $this->get('/season')->assertStatus(200)->assertSee('id="board-week-ca"', false);

        // The on-page switch (phones) sits in the main content of every browsing page.
        foreach (['/', '/snow-forecast', '/snowmaking-forecast', '/season', '/resorts'] as $url) {
            $main = explode('<footer', explode('<main', $this->get($url)->getContent())[1])[0];
            $this->assertStringContainsString('class="country-filter"', $main, $url);
            $this->assertStringContainsString('data-country-select', $main, $url);
            $this->assertStringContainsString('<option value="fr">France</option>', $main, $url);
        }

        // Resort, state, province and region pages are never filtered (the footer and header aside).
        foreach (['/resorts/test-ridge', '/resorts/vermont', '/resorts/british-columbia', '/resorts/canada'] as $url) {
            $main = explode('<footer', explode('<main', $this->get($url)->getContent())[1])[0];
            $this->assertStringNotContainsString('data-cc=', $main, $url);
            $this->assertStringNotContainsString('data-scope=', $main, $url);
            $this->assertStringNotContainsString('data-country-filter', $main, $url);
            $this->assertStringNotContainsString('data-country-select', $main, $url);
        }
    }

    public function testPriorityPassChecksOnlyResortsWhoseAnswerMayChange()
    {
        Resort::query()->update(['is_enabled' => false]);
        $edge = $this->resort('edge-peak');
        $cold = $this->resort('cold-peak');
        $earlier = now()->subMinutes(20);
        Resort::whereKey($edge->id)->update(['last_wet_bulb' => -1.5, 'last_checked_at' => $earlier, 'time_zone' => 'America/New_York']);
        Resort::whereKey($cold->id)->update(['last_wet_bulb' => -12.0, 'last_checked_at' => $earlier, 'time_zone' => 'America/New_York']);

        $this->assertSame(0, Artisan::call('ctms:refresh-resorts', ['--priority' => true]));
        $this->assertNotEquals($earlier->timestamp, Resort::find($edge->id)->last_checked_at->timestamp);
        $this->assertSame($earlier->timestamp, Resort::find($cold->id)->last_checked_at->timestamp);
        $this->assertStringContainsString('Priority pass: refreshed 1 resorts', Artisan::output());
    }

    public function testOneBadForecastDoesNotStopTheAlerts()
    {
        $subscriber = $this->subscriber(['confirmed_at' => now()]);
        $this->subscribe($subscriber, $this->resort('a-malformed', -100.0), now());
        $this->subscribe($subscriber, $this->resort('b-fine'), now());

        $this->assertSame(0, Artisan::call('ctms:send-alerts', ['--force' => true]));

        $stats = Cache::get('ctms:alerts:last_run');
        $this->assertSame([1, 1, 1], [$stats['errors'], $stats['alerts'], $stats['emails']]);
    }

    public function testAreaAlertsCanBeLimitedToYourPasses()
    {
        // Two resorts with a storm coming; only Test-peak is on the Ikon Base Pass, and it's blacked out tomorrow.
        $peak = $this->resort('test-peak');
        $ridge = $this->resort('test-ridge', -72.6);
        $start = now('America/New_York')->addDay()->setTime(6, 0)->utc();
        foreach ([[$peak, 8], [$ridge, 12]] as [$resort, $inches]) {
            $resort->last_storm_in = $inches;
            $resort->last_storm_start = $start;
            $resort->last_storm_end = $start->copy()->addHours(18);
            $resort->last_checked_at = now();
            $resort->time_zone = 'America/New_York';
            $resort->forceSave();
        }
        $day = $start->copy()->setTimezone('America/New_York')->toDateString();
        \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons([[
            'season' => '2026-27', 'starts' => now()->subMonths(2)->toDateString(), 'ends' => now()->addMonths(5)->toDateString(),
            'passes' => [['id' => 'ikon', 'name' => 'Ikon Pass', 'operator' => 'Alterra', 'url' => 'https://example.com/ikon', 'checkedOn' => '2026-12-18',
                'products' => [['id' => 'ikon-base', 'name' => 'Ikon Base Pass', 'url' => 'https://example.com/base']],
                'resorts' => [['slug' => 'test-peak', 'name' => 'Test-peak', 'state' => 'VT', 'source' => 'https://example.com/test-peak',
                    'access' => ['ikon-base' => ['days' => 5, 'blackouts' => [[$day, $day]]]]]]]],
        ]]);
        try {
            $subscriber = $this->subscriber(['confirmed_at' => now()]);
            $area = new Subscription();
            $area->subscriber_id = $subscriber->id;
            $area->area_label = 'Montpelier, VT';
            $area->area_lat = 44.26;
            $area->area_lon = -72.58;
            $area->area_radius_mi = 100;
            $area->powder = true;
            $area->powder_threshold_in = 6;
            $area->passes = 'ikon-base,nope';
            $area->confirmed_at = now();
            $area->save();
            $this->assertSame(['ikon-base'], $area->passIds());
            $this->assertSame('powder (6″+ in 48 hours) at resorts on your Ikon Base Pass', $area->describe());

            $sent = [];
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($event) use (&$sent) {
                $sent[] = $event->message;
            });
            $this->assertSame(0, Artisan::call('ctms:send-alerts', ['--force' => true]));
            $this->assertCount(1, $sent);
            $body = (string) $sent[0]->getHtmlBody();
            $this->assertStringContainsString('on your Ikon Base Pass', $body);
            $this->assertStringContainsString('Test-peak, VT', $body);
            $this->assertStringNotContainsString('Test-ridge', $body, 'Not on the pass');
            $this->assertStringContainsString('Blacked out on your pass that day.', $body);

            // The manage page shows the limit, and unticking it drops it.
            $this->get($subscriber->manageUrl())->assertStatus(200)->assertSee('Only resorts on your Ikon Base Pass');
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons(null);
        }
    }

    public function testLostSkiAreaPages()
    {
        $this->resort('test-peak');
        $table = \AlbrightLabs\CanTheyMakeSnow\Classes\LostSkiAreas::TABLE;
        $row = fn ($id, $slug, $name, array $extra = []) => $extra + [
            'openskimap_id' => $id, 'slug' => $slug, 'name' => $name, 'state' => 'VT', 'locality' => 'Stowe', 'lat' => 44.5, 'lon' => -72.7,
            'skimap_id' => '123', 'websites' => json_encode(['https://www.nelsap.org/vt/old-hill.html']), 'lift_count' => 0, 'run_count' => 0,
            'history' => null, 'terrain' => null, 'created_at' => now(), 'updated_at' => now(),
        ];
        \Illuminate\Support\Facades\DB::table($table)->insert([
            $row('a1', 'old-hill', 'Old Hill', ['history' => json_encode(['text' => 'Old Hill opened in 1938 with a rope tow and closed in 1971.', 'source' => 'https://en.wikipedia.org/wiki/Old_Hill'])]),
            $row('a2', 'tiny-tow', 'Tiny Tow (Rope Tow)'),
            $row('a3', 'big-hill', 'Big Hill (Upper Slopes)', ['lift_count' => 2, 'run_count' => 3, 'terrain' => json_encode(['runs' => [['n' => 'Run A', 'd' => 'easy', 'l' => [[[-72.7, 44.5, 400], [-72.71, 44.51, 300]]]]], 'lifts' => [['n' => 'Chair 1', 't' => 'chair_lift', 'l' => [[-72.7, 44.5, 300], [-72.71, 44.51, 450]]]]])]),
            $row('a4', 'rocky-bowl', 'Rocky Bowl', ['state' => 'RI', 'locality' => null]),
            $row('j1', 'gorin-kogen', 'Gorin Kogen (ごりん高原スキー場)', ['state' => 'NA', 'locality' => null, 'websites' => null]),
            $row('j2', 'mito', 'Mito (水戸スキー場)', ['state' => 'JP-08', 'locality' => null, 'websites' => null]),
            // A closed area in a place with resorts, one in a department with none, and the Swiss Jura beside the French one.
            $row('e1', 'praxmar', 'Praxmar', ['state' => 'AT-7', 'locality' => null, 'websites' => null]),
            $row('e2', 'varneige', 'Varneige', ['state' => 'FR-83', 'locality' => null, 'websites' => null]),
            $row('e3', 'la-swiss', 'La Swiss', ['state' => 'CH-JU', 'locality' => null, 'websites' => null]),
            $row('e4', 'la-french', 'La French', ['state' => 'FR-39', 'locality' => null, 'websites' => null]),
        ]);

        // The index: states with their own lists, every area page, and the states with only a few listed in place.
        $this->get('/lost-ski-areas')->assertStatus(200)->assertSee('10 ski areas in the US, Canada, Austria, Switzerland, France, Italy, Japan, Australia and New Zealand that have closed')
            ->assertSee('id="tyrol"', false)->assertSee('Praxmar')->assertSee('id="var"', false)->assertSee('id="canton-of-jura"', false)->assertSee('id="jura"', false)
            ->assertSee('id="nagano"', false)->assertSee('Gorin Kogen')->assertSee('id="ibaraki"', false)
            ->assertSee('/lost-ski-areas/vermont"', false)
            ->assertSee('/lost-ski-areas/vermont/old-hill', false)
            ->assertSee('id="rhode-island"', false)->assertSee('Rocky Bowl')
            ->assertSee('class="site-footer', false);
        $this->get('/lost-ski-areas/rhode-island')->assertRedirect('/lost-ski-areas#rhode-island');
        // A state's list: a page only for areas with a history or mapped terrain; the nearest open resort; the history sites.
        $this->get('/lost-ski-areas/vermont')->assertStatus(200)
            ->assertSee('Lost ski areas in Vermont')
            ->assertSee('Skimap.org lists 3 closed ski areas in Vermont')
            ->assertSee('/lost-ski-areas/vermont/old-hill', false)
            ->assertDontSee('/lost-ski-areas/vermont/tiny-tow', false)
            ->assertSee(' mi</span>', false)
            ->assertSee('New England Lost Ski Areas Project')
            ->assertSee('https://skimap.org/skiareas/view/123', false);
        // An area page: its history, the breadcrumb to the hub (not to itself), the footer, its breadcrumb data.
        $this->get('/lost-ski-areas/vermont/old-hill')->assertStatus(200)
            // "Ski" once in the title, and no brand suffix.
            ->assertSee('<title>Old Hill (Stowe, VT): Lost Ski Area History</title>', false)
            ->assertSee('Old Hill opened in 1938 with a rope tow and closed in 1971.')
            ->assertSee('/lost-ski-areas">Lost ski areas</a>', false)
            ->assertSee('"@type":"BreadcrumbList"', false)
            ->assertSee('Open resorts nearby')
            ->assertSee('Other lost ski areas nearby')
            ->assertSee('class="site-footer', false);
        // A terrain page says what's mapped in the page itself; its title uses the first name and "Ski Area".
        $this->get('/lost-ski-areas/vermont/big-hill')->assertStatus(200)
            ->assertSee('<h1 class="page-title">Big Hill</h1>', false)
            ->assertSee('Chair 1')
            ->assertSee('1 beginner');
        // Old slugs (from the whole name) move to the new ones.
        $this->get('/lost-ski-areas/vermont/big-hill-upper-slopes')->assertRedirect('/lost-ski-areas/vermont/big-hill');
        // One we only list, with nothing for a page of its own, goes to the list; one we don't know isn't found.
        $this->get('/lost-ski-areas/vermont/tiny-tow')->assertStatus(301)->assertRedirect('/lost-ski-areas/vermont');
        $this->get('/lost-ski-areas/vermont/tiny-toe')->assertStatus(404);
        // In one step from its old address too, and to its place on the index where a state has only a few.
        $this->get('/lost-ski-areas/vermont/tiny-tow-rope-tow')->assertStatus(301)->assertRedirect('/lost-ski-areas/vermont');
        $this->get('/lost-ski-areas/rhode-island/rocky-bowl')->assertStatus(301)->assertRedirect('/lost-ski-areas#rhode-island');
        $this->get('/lost-ski-areas/narnia')->assertStatus(404);
        // The state's resort page links its list and names its area pages.
        // A state with no resorts is linked from its region page.
        $this->get('/resorts/northeast')->assertSee('Places with no resorts left:', false)->assertSee('Lost ski areas in Rhode Island', false);
        $this->get('/resorts/vermont')->assertSee('Lost ski areas in Vermont →', false)->assertSee('/lost-ski-areas/vermont/old-hill', false);
        $sitemap = $this->get('/sitemap.xml')->getContent();
        $this->assertStringContainsString('/lost-ski-areas/vermont/old-hill</loc>', $sitemap);
        $this->assertStringContainsString('/lost-ski-areas/vermont</loc>', $sitemap);
        $this->assertStringNotContainsString('rhode-island', $sitemap);
        $this->assertStringNotContainsString('tiny-tow', $sitemap);
    }

    public function testAlertSignupsDontRevealSubscribersOrFloodAnInbox()
    {
        foreach (range(1, 12) as $i) {
            $this->resort("peak-{$i}", -72.78 + $i / 100);
        }
        $sent = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function () use (&$sent) {
            $sent++;
        });
        $signup = fn (array $data) => $this->post('/resorts/peak-1', $data + ['email' => 'skier@example.test', 'snowmaking' => 1],
            ['X-AJAX-HANDLER' => 'Alerts::onSubscribe', 'X-Requested-With' => 'XMLHttpRequest', 'REMOTE_ADDR' => '10.0.0.' . random_int(1, 250)]);

        // A bot filling the hidden field gets the usual answer, and nothing happens.
        $signup(['resort' => 'peak-1', 'website' => 'http://spam.example'])->assertJsonFragment(['ok' => true]);
        $this->assertSame(0, Subscription::count());
        // Arrays where text belongs don't break anything.
        $signup(['resort' => ['peak-1'], 'email' => ['x']])->assertJsonFragment(['ok' => false]);
        // An address with angle brackets or quotes is refused.
        $signup(['resort' => 'peak-1', 'email' => '"a<b>"@example.test'])->assertJsonFragment(['ok' => false]);

        // Already subscribed: the same answer as a new sign-up (no way to test who subscribes).
        $first = $signup(['resort' => 'peak-1'])->json('message');
        Subscription::query()->update(['confirmed_at' => now()]);
        $this->assertSame($first, $signup(['resort' => 'peak-1'])->json('message'));

        // Many sign-ups for one address: at most 6 emails an hour, at most 10 waiting to be confirmed.
        foreach (range(2, 12) as $i) {
            $signup(['resort' => "peak-{$i}"])->assertJsonFragment(['ok' => true]);
        }
        $this->assertLessThanOrEqual(6, $sent);
        $this->assertLessThanOrEqual(10, Subscription::whereNull('confirmed_at')->count());

        // Unconfirmed sign-ups go once their link has expired, counted from the last time it was asked for.
        Subscription::whereNull('confirmed_at')->update(['created_at' => now()->subDays(9), 'updated_at' => now()->subDays(9)]);
        [$gone] = Subscription::prunePending();
        $this->assertGreaterThan(0, $gone);
        $this->assertSame(0, Subscription::whereNull('confirmed_at')->count());
        $this->assertSame(1, Subscription::count(), 'The confirmed one stays');
    }

    public function testConfirmingNeedsAClickAndStartsOnlyThatAlert()
    {
        $subscriber = $this->subscriber(['confirmed_at' => now()->subMonth(), 'unsubscribed_at' => now()->subWeek()]);
        $old = $this->subscribe($subscriber, $this->resort('old-peak'), now()->subMonth());
        $new = $this->subscribe($subscriber, $this->resort('new-peak'));
        $link = parse_url($new->confirmUrl(), PHP_URL_PATH) . '?' . parse_url($new->confirmUrl(), PHP_URL_QUERY);

        // Opening the link (as email scanners do) changes nothing.
        $this->get($link)->assertStatus(200)->assertSee('Confirm alerts')->assertDontSee('googletagmanager');
        $this->assertSame(0, Subscription::active()->count());

        $this->post('/alerts/confirm/' . $new->id)->assertRedirect('alerts?expired=1');
        $this->assertSame(0, Subscription::active()->count());

        $this->post($link)->assertRedirect('alerts/manage/' . $subscriber->token . '?confirmed=new-peak');
        $this->assertSame([$new->id], Subscription::active()->pluck('id')->all());
        $this->assertNull($old->fresh()->confirmed_at);
    }

    public function testConfirmingKeepsAnActiveSubscribersOtherAlerts()
    {
        $subscriber = $this->subscriber(['confirmed_at' => now()]);
        $this->subscribe($subscriber, $this->resort('old-peak'), now());
        $this->subscribe($subscriber, $this->resort('new-peak'))->confirm();
        $this->assertSame(2, Subscription::active()->count());
    }

    public function testSavingAlertsLeavesOneStillToBeConfirmedAlone()
    {
        $subscriber = $this->subscriber(['confirmed_at' => now()]);
        $on = $this->subscribe($subscriber, $this->resort('old-peak'), now());
        $waiting = $this->subscribe($subscriber, $this->resort('new-peak'));
        $what = $waiting->fresh()->describe();
        // The form lists only the confirmed one.
        $this->post('/alerts/manage/' . $subscriber->token, ['token' => $subscriber->token, 'units' => 'f', 'subs' => [$on->id => ['powder' => 1, 'powder_threshold_in' => 6]]],
            ['X-AJAX-HANDLER' => 'Alerts::onSave', 'X-Requested-With' => 'XMLHttpRequest'])->assertStatus(200);
        $this->assertSame([false, true], [(bool) $on->fresh()->snowmaking, (bool) $on->fresh()->powder]);
        $this->assertSame($what, $waiting->fresh()->describe());
        $waiting->fresh()->confirm();
        $this->assertSame(2, Subscription::active()->count());
    }

    public function testSaleAlertsHaveRoomForEveryPass()
    {
        // MySQL refuses what doesn't fit, SQLite doesn't: the column must be text.
        $ids = \AlbrightLabs\CanTheyMakeSnow\Components\Alerts::newsPassChoices();
        $this->assertGreaterThan(120, strlen(implode(',', $ids)), 'More than the first column held');
        $this->assertSame('text', \Schema::getColumnType('albrightlabs_cantheymakesnow_subscriptions', 'pass_news'));
    }

    public function testNoAnswerFromOpenMeteoStopsTheAskingForAFewMinutes()
    {
        $budget = \AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoBudget::class;
        $asked = 0;
        $answers = false;
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function () use (&$asked, &$answers) {
            $asked++;
            if (!$answers) {
                throw new \Illuminate\Http\Client\ConnectionException('timed out');
            }
            return Http::response(['ok' => true], 200, ['X-RateLimit-Cost' => '1']);
        });
        $cost = 0.0;
        // Two misses, then an answer: carry on, from a clean count.
        $budget::ask(['a' => 1], 1, $cost);
        $budget::ask(['a' => 1], 1, $cost);
        $answers = true;
        $this->assertNotNull($budget::ask(['a' => 1], 1, $cost));
        $answers = false;
        $asked = 0;
        for ($i = 0; $i < 10; $i++) {
            $budget::ask(['a' => 1], 1, $cost);
        }
        $this->assertSame([3, true, null], [$asked, $budget::paused(), $budget::refusedAt()], 'Not counted as the day being used up');
        $this->travel(6)->minutes();
        $this->assertFalse($budget::paused());
    }

    public function testLookedUpPlacesStayOutOfAnalytics()
    {
        // The page's own title names the place (its coordinates outside the US); Analytics gets a plain one.
        $page = $this->get('/?lat=44.26&lon=-72.58')->assertStatus(200)->getContent();
        $this->assertStringContainsString("gaConfig.page_title = 'A place looked up'", $page);
        $this->assertStringContainsString("['lat', 'lon', 'address', 'near', 'place', 'email', 'internal']", $page);
        // Passes and starting points are posted (site.js), so they don't reach the request logs.
        $js = file_get_contents(base_path('themes/site/assets/js/site.js'));
        $this->assertStringNotContainsString('best.json?', $js);
        $this->assertStringNotContainsString('drive.json?', $js);
    }

    public function testPrivateLinksSkipAnalytics()
    {
        $token = $this->subscriber(['confirmed_at' => now()])->token;
        $this->get("/alerts/manage/{$token}")->assertStatus(200)
            ->assertDontSee('googletagmanager')->assertSee('content="strict-origin"', false)
            // No analytics, so no question about it either.
            ->assertDontSee('data-privacy-card', false);
        $this->get('/alerts')->assertSee('googletagmanager')->assertSee('content="strict-origin"', false)
            ->assertSee('data-privacy-card', false)->assertSee('data-privacy-open', false);
    }

    public function testAResortThatClosedForGoodSendsItsPageToItsState()
    {
        $this->resort('nagano-peak')->forceFill(['state' => 'NA'])->save();
        foreach (Resort::RETIRED as $slug => $state) {
            $this->get("/resorts/{$slug}")->assertStatus(301)->assertRedirect(Resort::stateUrl($state));
        }
        // A region's old address, with an accent in it.
        $this->resort('ruapehu-peak')->forceFill(['state' => 'MW'])->save();
        $this->get('/resorts/manawat%C5%AB-whanganui')->assertStatus(301)->assertRedirect(Resort::stateUrl('MW'));
        $this->get('/resorts/manawatu-whanganui')->assertStatus(200)->assertSee('Manawatū-Whanganui');
        preg_match_all('#<loc>([^<]+)</loc>#', $this->get('/sitemap.xml')->getContent(), $m);
        $this->assertSame([], array_values(preg_grep('#^https?://[^/]+/[a-z0-9./-]*$#', $m[1], PREG_GREP_INVERT)), 'Plain letters in every sitemap address');
    }

    public function testPrivacyChoicesAreOnEveryPageAndExplained()
    {
        $home = $this->get('/')->assertStatus(200)->getContent();
        // Google's own region list, as a second safeguard: Europe and Quebec.
        $this->assertMatchesRegularExpression("/analytics_storage: 'denied'.*region: \\[[^\\]]*'FR'[^\\]]*'GB'[^\\]]*'CA-QC'\\]/s", $home);
        // Two equal answers, neither chosen for the visitor.
        $this->assertSame(1, preg_match('/<section class="privacy-card".*?<\/section>/s', $home, $card));
        preg_match_all('/<button type="button" class="([^"]+)" data-privacy-choice="(\w+)"/', $card[0], $buttons);
        $this->assertSame([['no', 'yes'], 1], [$buttons[2], count(array_unique($buttons[1]))]);

        $page = $this->get('/privacy')->assertStatus(200)->getContent();
        foreach (['choices', 'corrections', 'analytics', 'services', 'keep', 'rights', 'contact'] as $id) {
            $this->assertStringContainsString("<section id=\"{$id}\">", $page);
            $this->assertStringContainsString("href=\"#{$id}\"", $page);
        }
        $this->assertStringContainsString('class="privacy-switch"', $page);
        $this->assertStringContainsString('30 days later', $page);
        $this->assertSame(30, Subscription::UNSUBSCRIBED_DAYS, 'The page says 30 days');
    }

    public function testUnsubscribedAddressesAreDeletedAfterThirtyDays()
    {
        $kept = $this->subscriber(['email' => 'kept@example.test', 'confirmed_at' => now()->subYear(), 'unsubscribed_at' => now()->subDays(29)]);
        $back = $this->subscriber(['email' => 'back@example.test', 'confirmed_at' => now()->subYear(), 'unsubscribed_at' => now()->subDays(31)]);
        $gone = $this->subscriber(['email' => 'gone@example.test', 'confirmed_at' => now()->subYear(), 'unsubscribed_at' => now()->subDays(31)]);
        $on = $this->subscriber(['email' => 'on@example.test', 'confirmed_at' => now()->subYear()]);
        $peak = $this->resort('old-peak');
        foreach ([$kept, $back, $gone, $on] as $s) {
            $this->subscribe($s, $peak, now()->subYear());
        }
        Subscription::query()->update(['created_at' => now()->subYear(), 'updated_at' => now()->subMonths(2)]);
        // Just signed up again for the same resort (the old row, with a link still to confirm): stays.
        $this->post('/resorts/old-peak', ['email' => 'back@example.test', 'resort' => 'old-peak', 'snowmaking' => 1],
            ['X-AJAX-HANDLER' => 'Alerts::onSubscribe', 'X-Requested-With' => 'XMLHttpRequest'])->assertJsonFragment(['ok' => true]);
        $this->assertSame(1, $back->subscriptions()->count());
        $this->assertNull($back->subscriptions()->first()->confirmed_at);

        $this->assertSame([0, 0, 1], Subscription::prunePending());
        $this->assertSame(['back@example.test', 'kept@example.test', 'on@example.test'], \AlbrightLabs\CanTheyMakeSnow\Models\Subscriber::orderBy('email')->pluck('email')->all());
        $this->assertSame(0, Subscription::where('subscriber_id', $gone->id)->count(), 'Its alerts go too');
        Subscription::prunePending(now()->addDays(7));
        $this->assertSame(1, $back->subscriptions()->count(), 'Its link works for 7 days');
    }

    public function testTheFeaturesPageListsEveryFeatureWithAWorkingLink()
    {
        $this->resort('test-peak');
        $groups = \AlbrightLabs\CanTheyMakeSnow\Classes\Features::all();
        $this->assertNotEmpty($groups);
        $page = $this->get('/features')->assertStatus(200)
            ->assertSee('<link rel="canonical" href="https://cantheymakesnow.com/features" />', false)
            ->getContent();
        $this->assertSame(\AlbrightLabs\CanTheyMakeSnow\Classes\Features::count(), substr_count($page, 'class="features__item"'));
        foreach ($groups as $group) {
            $this->assertStringContainsString('id="' . $group['id'] . '"', $page);
            // Three across: a group of 3, 6 or 9 never leaves a row part-filled.
            $this->assertSame(0, count($group['items']) % 3, $group['title'] . ' needs a multiple of three features');
            foreach ($group['items'] as $feature) {
                // Plain words, no em dashes, and every link is a page that exists (resort examples
                // aside, and /early-season, which can't render under SQLite: MySQL's LEAST()).
                $this->assertStringNotContainsString("\u{2014}", $feature['name'] . $feature['text']);
                $path = explode('#', $feature['url'])[0];
                if (!str_starts_with($path, '/resorts/') && $path !== '/early-season') {
                    $this->get($path)->assertStatus(200);
                }
            }
        }
        $this->get('/how-it-works')->assertSee('href="' . url('/features') . '"', false);
        // The counts it gives are the real ones.
        $text = json_encode($groups, JSON_UNESCAPED_UNICODE);
        $data = dirname(__DIR__, 2);
        $this->assertStringContainsString(count(json_decode(file_get_contents($data . '/updates/seeds/resorts-europe.json'), true)) . ' resorts in Austria', $text);
        $this->assertStringContainsString((count(json_decode(file_get_contents($data . '/data/passes/2026-27.json'), true)['passes']) - 4) . ' regional passes', $text);
    }

    public function testEveryPageHasTheSameFooter()
    {
        $this->resort('test-peak');
        $paths = array_merge(...array_map('array_keys', array_values(\AlbrightLabs\CanTheyMakeSnow\Classes\Sitemap::PAGES)));
        // (/early-season can't render under SQLite: MySQL's LEAST().)
        $paths = array_merge(array_diff($paths, ['/early-season']), ['/resorts', '/resorts/test-peak', '/resorts/vermont', '/alerts/manage/not-a-token']);
        $footers = [];
        foreach ($paths as $path) {
            preg_match_all('#<footer class="site-footer">.*?</footer>#s', $this->get($path)->getContent(), $m);
            $this->assertCount(1, $m[0], "$path has one footer");
            // The same footer everywhere, apart from marking the page you're on; its links never
            // carry the current page's address (the alerts manage page's token, a state).
            $footers[$path] = preg_replace('/\s+aria-current="page"/', '', $m[0][0]);
        }
        $this->assertCount(1, array_unique($footers), 'Every page has the same footer');
    }

    public function testTheHtmlSitemapLinksEveryPageInSitemapXml()
    {
        $this->resort('test-peak');
        $path = fn ($url) => rtrim(parse_url($url, PHP_URL_PATH) ?: '/', '/') ?: '/';
        preg_match_all('#href="([^"]+)"#', $this->get('/sitemap')->assertStatus(200)->getContent(), $m);
        $linked = array_unique(array_map($path, $m[1]));
        foreach (simplexml_load_string($this->get('/sitemap.xml')->getContent())->url as $url) {
            $this->assertContains($path((string) $url->loc), $linked, (string) $url->loc . ' is in sitemap.xml but not on /sitemap');
        }
    }

    public function testDualUnitsReadAsOneValueToSearchEngines()
    {
        // The second unit sits in " (" and ")" that are never shown, so snippets and AI read "28°F (−2°C)".
        $this->get('/snowmaking-guide')->assertStatus(200)
            ->assertSee('<span class="u-f">28°F</span><span class="u-x"> (</span><span class="u-c">−2°C</span><span class="u-x">)</span>', false);
    }

    public function testSitemapListsEveryPublicPageAndMatchesItsPage()
    {
        $this->resort('test-peak');
        $xml = simplexml_load_string($this->get('/sitemap.xml')->assertStatus(200)->getContent());
        $dates = [];
        foreach ($xml->url as $url) {
            $dates[parse_url((string) $url->loc, PHP_URL_PATH) ?: '/'] = (string) $url->lastmod;
        }
        $this->assertCount(count($xml->url), $dates, 'No page is listed twice');

        // Every indexable theme page, except those with route parameters (resorts and states are checked below).
        foreach (glob(themes_path('site/pages/*.htm')) as $file) {
            $page = file_get_contents($file);
            preg_match('/^url = "([^"]+)"/m', $page, $m);
            $path = explode('/:', $m[1])[0];
            if (preg_match('/^noindex = 1/m', $page)) {
                continue;
            }
            // A page that only exists with a parameter (/season/week/:week) is listed by its own test.
            if (preg_match('#/:\w+(/|$)#', $m[1])) {
                continue;
            }
            $this->assertArrayHasKey($path, $dates, basename($file) . ' is missing: add it to Sitemap::PAGES');
        }
        $this->assertArrayHasKey('/resorts/vermont', $dates);
        $this->assertArrayHasKey('/resorts/northeast', $dates);
        $this->assertArrayHasKey('/resorts/test-peak', $dates);
        $this->assertArrayNotHasKey('/my-resorts', $dates);

        // Only pages with a forecast have a date, once it has been checked.
        $this->assertSame('', $dates['/privacy']);
        $this->assertSame('', $dates['/resorts/test-peak']);
        $this->get('/resorts/test-peak')->assertStatus(200);
        $checked = Resort::where('slug', 'test-peak')->first()->last_checked_at->toAtomString();
        $xml = $this->get('/sitemap.xml')->getContent();
        $this->assertStringContainsString("/resorts/test-peak</loc><lastmod>{$checked}</lastmod>", $xml);
        $this->assertStringContainsString("/resorts/northeast</loc><lastmod>{$checked}</lastmod>", $xml);
        $this->assertStringContainsString('/privacy</loc></url>', $xml);

        // The page people see links to exactly the same addresses.
        $main = explode('<footer', explode('<main', $this->get('/sitemap')->assertStatus(200)->getContent())[1])[0];
        preg_match_all('/href="([^"]+)"/', $main, $m);
        $linked = array_unique(array_map(fn ($href) => parse_url($href, PHP_URL_PATH) ?: '/', $m[1]));
        $this->assertEqualsCanonicalizing(array_keys($dates), array_values($linked));
    }

    public function testCoordinatesAreRoundedInShareLinks()
    {
        $result = (new SnowReport())->resolve(null, '44.53127', '-72.78164')['result'];
        $this->assertStringEndsWith('/?lat=44.53&lon=-72.78', $result['shareUrl']);
    }

    public function testShareImagesIgnoreExtraInputAndAreLimited()
    {
        $same = ['resort' => 'stowe'];
        $this->assertSame($same, SnowReport::canonicalInput(['resort' => ' Stowe ', 'address' => 'junk', 'lat' => '1', 'lon' => '2']));
        $this->assertSame(['address' => 'stowe, vt'], SnowReport::canonicalInput(['address' => "Stowe,   VT\n", 'lat' => '1']));
        $this->assertSame(['lat' => 44.53, 'lon' => -72.78], SnowReport::canonicalInput(['lat' => '44.5312', 'lon' => '-72.7816']));
        $this->assertSame([], SnowReport::canonicalInput(['address' => ['array'], 'lat' => 'x']));

        for ($i = 0; $i < 30; $i++) {
            $this->get("/share.png?resort=unknown-{$i}")->assertStatus(404);
        }
        $this->get('/share.png?resort=unknown-30')->assertStatus(429);
    }

    public function testResortAndStatePagesGiveDatedQuotableAnswers()
    {
        // North Dakota, with its seeded resorts switched off, so Test-peak is the only one.
        Resort::where('state', 'ND')->update(['is_enabled' => false]);
        $resort = $this->resort('test-peak');
        $resort->state = 'ND';
        $resort->save();
        $page = $this->get('/resorts/test-peak')->assertStatus(200)
            ->assertSee('Test-peak, ND snow report, forecast and conditions: ', false)
            ->assertSee('Can Test-peak make snow right now?')
            ->assertSee('"@type":"FAQPage"', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/Yes\. As of \d{1,2}:\d{2} [AP]M E[SD]T on \w{3} \d{1,2}, \d{4}, it&#039;s cold enough to make snow at the base/', $page);
        // Its own units first; outside the US, the other way round.
        $this->assertStringContainsString('Snow guns can run below 28°F (−2°C) wet-bulb.', $page);

        // The resort page's check makes the state's board current.
        $this->get('/resorts/north-dakota')->assertStatus(200)
            ->assertSee('North Dakota ski resort snow report and forecast for Test-peak:', false)
            ->assertSee('Test-peak, the one ski resort we track in North Dakota, can make snow right now.', false)
            ->assertSee('whether it can make snow right now, snowmaking hours', false)
            ->assertSee('No measurable new snow is forecast in the next 48 hours.');

        // Every page's footer links every state with a resort.
        $footer = explode('<footer', $this->get('/privacy')->getContent())[1];
        $this->assertStringContainsString('href="' . url('/resorts/north-dakota') . '"', $footer);
    }

    public function testGroupsForARanking()
    {
        $names = fn ($country) => array_column(Resort::groupsFor($country), 'name');
        $this->assertSame(['Northeast', 'Southeast', 'Midwest', 'Rocky Mountains', 'Pacific Northwest', 'Pacific Southwest', 'Western Canada', 'Eastern Canada'],
            array_values(array_intersect(array_column(Resort::REGIONS, 'name'), $names('NA'))));
        $this->assertCount(8, $names('NA'));
        $this->assertEqualsCanonicalizing(['Hokkaido', 'Tohoku', 'Kanto', 'Chubu', 'Western Japan'], $names('JP'));
        $this->assertCount(count(Resort::AU_STATE_NAMES) + count(Resort::NZ_REGION_NAMES), $names('ANZ'), 'Small countries rank their states');
        // Every code once.
        foreach (['NA', 'JP', 'ANZ'] as $country) {
            $this->assertEqualsCanonicalizing(Resort::countryCodes($country), array_merge(...array_column(Resort::groupsFor($country), 'codes')));
        }
    }

    public function testRegionAndCombinedStatePages()
    {
        $this->resort('test-peak');

        // A region is an indexed page with a table for each of its states.
        $region = $this->get('/resorts/northeast')->assertStatus(200)
            ->assertSee('Northeast ski resorts: snow and snowmaking forecast')
            ->assertSee('<link rel="canonical" href="https://cantheymakesnow.com/resorts/northeast" />', false)
            ->assertDontSee('name="robots"', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/All <a href="[^"]*\/resorts\/vermont">Vermont<\/a> resorts/', $region);

        // A state page sits under its region, on the page and in its breadcrumb data.
        $this->get('/resorts/vermont')->assertStatus(200)
            ->assertSee('href="' . url('/resorts/northeast') . '">Northeast</a>', false)
            ->assertSee('"name":"Northeast"', false);

        // Several states by link: a page for sharing, kept out of search.
        $this->get('/resorts?states=vt,ny')->assertStatus(200)
            ->assertSee('New York and Vermont ski resorts: snow and snowmaking forecast')
            ->assertSee('<link rel="canonical" href="https://cantheymakesnow.com/resorts?states=NY,VT" />', false)
            ->assertSee('<meta name="robots" content="noindex" />', false);

        // One state goes to its own page; nothing usable is just the directory.
        $this->get('/resorts?states=VT')->assertRedirect(url('/resorts/vermont'))->assertStatus(301);
        $this->get('/resorts?states=XX')->assertStatus(200)->assertSee('Ski resorts by state');
    }

    public function testSeasonStatsFromTheRollup()
    {
        $resort = $this->resort('test-peak');
        $resort->state = 'ND';
        $resort->time_zone = 'America/New_York';
        $resort->save();
        // Yesterday in New York: 24 logged hours, 14 cold enough (6 of them great), 2" of snow.
        $start = now('America/New_York')->subDay()->startOfDay()->utc();
        $rows = [];
        for ($i = 0; $i < 24; $i++) {
            $wb = $i < 14 ? ($i < 6 ? -6.0 : -3.0) : 2.0;
            $rows[] = ['resort_id' => $resort->id, 'hour' => $start->copy()->addHours($i)->toDateTimeString(), 'base_wet_bulb' => $wb, 'summit_wet_bulb' => null, 'snow_in' => $i < 4 ? 0.5 : 0.0];
        }
        \DB::table('albrightlabs_cantheymakesnow_resort_hours')->insert($rows);

        $this->assertSame(0, \Artisan::call('ctms:rollup'));
        $stats = Resort::find($resort->id)->season_stats;
        $this->assertSame([24, 14, 6, 14], [$stats['hoursLogged'], $stats['smHours'], $stats['greatHours'], $stats['longestWindow']['hours']]);

        $label = $start->copy()->setTimezone('America/New_York')->format('D, M j');
        $this->get('/season')->assertStatus(200)
            ->assertSee("On {$label}, 1 of 1 North American ski resorts (100%) could make snow for at least an hour", false)
            ->assertSee('Test-peak, ND</a> (14 h)', false)
            ->assertSee('id="board-snowWeek"', false);
        $leaders = \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory::leaders('ND');
        $this->assertSame([2.0, 2.0], [$leaders['snowWeek'][0]['value'], $leaders['snowSeason'][0]['value'] + 0.0]);
        $this->get('/resorts/north-dakota')->assertStatus(200)->assertSee('Longest snowmaking window in North Dakota', false);
        $this->get('/resorts/test-peak')->assertStatus(200)->assertSee('Best snowmaking day')->assertSee('<dt>Longest window</dt><dd>14 h', false);
    }

    public function testSeasonPassPagesAndTheResortSection()
    {
        $this->resort('test-peak');
        $this->resort('test-ridge', -72.5);
        $today = now('America/New_York');
        $from = $today->copy()->addDays(3)->toDateString();
        $to = $today->copy()->addDays(5)->toDateString();
        \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons([[
            'season' => '2026-27', 'starts' => $today->copy()->subMonths(2)->toDateString(), 'ends' => $today->copy()->addMonths(5)->toDateString(),
            'passes' => [['id' => 'ikon', 'name' => 'Ikon Pass', 'operator' => 'Alterra Mountain Company', 'url' => 'https://example.com/ikon', 'checkedOn' => '2026-12-18',
                'products' => [
                    ['id' => 'ikon', 'name' => 'Ikon Pass', 'url' => 'https://example.com/ikon', 'notes' => 'Unlimited or 7 days.'],
                    ['id' => 'ikon-base', 'name' => 'Ikon Base Pass', 'url' => 'https://example.com/base'],
                ],
                'resorts' => [['slug' => 'test-peak', 'name' => 'Test-peak', 'state' => 'VT', 'source' => 'https://example.com/test-peak', 'access' => [
                    'ikon' => ['days' => 'unlimited', 'blackouts' => []],
                    'ikon-base' => ['days' => 5, 'blackouts' => [[$from, $to]]],
                ]]]]],
        ]]);
        try {
            $label = \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::rangeLabel([$from, $to]);

            // The resort page: its passes, days and blackout dates, and the quotable answer.
            $this->get('/resorts/test-peak')->assertStatus(200)
                ->assertSee('id="resortPassesTitle"', false)
                ->assertSee('Ikon Base Pass')->assertSee('5 days')->assertSee($label)
                ->assertSee('Is Test-peak on the Epic, Ikon, Indy or Mountain Collective pass?');
            $this->get('/resorts/test-ridge')->assertStatus(200)
                ->assertSee("Test-ridge isn&#039;t on any of the season passes we compare", false);

            // The passes side by side.
            $this->get('/passes')->assertStatus(200)->assertSee('Ikon Base Pass')->assertSee('When blacked out');

            // The pass finder: the visitor's resorts down the side, the products covering any of them across.
            $finder = \AlbrightLabs\CanTheyMakeSnow\Classes\PassPages::finder(['test-peak', 'test-ridge', 'no-such-resort']);
            $this->assertSame(['test-peak', 'test-ridge'], array_column($finder['resorts'], 'slug'));
            // Both products cover Test-peak only; the unlimited one comes first.
            $this->assertSame(['ikon', 'ikon-base'], array_column($finder['columns'], 'id'));
            $this->assertSame([1, 1], array_column($finder['columns'], 'covered'));
            $this->assertSame(['days' => 'Unlimited', 'unlimited' => true, 'blackouts' => null, 'notes' => ''], $finder['columns'][0]['cells']['test-peak']);
            $this->assertSame($label, $finder['columns'][1]['cells']['test-peak']['blackouts']);
            $this->assertNull($finder['columns'][0]['cells']['test-ridge']);
            $this->assertSame(['test-ridge'], array_column($finder['uncovered'], 'slug'));
            $this->get('/passes?r=test-peak,bad%20slug&add=test-ridge')->assertStatus(200)
                ->assertSee('data-slugs="test-peak,test-ridge"', false)
                ->assertSee('<strong>1 of 2</strong>', false)
                ->assertSee('Not on any of these passes: Test-ridge.')
                ->assertSee('<tr data-products="ikon ikon-base">', false)
                ->assertSee('<tr data-products="">', false);

            // One pass: its own canonical, the resort with its days and dates; unknown passes are a 404.
            $this->get('/passes/ikon')->assertStatus(200)
                ->assertSee('<link rel="canonical" href="https://cantheymakesnow.com/passes/ikon" />', false)
                ->assertSee('Ikon Pass resorts and blackout dates')
                ->assertSee('href="' . url('/resorts/test-peak') . '"', false)
                ->assertSee($label)
                ->assertSee('data-slug="test-peak"', false)
                ->assertSee('aria-label="When it&#039;s blacked out (darker: at more of its resorts). Blackout dates: ' . $label . '"', false)
                ->assertSee('<script type="application/json" id="passBlackouts">{"ikon-base":{"test-peak":[["' . $from . '","' . $to . '"]]}}</script>', false);
            $this->get('/passes/nope')->assertStatus(404);

            // The sitemap lists the pass pages.
            $this->assertStringContainsString('/passes/ikon</loc>', $this->get('/sitemap.xml')->getContent());

            // The resort page carries its passes for the "your pass" line, and folds the table away.
            $page = $this->get('/resorts/test-peak')->assertStatus(200)
                ->assertSee('<details class="pass-all">', false)
                ->assertSee('data-pass-choice', false)
                ->getContent();
            preg_match('#<script type="application/json" id="passAccess">(.*?)</script>#s', $page, $m);
            $access = json_decode($m[1] ?? 'null', true);
            $this->assertSame(['name' => 'Ikon Base Pass', 'days' => '5 days', 'blackouts' => $label, 'hadBlackouts' => true, 'unstated' => false, 'notes' => ''], array_diff_key($access['ikon-base'], ['strip' => 1, 'ranges' => 1]));
            // The blackout ranges still to come, for marking days in "Should I go?".
            $this->assertCount(1, $access['ikon-base']['ranges']);
            $this->assertCount(1, $access['ikon-base']['strip']['segments']);
            $this->assertNull($access['ikon']['strip']);
            $this->assertSame('Unlimited', $access['ikon']['days']);

            // "Best on your pass": checked resorts on the product, with blackout dates in the next week.
            $best = $this->getJson('/passes/best.json?product=ikon-base')->assertStatus(200)->json();
            $this->assertSame(['Test-peak'], array_column($best['rows'], 'name'));
            $this->assertSame([$label], $best['rows'][0]['blackedOutSoon']);
            $this->getJson('/passes/best.json?product=nope')->assertStatus(404);

            // Several passes at once: the union, which of them covers each resort, and only the
            // days every covering pass is blacked out (the Ikon Pass has none at Test-peak).
            $best = $this->getJson('/passes/best.json?product=ikon,ikon-base,nope')->assertStatus(200)->json();
            $this->assertSame(['ikon', 'ikon-base'], array_column($best['products'], 'id'));
            $this->assertSame(['Test-peak'], array_column($best['rows'], 'name'));
            $this->assertSame(['Ikon Pass', 'Ikon Base Pass'], $best['rows'][0]['on']);
            $this->assertSame([], $best['rows'][0]['blackedOutSoon']);
            $this->getJson('/passes/best.json?product=nope,also-nope')->assertStatus(404);

            // Within a distance of where the visitor travels from: each resort's distance, how many
            // of the pass resorts are within it, and nothing about where the resorts are.
            $near = $this->post('/passes/best.json', ['product' => 'ikon', 'lat' => '44.26', 'lon' => '-72.58', 'radius' => '50'])->assertStatus(200);
            $this->assertStringContainsString('private', $near->headers->get('Cache-Control'));
            $near = $near->json();
            $this->assertSame(['Test-peak'], array_column($near['rows'], 'name'));
            $this->assertSame(21, $near['rows'][0]['distanceMi']);
            $this->assertSame(1, $near['withinCount']);
            $this->assertArrayNotHasKey('points', $near);
            $this->assertArrayNotHasKey('slug', $near['rows'][0]);
            $far = $this->getJson('/passes/best.json?product=ikon&lat=39.74&lon=-104.99&radius=500')->json();
            $this->assertSame([], $far['rows']);
            $this->assertSame(0, $far['withinCount']);
            // A distance that isn't offered means any distance; without a place, nothing changes.
            $this->assertSame(['Test-peak'], array_column($this->getJson('/passes/best.json?product=ikon&lat=39.74&lon=-104.99&radius=7')->json()['rows'], 'name'));
            $plain = $this->get('/passes/best.json?product=ikon');
            $this->assertStringContainsString('public', $plain->headers->get('Cache-Control'));
            $this->assertArrayNotHasKey('distanceMi', $plain->json()['rows'][0]);
            $this->assertArrayNotHasKey('withinCount', $plain->json());

            // Naming the place: a resort's name, or the browser's location (NOAA names the town).
            $this->postJson('/data/place.json', ['q' => 'Test-peak'])->assertStatus(200)->assertJson(['lat' => 44.53, 'lon' => -72.78]);
            $this->postJson('/data/place.json', ['lat' => '44.5', 'lon' => '-72.7'])->assertStatus(200)->assertJson(['label' => 'Stowe, VT', 'lat' => 44.5, 'lon' => -72.7]);
            $this->postJson('/data/place.json', ['q' => ' '])->assertStatus(422)->assertJsonStructure(['error']);

            // Live lifts open, where the resort publishes them; reports older than a few hours are left out.
            $peak = \AlbrightLabs\CanTheyMakeSnow\Models\Resort::where('slug', 'test-peak')->first();
            \Illuminate\Support\Facades\DB::table('albrightlabs_cantheymakesnow_resort_status')->insert([
                'resort_id' => $peak->id, 'source' => 'boyne', 'lifts' => '[]', 'trails' => '[]', 'lifts_open' => 3, 'lifts_total' => 5,
                'fetched_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            \Illuminate\Support\Facades\Cache::flush();
            $this->assertSame(['open' => 3, 'total' => 5], $this->getJson('/passes/best.json?product=ikon')->json()['rows'][0]['lifts']);
            $this->get('/passes/ikon')->assertSee('3 of 5 lifts open');
            \Illuminate\Support\Facades\DB::table('albrightlabs_cantheymakesnow_resort_status')->where('resort_id', $peak->id)->update(['fetched_at' => now()->subHours(8)]);
            \Illuminate\Support\Facades\Cache::flush();
            $this->assertNull($this->getJson('/passes/best.json?product=ikon')->json()['rows'][0]['lifts']);
            $this->get('/passes/ikon')->assertDontSee('lifts open');

            // The trip planner sticks to the pass; an unknown pass is ignored.
            $this->get('/trip-planner?state=VT&pass=ikon-base')->assertStatus(200)->assertSee('Best bets on your Ikon Base Pass in Vermont');
            $this->get('/trip-planner?state=VT&pass=nope')->assertStatus(200)->assertSee('Best bets in Vermont');
            $this->get('/trip-planner?state=VT&pass=ikon,ikon-base')->assertStatus(200)
                ->assertSee('Best bets on your passes in Vermont')
                ->assertSee('Your passes: Ikon + Ikon Base')
                ->assertSee('On your Ikon Pass or Ikon Base Pass');
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons(null);
        }
    }

    public function testResortHubSections()
    {
        $resort = $this->resort('hub-peak');
        // Without hub data: no profile, no terrain, no status, and terrain.json is a 404.
        $page = $this->get('/resorts/hub-peak')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString('resort-profile', $page);
        $this->assertStringNotContainsString('data-slug="hub-peak" data-terrain', $page);
        $this->assertStringNotContainsString('Lifts and trails', $page);
        $this->assertStringNotContainsString('name="lifts"', $page, 'No lift alerts without a status feed');
        $this->get('/resorts/hub-peak/terrain.json')->assertStatus(404);

        $resort->ids = ['openskimap' => 'x', 'skimap' => '42'];
        $resort->profile = ['skiArea' => ['checked' => '2026-12-19'], 'stats' => ['runCount' => 2, 'runs' => ['easy' => 1, 'expert' => 1], 'liftCount' => 1, 'lifts' => ['chair_lift' => 1]]];
        $resort->forceSave();
        $line = [[-72.78, 44.53, 600], [-72.781, 44.531, 500]];
        \Illuminate\Support\Facades\DB::table('albrightlabs_cantheymakesnow_resort_terrain')->insert([
            'resort_id' => $resort->id, 'runs' => json_encode([['n' => 'Run A', 'd' => 'easy', 'l' => [$line]]]), 'lifts' => json_encode([['n' => 'Chair 1', 't' => 'chair_lift', 'l' => $line]]),
            'source_date' => '2026-12-19', 'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('albrightlabs_cantheymakesnow_resort_status')->insert([
            'resort_id' => $resort->id, 'source' => 'boyne', 'lifts' => json_encode([['n' => 'Chair 1', 's' => 'open'], ['n' => 'Chair 2', 's' => 'closed']]), 'trails' => json_encode([['n' => 'Run A', 's' => 'open', 'd' => 'easy']]),
            'lifts_open' => 1, 'lifts_total' => 2, 'trails_open' => 1, 'trails_total' => 1, 'fetched_at' => now()->subHours(8), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $page = $this->get('/resorts/hub-peak')->assertStatus(200)
            ->assertSee('About Hub-peak')
            ->assertSee('<span class="rating-open__n"><strong>1</strong> · 50%</span>', false)
            ->assertSee('https://skimap.org/skiareas/view/42', false)
            ->assertSee('data-slug="hub-peak" data-terrain', false)
            ->assertSee('aria-label="1 of 2 lifts open"', false)
            ->assertSee('may be out of date')
            ->assertSee('<script type="application/json" id="liftStatus">{"Chair 1":true,"Chair 2":false}</script>', false)
            ->getContent();
        $this->assertStringContainsString('name="lifts"', $page, 'Lift alerts offered with a status feed');

        // Published snowmaking facts: the About card's Snowmaking block and a quick answer.
        \AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts::use(['checked' => '2026-12-19', 'resorts' => ['hub-peak' => [
            'coveragePct' => 85, 'coverageOf' => 'trails', 'guns' => 300, 'water' => 'Hub Pond', 'sources' => ['https://hubpeak.example/snowmaking'],
        ]]]);
        try {
            $this->get('/resorts/hub-peak')->assertStatus(200)
                ->assertSee('of trails covered')
                ->assertSee('Water source: <strong>Hub Pond</strong>', false)
                ->assertSee('Does Hub-peak have snowmaking?')
                ->assertSee('Yes. Hub-peak has snowmaking on 85% of its trails and 300 snow guns. Water source: Hub Pond.');
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts::use(null);
        }

        // A resort that says it makes no snow: the answer is NO whatever the weather, with no snowmaking alert; the card and the FAQ agree.
        \AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts::use(['resorts' => ['hub-peak' => ['none' => true, 'sources' => ['https://hubpeak.example/about']]]]);
        try {
            $this->get('/resorts/hub-peak')->assertStatus(200)
                ->assertSee('No snowmaking here: it relies on natural snow.', false)
                ->assertSee('data-answer="no">NO</div>', false)
                ->assertDontSee('>YES<', false)
                ->assertDontSee('name="snowmaking"', false)
                ->assertSee('<span class="sm-coverage__value">None</span>', false)
                ->assertSee('has no snowmaking and relies on natural snow, according to hubpeak.example.', false)
                // The first quick answer and the share title lead with it too.
                ->assertSee('No. Hub-peak has no snowmaking; it relies on natural snow.', false)
                ->assertSee('has no snowmaking (natural snow only)', false);
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts::use(null);
        }

        // Webcams first among the glance card's links; lifts through the years in the About card.
        \AlbrightLabs\CanTheyMakeSnow\Classes\WebcamLinks::use(['resorts' => ['hub-peak' => 'https://hubpeak.example/webcams']]);
        \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHistory::use(['resorts' => ['hub-peak' => ['source' => 'https://en.wikipedia.org/wiki/Hub_Peak', 'lifts' => [
            ['name' => 'Summit Express', 'type' => 'high-speed quad', 'year' => 2022], ['name' => 'Chair 1', 'type' => 'double', 'year' => 1968], ['name' => 'Tow', 'year' => 1990],
        ]]]]);
        try {
            $this->get('/resorts/hub-peak')->assertStatus(200)
                ->assertSee('<a class="link-chip" href="https://hubpeak.example/webcams"', false)
                ->assertSee('Lifts through the years')
                ->assertSee('Newest lift: <strong>Summit Express</strong> (2022). Oldest still running: <strong>Chair 1</strong> (1968).', false);
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\WebcamLinks::use(null);
            \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHistory::use(null);
        }
        $this->get('/resorts/hub-peak')->assertDontSee('Lifts through the years')->assertDontSee('>Webcams<', false);

        // A short history at the top of the About card, linked to its article (and no second Wikipedia chip).
        \AlbrightLabs\CanTheyMakeSnow\Classes\HistoryNotes::use(['resorts' => ['hub-peak' => ['text' => 'Hub-peak opened in 1960 on a farm.', 'source' => 'https://en.wikipedia.org/wiki/Hub_Peak']]]);
        try {
            $page = $this->get('/resorts/hub-peak')->assertStatus(200)
                ->assertSee('<p class="resort-history">Hub-peak opened in 1960 on a farm. <a href="https://en.wikipedia.org/wiki/Hub_Peak"', false)
                ->getContent();
            $this->assertSame(1, substr_count($page, 'https://en.wikipedia.org/wiki/Hub_Peak'));
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\HistoryNotes::use(null);
        }

        $terrain = $this->get('/resorts/hub-peak/terrain.json')->assertStatus(200)->json();
        $this->assertSame(['Run A'], array_column($terrain['runs'], 'n'));
        $this->assertSame('Chair 1', $terrain['lifts'][0]['n']);

        // Suggest a correction: saved; a bot filling the hidden field isn't; the throttle stops floods.
        config(['services.ctms.admin_email' => null]);
        $post = fn (array $data) => $this->post('/resorts/hub-peak', $data, ['X-AJAX-HANDLER' => 'Locations::onSuggestCorrection', 'X-Requested-With' => 'XMLHttpRequest']);
        $post(['resort' => 'hub-peak', 'field' => 'lifts', 'message' => 'There are three lifts now.'])->assertJsonFragment(['ok' => true]);
        $post(['resort' => 'hub-peak', 'field' => 'lifts', 'message' => 'Buy cheap stuff', 'website' => 'http://spam.example'])->assertJsonFragment(['ok' => true]);
        $post(['resort' => 'hub-peak', 'field' => 'nope', 'message' => 'Something'])->assertJsonFragment(['ok' => false]);
        $post(['resort' => 'hub-peak', 'field' => 'other', 'message' => 'x'])->assertJsonFragment(['ok' => false]);
        $this->assertSame(['There are three lifts now.'], \Illuminate\Support\Facades\DB::table('albrightlabs_cantheymakesnow_corrections')->pluck('message')->all());
        for ($i = 0; $i < 5; $i++) {
            $last = $post(['resort' => 'hub-peak', 'field' => 'other', 'message' => "Note number {$i}"]);
        }
        $last->assertJsonFragment(['ok' => false]);
    }

    public function testPagesFetchTheResortListAndMapPointsInsteadOfCarryingThem()
    {
        $this->resort('test-peak');
        $home = $this->get('/')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString('id="resortData"', $home);
        $this->assertStringNotContainsString('id="mapData"', $home);

        $list = $this->get('/data/resorts.json')->assertStatus(200)->assertHeader('Cache-Control', 'max-age=3600, public');
        $this->assertSame(['slug' => 'test-peak', 'name' => 'Test-peak', 'state' => 'VT'], collect($list->json())->firstWhere('slug', 'test-peak'));
        $points = $this->get('/data/map-points.json')->assertStatus(200)->assertHeader('Cache-Control', 'max-age=300, public')->json();
        $this->assertSame(['resort', 'test-peak', 'VT'], array_values(array_intersect_key(collect($points)->firstWhere('slug', 'test-peak'), array_flip(['type', 'slug', 'state']))));
    }

    public function testResortPagesSayWhetherToGo()
    {
        $this->resort('test-peak');
        $page = $this->get('/resorts/test-peak')->assertStatus(200)
            ->assertSee('id="should-i-go"', false)
            ->assertSee('Should I go?')
            ->assertSee('class="verdict-pill" data-rating="', false)
            ->assertSee('data-verdict-pass hidden', false)
            // Hour by hour for the three detailed days, the rest of the week as an early look, the key.
            ->assertSee('class="hour-strip"', false)
            ->assertSee('data-verdict-later', false)
            ->assertSee('class="verdict__key"', false)
            ->assertSee('How we rate a day', false)
            // US resorts name NOAA in the title.
            ->assertSee('<title>Test-peak NOAA Snow Forecast &amp; Snow Report, VT | Can They Make Snow?</title>', false);
        // The first day's rating is kept for the home page and the embed.
        $verdict = Resort::where('slug', 'test-peak')->first()->last_verdict;
        $this->assertContains($verdict['rating'], ['powder', 'good', 'fair', 'poor']);
        $embed = $this->get('/embed/test-peak.json')->assertStatus(200)->json();
        $this->assertSame('NOAA', $embed['source']);
        $this->assertSame($verdict['rating'], $embed['verdict']['rating']);
    }

    public function testThePassCardWindows()
    {
        $now = now('America/New_York')->startOfDay();
        $date = fn ($i) => $now->copy()->addDays($i)->toDateString();
        $peak = $this->resort('test-peak');
        $peak->last_checked_at = now();
        $peak->time_zone = 'America/New_York';
        $peak->last_snow_24h_in = 1.0;
        $peak->last_snow_48h_in = 3.0;
        $peak->last_snow_72h_in = 4.0;
        $peak->last_sm_hours_24 = 6;
        $peak->last_sm_hours_48 = 20;
        $peak->last_sm_hours_72 = 30;
        $peak->last_daily = array_map(fn ($i) => ['date' => $date($i), 'label' => 'x', 'smHours' => 10, 'snowIn' => $i < 3 ? 1.0 : null], range(0, 6));
        // The models: 2" on day 4 and 3" on day 6 (NOAA's 72 hours stop before them).
        $peak->last_outlook = [$date(3) => ['low' => 1.0, 'high' => 3.0, 'median' => 2.0, 'agree' => true], $date(5) => ['low' => 2.0, 'high' => 4.0, 'median' => 3.0, 'agree' => true]];
        $peak->last_verdict = ['date' => $date(0), 'name' => 'Today', 'rating' => 'good', 'ratingLabel' => 'Good', 'reason' => null,
            'days' => array_map(fn ($i) => ['date' => $date($i), 'rating' => $i === 1 ? 'powder' : ($i % 2 ? 'fair' : 'good'), 'score' => 2, 'early' => $i >= 3, 'reason' => null, 'kinds' => []], range(0, 6))];
        $peak->forceSave();
        \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons([[
            'season' => '2026-27', 'starts' => now()->subMonths(2)->toDateString(), 'ends' => now()->addMonths(5)->toDateString(),
            'passes' => [['id' => 'ikon', 'name' => 'Ikon Pass', 'operator' => 'Alterra', 'url' => 'https://example.com/ikon', 'checkedOn' => '2026-12-18',
                'products' => [['id' => 'ikon-base', 'name' => 'Ikon Base Pass', 'url' => 'https://example.com/base']],
                'resorts' => [['slug' => 'test-peak', 'name' => 'Test-peak', 'state' => 'VT', 'source' => 'https://example.com/test-peak',
                    'access' => ['ikon-base' => ['days' => 5, 'blackouts' => []]]]]]],
        ]]);
        try {
            // 48 hours by default; 24 hours with one day's rating; the week with the models' snow added.
            $row = $this->getJson('/passes/best.json?product=ikon-base')->json()['rows'][0];
            $this->assertEquals([3.0, 20, false], [$row['snow'], $row['smHours'], $row['rough']]);
            $this->assertCount(2, $row['days']);
            $day = $this->getJson('/passes/best.json?product=ikon-base&window=24')->json();
            $this->assertEquals([24, 1.0, 6], [$day['window'], $day['rows'][0]['snow'], $day['rows'][0]['smHours']]);
            $this->assertSame([['Today', 'good']], array_map(fn ($d) => [$d['name'], $d['rating']], $day['rows'][0]['days']));
            $week = $this->getJson('/passes/best.json?product=ikon-base&window=168')->json()['rows'][0];
            $this->assertEquals([8.0, 70, true], [$week['snow'], $week['smHours'], $week['rough']], 'Three days of 1 inch, and 5 from the models');
            $this->assertCount(7, $week['days']);
            $this->assertSame(['powder', true], [$week['days'][1]['rating'], $week['days'][4]['early']]);
            // Anything else means 48 hours.
            $this->assertSame(48, $this->getJson('/passes/best.json?product=ikon-base&window=5')->json()['window']);
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons(null);
        }
    }

    public function testGoodDayAlerts()
    {
        $tomorrow = now('America/New_York')->addDay()->toDateString();
        $peak = $this->resort('test-peak');
        $peak->time_zone = 'America/New_York';
        $peak->last_checked_at = now();
        $peak->last_verdict = ['date' => $tomorrow, 'name' => 'Tomorrow', 'rating' => 'good', 'ratingLabel' => 'Good', 'reason' => null,
            'days' => [['date' => $tomorrow, 'rating' => 'good', 'score' => 2, 'early' => false, 'reason' => ['kind' => 'snow', 'f' => '3″ of new snow', 'c' => '8 cm of new snow'], 'kinds' => ['snow']]]];
        $peak->forceSave();
        $sent = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($event) use (&$sent) {
            $sent[] = $event->message;
        });

        // Sign-up: good days alone are enough, at a resort or in an area.
        $this->post('/alerts', ['email' => 'skier@example.test', 'resort' => 'test-peak', 'snowmaking' => 0, 'powder' => 0, 'good_days' => 'sun,sat,nope'],
            ['X-AJAX-HANDLER' => 'Alerts::onSubscribe', 'X-Requested-With' => 'XMLHttpRequest', 'REMOTE_ADDR' => '10.0.2.' . random_int(1, 250)])
            ->assertJsonFragment(['ok' => true]);
        $sub = Subscription::whereNotNull('resort_id')->first();
        $this->assertSame('sat,sun', $sub->good_days);
        $this->assertSame(['sat', 'sun'], $sub->goodDays());
        $this->assertStringContainsString('the evening before a Good or Powder day (Sat, Sun)', $sub->describe());

        // Confirmed and watching every day: tomorrow is Good, so it goes out once.
        $sub->good_days = 'mon,tue,wed,thu,fri,sat,sun';
        $sub->confirmed_at = now();
        $sub->save();
        $sub->subscriber->confirmed_at = now();
        $sub->subscriber->save();
        $sent = [];
        Artisan::call('ctms:send-good-days', ['--force' => true]);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('looks good at Test-peak', $sent[0]->getSubject());
        $this->assertStringContainsString('3″ of new snow', (string) $sent[0]->getHtmlBody());
        $this->assertStringContainsString('utm_campaign=good-day', (string) $sent[0]->getHtmlBody());
        $this->assertSame($tomorrow, (string) Subscription::find($sub->id)->good_sent_on);

        // Not a picked day, or Fair: nothing.
        $sent = [];
        Subscription::where('id', $sub->id)->update(['good_days' => strtolower(now('America/New_York')->addDays(2)->format('D'))]);
        Artisan::call('ctms:send-good-days', ['--force' => true]);
        $this->assertCount(0, $sent);

        // An area: resorts within its distance that are Good or better tomorrow.
        $area = new Subscription();
        $area->subscriber_id = $sub->subscriber_id;
        $area->area_label = 'Stowe, VT';
        $area->area_lat = 44.5;
        $area->area_lon = -72.7;
        $area->area_radius_mi = 100;
        $area->powder = false;
        $area->good_days = 'mon,tue,wed,thu,fri,sat,sun';
        $area->confirmed_at = now();
        $area->save();
        Artisan::call('ctms:send-good-days', ['--force' => true]);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('looks good near Stowe, VT: Test-peak, good', $sent[0]->getSubject());
    }

    public function testDriveTimesInHours()
    {
        $daily = array_map(fn ($i) => ['date' => now('America/New_York')->addDays($i)->toDateString(), 'label' => 'x', 'smHours' => 5, 'snowIn' => 0.0], range(0, 6));
        $peak = $this->resort('test-peak');                // 44.53, -72.78 (Stowe)
        $peak->last_checked_at = now();
        $peak->last_daily = $daily;
        $peak->forceSave();
        $ridge = $this->resort('test-ridge', -72.6);
        $ridge->last_checked_at = now();
        $ridge->last_daily = $daily;
        $ridge->forceSave();
        // One ZIP area near Montpelier: 40 minutes to Test-peak, 4 hours to Test-ridge.
        \Illuminate\Support\Facades\DB::table('albrightlabs_cantheymakesnow_drive_origins')->insert(['id' => 1, 'code' => '05602', 'country' => 'US', 'lat' => 44.27, 'lon' => -72.60]);
        \Illuminate\Support\Facades\DB::table('albrightlabs_cantheymakesnow_drive_times')->insert([
            ['origin_id' => 1, 'resort_id' => $peak->id, 'minutes' => 40],
            ['origin_id' => 1, 'resort_id' => $ridge->id, 'minutes' => 240],
        ]);
        $times = \AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes::bySlug(44.26, -72.58);
        // The point is about a mile from the area's centre: a couple of minutes added.
        $this->assertSame(['test-peak', 'test-ridge'], array_keys($times));
        $this->assertGreaterThanOrEqual(41, $times['test-peak']);
        $this->assertLessThanOrEqual(44, $times['test-peak']);
        $this->assertNull(\AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes::bySlug(40.0, -100.0));
        // For sorting saved resorts: drive minutes by slug, and each resort's place in its widget data.
        $this->assertSame(['test-peak', 'test-ridge'], array_keys($this->post('/data/drive.json', ['lat' => '44.26', 'lon' => '-72.58'])->assertStatus(200)->json('minutes')));
        $this->assertNull($this->getJson('/data/drive.json?lat=40.0&lon=-100.0')->json('minutes'));
        $this->getJson('/data/drive.json?lat=nope&lon=1')->assertStatus(422);
        $this->getJson('/embed/test-peak.json')->assertJsonFragment(['slug' => 'test-peak', 'lat' => 44.53, 'lon' => -72.78]);
        $this->assertSame('2 h 40 min', \AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes::label(160));

        \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons([[
            'season' => '2026-27', 'starts' => now()->subMonths(2)->toDateString(), 'ends' => now()->addMonths(5)->toDateString(),
            'passes' => [['id' => 'ikon', 'name' => 'Ikon Pass', 'operator' => 'Alterra', 'url' => 'https://example.com/ikon', 'checkedOn' => '2026-12-18',
                'products' => [['id' => 'ikon-base', 'name' => 'Ikon Base Pass', 'url' => 'https://example.com/base']],
                'resorts' => [
                    ['slug' => 'test-peak', 'name' => 'Test-peak', 'state' => 'VT', 'source' => 'https://example.com/a', 'access' => ['ikon-base' => ['days' => 5, 'blackouts' => []]]],
                    ['slug' => 'test-ridge', 'name' => 'Test-ridge', 'state' => 'VT', 'source' => 'https://example.com/b', 'access' => ['ikon-base' => ['days' => 5, 'blackouts' => []]]],
                ]]],
        ]]);
        try {
            // The pass card within 2 hours' drive: Test-peak only, with its drive time.
            $best = $this->getJson('/passes/best.json?product=ikon-base&lat=44.26&lon=-72.58&radius=200&unit=h&hours=2')->json();
            $this->assertSame(['Test-peak'], array_column($best['rows'], 'name'));
            $this->assertSame([1, 120], [$best['withinCount'], $best['maxMinutes']]);
            $this->assertIsInt($best['rows'][0]['driveMinutes']);
            // Far from any ZIP area: miles, and it says so.
            $far = $this->getJson('/passes/best.json?product=ikon-base&lat=40.0&lon=-100.0&radius=0&unit=h&hours=2')->json();
            $this->assertTrue($far['driveUnavailable']);
            $this->assertArrayNotHasKey('maxMinutes', $far);
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons(null);
        }

        // The trip planner within 5 hours' drive: both, with drive times instead of miles.
        $page = $this->get('/trip-planner?lat=44.26&lon=-72.58&radius=h5')->assertStatus(200)->getContent();
        $this->assertStringContainsString("within 5 hours&#039; drive of", $page);
        $this->assertStringContainsString('<option value="h5" selected>', $page);
        $this->assertStringContainsString('4 h 3 min drive', $page);
        $this->assertStringContainsString('Drive times assume no traffic or snow', $page);
        $this->get('/trip-planner?lat=40.0&lon=-100.0&radius=h3')->assertSee("Drive times aren&#039;t available this far from a town", false);

        // The pass finder by drive time too: within an hour, Test-peak only.
        $finder = $this->get('/passes?lat=44.26&lon=-72.58&radius=h1')->assertStatus(200)->getContent();
        $this->assertStringContainsString('<option value="h1" selected>', $finder);
        $this->assertStringNotContainsString('No resorts we track are within', $finder);
        $this->assertStringContainsString('/passes/planner', $finder);
        $this->assertStringContainsString('/alerts#pass-sales', $finder);

        // Loading the shipped files: areas and trips, resorts matched by slug.
        $dir = sys_get_temp_dir() . '/ctms-drive-' . uniqid();
        mkdir($dir);
        file_put_contents("compress.zlib://{$dir}/origins.csv.gz", "id,code,country,lat,lon\n7,K1A,CA,45.42,-75.70\n");
        file_put_contents("compress.zlib://{$dir}/times.csv.gz", "resort,origin,minutes\ntest-peak,7,250\nno-such-resort,7,10\n");
        $this->assertSame([1, 1], \AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes::import($dir));
        $this->assertSame(250, (int) \Illuminate\Support\Facades\DB::table('albrightlabs_cantheymakesnow_drive_times')->where('origin_id', 7)->value('minutes'));
        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
    }

    public function testResortsNotOpenForTheSeason()
    {
        $tomorrow = now('America/New_York')->addDays(30)->toDateString();
        \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::use(['resorts' => ['test-peak' => ['opens' => $tomorrow, 'closes' => null, 'source' => 'https://example.com/season']]]);
        \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(['resorts' => ['test-peak' => ['weekday' => null, 'weekend' => null, 'season' => null, 'source' => 'https://example.com/hours',
            'periods' => [['from' => now()->toDateString(), 'to' => now()->addDays(5)->toDateString(), 'weekday' => ['open' => '08:30', 'close' => '16:00'], 'weekend' => null]]]]]);
        try {
            $this->resort('test-peak');
            // The band says so on top, with the source, and its days are Closed.
            $page = $this->get('/resorts/test-peak')->assertStatus(200)
                ->assertSee('class="verdict__season"', false)
                ->assertSee('<strong>Not open yet: opens ' . \Carbon\Carbon::parse($tomorrow)->format('l, M j') . '</strong> <span>The resort’s planned opening day, in 30 days</span>', false)
                ->assertSee('Season dates')
                ->assertSee('Not open yet: opens ' . \Carbon\Carbon::parse($tomorrow)->format('M j') . ' (planned)')
                ->assertSee('https://example.com/season', false)
                ->assertSee('class="verdict-pill" data-rating="closed"', false)
                // Dated lift hours in the sidebar.
                ->assertSee(': 8:30 AM to 4 PM', false)
                ->getContent();
            $kept = Resort::where('slug', 'test-peak')->first()->last_verdict;
            $this->assertSame('closed', $kept['days'][0]['rating']);
            $this->assertSame(-1, $kept['days'][0]['score']);
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::use(null);
            \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::use(null);
        }

        // The trip planner leaves out a resort closed on every chosen day.
        $daily = array_map(fn ($i) => ['date' => now('America/New_York')->addDays($i)->toDateString(), 'label' => 'x', 'smHours' => 5, 'snowIn' => 1.0], range(0, 6));
        $closedDays = array_map(fn ($d) => ['date' => $d['date'], 'rating' => 'closed', 'score' => -1, 'early' => false, 'reason' => null, 'kinds' => ['season']], $daily);
        $openDays = array_map(fn ($d) => ['date' => $d['date'], 'rating' => 'good', 'score' => 2, 'early' => false, 'reason' => null, 'kinds' => ['calm']], $daily);
        foreach ([['test-peak', -72.78, $openDays], ['test-ridge', -72.6, $closedDays]] as [$slug, $lon, $days]) {
            $r = Resort::where('slug', $slug)->first() ?? $this->resort($slug, $lon);
            $r->last_checked_at = now();
            $r->last_daily = $daily;
            $r->last_verdict = ['date' => $days[0]['date'], 'name' => 'Today', 'rating' => $days[0]['rating'], 'ratingLabel' => 'x', 'reason' => null, 'days' => $days];
            $r->forceSave();
        }
        $plan = $this->get('/trip-planner?lat=44.26&lon=-72.58&radius=150')->assertStatus(200)->getContent();
        $this->assertStringContainsString('/resorts/test-peak', $plan);
        // It's named below the list instead.
        [$list, $below] = explode('trip-results__blacked', $plan, 2);
        $this->assertStringNotContainsString('/resorts/test-ridge"', $list);
        $this->assertMatchesRegularExpression('#1 more resort is closed on these days: <a href="[^"]*/resorts/test-ridge"#', $below);
    }

    public function testTheVerdictLog()
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-23 11:50', 'America/New_York'));
        try {
            $peak = $this->resort('test-peak');
            $peak->time_zone = 'America/New_York';
            $peak->last_verdict = ['date' => '2026-12-23', 'name' => 'Today', 'rating' => 'fair', 'ratingLabel' => 'Fair', 'reason' => null,
                'days' => [['date' => '2026-12-23', 'rating' => 'fair', 'score' => 1, 'early' => false, 'reason' => null, 'kinds' => ['wind', 'making']]]];
            $peak->forceSave();
            \Illuminate\Support\Facades\DB::table('albrightlabs_cantheymakesnow_resort_status')->insert([
                'resort_id' => $peak->id, 'source' => 'boyne', 'trails' => '[]', 'lifts_open' => 3, 'lifts_total' => 5,
                'lifts' => json_encode([['n' => 'A', 's' => 'open'], ['n' => 'B', 's' => 'hold'], ['n' => 'C', 's' => 'closed']]),
                'fetched_at' => now()->subMinutes(10), 'created_at' => now(), 'updated_at' => now(),
            ]);
            Artisan::call('ctms:log-verdicts');
            $row = \Illuminate\Support\Facades\DB::table('albrightlabs_cantheymakesnow_verdict_checks')->where('resort_id', $peak->id)->first();
            $this->assertSame(['fair', 'wind,making', 5, 3, 1], [$row->rating, $row->kinds, (int) $row->lifts_total, (int) $row->lifts_open_11, (int) $row->holds_11]);
            $this->assertNull($row->gust_mph, 'No gust in an older stored verdict');
            // Logged once a day.
            Artisan::call('ctms:log-verdicts');
            $this->assertSame(1, \Illuminate\Support\Facades\DB::table('albrightlabs_cantheymakesnow_verdict_checks')->count());
            Artisan::call('ctms:verdict-check');
            $this->assertStringContainsString('Wind in the reasons', Artisan::output());
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function testTheWeekendEmail()
    {
        // Thursday, 4:05 PM in Vermont.
        $this->travelTo(\Carbon\Carbon::parse('2026-12-17 16:05', 'America/New_York'));
        $dates = \AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks::dates(now());
        $day = fn ($date, $snow, $sm) => ['date' => $date, 'label' => 'x', 'smHours' => $sm, 'greatHours' => 0, 'coldestWb' => -3.0, 'snowIn' => $snow, 'snowCovered' => $snow !== null, 'highC' => -2.0, 'lowC' => -9.0];
        // Peak: on the pass, blacked out Saturday; Ridge: more snow, but not on the pass; Far: out of range.
        foreach ([['test-peak', -72.78, [4.0, 2.0, null]], ['test-ridge', -72.6, [8.0, 6.0, 1.0]], ['test-far', -60.0, [20.0, 20.0, 20.0]]] as [$slug, $lon, $snow]) {
            $r = $this->resort($slug, $lon);
            $r->last_checked_at = now();
            $r->last_daily = [$day($dates['fri'], $snow[0], 10), $day($dates['sat'], $snow[1], 8), $day($dates['sun'], $snow[2], 6)];
            if ($slug === 'test-ridge') {
                $r->last_verdict = ['date' => $dates['sat'], 'name' => 'Saturday', 'rating' => 'good', 'ratingLabel' => 'Good', 'reason' => null,
                    'days' => [['date' => $dates['sat'], 'rating' => 'good', 'score' => 2, 'early' => false, 'reason' => null, 'kinds' => []]]];
            }
            $r->forceSave();
        }
        $sent = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($event) use (&$sent) {
            $sent[] = $event->message;
        });

        // Sign-up: the weekend email alone, or nothing (refused).
        $signup = fn (array $data) => $this->post('/alerts', $data + ['email' => 'skier@example.test', 'place' => '', 'lat' => '44.26', 'lon' => '-72.58', 'radius' => 100],
            ['X-AJAX-HANDLER' => 'Alerts::onSubscribeArea', 'X-Requested-With' => 'XMLHttpRequest', 'REMOTE_ADDR' => '10.0.1.' . random_int(1, 250)]);
        $signup(['powder' => 0, 'weekend' => 0])->assertJsonFragment(['ok' => false]);
        $signup(['powder' => 0, 'weekend' => 1])->assertJsonFragment(['ok' => true]);
        $sub = Subscription::areas()->first();
        $this->assertSame([false, true], [(bool) $sub->powder, (bool) $sub->weekend]);
        $this->assertStringContainsString('a Thursday email on where to ski this weekend', $sub->describe());

        // Not confirmed yet: nothing goes out.
        $sent = [];
        Artisan::call('ctms:send-weekend');
        $this->assertCount(0, $sent);

        $sub->confirmed_at = now();
        $sub->save();
        $sub->subscriber->confirmed_at = now();
        $sub->subscriber->save();
        $this->assertSame(0, Artisan::call('ctms:send-weekend'));
        $this->assertCount(1, $sent);
        $this->assertStringStartsWith('Where to ski this weekend near ', $sent[0]->getSubject());
        $this->assertStringContainsString('Test-ridge, 15″ of new snow', $sent[0]->getSubject());
        $body = (string) $sent[0]->getHtmlBody();
        // The sample's table: best first, each day rated, its details under it. (Styles are inlined, and nothing is left as Markdown.)
        $this->assertStringContainsString('<h1', $body);
        $said = fn (string $cell) => preg_replace('/^[\s\x{200B}]+|[\s\x{200B}]+$/u', '', html_entity_decode(strip_tags($cell)));
        $rows = fn (string $html) => preg_match_all('#<td class="wk-name"[^>]*>\s*<a [^>]*>([^<]+)</a>\s*<span[^>]*>([^<]+)</span>\s*</td>\s*<td class="wk-rate"[^>]*>(.*?)</td>\s*<td class="wk-rate"[^>]*>(.*?)</td>#s', $html, $m, PREG_SET_ORDER)
            ? array_map(fn ($r) => [$r[1], $said($r[2]), $said($r[3]), $said($r[4])], $m) : [];
        $this->assertSame([['Test-ridge', 'Good', '–'], ['Test-peak', '–', '–']], array_map(fn ($r) => [$r[0], $r[2], $r[3]], $rows($body)));
        $this->assertStringStartsWith("VT\u{A0}·\u{A0}", $rows($body)[0][1], 'The distance never starts a line with its dot');
        // Long names and places can break, so the email never outgrows a phone; only the rating pills can't.
        $this->assertMatchesRegularExpression('#<td class="wk-name" style="[^"]*overflow-wrap: ?anywhere#', $body);
        $this->assertDoesNotMatchRegularExpression('#class="wk-state" style="[^"]*nowrap#', $body);
        $this->assertMatchesRegularExpression('#<span class="wk-bar" style="[^"]*height: ?10px#', $body);
        $this->assertDoesNotMatchRegularExpression('#\*\*|&lt;(td|span|table)|&amp;nbsp|<(pre|code)#', $body);
        // The plain version for apps without HTML.
        $text = (string) $sent[0]->getTextBody();
        $this->assertStringContainsString('1. Test-ridge, VT', $text);
        $this->assertStringContainsString('2. Test-peak, VT', $text);
        $this->assertStringContainsString('Should I go? Saturday Good', $text);
        $this->assertDoesNotMatchRegularExpression('#<(td|span|table|p)\b#', $text);
        $this->assertStringNotContainsString('Test-far', $body);
        $this->assertStringContainsString('Sun no amount yet', $body);
        $this->assertDoesNotMatchRegularExpression('/ h-|h- (Best|Should)/', $body, 'each line of its own');
        $this->assertMatchesRegularExpression('#<br ?/?>Cold enough to make snow: [^<]*<br#', $body);
        $this->assertStringContainsString('utm_campaign=weekend', $body);
        $this->assertSame(now('America/New_York')->toDateString(), (string) Subscription::find($sub->id)->last_weekend_sent_on);

        // Once a day.
        Artisan::call('ctms:send-weekend');
        $this->assertCount(1, $sent);

        // Only at 4 PM on Thursday where they are: in Japan that's 2 AM in New York.
        $due = fn (string $utc, string $zone) => \AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks::due(\Carbon\Carbon::parse($utc, 'UTC'), $zone);
        $this->assertSame([true, false, true, false, true], [
            $due('2026-12-17 07:05', 'Asia/Tokyo'), $due('2026-12-17 21:05', 'Asia/Tokyo'), $due('2026-12-18 00:05', 'America/Los_Angeles'),
            $due('2026-12-17 20:05', 'America/New_York'), $due('2026-12-17 03:05', 'Pacific/Auckland'),
        ]);
        $this->assertSame('2026-12-18', \AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks::dates(\Carbon\Carbon::parse('2026-12-17 07:05', 'UTC'), 'Asia/Tokyo')['fri']);

        // Limited to a pass: only its resorts, with the blacked-out day named.
        \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons([[
            'season' => '2026-27', 'starts' => now()->subMonths(2)->toDateString(), 'ends' => now()->addMonths(5)->toDateString(),
            'passes' => [['id' => 'ikon', 'name' => 'Ikon Pass', 'operator' => 'Alterra', 'url' => 'https://example.com/ikon', 'checkedOn' => '2026-12-18',
                'products' => [['id' => 'ikon-base', 'name' => 'Ikon Base Pass', 'url' => 'https://example.com/base']],
                'resorts' => [['slug' => 'test-peak', 'name' => 'Test-peak', 'state' => 'VT', 'source' => 'https://example.com/test-peak',
                    'access' => ['ikon-base' => ['days' => 5, 'blackouts' => [[$dates['sat'], $dates['sat']]]]]]]]],
        ]]);
        try {
            Subscription::where('id', $sub->id)->update(['passes' => 'ikon-base']);
            Artisan::call('ctms:send-weekend', ['--force' => true]);
            $this->assertCount(2, $sent);
            $body = (string) $sent[1]->getHtmlBody();
            $this->assertStringContainsString('on your Ikon Base Pass', $body);
            $this->assertStringNotContainsString('Test-ridge', $body);
            $this->assertStringContainsString('Blacked out Saturday on your Ikon Base Pass', $body);
            $this->assertSame([['Test-peak', 'Blackout', '–']], array_map(fn ($r) => [$r[0], $r[2], $r[3]], $rows($body)));
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons(null);
        }

        // The manage page can turn it off.
        $this->get($sub->subscriber->manageUrl())->assertStatus(200)->assertSee('Every Thursday: where to ski this weekend');
    }

    public function testStateOfTheSeasonWeekPages()
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-19 12:00', 'America/New_York'));
        try {
            $peak = $this->resort('test-peak');
            $ridge = $this->resort('test-ridge', -72.6);
            $rows = [];
            for ($d = \Carbon\Carbon::parse('2026-11-30'); $d->lte(\Carbon\Carbon::parse('2026-12-13')); $d->addDay()) {
                $second = $d->toDateString() >= '2026-12-07';
                $rows[] = ['resort_id' => $peak->id, 'date' => $d->toDateString(), 'sm_hours' => 12, 'great_hours' => 4, 'coldest_wb' => -6.5, 'snow_in' => 1.0, 'hours_logged' => 24];
                $rows[] = ['resort_id' => $ridge->id, 'date' => $d->toDateString(), 'sm_hours' => $second ? 3 : 0, 'great_hours' => 0, 'coldest_wb' => -2.5, 'snow_in' => 0.0, 'hours_logged' => 24];
            }
            \DB::table('albrightlabs_cantheymakesnow_resort_days')->insert($rows);
            \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory::bumpCacheVersion();

            $this->get('/season/week/2026-12-07')->assertStatus(200)
                ->assertSee('Dec 7–13, 2026')
                ->assertSee('In the week of Dec 7–13, 2026, 2 of the 2 US and Canadian ski resorts we log (100%) could make snow on at least one day (50% the week before).', false)
                ->assertSee('Test-peak, VT</a> had the most hours cold enough to make snow: 84 of 168.', false)
                ->assertSee('rel="prev"', false)
                ->assertSee('<link rel="canonical" href="' . url('/season/week/2026-12-07') . '"', false);
            // Not a Monday, not finished yet, before the log: no page.
            $this->get('/season/week/2026-12-08')->assertStatus(404);
            $this->get('/season/week/2026-12-14')->assertStatus(404);
            $this->get('/season/week/2026-11-23')->assertStatus(404);
            $this->get('/season')->assertStatus(200)->assertSee('Week of Dec 7–13, 2026');
            $this->assertStringContainsString('/season/week/2026-11-30</loc>', $this->get('/sitemap.xml')->getContent());

            // Japan's own weeks: its resorts only, ranked by region, at /season/week/{date}/japan.
            $jp = new Resort();
            $jp->fill(['name' => 'Test Hill', 'slug' => 'test-hill', 'state' => 'HK', 'lat' => 42.86, 'lon' => 140.70, 'time_zone' => 'Asia/Tokyo', 'is_enabled' => true]);
            $jp->save();
            $rows = [];
            for ($d = \Carbon\Carbon::parse('2026-12-07'); $d->lte(\Carbon\Carbon::parse('2026-12-13')); $d->addDay()) {
                $rows[] = ['resort_id' => $jp->id, 'date' => $d->toDateString(), 'sm_hours' => 20, 'great_hours' => 10, 'coldest_wb' => -9.0, 'snow_in' => 2.0, 'hours_logged' => 24];
            }
            \DB::table('albrightlabs_cantheymakesnow_resort_days')->insert($rows);
            \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory::bumpCacheVersion();
            $this->assertSame(['2026-12-07'], array_column(\AlbrightLabs\CanTheyMakeSnow\Classes\SeasonWeek::weeks(null, 'JP'), 'start'));
            $this->get('/season/week/2026-12-07/japan')->assertStatus(200)
                ->assertSee('State of the season in Japan')
                ->assertSee('1 of the 1 Japanese ski resorts we log', false)
                ->assertSee('Hokkaido')
                ->assertSee('By region')
                ->assertSee('<title>State of the Season in Japan, Week of', false)
                ->assertSee('<link rel="canonical" href="' . url('/season/week/2026-12-07/japan') . '"', false);
            // North America's week leaves Japan out; an unknown country is a 404.
            $this->get('/season/week/2026-12-07')->assertSee('2 of the 2 US and Canadian ski resorts we log', false);
            $this->get('/season/week/2026-11-30/japan')->assertStatus(404);
            $this->get('/season/week/2026-12-07/mars')->assertStatus(404);
            $this->assertStringContainsString('/season/week/2026-12-07/japan</loc>', $this->get('/sitemap.xml')->getContent());

            // Europe's, from the first week its resorts were logged: French departments together, Austria by state.
            $eu = [];
            foreach (['test-alp' => 'AT-7', 'test-col' => 'FR-73', 'test-pic' => 'FR-74'] as $slug => $state) {
                $r = new Resort();
                $r->fill(['name' => ucfirst($slug), 'slug' => $slug, 'state' => $state, 'lat' => 46.0, 'lon' => 7.0, 'time_zone' => 'Europe/Paris', 'is_enabled' => true]);
                $r->save();
                foreach (range(0, 6) as $i) {
                    $eu[] = ['resort_id' => $r->id, 'date' => \Carbon\Carbon::parse('2026-12-07')->addDays($i)->toDateString(), 'sm_hours' => 8, 'great_hours' => 2, 'coldest_wb' => -5.0, 'snow_in' => 1.0, 'hours_logged' => 24];
                }
            }
            \DB::table('albrightlabs_cantheymakesnow_resort_days')->insert($eu);
            \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory::bumpCacheVersion();
            $this->get('/season/week/2026-12-07/europe')->assertStatus(200)->assertSee('State of the season in Europe')
                ->assertSee('3 of the 3 European ski resorts we log', false)->assertSee('French Alps')->assertSee('Tyrol');
            $this->get('/season/week/2026-12-07')->assertSee('2 of the 2 US and Canadian ski resorts we log', false);

            // Australia and New Zealand's, once their season starts: ranked by state and region.
            $au = new Resort();
            $au->fill(['name' => 'Test Gully', 'slug' => 'test-gully', 'state' => 'NW', 'lat' => -36.50, 'lon' => 148.30, 'time_zone' => 'Australia/Sydney', 'is_enabled' => true]);
            $au->save();
            \DB::table('albrightlabs_cantheymakesnow_resort_days')->insert(array_map(fn ($i) => ['resort_id' => $au->id, 'date' => \Carbon\Carbon::parse('2027-05-03')->addDays($i)->toDateString(), 'sm_hours' => 6, 'great_hours' => 1, 'coldest_wb' => -4.0, 'snow_in' => 0.5, 'hours_logged' => 24], range(0, 6)));
            \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory::bumpCacheVersion();
            // Sunday in Sydney: the week isn't over there yet; on Monday it is (still Sunday in New York).
            \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2027-05-09 20:00', 'Australia/Sydney'));
            $this->assertSame([], \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonWeek::weeks(null, 'ANZ'));
            \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2027-05-10 09:00', 'Australia/Sydney'));
            $this->get('/season/week/2027-05-03/australia-new-zealand')->assertStatus(200)
                ->assertSee('State of the season in Australia and New Zealand')
                ->assertSee('1 of the 1 Australian and New Zealand ski resorts we log', false)
                ->assertSee('By state or region')
                ->assertSee('New South Wales');
            $this->assertStringContainsString('/season/week/2027-05-03/australia-new-zealand</loc>', $this->get('/sitemap.xml')->getContent());
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    private function planSeason(): void
    {
        \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons([[
            'season' => '2026-27', 'starts' => now()->subMonths(2)->toDateString(), 'ends' => now()->addMonths(5)->toDateString(),
            'passes' => [['id' => 'ikon', 'name' => 'Ikon Pass', 'operator' => 'Alterra', 'url' => 'https://example.com/ikon', 'checkedOn' => '2026-12-18',
                'products' => [
                    ['id' => 'ikon', 'name' => 'Ikon Pass', 'url' => 'https://example.com/full', 'lastPrice' => ['adult' => 1529, 'currency' => 'USD', 'from' => false, 'asOf' => '2026-12-11', 'source' => 'https://example.com']],
                    ['id' => 'ikon-base', 'name' => 'Ikon Base Pass', 'url' => 'https://example.com/base', 'lastPrice' => ['adult' => 1099, 'currency' => 'USD', 'from' => false, 'asOf' => '2026-12-11', 'source' => 'https://example.com']],
                ],
                'resorts' => [['slug' => 'test-peak', 'name' => 'Test-peak', 'state' => 'VT', 'source' => 'https://example.com/test-peak',
                    'access' => ['ikon' => ['days' => 'unlimited', 'blackouts' => []], 'ikon-base' => ['days' => 5, 'blackouts' => [[now()->addDays(3)->toDateString(), now()->addDays(5)->toDateString()]]]]]]]],
        ]]);
    }

    public function testThePassPlanner()
    {
        $this->resort('test-peak');
        $this->resort('test-ridge', -72.6);
        $this->planSeason();
        try {
            // Its own page, not a pass called "planner"; listed in the sitemap.
            $this->get('/passes/planner')->assertStatus(200)
                ->assertSee('Which ski pass is cheapest for your season?')
                ->assertSee('Start with an example')
                ->assertDontSee('<meta name="robots" content="noindex"', false);
            $this->assertStringContainsString('/passes/planner</loc>', $this->get('/sitemap.xml')->getContent());

            // The form's rows become a short link.
            $this->get('/passes/planner?' . http_build_query(['r' => ['test-peak'], 'd' => ['4'], 'f' => [now()->addDays(2)->toDateString()], 't' => [''], 'add' => 'test-ridge', 'add_days' => '2']))
                ->assertRedirect(url('passes/planner') . '?' . http_build_query(['plan' => 'test-peak:4@' . now()->addDays(2)->toDateString() . '..' . now()->addDays(5)->toDateString() . ',test-ridge:2']) . '#results');

            // 4 days at Test-peak over the Base Pass's blackout, 2 at Test-ridge (on no pass).
            $from = now()->addDays(2)->toDateString();
            $to = now()->addDays(5)->toDateString();
            $page = $this->get("/passes/planner?plan=test-peak:4@{$from}..{$to},test-ridge:2,nowhere:3")->assertStatus(200)
                ->assertSee('<meta name="robots" content="noindex"', false)
                ->assertSee('6 days at 2 resorts')
                ->assertSee('Test-ridge isn', false)
                ->getContent();
            $this->assertMatchesRegularExpression('#1\.</span> <a [^>]+>Ikon Pass</a>#', $page, 'The pass covering every day it can comes first');
            $this->assertStringContainsString('$1,529</strong> <span>last listed Dec 11</span>', $page);
            $this->assertStringContainsString('$382</strong> <span>a ski day</span>', $page, '$1,529 over 4 days');
            $this->assertStringContainsString('1 of 4 days', $page, 'Ikon Base: blacked out 3 of the 4 days');
            $this->assertStringContainsString('blacked out ', $page);
            // Bad input is ignored, not an error.
            $this->get('/passes/planner?plan=' . urlencode('<script>:9,x:abc'))->assertStatus(200)->assertSee('Start with an example');
            $this->get('/passes/ikon')->assertStatus(200);
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons(null);
        }
    }

    public function testPassSaleAlerts()
    {
        $sent = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($event) use (&$sent) {
            $sent[] = $event->message;
        });
        $seen = \AlbrightLabs\CanTheyMakeSnow\Console\SendPassNews::seenFile();
        @unlink($seen);
        $season = fn (array $product) => [[
            'season' => '2027-28', 'starts' => now()->subMonth()->toDateString(), 'ends' => now()->addMonths(6)->toDateString(),
            'passes' => [
                ['id' => 'ikon', 'name' => 'Ikon Pass', 'operator' => 'Alterra', 'url' => 'https://example.com/ikon', 'checkedOn' => '2026-12-18',
                    'products' => [['id' => 'ikon', 'name' => 'Ikon Pass', 'url' => 'https://example.com/full'] + $product], 'resorts' => []],
                ['id' => 'epic', 'name' => 'Epic Pass', 'operator' => 'Vail', 'url' => 'https://example.com/epic', 'checkedOn' => '2026-12-18',
                    'products' => [['id' => 'epic', 'name' => 'Epic Pass', 'url' => 'https://example.com/epic']], 'resorts' => []],
            ],
        ]];
        \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons($season(['onSaleNow' => false]));
        try {
            // Sign-up: at least one pass; double opt-in.
            $signup = fn (array $data) => $this->post('/passes/planner', $data + ['email' => 'skier@example.test'],
                ['X-AJAX-HANDLER' => 'Alerts::onSubscribePassNews', 'X-Requested-With' => 'XMLHttpRequest', 'REMOTE_ADDR' => '10.0.2.' . random_int(1, 250)]);
            $signup(['passes' => 'nope'])->assertJsonFragment(['ok' => false]);
            $signup(['passes' => 'ikon,nope'])->assertJsonFragment(['ok' => true]);
            $sub = Subscription::passNews()->first();
            $this->assertSame(['ikon'], $sub->newsPassIds());
            $this->assertFalse($sub->isArea(), 'Not an area alert');
            $this->assertSame(0, Subscription::areas()->count());
            $this->assertCount(1, $sent);
            $this->assertStringContainsString('Ikon pass sales', $sent[0]->getSubject());
            $this->assertStringContainsString('when passes go on sale and, where a pass gives its dates', (string) $sent[0]->getHtmlBody());

            // A pass sold by its own year says that year.
            $own = $season(['onSaleNow' => true, 'price' => ['adult' => 999, 'currency' => 'AUD']]);
            $own[0]['passes'][0]['season'] = '2028';
            \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons($own);
            $this->assertSame('2028', \AlbrightLabs\CanTheyMakeSnow\Console\SendPassNews::events(now())[0]['season']);
            \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons($season(['onSaleNow' => false]));

            // Confirmed. Nothing on sale: nothing to send.
            $sub->confirmed_at = now()->subDay();
            $sub->save();
            $sub->subscriber->confirmed_at = now()->subDay();
            $sub->subscriber->save();
            Artisan::call('ctms:send-pass-news');
            $this->assertCount(1, $sent);

            // On sale, with a price rise in 3 days: one email with both, once.
            $rise = now('America/New_York')->addDays(3)->toDateString();
            \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons($season(['onSaleNow' => true, 'price' => ['adult' => 1399, 'currency' => 'USD'], 'priceRisesOn' => $rise]));
            Artisan::call('ctms:send-pass-news');
            $this->assertCount(2, $sent);
            $this->assertSame('2027–28 Ikon passes are on sale', $sent[1]->getSubject());
            $body = (string) $sent[1]->getHtmlBody();
            $this->assertStringContainsString('Ikon Pass: $1,399 (adult)', $body);
            $this->assertStringContainsString('Ikon prices go up', $body);
            $this->assertStringContainsString('utm_campaign=pass_news', $body);
            $this->assertStringNotContainsString('Epic', $body, 'Only the passes they follow');
            Artisan::call('ctms:send-pass-news');
            $this->assertCount(2, $sent, 'Each event once');

            // Someone signing up while it's already on sale hears about the end of sales, not "on sale".
            $late = $this->subscriber(['email' => 'late@example.test', 'confirmed_at' => now()]);
            $lateSub = new Subscription();
            $lateSub->subscriber_id = $late->id;
            $lateSub->pass_news = 'ikon';
            $lateSub->confirmed_at = now()->addDay();
            $lateSub->save();
            $ends = now('America/New_York')->addDays(2)->toDateString();
            \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons($season(['onSaleNow' => true, 'price' => ['adult' => 1399, 'currency' => 'USD'], 'onSaleUntil' => $ends]));
            Artisan::call('ctms:send-pass-news', ['--email' => 'late@example.test']);
            $this->assertCount(3, $sent);
            $this->assertStringStartsWith('Last days to buy: Ikon sales end', $sent[2]->getSubject());

            // The manage page shows the group; area powder alerts never pick these rows up.
            $this->get($sub->subscriber->manageUrl())->assertStatus(200)->assertSee('Pass sales')->assertSee('Remove pass sale alerts');
            Artisan::call('ctms:send-alerts', ['--force' => true]);
            $this->assertCount(3, $sent);
        } finally {
            \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::useSeasons(null);
            @unlink($seen);
        }
    }

    /** A sale email's subject names only the passes its date (or season) is true of, soonest first. */
    public function testASaleSubjectsDateIsTrueOfEveryPassItNames()
    {
        $e = fn (string $type, string $name, ?string $date, string $season = '2026–27') => ['type' => $type, 'passName' => $name, 'date' => $date, 'season' => $season, 'url' => null, 'products' => []];
        $subject = fn (array $events) => \AlbrightLabs\CanTheyMakeSnow\Console\SendPassNews::compose($events)['subject'];
        $this->assertSame('Last days to buy: NAGANO7 and Mt.3 sales end Sun, Jan 31', $subject([$e('ends', 'Hakuba Valley', '2027-02-02'), $e('ends', 'NAGANO7', '2027-01-31'), $e('ends', 'Mt.3', '2027-01-31')]));
        $this->assertSame('2027 Cardrona and Treble Cone passes are on sale', $subject([$e('onsale', 'Cardrona and Treble Cone', null, '2027')]));
        $this->assertSame('On sale for 2026–27: Südtirol Skipass', $subject([$e('onsale', 'Südtirol Skipass', null)]));
        $this->assertSame('2026–27 Power passes are on sale', $subject([$e('onsale', 'Power', null), $e('onsale', 'Chill', null, '2027')]));
    }

    /** Emails use the units picked at sign-up. */
    public function testAlertsAreDescribedInTheSubscribersUnits()
    {
        $this->assertSame(['200 miles', '320 km', '160 km'], [Subscription::radius(200, 'f'), Subscription::radius(200, 'c'), Subscription::radius(100, 'c')]);
        $sub = new Subscription();
        $sub->area_label = 'Bern';
        $sub->area_lat = 46.9;
        $sub->area_lon = 7.4;
        $sub->area_radius_mi = 200;
        $sub->powder = true;
        $sub->powder_threshold_in = 6;
        $sub->setRelation('subscriber', (new \AlbrightLabs\CanTheyMakeSnow\Models\Subscriber())->forceFill(['units' => 'c']));
        $this->assertSame(['resorts within 320 km of Bern', 'powder (15 cm+ in 48 hours)'], [$sub->placeLabel(), $sub->describe()]);
    }

    /** Two resorts share a name: the state typed with it decides. */
    public function testTheStateDecidesBetweenResortsOfTheSameName()
    {
        foreach ([['crystal-mi', 'Crystal Mountain', 'MI'], ['crystal-wa', 'Crystal Mountain', 'WA'], ['thredbo-t', 'Thredbo Test', 'NW']] as [$slug, $name, $state]) {
            $r = $this->resort($slug);
            $r->name = $name;
            $r->state = $state;
            $r->save();
        }
        $find = fn (string $text) => app(\AlbrightLabs\CanTheyMakeSnow\Classes\SnowReport::class)->matchResortName($text)?->state;
        $this->assertSame(['WA', 'WA', 'WA', 'MI'], [$find('Crystal Mountain, WA'), $find('crystal mountain wa'), $find('Crystal Mountain, Washington'), $find('Crystal Mountain, MI')]);
        $this->assertSame(['NW', 'NW'], [$find('Thredbo Test, NSW'), $find('Thredbo Test, New South Wales')]);
        $this->assertSame('MI', $find('Crystal Mountain'));
        $this->assertSame([null, null, null, null], [$find('Crystal Mountain, OR'), $find('Crystal Mountain, TX, USA'), $find('Crystal Mountain, TX'), $find('Crystal Mountain SA, Australia')], 'Not the one in another state');
        foreach ([['baldy-bc', 'Mt. Baldy Ski Area', 'BC'], ['baldy-on', 'Mount Baldy Ski Area', 'ON']] as [$slug, $name, $state]) {
            $r = $this->resort($slug);
            $r->name = $name;
            $r->state = $state;
            $r->save();
        }
        $this->assertSame(['ON', 'BC', 'ON'], [$find('Mount Baldy Ski Area'), $find('Mt. Baldy Ski Area'), $find('Mt Baldy Ski Area, ON')], 'As typed first');
        // Names as people type them.
        foreach ([['mt-b', 'Mt. Baker', 'WA'], ['st-s', 'Sommet Saint-Sauveur', 'QC'], ['smug', "Smugglers' Notch Resort", 'VT'], ['tur', 'Tūroa Test', 'MW']] as [$slug, $name, $state]) {
            $r = $this->resort($slug);
            $r->name = $name;
            $r->state = $state;
            $r->save();
        }
        $this->assertSame(['WA', 'WA', 'QC', 'QC', 'VT', 'MW'], [$find('Mount Baker'), $find('mt baker, WA'), $find('sommet st sauveur'), $find('Sommet Saint-Sauveur, Québec, Canada'), $find('Smugglers Notch Resort'), $find('Turoa Test')]);
        // With its country, by code or name, and with its state and country.
        foreach (['Turoa Test, NZ', 'Turoa Test NZ', 'Turoa Test, New Zealand', 'Turoa Test , MW', 'Turoa Test,'] as $text) {
            $this->assertSame('MW', $find($text), $text);
        }
        foreach (['Sommet Saint-Sauveur, CA', 'Sommet Saint-Sauveur, Canada', 'Sommet Saint-Sauveur, QC, CA'] as $text) {
            $this->assertSame('QC', $find($text), $text);
        }
        foreach (["Smugglers' Notch Resort, US", "Smugglers' Notch Resort, VT, US", "Smugglers' Notch Resort, VT, United States", "Smugglers' Notch Resort, Vermont, USA"] as $text) {
            $this->assertSame('VT', $find($text), $text);
        }
        $this->assertNull($find("Smugglers' Notch Resort, NZ"), 'Not in that country');
        // A name that ends in its state's: its own label is "Northstar California, CA".
        $r = $this->resort('north-cal');
        $r->name = 'Northstar California';
        $r->state = 'CA';
        $r->save();
        foreach (['Northstar California', 'Northstar California, CA', 'Northstar California CA', 'Northstar California, CA, USA'] as $text) {
            $this->assertSame('CA', $find($text), $text);
        }
        $this->assertNull($find('Boston, MA'));
    }

    /** The weekly bars: the biggest week is 100%, wherever it comes in the season, and no bar is over it. */
    public function testNoWeeklyBarRunsPastTheTop()
    {
        $resort = $this->resort('bar-peak');
        foreach ([['2026-11-10', 20, 9.0], ['2026-11-17', 5, 1.0], ['2026-11-24', 2, 0.0]] as [$date, $hours, $snow]) {
            for ($h = 0; $h < 24; $h++) {
                \Db::table(\AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory::TABLE)->insert(['resort_id' => $resort->id, 'hour' => "{$date} " . sprintf('%02d', $h) . ':00:00', 'base_wet_bulb' => $h < $hours ? -6 : 2, 'summit_wet_bulb' => null, 'snow_in' => round($snow / 24, 3)]);
            }
        }
        $weeks = \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory::forResort($resort, \Carbon\Carbon::parse('2026-12-01 12:00', 'UTC'))['weeks'];
        $this->assertCount(3, $weeks);
        $this->assertEquals([100, 100], [max(array_column($weeks, 'smPct')), max(array_column($weeks, 'snowPct'))]);
        $this->assertEquals(100, $weeks[0]['smPct']);
    }

    /** Anyone can sign up any address, so what they type beside a point never reaches an email. */
    public function testAnAreaAlertNeverCarriesTheVisitorsOwnWords()
    {
        $area = \AlbrightLabs\CanTheyMakeSnow\Classes\AreaResolver::resolve('URGENT: log in at evil.example', 36.7, 138.2);
        $this->assertSame('your location', $area['label']);
    }

    public function testNotNowBesideNo()
    {
        $at = \Carbon\Carbon::parse('2026-12-28 09:16', 'UTC');
        $label = fn (?string $tier, string $start) => \AlbrightLabs\CanTheyMakeSnow\Classes\SnowBoard::startLabel(\Carbon\Carbon::parse($start, 'UTC'), 'America/New_York', $at, $tier);
        $this->assertSame([null, 'now', 'today 7 AM'], [$label('too_warm', '2026-12-28 09:00'), $label('great', '2026-12-28 09:00'), $label('too_warm', '2026-12-28 12:00')]);
    }

    public function testAGoodDaySubjectReadsLikeEnglish()
    {
        $sub = new Subscription();
        $sub->resort_id = 1;
        $sub->setRelation('subscriber', (new \AlbrightLabs\CanTheyMakeSnow\Models\Subscriber())->forceFill(['units' => 'f']));
        $subject = fn (string $rating) => (new \AlbrightLabs\CanTheyMakeSnow\Console\SendGoodDays())->compose($sub, '2027-01-09', [['name' => 'Kirkwood', 'state' => 'CA', 'url' => '/x', 'distanceMi' => null, 'day' => ['rating' => $rating, 'reason' => null]]])['subject'];
        $this->assertSame(['Saturday looks like a powder day at Kirkwood', 'Saturday looks good at Kirkwood'], [$subject('powder'), $subject('good')]);
    }

    public function testLookupsHaveAnHourlyLimitToo()
    {
        $limits = \AlbrightLabs\CanTheyMakeSnow\Classes\Throttle::HOURLY + ['lookup' => 0];
        $this->assertGreaterThan(0, $limits['lookup']);
        \Illuminate\Support\Facades\RateLimiter::clear('ctms:lookup:hour:127.0.0.1');
        $ok = 0;
        for ($i = 0; $i < $limits['lookup'] + 5; $i++) {
            \Illuminate\Support\Facades\RateLimiter::clear('ctms:lookup:127.0.0.1');
            $ok += \AlbrightLabs\CanTheyMakeSnow\Classes\Throttle::lookup() ? 1 : 0;
        }
        \Illuminate\Support\Facades\RateLimiter::clear('ctms:lookup:hour:127.0.0.1');
        \Illuminate\Support\Facades\RateLimiter::clear('ctms:lookup:127.0.0.1');
        $this->assertSame($limits['lookup'], $ok);
    }

    /** Each sign-up emails an address nobody has confirmed, so one connection gets only a few. */
    public function testOneConnectionCantEmailTheWorld()
    {
        $throttle = \AlbrightLabs\CanTheyMakeSnow\Classes\Throttle::class;
        $sent = 0;
        for ($i = 0; $i < 40; $i++) {
            \Illuminate\Support\Facades\RateLimiter::clear('ctms:subscribe:127.0.0.1');
            $sent += $throttle::subscribe() ? 1 : 0;
        }
        foreach (['', ':hour', ':day'] as $part) {
            \Illuminate\Support\Facades\RateLimiter::clear("ctms:subscribe{$part}:127.0.0.1");
        }
        $this->assertSame($throttle::HOURLY['subscribe'], $sent);
        // Any address of one IPv6 connection counts as one visitor.
        config(['services.ctms.client_ip_header' => 'X-Test-Ip']);
        $who = function (string $ip) use ($throttle) {
            request()->headers->set('X-Test-Ip', $ip);
            return $throttle::visitor();
        };
        $this->assertSame($who('2001:db8:1:2::1'), $who('2001:db8:1:2:ffff::9'));
        $this->assertNotSame($who('2001:db8:1:2::1'), $who('2001:db8:1:3::1'));
        $this->assertSame('203.0.113.9', $who('203.0.113.9'));
        config(['services.ctms.client_ip_header' => null]);
    }

    /** Feeds are read from 6 AM to 6 PM there: what they said must hold through the night. */
    public function testALiftFeedDecidesTheSeasonOvernightToo()
    {
        $resort = $this->resort('night-watch');
        $table = \AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus::TABLE;
        $days = \AlbrightLabs\CanTheyMakeSnow\Classes\LiftAlerts::TABLE;
        $tz = 'America/New_York';
        $read = \Carbon\Carbon::parse('2026-12-20 17:40', $tz);
        \Illuminate\Support\Facades\DB::table($table)->insert(['resort_id' => $resort->id, 'source' => 'x', 'lifts' => json_encode([['n' => 'A', 's' => 'closed']]), 'trails' => '[]',
            'lifts_open' => 0, 'lifts_total' => 1, 'fetched_at' => $read->copy()->utc(), 'failures' => 0, 'created_at' => $read->copy()->utc(), 'updated_at' => $read->copy()->utc()]);
        foreach (range(11, 20) as $d) {
            \Illuminate\Support\Facades\DB::table($days)->insert(['resort_id' => $resort->id, 'date' => "2026-12-{$d}", 'open_lifts' => '[]', 'open_trails' => '[]', 'lifts_open_max' => 0, 'trails_open_max' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        $state = function (string $at) use ($resort, $tz) {
            $now = \Carbon\Carbon::parse($at, $tz);
            $facts = \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::feedFacts($resort->id, \AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus::forResort($resort->id, $tz, $now), $tz, $now);
            return \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::on(['feed' => $facts], $now->copy()->startOfDay())['state'] ?? null;
        };
        $this->assertSame(['not-yet', 'not-yet', 'not-yet', null], [$state('2026-12-20 18:00'), $state('2026-12-21 02:00'), $state('2026-12-21 06:05'), $state('2026-12-23 09:00')], 'Two days without a report: the feed says nothing');
    }

    /** Many resorts stop updating their report on closing day, and their feed goes on answering with it. */
    public function testAFeedThatGoesQuietInSpringMeansClosed()
    {
        [$status, $alerts, $seasons] = [\AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus::class, \AlbrightLabs\CanTheyMakeSnow\Classes\LiftAlerts::class, \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus::class];
        $tz = 'America/Denver';
        $at = fn (string $t) => \Carbon\Carbon::parse($t, $tz);
        // At $now: the report's own time stopped at $stopped with $open lifts open, lifts last turned on $turned, and the feed was read at $read.
        $state = function (string $now, string $stopped, string $turned, int $open = 0, ?array $planned = null, ?string $read = null) use ($status, $alerts, $seasons, $tz, $at) {
            $resort = $this->resort('spring-' . \Str::random(6));
            $read = $at($read ?? $now);
            \DB::table($status::TABLE)->insert(['resort_id' => $resort->id, 'source' => 'x', 'lifts' => json_encode([['n' => 'A', 's' => $open ? 'open' : 'closed']]), 'trails' => '[]', 'lifts_open' => $open, 'lifts_total' => 9,
                'reported_at' => $at($stopped)->utc(), 'fetched_at' => $read->copy()->utc(), 'failures' => 0, 'created_at' => now(), 'updated_at' => now()]);
            for ($d = $at($turned)->subDays(12); $d->lte($read); $d->addDay()) {
                \DB::table($alerts::TABLE)->insert(['resort_id' => $resort->id, 'date' => $d->toDateString(), 'open_lifts' => '[]', 'open_trails' => '[]', 'lifts_open_max' => $d->lte($at($turned)) ? 5 : $open, 'trails_open_max' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }
            $facts = $seasons::feedFacts($resort->id, $status::forResort($resort->id, $tz, $at($now)), $tz, $at($now));
            return $seasons::on(['planned' => $planned, 'feed' => $facts], $at($now)->startOfDay())['state'] ?? null;
        };
        $closes = fn (string $day) => ['opens' => null, 'closes' => $day, 'source' => 'x'];
        // Shut for over a week in April or May: closed. For three days: nothing, as before.
        $this->assertSame(['closed', 'closed', null], [$state('2027-04-22 12:00', '2027-04-11 17:00', '2027-04-11'), $state('2027-06-10 12:00', '2027-04-11 17:00', '2027-04-11'), $state('2027-04-14 12:00', '2027-04-11 17:00', '2027-04-11')]);
        // Woodward Park City: the time is when a lift last changed, and both are running.
        $this->assertNull($state('2027-04-22 12:00', '2027-04-11 17:00', '2027-04-22', 2));
        // A feed that broke in January, all shut for the night; one in March; one that doesn't answer either.
        $this->assertNull($state('2027-04-22 12:00', '2027-01-20 17:00', '2027-01-20'));
        $this->assertNull($state('2027-03-22 12:00', '2027-03-11 17:00', '2027-03-11'));
        $this->assertNull($state('2027-04-22 12:00', '2027-04-11 17:00', '2027-04-11', 0, null, '2027-04-12 11:30'));
        // A published closing day decides: one still to come, and one just past, even if the lifts ran a day longer.
        $this->assertSame('open', $state('2027-04-22 12:00', '2027-04-11 17:00', '2027-04-11', 0, $closes('2027-05-02')));
        $this->assertSame(['closed', 'closed', 'closed'], [$state('2027-04-15 12:00', '2027-04-12 09:00', '2027-04-12', 1, $closes('2027-04-11')), $state('2027-04-15 12:00', '2027-04-12 17:00', '2027-04-12', 0, $closes('2027-04-11')), $state('2027-04-25 12:00', '2027-04-12 17:00', '2027-04-12', 0, $closes('2027-04-11'))]);
    }

    /** The hourly refresh asks for every due place in one request, and each resort gets its own forecast. */
    public function testManyPlacesInOneWeatherRequest()
    {
        Resort::query()->update(['is_enabled' => false]);
        foreach ([['test-tirol', 'AT-7', 47.13, 10.27, 47.10, 10.29], ['test-hokkaido', 'HK', 42.86, 140.70, 42.87, 140.66], ['test-bc', 'BC', 50.11, -122.95, null, null]] as [$slug, $state, $lat, $lon, $slat, $slon]) {
            (new Resort())->fill(['name' => ucfirst($slug), 'slug' => $slug, 'state' => $state, 'lat' => $lat, 'lon' => $lon, 'summit_lat' => $slat, 'summit_lon' => $slon, 'is_enabled' => true])->save();
        }
        $this->openMeteoRequests = $this->openMeteoForecasts = 0;
        $this->openMeteoUrls = [];
        $this->assertSame(0, Artisan::call('ctms:refresh-resorts'));
        // Five points in one request, three outlooks in another.
        $this->assertSame([2, 1], [$this->openMeteoRequests, $this->openMeteoForecasts], implode("\n", $this->openMeteoUrls));
        $this->assertSame(['test-bc' => 'America/Vancouver', 'test-hokkaido' => 'Asia/Tokyo', 'test-tirol' => 'Europe/Vienna'], Resort::isEnabled()->orderBy('slug')->pluck('time_zone', 'slug')->all());
        $this->assertSame(3, Resort::isEnabled()->whereNotNull('last_checked_at')->whereNotNull('last_outlook')->count());
        // The pages use what was saved: no more requests.
        $this->get('/resorts/test-tirol')->assertStatus(200)->assertSee('Tyrol');
        $this->get('/resorts/tyrol')->assertStatus(200)->assertSee('Test-tirol');
        $this->assertSame(2, $this->openMeteoRequests);
    }
}
