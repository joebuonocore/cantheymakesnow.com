<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Models\ResortHour;

/**
 * Turns a request (free-text address, coordinates or resort slug) into a
 * complete snowmaking report: geocoding, NOAA grid forecast, 48-hour series,
 * next window, chart geometry and the nearest station observation.
 * Shared by the WeatherData component and the share-image route.
 */
class SnowReport
{
    const HTTP_TIMEOUT = 10;
    const HTTP_CONNECT_TIMEOUT = 5;
    const FORECAST_HOURS = 48;
    /** The day-by-day outlook (compare, trip planner, My resorts) covers about a week. */
    const DAILY_HOURS = 168;
    const SNOW_HOURS = 72;
    const OBSERVATION_MAX_AGE_SECONDS = 7200;
    const CACHE_TTL_GEOCODE = 86400;

    const ERRORS = [
        'resort_not_found' => "We don't know that resort. Try searching for it by name.",
        'bad_coords' => "Those coordinates don't look right. Try typing a town instead.",
        'not_configured' => 'Location lookup is not configured. Please try again later.',
        'geocode_unreachable' => 'The Google Maps API is unreachable right now. Please try again later.',
        'geocode_unavailable' => 'Location lookup is temporarily unavailable. Please try again later.',
        'not_found' => "We couldn't find that location. Try another town, or add its state or country.",
        'over_limit' => 'Too many lookups right now. Please try again in a moment.',
        'rate_limited' => "You're checking a lot of places quickly. Please try again later.",
        'outside_us' => "We forecast the US, Canada, Austria, Switzerland, France, Italy, Japan, Australia and New Zealand so far, so we can't check that location yet. If you meant a place in one of these, add its country or state.",
        'weather_unavailable' => "We couldn't load the weather forecast for that location. Please try again shortly.",
    ];

    protected WeatherService $weather;
    protected NoaaClient $noaa;

    /** Canada (and later other countries): Open-Meteo, reshaped to NOAA's format. */
    protected OpenMeteoForecast $openMeteo;

    public function __construct(?WeatherService $weather = null, ?NoaaClient $noaa = null, ?OpenMeteoForecast $openMeteo = null)
    {
        $this->weather = $weather ?: new WeatherService();
        $this->noaa = $noaa ?: new NoaaClient();
        // Jobs pass a NoaaClient that never serves old data; Open-Meteo follows the same rule.
        $this->openMeteo = $openMeteo ?: new OpenMeteoForecast($noaa === null);
    }

    /** The Open-Meteo client in use, for jobs that log its cost. */
    public function openMeteo(): OpenMeteoForecast
    {
        return $this->openMeteo;
    }

    /** Roughly Canada: a point NOAA doesn't cover inside this box is forecast by Open-Meteo. */
    const CANADA_BOX = ['south' => 41.6, 'north' => 83.2, 'west' => -141.1, 'east' => -52.5];

    /** Japan's main islands, Kyushu to Hokkaido (map clicks and coordinates there go to Open-Meteo). */
    const JAPAN_BOX = ['south' => 30.9, 'north' => 45.6, 'west' => 129.3, 'east' => 146.0];

    /** Australia (with Tasmania) and New Zealand's main islands. */
    const AUSTRALIA_BOX = ['south' => -44.0, 'north' => -10.0, 'west' => 112.0, 'east' => 154.0];
    const NEW_ZEALAND_BOX = ['south' => -47.5, 'north' => -34.0, 'west' => 166.0, 'east' => 179.0];

    /** Austria, Switzerland, France (with Corsica) and Italy, and what lies between. */
    const EUROPE_BOX = ['south' => 36.4, 'north' => 51.3, 'west' => -5.3, 'east' => 18.7];

    /** Countries Open-Meteo forecasts (NOAA covers the US): geocoded places there go to it. */
    const OPEN_METEO_COUNTRIES = ['CA', 'JP', 'AU', 'NZ', 'AT', 'CH', 'FR', 'IT'];
    /** Places people set out from for the Alps, inside EUROPE_BOX: they have drive times (docs/drive-times), and a forecast too. */
    const START_COUNTRIES = ['DE', 'LI'];

    public static function inJapanBox(float $lat, float $lon): bool
    {
        $b = self::JAPAN_BOX;
        return $lat >= $b['south'] && $lat <= $b['north'] && $lon >= $b['west'] && $lon <= $b['east'];
    }

    public static function inEuropeBox(float $lat, float $lon): bool
    {
        $b = self::EUROPE_BOX;
        return $lat >= $b['south'] && $lat <= $b['north'] && $lon >= $b['west'] && $lon <= $b['east'];
    }

    /** Whether a place Google found gets Open-Meteo's forecast. */
    public static function openMeteoPlace(?string $country, float $lat, float $lon): bool
    {
        return in_array($country, self::OPEN_METEO_COUNTRIES, true) || (in_array($country, self::START_COUNTRIES, true) && self::inEuropeBox($lat, $lon));
    }

    /** Japan, Australia, New Zealand or Europe: never NOAA's, so a point there goes straight to Open-Meteo. */
    public static function inOpenMeteoBox(float $lat, float $lon): bool
    {
        foreach ([self::JAPAN_BOX, self::AUSTRALIA_BOX, self::NEW_ZEALAND_BOX, self::EUROPE_BOX] as $b) {
            if ($lat >= $b['south'] && $lat <= $b['north'] && $lon >= $b['west'] && $lon <= $b['east']) {
                return true;
            }
        }
        return false;
    }

    public static function inCanadaBox(float $lat, float $lon): bool
    {
        $b = self::CANADA_BOX;
        return $lat >= $b['south'] && $lat <= $b['north'] && $lon >= $b['west'] && $lon <= $b['east'];
    }

    /**
     * Resolve request input into a report.
     * Returns null when there is nothing to look up, ['error' => code], or
     * ['result' => array, 'resort' => ?Resort, 'query' => array, 'address' => ?string].
     */
    public function resolve($address, $lat, $lon, $resortSlug = null): ?array
    {
        $address = is_string($address) ? trim($address) : null;
        $resortSlug = is_string($resortSlug) ? trim($resortSlug) : null;
        $hasCoords = ($lat !== null && $lat !== '') || ($lon !== null && $lon !== '');

        if (!$address && !$hasCoords && !$resortSlug) {
            return null;
        }

        // Typing a resort's exact name is treated like picking it.
        $resort = null;
        if ($resortSlug) {
            $resort = Resort::isEnabled()->where('slug', $resortSlug)->first();
            if (!$resort) {
                return ['error' => 'resort_not_found'];
            }
        } elseif ($address) {
            $resort = $this->matchResortName($address);
        }

        $source = null;
        $label = null;
        if ($resort) {
            [$lat, $lon] = [$resort->lat, $resort->lon];
            $query = ['resort' => $resort->slug];
            $source = ($resort->country ?? 'US') === 'US' ? null : 'openmeteo';
        } elseif ($address) {
            $geocode = $this->geocode($address);
            if (isset($geocode['error'])) {
                return $geocode;
            }
            // Two decimals (about a mile), as below: the weather services never get the exact address.
            [$lat, $lon] = [round((float) $geocode['lat'], 2), round((float) $geocode['lon'], 2)];
            $query = ['address' => $address];
            if (self::openMeteoPlace($geocode['country'] ?? 'US', $lat, $lon)) {
                $source = 'openmeteo';
                $label = $geocode['label'] ?? null;
            }
        } else {
            if (!$this->isValidCoordinate($lat, $lon)) {
                return ['error' => 'bad_coords'];
            }
            // Resorts are a fixed, cached set; arbitrary points are where uncached NOAA calls come from.
            if (!Throttle::lookup()) {
                return ['error' => 'rate_limited'];
            }
            // Two decimals (about a mile): the forecast already uses that, and the URL shouldn't pinpoint anyone.
            [$lat, $lon] = [round((float) $lat, 2), round((float) $lon, 2)];
            $query = ['lat' => $lat, 'lon' => $lon];
        }

        $this->openMeteo->keep = (bool) $resort;
        // Forecast at the lodge point's own terrain height, as NOAA's grid does for
        // US resorts; the published base elevation is shown, not forecast at.
        $result = $this->build((float) $lat, (float) $lon, (bool) $resort, $source);
        if (isset($result['error'])) {
            return $result;
        }
        if ($label) {
            $result['place'] = $label;
            $result['spot'] = null;
        }

        if ($resort) {
            $result['place'] = $resort->label;
            $result['spot'] = null;
            $result['resort'] = [
                'slug' => $resort->slug,
                'name' => $resort->name,
                'state' => $resort->state,
                'country' => $resort->country,
                'stateName' => $resort->state_name,
                'stateWhere' => Resort::whereName($resort->state),
                'stateUrl' => $resort->state_url,
                // The region pages above the state (Japan, then Tohoku), for the breadcrumb.
                'regions' => Resort::regionSteps(Resort::regionsOf($resort->state)),
                'url' => $resort->url,
                'baseFt' => $resort->base_elev_ft,
                'summitFt' => $resort->summit_elev_ft,
                // Other resorts in the same state, for internal links.
                'nearby' => Resort::isEnabled()
                    ->where('state', $resort->state)
                    ->where('id', '!=', $resort->id)
                    ->orderBy('name')
                    ->get(['slug', 'name'])
                    ->map(fn ($r) => ['slug' => $r->slug, 'name' => $r->name, 'url' => $r->url])
                    ->all(),
                // The hub: facts and links from OpenSkiMap and Wikidata, and whether there's a terrain map.
                'profile' => ResortHub::profileFor((array) $resort->ids, (array) $resort->profile, LiftCensus::forResort($resort->id, $resort->slug), ResortHub::overrides($resort->slug), Europe::has($resort->state)),
                'hasTerrain' => $hasTerrain = Terrain::has($resort->id),
                // Published snowmaking facts (coverage, acres, guns, water), where the resort publishes them.
                'snowmakingFacts' => SnowmakingFacts::forSlug($resort->slug),
                // A short history in our own words, linked to its Wikipedia article.
                'history' => HistoryNotes::forSlug($resort->slug),
                // Lifts by year built (Wikipedia lift tables) and the resort's own webcam page.
                'liftHistory' => LiftHistory::forSlug($resort->slug),
                'webcams' => WebcamLinks::forSlug($resort->slug),
                // Published lift hours and night skiing (data/lift-hours.json, data/night-skiing.json)
                // (filled in below, as of today at the resort).
                'liftHours' => null,
                'nightSkiing' => null,
                // The train or bus there, where one runs (data/getting-there.json).
                'gettingThere' => GettingThere::summary($resort->slug),
                // Sleeping in the lot, parking, uphill, dogs and the like, as the resort publishes them (data/ski-culture.json).
                'culture' => SkiCulture::summary($resort->slug, Carbon::now($resort->time_zone ?: 'America/New_York')),
                'rulesPlace' => ResortLists::placeOf($resort->state),
                // Live lift and trail status, where the resort publishes a feed we read (R5).
                'status' => LiftStatus::forResort($resort->id, $resort->time_zone ?: ($result['timeZone'] ?? 'America/New_York')),
                // Season passes this season (Epic, Ikon, Indy, Mountain Collective), for the passes section.
                'passes' => $passes = Passes::forResort($resort->slug),
                // Product id => a short summary, for the "your pass" line (filled in the browser).
                'passAccess' => self::passAccess($passes),
                'passSeason' => Passes::seasonText(Passes::current(), $resort->state),
                'passChecked' => ($checked = array_map(fn ($e) => $e['pass']['checkedOn'], Passes::forResort($resort->slug))) ? Carbon::parse(min($checked))->format('M j, Y') : null,
                // The two closest resorts in any state, for "Compare with nearby resorts".
                'closest' => Resort::isEnabled()->where('id', '!=', $resort->id)->toBase()->get(['slug', 'lat', 'lon'])
                    ->sortBy(fn ($r) => AreaAlerts::distanceMi((float) $resort->lat, (float) $resort->lon, (float) $r->lat, (float) $r->lon))
                    ->take(2)->pluck('slug')->values()->all(),
            ];
            $result['pinLat'] = (float) $resort->lat;
            $result['pinLon'] = (float) $resort->lon;
            $result['zones'] = $this->resortZones($resort, $result, Carbon::now('UTC'));
            // Tonight's wet-bulb at two heights, for colouring runs on the terrain map.
            $result['runSnowmaking'] = $hasTerrain ? RunSnowmaking::profile($result['zones'], $result['timeZone'], Carbon::now('UTC'), $this->weather) : null;
        }
        $result['answer'] = $this->weather->combineZones($result['zones'] ?? ['here' => $result]);
        $result['nextWindow'] = $this->weather->nextWindow($result['zones'] ?? ['here' => $result], $result['answer'])['text'];
        $result['snowAnswer'] = $this->snowAnswerFor($result);
        // Day by day for the next week (either zone for snowmaking, base for snow and temperatures).
        $long = array_map(fn ($zone) => $zone['seriesLong'] ?? [], $result['zones'] ?? ['here' => $result]);
        $result['daily'] = $this->weather->dailySummary($long, $result['snowHourlyIn'], $result['timeZone'], Carbon::now('UTC'));
        if ($resort && SnowmakingFacts::natural($resort->slug)) {
            $result['daily'] = array_map(fn ($d) => ['smHours' => 0] + $d, $result['daily']); // no snow guns
        }
        $result['snowmakingHoursBy'] = $this->weather->snowmakingHoursWithin($long, Carbon::now('UTC'), [24, 72]);
        if ($resort) {
            // Open for the season today, there? And what the page says about its lifts and nights, as of that date.
            $facts = SeasonFacts::today($resort, $result['resort']['status'] ?? null, Carbon::now('UTC'), $result['timeZone']);
            $season = $facts['season'];
            $result['resort']['liftHours'] = $facts['hours'];
            $result['resort']['nightSkiing'] = $facts['night'];
            $result['resort']['seasonFacts'] = $facts;
            // "Should I go?": the next seven ski days (resort pages show three), and today's facts.
            $result['resort']['verdict'] = DayVerdict::build([
                'timeZone' => $result['timeZone'],
                'now' => Carbon::now('UTC'),
                'base' => $long['base'] ?? reset($long) ?: [],
                'summit' => $long['summit'] ?? [],
                'extras' => $result['hourlyExtras'] ?? [],
                'summitExtras' => $result['zones']['summit']['extras'] ?? [],
                'snowIn' => $result['snowHourlyIn'],
                'past' => ResortHour::recent($resort->id, Carbon::now('UTC')),
                'status' => $result['resort']['status'] ?? null,
                'outlook' => is_array($resort->last_outlook) ? $resort->last_outlook : [],
                'more' => $result['hourlyMore'] ?? [],
                'baseFt' => $resort->base_elev_ft ? (int) $resort->base_elev_ft : null,
                'summitFt' => $resort->summit_elev_ft ? (int) $resort->summit_elev_ft : null,
                'state' => $resort->state,
                'lat' => (float) $resort->lat,
                'lon' => (float) $resort->lon,
                'night' => NightSkiing::forSlug($resort->slug),
                'liftHours' => LiftHours::forSlug($resort->slug),
                'season' => $season,
                'natural' => SnowmakingFacts::natural($resort->slug),
                'windLimit' => $resort->wind_limit_mph ? (int) $resort->wind_limit_mph : null,
                'trails' => LiftAlerts::trailsLately($resort->id, $result['resort']['status'] ?? null, $result['timeZone'], Carbon::now('UTC')),
            ]);
            // The backup has no gusts, chance of rain or snow amounts: too little to call a day good. Closed is still closed.
            if ($result['backup']) {
                $result['resort']['verdict'] = DayVerdict::closedDaysOnly($result['resort']['verdict']);
            }
        }
        unset($result['series'], $result['seriesLong'], $result['snowHourlyIn'], $result['hourlyMore']);
        foreach (array_keys($result['zones'] ?? []) as $key) {
            unset($result['zones'][$key]['seriesLong'], $result['zones'][$key]['extras']);
        }

        $result['degraded'] = $result['source'] === 'openmeteo' ? $this->openMeteo->degraded : $this->noaa->degraded;
        $result['query'] = $query;
        $result['shareUrl'] = $resort ? $resort->url : rtrim(url('/'), '/') . '/?' . http_build_query($query);

        return ['result' => $result, 'resort' => $resort, 'query' => $query, 'address' => $address];
    }

    /**
     * The part of a request that decides its result (in resolve()'s order),
     * tidied so equivalent requests share one cache key.
     */
    public static function canonicalInput(array $input): array
    {
        $text = fn ($key) => is_string($input[$key] ?? null) ? strtolower(trim(preg_replace('/\s+/', ' ', $input[$key]))) : '';

        if ($text('resort') !== '') {
            return ['resort' => $text('resort')];
        }
        if ($text('address') !== '') {
            return ['address' => $text('address')];
        }
        if (is_numeric($text('lat')) && is_numeric($text('lon'))) {
            return ['lat' => round((float) $text('lat'), 2), 'lon' => round((float) $text('lon'), 2)];
        }
        return [];
    }

    public static function errorMessage(string $code): string
    {
        return self::ERRORS[$code] ?? self::ERRORS['weather_unavailable'];
    }

    /**
     * Find an enabled resort by its name, optionally followed by its state: "Killington Resort VT",
     * "Niseko United, Hokkaido", "Thredbo, NSW". Two resorts can share a name (Crystal Mountain is in
     * Washington and in Michigan), so the state decides; a name we only have elsewhere isn't a match.
     */
    public function matchResortName(string $text): ?Resort
    {
        // Compared without accents, hyphens or apostrophes, and with Mount as Mt and Saint as St.
        $plain = fn (?string $s) => trim(preg_replace(
            ['/[\'’]/u', '/[-\s]+/', '/\bmount\b|\bmt\b\.?/', '/\bsaint\b|\bsankt\b|\bst\b\.?/', '/\bsainte\b|\bste\b\.?/'],
            ['', ' ', 'mt', 'st', 'ste'],
            strtolower(\Illuminate\Support\Str::ascii((string) $s))
        ));
        $typed = trim($plain($text), ', ');
        if ($typed === '') {
            return null;
        }
        $one = fn (array $words) => implode('|', array_map(fn ($n) => preg_quote($n, '/'), $words));
        $labels = array_unique(array_map($plain, array_merge(array_values(Resort::SUBDIVISION_NAMES), array_values(Resort::AU_STATE_LABELS))));
        $countries = ['us' => 'US', 'usa' => 'US', 'united states' => 'US', 'ca' => 'CA', 'canada' => 'CA', 'jp' => 'JP', 'japan' => 'JP', 'au' => 'AU', 'australia' => 'AU', 'nz' => 'NZ', 'new zealand' => 'NZ',
            'at' => 'AT', 'austria' => 'AT', 'ch' => 'CH', 'switzerland' => 'CH', 'fr' => 'FR', 'france' => 'FR', 'it' => 'IT', 'italy' => 'IT'];
        // The ways to read it: a name; a name and its state (and country); a name and its country.
        $place = '/^(.+?)(?:\s*,\s*|\s+)([a-z]{2}|' . $one($labels) . ')\.?';
        // Both readings of "X, CA": the state last ("Northstar California, CA"), or a country after it ("Whistler, BC, CA").
        $states = [];
        foreach (['$/', '\s*,?\s+(?:' . $one(array_keys($countries)) . ')$/'] as $end) {
            if (preg_match($place . $end, $typed, $m)) {
                $states[] = $m;
            }
        }
        $country = preg_match('/^(.+?)(?:\s*,\s*|\s+)(' . $one(array_keys($countries)) . ')$/', $typed, $c) ? $c : null;
        $names = array_filter([$typed, ...array_column($states, 1), $country[1] ?? null]);
        // Two of a name with nothing to tell them apart: the one people look up more.
        $found = Resort::isEnabled()->orderByDesc('lookups')->orderBy('id')->get(['id', 'slug', 'name', 'state']);
        $called = $found->mapWithKeys(fn (Resort $r) => [$r->id => array_map($plain, [$r->name, ...Resort::alsoTyped($r->slug, $r->name)])]);
        $found = $found->filter(fn (Resort $r) => (bool) array_intersect($called[$r->id], $names));
        $named = fn (string $name) => $found->filter(fn (Resort $r) => in_array($name, $called[$r->id], true));
        // As typed first: Mount Baldy Ski Area is in Ontario, Mt. Baldy Ski Area in British Columbia.
        $match = $found->first(fn (Resort $r) => mb_strtolower($r->name) === mb_strtolower(trim($text))) ?? $named($typed)->first();
        foreach ($match ? [] : $states as $state) {
            // Another state than the resort's own (Breckenridge, TX) is a town, for the geocoder.
            $match = $match ?? $named($state[1])->first(fn (Resort $r) => in_array($state[2], array_map($plain, [$r->state, Resort::stateLabel($r->state), $r->state_name]), true));
        }
        if (!$match && $country) {
            $match = $named($country[1])->first(fn (Resort $r) => Resort::countryOf($r->state) === $countries[$country[2]]);
        }
        return $match ? Resort::find($match->id) : null;
    }

    public function isValidCoordinate($lat, $lon): bool
    {
        return is_numeric($lat) && is_numeric($lon)
            && (float) $lat >= -90 && (float) $lat <= 90
            && (float) $lon >= -180 && (float) $lon <= 180;
    }
    /**
     * NOAA's hourly forecast for the grid cell containing a point. Returns
     * ['error' => code] or the grid ids, properties, time zone and the
     * 48-hour series.
     */
    protected function gridForecast(float $lat, float $lon, Carbon $now, bool $precise = false, ?string $source = null, ?float $elevationM = null): array
    {
        // Japan, Australia and New Zealand (a map click or coordinates) are never NOAA's: straight to Open-Meteo.
        if ($source === 'openmeteo' || self::inOpenMeteoBox($lat, $lon)) {
            return $this->openMeteoForecast($lat, $lon, $now, $elevationM);
        }
        // Resort points (a fixed, cached set) use 4 decimals: rounding to 2
        // can shift a summit ~1 km into a lower grid cell. PHP prints these
        // floats without trailing zeros, so NOAA doesn't redirect them.
        $points = $precise
            ? $this->noaa->points(round($lat, 4), round($lon, 4))
            : $this->noaa->points($this->weather->customRound($lat), $this->weather->customRound($lon));
        if (!$points['ok']) {
            // Outside NOAA's coverage but in Canada (a map click or coordinates): Open-Meteo.
            if ($points['error'] === 'not_found' && self::inCanadaBox($lat, $lon)) {
                return $this->openMeteoForecast($lat, $lon, $now, $elevationM);
            }
            return ['error' => $points['error'] === 'not_found' ? 'outside_us' : 'weather_unavailable'];
        }

        $props = $points['data']['properties'] ?? [];
        $gridId = $props['gridId'] ?? null;
        $gridX = $props['gridX'] ?? null;
        $gridY = $props['gridY'] ?? null;
        if (!$gridId || $gridX === null || $gridY === null) {
            return ['error' => 'weather_unavailable'];
        }

        $grid = $this->noaa->gridpoints($gridId, (int) $gridX, (int) $gridY);
        if (!$grid['ok']) {
            return ['error' => 'weather_unavailable'];
        }

        $gridProps = $grid['data']['properties'] ?? [];
        // NOAA's temperatures are for the grid cell's elevation, so its wet-bulb uses that air pressure.
        $elevationM = isset($gridProps['elevation']['value']) ? (float) $gridProps['elevation']['value'] : null;
        $series = $this->weather->hourlySeries(
            $gridProps['temperature']['values'] ?? [],
            $gridProps['relativeHumidity']['values'] ?? [],
            $gridProps['temperature']['uom'] ?? 'wmoUnit:degC',
            $now,
            self::FORECAST_HOURS,
            $elevationM
        );
        if (!$series) {
            return ['error' => 'weather_unavailable'];
        }

        // The same grid data over a week, for the day-by-day outlook.
        $seriesLong = $this->weather->hourlySeries(
            $gridProps['temperature']['values'] ?? [],
            $gridProps['relativeHumidity']['values'] ?? [],
            $gridProps['temperature']['uom'] ?? 'wmoUnit:degC',
            $now,
            self::DAILY_HOURS,
            $elevationM
        );

        return [
            'props' => $props,
            'gridId' => $gridId,
            'gridX' => (int) $gridX,
            'gridY' => (int) $gridY,
            'grid' => "{$gridId}:{$gridX},{$gridY}",
            'gridProps' => $gridProps,
            'timeZone' => $props['timeZone'] ?? 'America/New_York',
            'elevationFt' => $elevationM !== null ? (int) round($elevationM * 3.28084) : null,
            'series' => $series,
            'seriesLong' => $seriesLong,
            'source' => 'noaa',
        ];
    }

    /**
     * gridForecast() from Open-Meteo: the same keys, with its forecast at the
     * given elevation (a resort's base or summit) reshaped to NOAA's format.
     */
    protected function openMeteoForecast(float $lat, float $lon, Carbon $now, ?float $elevationM): array
    {
        $grid = $this->openMeteo->grid($lat, $lon, $elevationM);
        if (!$grid['ok']) {
            return ['error' => 'weather_unavailable'];
        }
        $gridProps = $grid['data']['properties'];
        $gridM = $gridProps['elevation']['value'] ?? $elevationM;
        $make = fn (int $hours) => $this->weather->hourlySeries($gridProps['temperature']['values'], $gridProps['relativeHumidity']['values'], 'wmoUnit:degC', $now, $hours, $gridM);
        $series = $make(self::FORECAST_HOURS);
        if (!$series) {
            return ['error' => 'weather_unavailable'];
        }
        return [
            'props' => [],
            'gridId' => null, 'gridX' => null, 'gridY' => null,
            // Its own "cell" per point and elevation, so a summit gets its own forecast.
            'grid' => 'om:' . round($lat, 3) . ',' . round($lon, 3) . '@' . round((float) $gridM),
            'gridProps' => $gridProps,
            'periods' => $grid['data']['periods'],
            'timeZone' => $grid['data']['timeZone'],
            'sourceName' => $grid['data']['sourceName'] ?? 'Open-Meteo',
            'elevationFt' => $gridM !== null ? (int) round($gridM * 3.28084) : null,
            'series' => $series,
            'seriesLong' => $make(self::DAILY_HOURS),
            'source' => 'openmeteo',
        ];
    }

    /**
     * Snowmaking answer, windows and chart for one forecast series (a place,
     * or a resort's base or summit).
     */
    protected function zoneFromSeries(array $series, string $timeZone, float $lat, float $lon, Carbon $now): array
    {
        $current = $series[0];
        $tier = $this->weather->snowmakingTier($current['wetBulbC']);
        $seriesEnd = end($series)['time']->copy()->addHour();
        $windows = $this->weather->snowmakingWindows($series);

        return [
            'now' => $current + [
                'tier' => $tier['tier'],
                'label' => $tier['label'],
                'timeLabel' => $current['time']->copy()->setTimezone($timeZone)->format('g A'),
            ],
            'windows' => $this->weather->describeWindows($windows, $now, $timeZone, $seriesEnd),
            'windowList' => $windows,
            'chart' => (new ForecastChart())->build($series, $timeZone, $lat, $lon),
            'hourly' => array_map(fn ($p) => $p + [
                'label' => $p['time']->copy()->setTimezone($timeZone)->format('D g A'),
            ], $series),
        ];
    }

    /**
     * Base and summit zones for a resort. The summit uses NOAA's forecast for
     * the summit's own grid cell when it has one; otherwise (no summit point,
     * or it falls in the base's cell) it's estimated from the base forecast
     * with standard lapse rates, and marked as estimated.
     */
    protected function resortZones(Resort $resort, array $result, Carbon $now): array
    {
        $baseZone = array_intersect_key($result, array_flip(['now', 'windows', 'windowList', 'chart', 'hourly', 'seriesLong']));
        $zones = ['base' => $baseZone + [
            'label' => 'Base',
            'elevationFt' => $resort->base_elev_ft,
            'gridElevationFt' => $result['elevationFt'],
            'estimated' => false,
        ]];

        $summitFt = $resort->summit_elev_ft;
        $summit = null;
        if ($resort->summit_lat !== null && $resort->summit_lon !== null) {
            $source = ($result['source'] ?? 'noaa') === 'openmeteo' ? 'openmeteo' : null;
            // The top-of-lift point's terrain height, like NOAA's summit grid cell.
            $forecast = $this->gridForecast((float) $resort->summit_lat, (float) $resort->summit_lon, $now, true, $source);
            if (!isset($forecast['error']) && $forecast['grid'] !== $result['grid']) {
                $summit = $this->zoneFromSeries($forecast['series'], $forecast['timeZone'], (float) $resort->summit_lat, (float) $resort->summit_lon, $now)
                    + ['gridElevationFt' => $forecast['elevationFt'], 'estimated' => false, 'seriesLong' => $forecast['seriesLong'],
                        // Summit wind for the "Should I go?" wind holds (dropped once that's built).
                        'extras' => $this->weather->hourlyExtras($forecast['gridProps'] ?? [])];
            }
        }
        if (!$summit && $summitFt && $result['elevationFt'] !== null && $summitFt - $result['elevationFt'] >= 300) {
            $lift = ($summitFt - $result['elevationFt']) / 3.28084;
            $gridM = $result['elevationFt'] / 3.28084;
            $series = $this->weather->adjustForElevation($result['series'], $lift, $gridM);
            $summit = $this->zoneFromSeries($series, $result['timeZone'], (float) $resort->lat, (float) $resort->lon, $now)
                + ['gridElevationFt' => null, 'estimated' => true, 'seriesLong' => $this->weather->adjustForElevation($result['seriesLong'], $lift, $gridM)];
        }
        if ($summit) {
            $zones['summit'] = $summit + ['label' => 'Summit', 'elevationFt' => $summitFt];
        }
        return $zones;
    }

    /**
     * Fetch NOAA data for a point and assemble everything the result view needs.
     * Returns the result array or ['error' => code].
     */
    public function build(float $lat, float $lon, bool $precise = false, ?string $source = null, ?float $elevationM = null): array
    {
        $now = Carbon::now('UTC');
        $forecast = $this->gridForecast($lat, $lon, $now, $precise, $source, $elevationM);
        if (isset($forecast['error'])) {
            return $forecast;
        }
        ['props' => $props, 'gridId' => $gridId, 'gridX' => $gridX, 'gridY' => $gridY, 'gridProps' => $gridProps, 'timeZone' => $timeZone, 'series' => $series] = $forecast;

        $zone = $this->zoneFromSeries($series, $timeZone, $lat, $lon, $now);

        $city = $props['relativeLocation']['properties']['city'] ?? null;
        $state = $props['relativeLocation']['properties']['state'] ?? null;
        // GeoJSON order: [lon, lat]
        $cityCoords = $props['relativeLocation']['geometry']['coordinates'] ?? null;
        $hasCityCoords = is_array($cityCoords) && isset($cityCoords[0], $cityCoords[1]);

        $updated = isset($gridProps['updateTime']) ? Carbon::parse($gridProps['updateTime']) : null;

        return [
            // A shared or clicked point where no town is named: the resort it's near, or where it is.
            'place' => $city && $state ? "{$city}, {$state}" : self::spot($lat, $lon),
            // (Its name here isn't an address: links and the search box use the point.)
            'spot' => $city && $state ? null : sprintf('%.2f, %.2f', $lat, $lon),
            'city' => $city,
            'state' => $state,
            'timeZone' => $timeZone,
            // Map pins use NOAA's coordinates for the city, never the visitor's own.
            'pinLat' => $hasCityCoords ? round((float) $cityCoords[1], 6) : round($lat, 1),
            'pinLon' => $hasCityCoords ? round((float) $cityCoords[0], 6) : round($lon, 1),
            'hasCityCoords' => $hasCityCoords,
            'grid' => $forecast['grid'],
            'series' => $series,
            'seriesLong' => $forecast['seriesLong'],
            'hourlyExtras' => $this->weather->hourlyExtras($gridProps),
            'hourlyMore' => $this->weather->hourlyMore($gridProps),
            'snowHourlyIn' => array_map(fn ($mm) => $mm / WeatherService::MM_PER_INCH, $this->weather->snowfallHourly($gridProps['snowfallAmount']['values'] ?? [], $gridProps['snowfallAmount']['uom'] ?? null)),
            'elevationFt' => $forecast['elevationFt'],
            'updatedLabel' => $updated ? $updated->setTimezone($timeZone)->format('g:i A') : null,
            // Open-Meteo has no stations, and its daily forecast is reshaped into NOAA's periods.
            // In Japan, Canada and the Alps, their own weather agencies' stations (StationReadings).
            'observation' => $gridId ? $this->observation($gridId, $gridX, $gridY, $timeZone, $now)
                : StationReadings::near($lat, $lon, $forecast['elevationFt'] === null ? null : $forecast['elevationFt'] / 3.28084, $timeZone, $now),
            'conditions' => $this->weather->conditionsAt($gridProps, $now) + ['night' => $this->isNight($now->copy()->setTimezone($timeZone), $lat, $lon)],
            'snow' => $this->snowForecast($gridProps, $now, $timeZone, $lat, $lon),
            'outlook' => $gridId ? $this->outlook($gridId, $gridX, $gridY) : $this->weather->parseOutlook(['properties' => ['periods' => OpenMeteoForecast::fromToday($forecast['periods'] ?? [], $now->copy()->setTimezone($timeZone)->toDateString())]]),
            'source' => $forecast['source'],
            // Named on the page: NOAA in the US, Open-Meteo elsewhere, or its backup (MET Norway).
            'sourceName' => $forecast['sourceName'] ?? 'NOAA',
            'backup' => ($forecast['sourceName'] ?? null) === MetNorwayForecast::NAME,
        ] + $zone;
    }

    /**
     * Snowfall over the next 72 hours: totals, chart, and the biggest storm
     * starting in the next 48 hours (the "powder" headline). Null without data.
     */
    protected function snowForecast(array $gridProps, Carbon $now, string $timeZone, float $lat, float $lon): ?array
    {
        $buckets = $this->weather->snowfallBuckets(
            $gridProps['snowfallAmount']['values'] ?? [],
            $gridProps['snowfallAmount']['uom'] ?? null,
            $now,
            self::SNOW_HOURS
        );
        if (!$buckets) {
            return null;
        }

        $storms = $this->weather->storms($buckets);
        $powder = $this->weather->biggestStorm($storms, $now);
        if ($powder) {
            $local = $now->copy()->setTimezone($timeZone);
            $powder['byLabel'] = $this->weather->relativeTime($powder['end']->copy()->setTimezone($timeZone), $local);
            $powder['startLabel'] = $this->weather->relativeTime($powder['start']->copy()->setTimezone($timeZone), $local);
        }

        // Inches per hour over the same span, keyed by the hour's timestamp (for the hourly log).
        $first = $now->copy()->startOfHour()->timestamp;
        $hourly = [];
        foreach ($this->weather->snowfallHourly($gridProps['snowfallAmount']['values'] ?? [], $gridProps['snowfallAmount']['uom'] ?? null) as $t => $mm) {
            if ($t >= $first && $t < $first + self::SNOW_HOURS * 3600) {
                $hourly[$t] = $mm / WeatherService::MM_PER_INCH;
            }
        }

        return [
            'totals' => $this->weather->snowTotals($buckets),
            'storms' => $storms,
            'powder' => $powder,
            'chart' => (new SnowChart())->build($buckets, $timeZone, $lat, $lon),
            'hourly' => $hourly,
        ];
    }

    protected function outlook(string $gridId, int $gridX, int $gridY): array
    {
        $response = $this->noaa->forecast($gridId, $gridX, $gridY);
        return $response['ok'] ? $this->weather->parseOutlook($response['data']) : [];
    }

    /** Whether the sun's down at $at, a time in the place's own time zone. */
    protected function isNight(Carbon $at, float $lat, float $lon): bool
    {
        $sun = ForecastChart::sun($at, $lat, $lon);
        if (!is_int($sun['sunrise']) || !is_int($sun['sunset'])) {
            return $sun['sunrise'] === false;
        }
        return $at->timestamp < $sun['sunrise'] || $at->timestamp >= $sun['sunset'];
    }

    /**
     * Latest nearby station reading, if fresh enough to be a useful reality check.
     */
    protected function observation(string $gridId, int $gridX, int $gridY, string $timeZone, Carbon $now): ?array
    {
        $response = $this->noaa->latestObservation($gridId, $gridX, $gridY);
        if (!$response['ok']) {
            return null;
        }

        $observation = $this->weather->parseObservation($response['data']);
        if (!$observation || $now->timestamp - $observation['time']->timestamp > self::OBSERVATION_MAX_AGE_SECONDS) {
            return null;
        }

        $station = $response['data']['station'];
        return $observation + [
            'stationId' => $station['id'],
            'stationName' => $station['name'],
            'timeLabel' => $observation['time']->copy()->setTimezone($timeZone)->format('g:i A'),
            'tier' => $this->weather->snowmakingTier($observation['wetBulbC'])['tier'],
        ];
    }

    /**
     * WeatherService::snowAnswer() plus when its storm falls, in local time.
     */
    protected function snowAnswerFor(array $result): array
    {
        $answer = $this->weather->snowAnswer($result['snow'] ?? null, $result['outlook'] ?? []);
        $storm = $answer['storm'];
        $answer['when'] = $storm ? SnowBoard::when($storm['start'], $storm['end'], $result['timeZone'], Carbon::now('UTC')) : null;
        return $answer;
    }

    /**
     * Titles and description for the "Will it snow?" page's results.
     */
    public function snowPageTitle(array $result): string
    {
        $preposition = empty($result['resort']) && empty($result['spot']) ? 'in' : 'at';
        return "Will It Snow {$preposition} {$result['place']}? Snow Forecast | Can They Make Snow?";
    }

    public function snowMetaTitle(array $result): string
    {
        $preposition = empty($result['resort']) && empty($result['spot']) ? 'in' : 'at';
        return strtoupper($result['snowAnswer']['answer']) . ": will it snow {$preposition} {$result['place']}?";
    }

    public function snowMetaDescription(array $result): string
    {
        $src = $result['sourceName'] ?? 'NOAA';
        $snow = $result['snowAnswer'];
        if ($snow['answer'] === 'yes') {
            $amount = Units::snow($snow['totalIn'], 'f') . ' (' . Units::snow($snow['totalIn'], 'c') . ')';
            return ucfirst($result['place']) . ": {$amount} of new snow in {$src}'s forecast for the next 72 hours." . ($snow['when'] ? " Heaviest: {$snow['when']}." : '');
        }
        if ($snow['answer'] === 'maybe') {
            return !empty($result['backup'])
                ? ucfirst($result['place']) . ": snow is possible {$snow['day']} in {$src}'s forecast, which gives no amounts."
                : ucfirst($result['place']) . ": no measurable snow in the next 3 days, but snow is possible {$snow['day']} in {$src}'s 7-day forecast.";
        }
        return ucfirst($result['place']) . ": no snow in {$src}'s 7-day forecast.";
    }

    /**
     * Search-result title for a resort page: stable, so it doesn't flip
     * between YES and NO, and says what the page offers.
     */
    public function pageTitle(array $result): string
    {
        if (empty($result['resort'])) {
            return $this->metaTitle($result);
        }
        $r = $result['resort'];
        // Searchers name NOAA; Canadian resorts use Open-Meteo, so they keep the plain title.
        $noaa = ($result['source'] ?? 'noaa') === 'openmeteo' ? '' : 'NOAA ';
        $where = Resort::stateLabel($r['state']);
        return "{$r['name']} {$noaa}Snow Forecast & Snow Report, {$where} | Can They Make Snow?";
    }

    /**
     * Plain text gives both units, the one used there first: $two(fn ($u) => Units::temp($c, $u))
     * is "28°F (−2°C)" in the US and "−2°C (28°F)" everywhere else.
     */
    protected static function bothUnits(array $result): \Closure
    {
        $us = !empty($result['resort']['state']) ? Resort::countryOf($result['resort']['state']) === 'US' : ($result['source'] ?? 'noaa') === 'noaa';
        return fn (callable $in) => $us ? $in('f') . ' (' . $in('c') . ')' : $in('c') . ' (' . $in('f') . ')';
    }

    public function metaTitle(array $result): string
    {
        // A resort that makes no snow at all: that's the answer, whatever the weather.
        if (!empty($result['resort']['slug']) && (SnowmakingFacts::forSlug($result['resort']['slug'])['none'] ?? false)) {
            return "NO: {$result['place']} has no snowmaking (natural snow only)";
        }
        $answer = $result['answer']['snow'] ? 'YES' : 'NO';
        $preposition = empty($result['resort']) && empty($result['spot']) ? 'in' : 'at';
        return "{$answer}: can they make snow {$preposition} {$result['place']}?";
    }
    public function metaDescription(array $result): string
    {
        if (!empty($result['resort'])) {
            return $this->resortMetaDescription($result);
        }
        $two = self::bothUnits($result);
        $temp = fn (float $c) => $two(fn ($u) => $u === 'f' ? round($this->weather->toFahrenheit($c)) . '°F' : round($c, 1) . '°C');
        $zones = $result['zones'] ?? [];
        if (count($zones) > 1) {
            $answer = $result['answer'];
            $where = self::whereText($answer['where']);
            $lead = $answer['snow'] ? "Snowmaking possible {$where} of {$result['place']}" : "Too warm to make snow at {$result['place']}";
            $parts = array_map(fn ($z) => strtolower($z['label']) . ' ' . $temp($z['now']['wetBulbC']), $zones);
            return "{$lead}: " . implode(', ', $parts) . ' wet-bulb. ' . $this->weather->nextWindow($zones, $answer)['text'];
        }
        return ucfirst($result['place']) . ": {$temp($result['now']['wetBulbC'])} wet-bulb. {$result['now']['label']}. {$result['windows']['text']}";
    }

    /**
     * Resort pages lead with what the page offers, in the words people
     * search for (snow report, forecast, conditions), so the snippet
     * reads well whatever the weather; Google cuts it at about 155
     * characters. The next 48 hours follow, for anyone who reads on.
     */
    protected function resortMetaDescription(array $result): string
    {
        $src = $result['sourceName'] ?? 'NOAA';
        $r = $result['resort'];
        $snow = $result['snow']['totals'][48] ?? null;
        $hours = $this->weather->snowmakingStats($result['zones'] ?? ['here' => $result])['hours'];
        $parts = [];
        if ($snow !== null) {
            $parts[] = (round($snow, 1) >= 0.1 ? self::bothUnits($result)(fn ($u) => Units::snow($snow, $u)) : 'no') . ' new snow';
        }
        $none = SnowmakingFacts::forSlug($r['slug'] ?? null)['none'] ?? false;
        $parts[] = $none ? 'no snowmaking here (natural snow only)' : ($hours ? "{$hours} " . ($hours === 1 ? 'hour' : 'hours') . ' of snowmaking weather' : 'too warm to make snow');
        return "{$r['name']}, " . Resort::stateLabel($r['state']) . " snow report, forecast and conditions: " . (count($result['zones'] ?? []) > 1 ? 'base and summit ' : '') . "temperatures, snowmaking hours, new snow and a 7-day outlook, live from {$src}. "
            . 'Next 48 hours: ' . implode(', ', $parts) . '.';
    }

    /**
     * Each product covering a resort, for the "your pass" line: product id =>
     * ['name', 'days', 'blackouts' (dates still to come, "Dec 26–30, Jan
     * 16–17"), 'hadBlackouts', 'unstated', 'notes'].
     */
    public static function passAccess(array $passes): array
    {
        $out = [];
        foreach ($passes as $entry) {
            foreach ($entry['products'] as $p) {
                $a = $p['access'];
                $out[$p['product']['id']] = [
                    'name' => $p['product']['name'],
                    'days' => $a['daysLabel'],
                    'blackouts' => implode(', ', array_column($a['upcoming'], 'label')),
                    // Blackout ranges still to come, for marking days in "Should I go?", and the weekdays
                    // a midweek pass leaves out (marked with a third value: not valid, rather than blacked
                    // out), as far ahead as the forecast goes.
                    'ranges' => array_merge(
                        array_values(array_filter($a['blackouts'] ?? [], fn ($r) => $r[1] >= Passes::today())),
                        array_map(fn ($d) => [$d, $d, 1], Passes::offDates($a, Passes::today(), Carbon::parse(Passes::today())->addDays(21)->toDateString()))
                    ),
                    'hadBlackouts' => $a['hadBlackouts'],
                    'unstated' => $a['unstated'],
                    'notes' => implode(' ', array_filter([$a['restrictions'] ?? null, !empty($a['reservations']) ? 'Reservations needed.' : null])),
                    // The season strip for the line (site.js draws it).
                    'strip' => $a['blackouts'] && ($season = Passes::current()) ? Passes::strip($a['blackouts'], $season, Passes::today()) : null,
                ];
            }
        }
        return $out;
    }

    /**
     * Plain-text questions and answers for a resort page, each answer one
     * self-contained, dated statement, so search engines and AI assistants
     * can quote it as is. Shown on the page and as FAQPage data. Empty for
     * a result that isn't a resort.
     *
     * @return array<int, array{q: string, a: string}>
     */
    public function resortFaq(array $result, ?Carbon $now = null): array
    {
        $src = $result['sourceName'] ?? 'NOAA';
        if (empty($result['resort'])) {
            return [];
        }
        $name = ResortAnswers::name($result['resort']['name'], $result['resort']['state'] ?? null);
        $now = ($now ?? Carbon::now())->copy()->setTimezone($result['timeZone'] ?? 'America/New_York');
        $asOf = 'As of ' . $now->format('g:i A T') . ' on ' . $now->format('M j, Y');
        $two = self::bothUnits($result);
        $temp = fn (float $c) => $two(fn ($u) => Units::temp($c, $u));
        $snowText = fn (float $in) => $two(fn ($u) => Units::snow($in, $u));
        $height = fn (float $ft) => rtrim(str_replace(' (', ', ', $two(fn ($u) => $u === 'f' ? number_format($ft) . ' ft' : number_format($ft / 3.28084) . ' m')), ')');
        $zones = $result['zones'] ?? ['here' => $result + ['label' => 'Mountain']];
        $answer = $result['answer'];

        $readings = [];
        foreach ($zones as $zone) {
            $readings[] = $temp($zone['now']['wetBulbC']) . ' wet-bulb at the ' . strtolower($zone['label'])
                . (!empty($zone['elevationFt']) ? ' (' . $height($zone['elevationFt']) . ')' : '');
        }
        $readings = implode(' and ', $readings);
        $threshold = $temp(WeatherService::SNOWMAKING_THRESHOLD_C);
        // A resort that makes no snow at all leads with that; the weather follows.
        $noSnowmaking = SnowmakingFacts::forSlug($result['resort']['slug'] ?? null)['none'] ?? false;
        $faq = [[
            'q' => "Can {$name} make snow right now?",
            'a' => $noSnowmaking
                ? "No. {$name} has no snowmaking; it relies on natural snow. {$asOf}, it " . ($answer['snow'] ? 'is cold enough for snow guns ' . self::whereText(array_map(fn ($k) => $k === 'here' ? 'base' : $k, $answer['where'])) : 'is too warm for snow guns there anyway') . ": {$readings}."
                : ($answer['snow']
                ? "Yes. {$asOf}, it's cold enough to make snow " . self::whereText(array_map(fn ($k) => $k === 'here' ? 'base' : $k, $answer['where'])) . ": {$readings}. Snow guns can run below {$threshold} wet-bulb."
                : "No. {$asOf}, it's too warm to make snow: {$readings}. Snow guns need a wet-bulb temperature below {$threshold}."),
        ]];

        $stats = $this->weather->snowmakingStats($zones);
        // The hours above are the base's or the summit's; the window is the one that comes first.
        $window = $this->weather->nextWindow($zones, $answer)['text'];
        $next = [
            'q' => "When can {$name} make snow next?",
            'a' => ($stats['hours']
                ? "{$src}'s hourly forecast has {$stats['hours']} " . ($stats['hours'] === 1 ? 'hour' : 'hours') . " of snowmaking weather at {$name} in the next 48 hours"
                    . ($stats['greatHours'] ? ($stats['greatHours'] === $stats['hours'] ? ($stats['hours'] === 1 ? ', a great one,' : ', all of them great,') : ", including {$stats['greatHours']} great " . ($stats['greatHours'] === 1 ? 'hour' : 'hours')) . ' with a wet-bulb below ' . $temp(-4.0) : '') . '. '
                : "{$src}'s hourly forecast has no snowmaking weather at {$name} in the next 48 hours. ")
                . ($stats['hours'] && $window ? $window . ' ' : '') . "({$asOf}.)",
        ];
        // Is it open, its hours, its season, nights, the way there and its size, where we hold them (ResortAnswers).
        $known = isset($result['resort']['seasonFacts']) ? ResortAnswers::all($name, $result['resort']['slug'], $result['resort']['seasonFacts'], self::sizeWords($result['resort'], $two)) : [];
        $add = function (string ...$keys) use (&$faq, $known, $result) {
            foreach ($keys as $key) {
                if (isset($known[$key])) {
                    // On to the list it belongs to.
                    $list = ['open' => ['open-now', 'Every resort open now in {place}'], 'night' => ['night-skiing', 'More night skiing in {place}'], 'transport' => ['ski-by-train', 'More resorts by train or bus in {place}'],
                        'overnight' => ['overnight-parking', 'Every resort that lets you sleep in the lot'], 'uphill' => ['uphill-skiing', 'Uphill rules at other resorts']][$key] ?? null;
                    $faq[] = $known[$key] + ['more' => $list && !str_starts_with($known[$key]['a'], 'No. We found') ? ResortLists::link($list[0], $result['resort']['state'] ?? null, $list[1]) : null];
                }
            }
        };
        $add('open', 'hours');
        // Not a question for a resort with no snow guns.
        if (!$noSnowmaking) {
            $faq[] = $next;
        }

        $totals = $result['snow']['totals'] ?? null;
        if ($totals) {
            $storm = $result['snow']['powder'] ?? null;
            $parts = [];
            foreach ([24, 48, 72] as $hours) {
                if (isset($totals[$hours])) {
                    $parts[] = $snowText((float) $totals[$hours]) . " in {$hours} hours";
                }
            }
            $faq[] = [
                'q' => "How much new snow is {$name} getting?",
                'a' => (round(max(array_map('floatval', $totals)), 1) >= 0.1
                    ? "{$src} forecasts " . implode(', ', $parts) . " at {$name}'s base."
                        . ($storm && $storm['totalIn'] >= 1 ? ' The biggest storm brings ' . $snowText((float) $storm['totalIn']) . ", starting {$storm['startLabel']}." : '')
                    : "{$src} forecasts no measurable new snow at {$name} in the next 72 hours.")
                    . " ({$asOf}.)",
            ];
        }

        $add('season', 'night');
        if (!empty($result['resort']['slug']) && ($facts = SnowmakingFacts::sentence($result['resort']['slug'], $name))) {
            $faq[] = ['q' => "Does {$name} have snowmaking?", 'a' => $facts];
        }
        if (!empty($result['resort']['slug']) && ($passes = Passes::sentence($result['resort']['slug'], $name, $now, $result['resort']['state'] ?? null))) {
            // In the US and Canada, the question people search for, unless it's only on a regional pass.
            $on = array_column(array_column(Passes::forResort($result['resort']['slug'], $now), 'pass'), 'id');
            $faq[] = ['q' => in_array($result['resort']['country'] ?? 'US', ['US', 'CA'], true) && (!$on || array_intersect($on, Passes::ORDER)) ? "Is {$name} on the Epic, Ikon, Indy or Mountain Collective pass?" : "Which season passes include {$name}?", 'a' => $passes];
        }
        $add('transport', 'overnight', 'uphill', 'size');
        return $faq;
    }

    /** A resort's size in words, for ResortAnswers::size(): the figures its sidebar shows. $two: bothUnits(). */
    protected static function sizeWords(array $r, \Closure $two): array
    {
        $p = $r['profile'] ?? null;
        $height = fn (?float $ft) => $ft === null ? null : $two(fn ($u) => Units::height($ft, $u));
        [$base, $summit] = [$r['baseFt'] ?? null, $r['summitFt'] ?? null];
        $miles = $p['trails']['miles'] ?? null;
        return [
            'vertical' => $base && $summit && $summit > $base ? $height($summit - $base) : null,
            'base' => $height($base),
            'summit' => $height($summit),
            'lifts' => $p['lifts']['total'] ?? null,
            // (Alpine runs are mapped in pieces, so their number says nothing: the length does.)
            'trails' => !empty($p['trails']) && empty($p['trails']['byLength']) ? $p['trails']['total'] : null,
            'miles' => $miles,
            'runs' => $miles ? $two(fn ($u) => Units::length((float) $miles, $u)) : null,
        ];
    }

    /**
     * "at the base", "at the summit", "at the base and summit" for zone keys.
     */
    public static function whereText(array $where): string
    {
        $names = array_map(fn ($k) => $k === 'base' ? 'base' : 'summit', $where);
        return $names ? 'at the ' . implode(' and ', $names) : '';
    }
    /**
     * Geocode a free-text address via Google Maps.
     * Returns ['lat' => float, 'lon' => float] or ['error' => code].
     */
    /** "Banff, AB" from a Google geocoding result (locality and province or state), or null. */
    /** "a spot near Ischgl" (within 25 miles of a resort), or "the spot at 48.14, 11.58". */
    protected static function spot(float $lat, float $lon): string
    {
        $near = Resort::isEnabled()->whereBetween('lat', [$lat - 0.4, $lat + 0.4])->whereBetween('lon', [$lon - 0.7, $lon + 0.7])->get(['name', 'lat', 'lon'])
            ->sortBy(fn ($r) => AreaAlerts::distanceMi($lat, $lon, (float) $r->lat, (float) $r->lon))->first();
        return $near && AreaAlerts::distanceMi($lat, $lon, (float) $near->lat, (float) $near->lon) <= 25
            ? "a spot near {$near->name}" : 'the spot at ' . sprintf('%.2f, %.2f', $lat, $lon);
    }

    protected function placeLabel(array $result): ?string
    {
        $city = $region = $country = $nation = null;
        foreach ($result['address_components'] ?? [] as $component) {
            $types = $component['types'] ?? [];
            if (in_array('country', $types, true)) {
                $country = $component['short_name'] ?? null;
                $nation = $component['long_name'] ?? null;
            }
            if (!$city && (in_array('locality', $types, true) || in_array('postal_town', $types, true))) {
                $city = $component['long_name'] ?? null;
            }
            if (in_array('administrative_area_level_1', $types, true)) {
                $region = $component['short_name'] ?? null;
            }
        }
        // Some cities aren't a "locality" to Google (Turin is a municipality, Tokyo a prefecture), nor is a place like the Dolomites.
        $first = $result['address_components'][0] ?? [];
        $city ??= array_intersect(['country', 'postal_code', 'plus_code', 'street_number', 'route'], $first['types'] ?? []) ? null : ($first['long_name'] ?? null);
        // Europe's towns by country, as travellers know them: "Munich, Germany", not "Munich, BY".
        $region = in_array($country, ['AT', 'CH', 'FR', 'IT', 'DE', 'LI'], true) || !$region || $region === $city ? $nation ?? $region : $region;
        return $city && $region ? "{$city}, {$region}" : null;
    }

    public function geocode(string $address): array
    {
        $cacheKey = 'geocode:' . md5(strtolower($address));
        if ($cached = Cache::get($cacheKey)) {
            return $cached;
        }

        $apiKey = config('services.google_maps.server_key');

        if (!$apiKey) {
            return ['error' => 'not_configured'];
        }
        if (!Throttle::attempt('geocode') || !Throttle::attemptLong('geocode')) {
            return ['error' => 'rate_limited'];
        }

        try {
            $response = Http::connectTimeout(self::HTTP_CONNECT_TIMEOUT)
                ->timeout(self::HTTP_TIMEOUT)
                ->get('https://maps.googleapis.com/maps/api/geocode/json', [
                    'address' => $address,
                    'key' => $apiKey,
                ]);
        } catch (\Throwable $e) {
            Log::warning('Geocode network error', ['address' => substr(sha1($address), 0, 10), 'error' => get_class($e)]); // its message holds the address and our key
            return ['error' => 'geocode_unreachable'];
        }

        if (!$response->successful()) {
            Log::warning('Geocode HTTP error', ['address' => substr(sha1($address), 0, 10), 'status' => $response->status()]);
            return ['error' => 'geocode_unavailable'];
        }

        $jsonData = $response->json();
        $gStatus = $jsonData['status'] ?? null;

        if ($gStatus === 'OK' && !empty($jsonData['results'])) {
            $first = $jsonData['results'][0];
            $country = null;
            foreach ($first['address_components'] ?? [] as $component) {
                if (in_array('country', $component['types'] ?? [], true)) {
                    $country = $component['short_name'] ?? null;
                }
            }
            $at = $first['geometry']['location'];
            $geocoded = $country && !$this->weather->isNoaaCountry($country) && !self::openMeteoPlace($country, (float) $at['lat'], (float) $at['lng'])
                ? ['error' => 'outside_us']
                : ['lat' => (float) $first['geometry']['location']['lat'], 'lon' => (float) $first['geometry']['location']['lng'], 'country' => $country ?: 'US', 'label' => $this->placeLabel($first)];
            Cache::put($cacheKey, $geocoded, self::CACHE_TTL_GEOCODE);
            return $geocoded;
        }

        Log::warning('Geocode non-OK', [
            'address' => substr(sha1($address), 0, 10),
            'google_status' => $gStatus,
            'google_error' => $jsonData['error_message'] ?? null,
        ]);

        switch ($gStatus) {
            case 'ZERO_RESULTS':
                // Cached so repeated nonsense queries don't each cost a geocode call.
                Cache::put($cacheKey, ['error' => 'not_found'], self::CACHE_TTL_GEOCODE);
                return ['error' => 'not_found'];
            case 'OVER_QUERY_LIMIT':
                return ['error' => 'over_limit'];
            default:
                return ['error' => 'geocode_unavailable'];
        }
    }
}
