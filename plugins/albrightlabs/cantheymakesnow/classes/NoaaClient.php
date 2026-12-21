<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Thin, cached client for api.weather.gov.
 *
 * Every method returns ['ok' => bool, 'error' => null|'not_found'|'unavailable', 'data' => ?array].
 * NOAA answers 404 for points outside its coverage, which callers surface
 * as "outside the US" rather than as an outage.
 *
 * When NOAA is slow or down, the last answer is used for up to STALE_SECONDS
 * past its normal life. A failing URL is left alone for RETRY_SECONDS, and
 * after one timeout the rest of that page's requests are skipped, so an
 * outage costs one short wait. The scheduled jobs pass $staleOk = false:
 * they always try NOAA, and store and email only current forecasts.
 *
 * Forecasts (gridpoints and the 12-hour periods) are revalidated rather than
 * downloaded again: NOAA updates a grid only a few times a day, so once an
 * entry is past its TTL we ask with If-Modified-Since and a 304 (no body)
 * keeps the copy we have. That makes checking every resort every hour cheap.
 */
class NoaaClient
{
    const BASE_URL = 'https://api.weather.gov';
    const USER_AGENT = 'cantheymakesnow.com (support@albrightlabs.com)';
    const HTTP_TIMEOUT = 10;
    /** Wait less when there's an older answer to fall back on. */
    const HTTP_TIMEOUT_WITH_FALLBACK = 4;
    const HTTP_CONNECT_TIMEOUT = 5;

    const CACHE_TTL_POINTS = 86400;
    const CACHE_TTL_GRIDPOINTS = 1800;
    const CACHE_TTL_STATIONS = 86400;
    const CACHE_TTL_OBSERVATION = 600;
    const STALE_SECONDS = 21600;
    const RETRY_SECONDS = 60;
    /** How long a revalidatable forecast is kept to ask NOAA "has this changed?". */
    const KEEP_REVALIDATABLE_SECONDS = 86400;

    /** @var bool degraded is true once an answer was out of date or skipped. */
    public bool $degraded = false;

    /** Forecasts downloaded because NOAA had something new (or we had nothing). */
    public int $downloads = 0;

    /** Forecasts NOAA confirmed unchanged (304), so the kept copy was used. */
    public int $notModified = 0;

    protected bool $timedOut = false;

    public function __construct(protected bool $staleOk = true)
    {
    }

    public function points(float $lat, float $lon): array
    {
        return $this->cached("noaa:points:{$lat},{$lon}", self::CACHE_TTL_POINTS, "/points/{$lat},{$lon}");
    }

    public function gridpoints(string $gridId, int $gridX, int $gridY): array
    {
        return $this->cached("noaa:grid:{$gridId}:{$gridX},{$gridY}", self::CACHE_TTL_GRIDPOINTS, "/gridpoints/{$gridId}/{$gridX},{$gridY}", true);
    }

    /**
     * 7-day forecast in 12-hour day/night periods.
     */
    public function forecast(string $gridId, int $gridX, int $gridY): array
    {
        return $this->cached("noaa:forecast:{$gridId}:{$gridX},{$gridY}", self::CACHE_TTL_GRIDPOINTS, "/gridpoints/{$gridId}/{$gridX},{$gridY}/forecast", true);
    }

    /**
     * Latest observation from the nearest station to a grid cell.
     * Adds a 'station' key (id, name, elevation in metres) to the data.
     */
    public function latestObservation(string $gridId, int $gridX, int $gridY): array
    {
        $stations = $this->cached(
            "noaa:stations:{$gridId}:{$gridX},{$gridY}",
            self::CACHE_TTL_STATIONS,
            "/gridpoints/{$gridId}/{$gridX},{$gridY}/stations?limit=1"
        );
        $station = $stations['data']['features'][0]['properties'] ?? null;
        if (!$stations['ok'] || !isset($station['stationIdentifier'])) {
            return ['ok' => false, 'error' => $stations['error'] ?? 'not_found', 'data' => null];
        }

        $id = $station['stationIdentifier'];
        $observation = $this->cached("noaa:obs:{$id}", self::CACHE_TTL_OBSERVATION, "/stations/{$id}/observations/latest");
        if ($observation['ok']) {
            $observation['data']['station'] = [
                'id' => $id,
                'name' => $station['name'] ?? $id,
                'elevationM' => $station['elevation']['value'] ?? null,
            ];
        }
        return $observation;
    }

    protected function cached(string $key, int $ttl, string $path, bool $revalidate = false): array
    {
        // "v2": entries hold when they were fetched, unlike the plain data cached before.
        $key = "v2:{$key}";
        $saved = Cache::get($key);
        $age = $saved ? now()->timestamp - $saved['at'] : null;
        if ($saved && $age < $ttl) {
            return ['ok' => true, 'error' => null, 'data' => $saved['data']];
        }
        // Kept longer only to revalidate: an outage still falls back no further than before.
        $fallback = $this->staleOk && $saved && $age < $ttl + self::STALE_SECONDS ? $saved : null;
        $lastModified = $revalidate ? ($saved['lastModified'] ?? null) : null;
        $keep = $revalidate ? max($ttl + self::STALE_SECONDS, self::KEEP_REVALIDATABLE_SECONDS) : $ttl + self::STALE_SECONDS;

        $unavailable = ['ok' => false, 'error' => 'unavailable', 'data' => null];
        $skip = $this->staleOk && ($this->timedOut || Cache::get("{$key}:down"));
        $result = $skip
            ? $unavailable
            : $this->fetch(self::BASE_URL . $path, $fallback ? self::HTTP_TIMEOUT_WITH_FALLBACK : self::HTTP_TIMEOUT, $lastModified);

        if ($result['ok'] && !empty($result['notModified'])) {
            // NOAA has nothing newer: the copy we kept is current again.
            Cache::put($key, ['at' => now()->timestamp, 'data' => $saved['data'], 'lastModified' => $lastModified], $keep);
            Cache::forget("{$key}:down");
            $this->notModified++;
            return ['ok' => true, 'error' => null, 'data' => $saved['data']];
        }
        if ($result['ok']) {
            Cache::put($key, ['at' => now()->timestamp, 'data' => $result['data'], 'lastModified' => $result['lastModified'] ?? null], $keep);
            Cache::forget("{$key}:down");
            if ($revalidate) {
                $this->downloads++;
            }
            unset($result['notModified'], $result['lastModified']);
            return $result;
        }
        if ($result['error'] === 'unavailable') {
            if (!$skip) {
                Cache::put("{$key}:down", 1, self::RETRY_SECONDS);
            }
            $this->degraded = true;
            if ($fallback) {
                return ['ok' => true, 'error' => null, 'data' => $fallback['data']];
            }
        }
        return $result;
    }

    /**
     * GET a NOAA URL. With $ifModifiedSince, a 304 comes back as
     * ['ok' => true, 'notModified' => true, 'data' => null]; a 200 also
     * returns the response's Last-Modified, to revalidate it next time.
     */
    protected function fetch(string $url, int $timeout, ?string $ifModifiedSince = null): array
    {
        $headers = ['User-Agent' => self::USER_AGENT, 'Accept' => 'application/geo+json'];
        if ($ifModifiedSince) {
            $headers['If-Modified-Since'] = $ifModifiedSince;
        }
        try {
            $response = Http::withHeaders($headers)
                ->connectTimeout(min(self::HTTP_CONNECT_TIMEOUT, $timeout))
                ->timeout($timeout)
                ->get($url);
        } catch (\Throwable $e) {
            $this->timedOut = true;
            return ['ok' => false, 'error' => 'unavailable', 'data' => null];
        }

        if ($ifModifiedSince && $response->status() === 304) {
            return ['ok' => true, 'error' => null, 'data' => null, 'notModified' => true];
        }
        if ($response->status() === 404) {
            return ['ok' => false, 'error' => 'not_found', 'data' => null];
        }
        if (!$response->successful() || !is_array($response->json())) {
            return ['ok' => false, 'error' => 'unavailable', 'data' => null];
        }

        return ['ok' => true, 'error' => null, 'data' => $response->json(), 'lastModified' => $response->header('Last-Modified') ?: null];
    }
}
