<?php

use Illuminate\Support\Facades\Http;
use AlbrightLabs\CanTheyMakeSnow\Classes\NoaaClient;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowReport;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Models\ResortHour;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscriber;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;

/**
 * What the page tests share: an in-memory database, a fake NOAA and Open-Meteo, and resorts and subscribers to test with.
 */
abstract class SiteTestCase extends PluginTestCase
{
    protected $useTransactions = true;

    protected bool $noaaUp = true;
    protected int $noaaRequests = 0;

    /** The fake grid forecast's Last-Modified; change it to "publish" a new forecast. */
    protected string $gridLastModified = 'Wed, 16 Dec 2026 06:30:12 GMT';

    /** Grid forecasts sent in full, and answered 304 (not modified). */
    protected int $gridDownloads = 0;
    protected int $gridNotModified = 0;

    protected int $openMeteoRequests = 0;
    protected int $openMeteoForecasts = 0;
    protected int $metNorwayRequests = 0;
    protected bool $openMeteoRefuses = false;
    protected bool $openMeteoKeyWorks = true;
    protected array $openMeteoUrls = [];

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
    protected function noaa(string $url, ?string $ifModifiedSince = null)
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

    protected function resort(string $slug, float $lon = -72.78): Resort
    {
        $resort = new Resort();
        $resort->fill(['name' => ucfirst($slug), 'slug' => $slug, 'state' => 'VT', 'lat' => 44.53, 'lon' => $lon, 'is_enabled' => true]);
        $resort->save();
        return $resort;
    }

    protected function subscribe(Subscriber $subscriber, Resort $resort, $confirmedAt = null): Subscription
    {
        $subscription = new Subscription();
        $subscription->subscriber_id = $subscriber->id;
        $subscription->resort_id = $resort->id;
        $subscription->snowmaking = true;
        $subscription->confirmed_at = $confirmedAt;
        $subscription->save();
        return $subscription;
    }

    protected function subscriber(array $attributes = []): Subscriber
    {
        $subscriber = new Subscriber();
        $subscriber->email = 'skier@example.test';
        foreach ($attributes as $key => $value) {
            $subscriber->$key = $value;
        }
        $subscriber->save();
        return $subscriber;
    }
}
