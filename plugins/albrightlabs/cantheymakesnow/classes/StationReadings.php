<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * What the nearest official weather station reads now, in Japan, Canada and the Alps: temperature and
 * humidity (so the wet-bulb is measured, not forecast), wind, and snow on the ground. The US
 * has NOAA's stations (NoaaClient::latestObservation). ctms:refresh-stations saves each
 * country's stations every half hour, in one request (and the station lists once a day).
 *
 * - Japan: the Japan Meteorological Agency's AMeDAS network (Public Data License 1.0, credit
 *   with a link; every resort has a station within 25 km).
 * - Canada: Environment and Climate Change Canada's and its partners' stations through MSC
 *   GeoMet (Data Services End-use Licence, credit with a link).
 * - Austria: GeoSphere Austria's TAWES stations (CC BY 4.0; 240 requests an hour allowed).
 * - Switzerland: MeteoSwiss's automatic stations (CC BY 4.0, "Source: MeteoSwiss"); no snow
 *   depth in the file of current values.
 *   Both serve any place near enough in the Alps, whichever side of the border it's on.
 * - Australia's bureau refuses automated reads and New Zealand publishes no suitable feed. France's and Italy's
 *   need an account or come region by region.
 *
 * A station only counts within MAX_KM and MAX_HEIGHT_M of the place: a valley town says
 * little about a base a kilometre above it.
 */
class StationReadings
{
    const MAX_KM = ['JP' => 25, 'CA' => 40, 'AT' => 25, 'CH' => 25];
    const MAX_HEIGHT_M = 400;
    const MAX_AGE_SECONDS = 7200;
    const KEEP_SECONDS = 10800;

    const JMA = 'https://www.jma.go.jp/bosai/amedas/';
    const GEOMET = 'https://api.weather.gc.ca/collections/swob-realtime/items';
    const GEOSPHERE = 'https://dataset.api.hub.geosphere.at/v1/station/current/tawes-v1-10min';
    const METEOSWISS = 'https://data.geo.admin.ch/';

    const CREDITS = [
        'JP' => ['name' => 'Japan Meteorological Agency', 'url' => 'https://www.jma.go.jp/bosai/amedas/'],
        'CA' => ['name' => 'Environment and Climate Change Canada', 'url' => 'https://eccc-msc.github.io/open-data/en/licence/'],
        'AT' => ['name' => 'GeoSphere Austria (CC BY 4.0)', 'url' => 'https://data.hub.geosphere.at/dataset/tawes-v1-10min'],
        'CH' => ['name' => 'MeteoSwiss (CC BY 4.0)', 'url' => 'https://opendatadocs.meteoswiss.ch/'],
    ];

    /** Fetch and save a country's stations; returns how many. Throws when the agency can't be read. */
    public static function refresh(string $country): int
    {
        $stations = match ($country) {
            'JP' => self::japan(),
            'CA' => self::canada(),
            'AT' => self::austria(),
            'CH' => self::switzerland(),
        };
        if (!$stations) {
            throw new \RuntimeException("No stations from {$country}");
        }
        OpenMeteoBudget::store()->put('stations:' . $country, $stations, self::KEEP_SECONDS);
        return count($stations);
    }

    protected static function get(string $url, array $query = []): \Illuminate\Http\Client\Response
    {
        $response = Http::withHeaders(['User-Agent' => NoaaClient::USER_AGENT])->connectTimeout(5)->timeout(30)->get($url, $query ?: null);
        if (!$response->successful()) {
            throw new \RuntimeException("HTTP {$response->status()} from " . parse_url($url, PHP_URL_HOST));
        }
        return $response;
    }

    protected static function japan(): array
    {
        $at = Carbon::parse(trim(self::get(self::JMA . 'data/latest_time.txt')->body()));
        $table = OpenMeteoBudget::store()->remember('stations:JP:table', 86400, fn () => self::get(self::JMA . 'const/amedastable.json')->json());
        $map = fn (Carbon $t) => (array) self::get(self::JMA . 'data/map/' . $t->format('YmdHis') . '.json')->json();
        $local = $at->copy()->setTimezone('Asia/Tokyo');
        $latest = $map($local);
        // Snow on the ground is only in the maps on the hour.
        if ($local->minute !== 0) {
            foreach ($map($local->copy()->startOfHour()) as $id => $r) {
                if (isset($latest[$id], $r['snow'])) {
                    $latest[$id]['snow'] = $r['snow'];
                }
            }
        }
        return self::parseJapan((array) $table, $latest, $at);
    }

    protected static function canada(): array
    {
        $now = Carbon::now('UTC');
        return self::parseCanada((array) self::get(self::GEOMET, [
            'f' => 'json', 'lang' => 'en', 'limit' => 10000,
            'datetime' => $now->copy()->subMinutes(80)->format('Y-m-d\TH:i:00\Z') . '/' . $now->format('Y-m-d\TH:i:00\Z'),
            '_is-minutely_obs-value' => 'false',
            'properties' => 'stn_nam-value,date_tm-value,air_temp,rel_hum,avg_wnd_spd_10m_pst10mts,avg_wnd_spd_10m_pst2mts,snw_dpth,avg_snw_dpth_pst5mts',
        ])->json());
    }

    protected static function austria(): array
    {
        // Every station has to be named in the request.
        $table = OpenMeteoBudget::store()->remember('stations:AT:table', 86400, fn () => array_values(array_filter(
            (array) self::get(self::GEOSPHERE . '/metadata')->json('stations'), fn ($s) => !empty($s['is_active']) && preg_match('/^\d+$/', (string) ($s['id'] ?? '')))));
        return self::parseAustria($table, (array) self::get(self::GEOSPHERE, ['parameters' => 'TL,RF,FF,SCHNEE', 'station_ids' => implode(',', array_column($table, 'id'))])->json());
    }

    protected static function switzerland(): array
    {
        $table = OpenMeteoBudget::store()->remember('stations:CH:table', 86400,
            fn () => mb_convert_encoding(self::get(self::METEOSWISS . 'ch.meteoschweiz.ogd-smn/ogd-smn_meta_stations.csv')->body(), 'UTF-8', 'ISO-8859-1'));
        return self::parseSwitzerland($table, self::get(self::METEOSWISS . 'ch.meteoschweiz.messwerte-aktuell/VQHA80.csv')->body());
    }

    /** TAWES: the station list, and each station's newest temperature with humidity (the response has a few times for all). */
    public static function parseAustria(array $table, array $json): array
    {
        $table = array_column($table, null, 'id');
        $times = array_map(fn ($t) => (int) strtotime((string) $t), $json['timestamps'] ?? []);
        $out = [];
        foreach ($json['features'] ?? [] as $f) {
            $s = $table[$f['properties']['station'] ?? ''] ?? null;
            if (!$s) {
                continue;
            }
            $data = fn (string $key) => (array) ($f['properties']['parameters'][$key]['data'] ?? []);
            [$c, $rh, $wind, $snow] = [$data('TL'), $data('RF'), $data('FF'), $data('SCHNEE')];
            for ($i = count($times) - 1; $i >= 0; $i--) {
                if ((isset($c[$i]) && isset($rh[$i])) || isset($snow[$i])) {
                    $out[] = self::station(self::title((string) $s['name']), (float) $s['lat'], (float) $s['lon'], (float) $s['altitude'], $times[$i],
                        $c[$i] ?? null, $rh[$i] ?? null, isset($wind[$i]) ? $wind[$i] * 3.6 : null, $snow[$i] ?? null);
                    break;
                }
            }
        }
        return array_values(array_filter($out));
    }

    /** SwissMetNet: the station list and the newest value of everything, both separated by semicolons; "-" is no reading. */
    public static function parseSwitzerland(string $table, string $values): array
    {
        $rows = function (string $csv) {
            $lines = preg_split('/\R/', trim($csv));
            $head = str_getcsv((string) array_shift($lines), ';', '"', '');
            return array_filter(array_map(function ($line) use ($head) {
                $row = str_getcsv($line, ';', '"', '');
                return count($row) === count($head) ? array_combine($head, $row) : null;
            }, $lines));
        };
        $stations = array_column($rows($table), null, 'station_abbr');
        $out = [];
        foreach ($rows($values) as $r) {
            $s = $stations[$r['Station/Location'] ?? ''] ?? null;
            $at = Carbon::createFromFormat('!YmdHi', preg_match('/^\d{12}$/', $r['Date'] ?? '') ? $r['Date'] : '197001010000', 'UTC');
            if ($s && is_numeric($s['station_height_masl'] ?? null)) {
                $out[] = self::station((string) $s['station_name'], (float) $s['station_coordinates_wgs84_lat'], (float) $s['station_coordinates_wgs84_lon'],
                    (float) $s['station_height_masl'], $at->timestamp, $r['tre200s0'] ?? null, $r['ure200s0'] ?? null, $r['fu3010z0'] ?? null, null);
            }
        }
        return array_values(array_filter($out));
    }

    /** AMeDAS: the station table and the latest map of readings ([value, quality], 0 being normal). */
    public static function parseJapan(array $table, array $map, Carbon $at): array
    {
        $out = [];
        foreach ($map as $id => $r) {
            $s = $table[$id] ?? null;
            if (!$s || !isset($s['lat'][1], $s['lon'][1])) {
                continue;
            }
            $value = fn (string $key) => isset($r[$key][0]) && ($r[$key][1] ?? null) === 0 ? (float) $r[$key][0] : null;
            $wind = $value('wind');
            $out[] = self::station((string) ($s['enName'] ?? ''), $s['lat'][0] + $s['lat'][1] / 60, $s['lon'][0] + $s['lon'][1] / 60, (float) ($s['alt'] ?? 0),
                $at->timestamp, $value('temp'), $value('humidity'), $wind === null ? null : $wind * 3.6, $value('snow'));
        }
        return array_values(array_filter($out));
    }

    /** GeoMet's surface observations: each station's newest reading of each kind. */
    public static function parseCanada(array $json): array
    {
        $latest = [];
        foreach ($json['features'] ?? [] as $f) {
            $c = $f['geometry']['coordinates'] ?? [];
            $p = $f['properties'] ?? [];
            $at = strtotime((string) ($p['date_tm-value'] ?? ''));
            if (count($c) < 2 || !$at) {
                continue;
            }
            $number = fn (string ...$keys) => collect($keys)->map(fn ($k) => $p[$k] ?? null)->first(fn ($v) => is_numeric($v));
            $s = &$latest[round($c[1], 3) . ',' . round($c[0], 3)];
            $s ??= ['name' => self::title((string) ($p['stn_nam-value'] ?? '')), 'lat' => $c[1], 'lon' => $c[0], 'm' => $c[2] ?? 0, 'at' => 0, 'c' => null, 'rh' => null, 'kmh' => null, 'snowAt' => 0, 'snow' => null];
            if (is_numeric($p['air_temp'] ?? null) && is_numeric($p['rel_hum'] ?? null) && $at > $s['at']) {
                [$s['at'], $s['c'], $s['rh'], $s['kmh']] = [$at, $p['air_temp'], $p['rel_hum'], $number('avg_wnd_spd_10m_pst10mts', 'avg_wnd_spd_10m_pst2mts')];
            }
            $snow = $number('snw_dpth', 'avg_snw_dpth_pst5mts');
            if ($snow !== null && $at > $s['snowAt']) {
                [$s['snowAt'], $s['snow']] = [$at, $snow];
            }
            unset($s);
        }
        return array_values(array_filter(array_map(
            fn ($s) => self::station($s['name'], $s['lat'], $s['lon'], (float) $s['m'], $s['at'] ?: $s['snowAt'], $s['c'], $s['rh'], $s['kmh'], $s['snow']),
            $latest
        )));
    }

    /** "PEMBERTON AIRPORT (WINDS)" → "Pemberton Airport". */
    protected static function title(string $name): string
    {
        $name = preg_replace('/\.(?=\p{L})/u', '. ', trim(preg_replace('/\s*\([^)]*\)/', '', $name))); // "ST.ANTON"
        return $name === mb_strtoupper($name) ? mb_convert_case(mb_strtolower($name), MB_CASE_TITLE) : $name;
    }

    /** One station, with impossible values dropped; null when nothing's left to show. */
    protected static function station(string $name, float $lat, float $lon, float $m, int $at, $c, $rh, $kmh, $snowCm): ?array
    {
        $in = fn ($v, $lo, $hi) => is_numeric($v) && $v >= $lo && $v <= $hi ? round((float) $v, 1) : null;
        [$c, $rh, $kmh, $snowCm] = [$in($c, -60, 50), $in($rh, 1, 100), $in($kmh, 0, 300), $in($snowCm, 0, 1200)];
        if ($name === '' || (($c === null || $rh === null) && $snowCm === null)) {
            return null;
        }
        return ['name' => mb_substr(strip_tags($name), 0, 60), 'lat' => round($lat, 4), 'lon' => round($lon, 4), 'm' => round($m), 'at' => $at,
            'c' => $rh === null ? null : $c, 'rh' => $c === null ? null : $rh, 'kmh' => $kmh, 'snow' => $snowCm];
    }

    /**
     * The nearest reading to a place, shaped like SnowReport::observation(), plus 'heightFt',
     * 'credit' and 'snow' (snow on the ground at the nearest station that measures it: ['in',
     * 'stationName', 'heightFt'], or null). Null when no station is near enough or recent.
     */
    public static function near(float $lat, float $lon, ?float $elevationM, string $timeZone, Carbon $now): ?array
    {
        $countries = SnowReport::inJapanBox($lat, $lon) ? ['JP'] : (SnowReport::inEuropeBox($lat, $lon) ? ['AT', 'CH'] : ['CA']);
        $best = null;
        foreach ($countries as $country) {
            $stations = OpenMeteoBudget::store()->get('stations:' . $country);
            $found = is_array($stations) ? self::pick($stations, $country, $lat, $lon, $elevationM, $timeZone, $now) : null;
            // Beside a border, the nearer of the two; a reading before snow on the ground alone.
            if ($found && (!$best || [!isset($found['tempC']), $found['km']] < [!isset($best['tempC']), $best['km']])) {
                $best = $found;
            }
        }
        return $best;
    }

    public static function pick(array $stations, string $country, float $lat, float $lon, ?float $elevationM, string $timeZone, Carbon $now): ?array
    {
        $reading = $snow = null;
        $limit = self::MAX_KM[$country];
        foreach ($stations as $s) {
            // A quick box first: this runs on every page view.
            if (abs($s['lat'] - $lat) > $limit / 110 || $now->timestamp - $s['at'] > self::MAX_AGE_SECONDS
                || ($elevationM !== null && abs($s['m'] - $elevationM) > self::MAX_HEIGHT_M)) {
                continue;
            }
            $km = AreaAlerts::distanceMi($lat, $lon, $s['lat'], $s['lon']) * 1.609344;
            if ($km > $limit) {
                continue;
            }
            if ($s['c'] !== null && (!$reading || $km < $reading['km'])) {
                $reading = ['km' => $km] + $s;
            }
            if ($s['snow'] !== null && (!$snow || $km < $snow['km'])) {
                $snow = ['km' => $km] + $s;
            }
        }
        if (!$reading && !$snow) {
            return null;
        }
        $feet = fn (array $s) => (int) round($s['m'] * 3.28084);
        $out = ['credit' => self::CREDITS[$country], 'km' => ($reading ?? $snow)['km'], 'snow' => $snow ? ['in' => $snow['snow'] / 2.54, 'stationName' => $snow['name'], 'heightFt' => $feet($snow)] : null];
        if ($reading) {
            $weather = new WeatherService();
            $wetBulb = $weather->calculateWetBulb($reading['c'], $reading['rh'], $reading['m']);
            $time = Carbon::createFromTimestampUTC($reading['at']);
            $out += [
                'time' => $time, 'timeLabel' => $time->copy()->setTimezone($timeZone)->format('g:i A'),
                'stationId' => null, 'stationName' => $reading['name'], 'heightFt' => $feet($reading), 'text' => null,
                'tempC' => $reading['c'], 'rh' => $reading['rh'], 'wetBulbC' => $wetBulb, 'tier' => $weather->snowmakingTier($wetBulb)['tier'],
                'windMph' => $reading['kmh'] === null ? null : $reading['kmh'] / 1.609344,
            ];
        }
        return $out;
    }
}
