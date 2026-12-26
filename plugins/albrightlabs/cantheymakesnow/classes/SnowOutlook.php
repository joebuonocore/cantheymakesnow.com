<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The snow outlook past NOAA's snowfall amounts (about 3 days): daily new
 * snow from three global weather models (GFS, ECMWF and Canada's GEM) via
 * Open-Meteo, shown as a range with the median, because by days 4–10 the
 * models often disagree. Less certain than NOAA's forecast, and labelled so.
 *
 * Open-Meteo's free API is for non-commercial use (see the memory note
 * international-and-outlook); data CC BY 4.0, credited on the page.
 */
class SnowOutlook
{
    const URL = 'https://api.open-meteo.com/v1/forecast';
    const MODELS = ['gfs_seamless', 'ecmwf_ifs025', 'gem_seamless'];
    const DAYS = 10;
    const CACHE_SECONDS = 10800;   // the models update about four times a day
    const TIMEOUT = 10;
    const CREDIT_URL = 'https://open-meteo.com/';

    /** Open-Meteo's request cost used by this instance (its X-RateLimit-Cost). */
    public float $cost = 0.0;

    /**
     * Fetch and summarise the outlook for a point, or null if Open-Meteo is
     * unavailable. $elevationM: the forecast elevation (the resort's base),
     * so the models' snow is for that height rather than their own terrain.
     */
    public function fetch(float $lat, float $lon, ?float $elevationM): ?array
    {
        $query = [
            'latitude' => round($lat, 4), 'longitude' => round($lon, 4),
            'daily' => 'snowfall_sum', 'models' => implode(',', self::MODELS),
            'forecast_days' => self::DAYS, 'timezone' => 'auto',
        ];
        if ($elevationM !== null) {
            $query['elevation'] = round($elevationM);
        }
        $key = 'openmeteo:outlook:' . md5(json_encode($query));
        if ($cached = Cache::get($key)) {
            return $cached;
        }
        try {
            $response = Http::withHeaders(['User-Agent' => NoaaClient::USER_AGENT])
                ->timeout(self::TIMEOUT)->get(self::URL, $query);
        } catch (\Throwable $e) {
            return null;
        }
        $cost = (float) ($response->header('X-RateLimit-Cost') ?: 1);
        $this->cost += $cost;
        OpenMeteoBudget::add($cost);
        if (!$response->successful() || !is_array($response->json())) {
            return null;
        }
        $outlook = self::parse($response->json());
        if ($outlook) {
            Cache::put($key, $outlook, self::CACHE_SECONDS);
        }
        return $outlook ?: null;
    }

    /**
     * Open-Meteo's multi-model daily response → [date => ['low', 'high',
     * 'median' (inches), 'models' (how many answered), 'agree' (bool)]].
     * Days no model covers are left out.
     */
    public static function parse(array $json): array
    {
        $daily = $json['daily'] ?? [];
        $out = [];
        foreach ($daily['time'] ?? [] as $i => $date) {
            $inches = [];
            foreach (self::MODELS as $model) {
                $cm = $daily["snowfall_sum_{$model}"][$i] ?? null;
                if ($cm !== null) {
                    $inches[] = $cm / 2.54;
                }
            }
            if (!$inches) {
                continue;
            }
            sort($inches);
            $n = count($inches);
            $median = $n % 2 ? $inches[intdiv($n, 2)] : ($inches[$n / 2 - 1] + $inches[$n / 2]) / 2;
            $low = $inches[0];
            $high = $inches[$n - 1];
            $out[$date] = [
                'low' => round($low, 1),
                'high' => round($high, 1),
                'median' => round($median, 1),
                'models' => $n,
                // Close enough to read as one answer: within an inch, or half the biggest.
                'agree' => $high - $low <= max(1.0, 0.5 * $high),
            ];
        }
        return $out;
    }

    /**
     * The days to show: after the last day NOAA gives a snow amount for
     * ($daily from WeatherService::dailySummary, its snowCovered), up to
     * DAYS days from today in the resort's time zone. Each row adds 'date'.
     */
    public static function forPage(?array $outlook, array $daily, string $timeZone, Carbon $now): array
    {
        if (!$outlook) {
            return [];
        }
        $covered = array_column(array_filter($daily, fn ($d) => !empty($d['snowCovered'])), 'date');
        $after = $covered ? max($covered) : $now->copy()->setTimezone($timeZone)->toDateString();
        $until = $now->copy()->setTimezone($timeZone)->addDays(self::DAYS - 1)->toDateString();
        $rows = [];
        foreach ($outlook as $date => $day) {
            if ($date > $after && $date <= $until) {
                $rows[] = ['date' => $date] + $day;
            }
        }
        return $rows;
    }
}
