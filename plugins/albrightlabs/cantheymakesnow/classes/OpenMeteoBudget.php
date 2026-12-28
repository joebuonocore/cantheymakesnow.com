<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Asking Open-Meteo, on the plan we have, and staying inside it.
 *
 * With a key (OPEN_METEO_KEY) that's the paid Standard plan: its own address, a commercial
 * licence, 1 million calls a month and no limit by the minute, hour or day. Without one, or for an
 * hour after it's refused, it's the free plan: 10,000 calls a day, 600 a minute, non-commercial.
 * A running total of each answered request's cost is kept per plan and UTC day.
 *
 * How often each resort is fetched again (PLANS has both plans' numbers):
 * - Priority resorts (Resort::priorityIds: most looked up this week, subscribed, or about to
 *   change), and the rest. The models only update every 1 to 6 hours.
 * - The outlook past day 3.
 * - Closed for the season: every 12 hours, the outlook every 24.
 * - Past 'stretch' in a day, quiet resorts wait 12 hours; past 'priorityOnly', only priority
 *   resorts are fetched and the rest keep their last forecast. On the paid plan these keep a month
 *   under its million, and normal use doesn't come near them.
 *
 * When Open-Meteo refuses a request (429), nothing is asked again until the time it gives: a
 * minute, or midnight UTC once the free plan's day is gone. Refused requests cost nothing.
 *
 * On the free plan the rest's times are staggered by id, so they don't all come due in the same hour.
 *
 * The count and the resorts' saved forecasts are in their own cache store ('kept',
 * config/cache.php): a deploy clears the default one, which would start the count again from 0
 * and fetch every resort again.
 */
class OpenMeteoBudget
{
    const FREE_URL = 'https://api.open-meteo.com/v1/forecast';
    const PAID_URL = 'https://customer-api.open-meteo.com/v1/forecast';

    /** Calls a day and the two thresholds; then seconds between forecasts, and hours between outlooks. */
    const PLANS = [
        'free' => ['day' => 10000, 'stretch' => 8000, 'priorityOnly' => 9300, 'priority' => 10800, 'quiet' => 14400, 'stagger' => 900, 'outlook' => 12],
        // Every 3 hours, less a quarter of one: the job runs hourly, so a forecast a few minutes short of 3 hours
        // old is due. With Europe that's about 1,250 resorts outside the US at 2 calls each and 1,600 outlooks
        // twice a day: about 23,000 calls a day in winter (every 2 hours would be 36,000, past the plan).
        'paid' => ['day' => 32000, 'stretch' => 27000, 'priorityOnly' => 30000, 'priority' => 9900, 'quiet' => 9900, 'stagger' => 0, 'outlook' => 12],
    ];
    const MONTHLY_PAID = 1000000;
    const CLOSED_SECONDS = 43200;
    const OUTLOOK_SLOW_HOURS = 24;

    /** Forecasts are kept this long, so a quiet resort's last one is there to fall back on. */
    const KEEP_SECONDS = 172800;
    /** The counts are kept this long, for the month's total. */
    const COUNT_SECONDS = 3456000;
    /** After the key is refused, the free plan is used for this long before the key is tried again. */
    const KEY_RETRY_SECONDS = 3600;
    /** Requests in a row without any answer (a timeout) before we stop asking for a while. */
    const MAX_UNANSWERED = 3;

    /** What's kept through deploys: the counts and the resorts' forecasts. */
    public static function store(): \Illuminate\Contracts\Cache\Repository
    {
        return Cache::store('kept');
    }

    /** Whether we're on the paid plan: there's a key, and it hasn't just been refused. */
    public static function paid(): bool
    {
        return (string) config('services.open_meteo.key') !== '' && !self::store()->get('openmeteo:key-refused');
    }

    protected static function plan(?bool $paid = null): string
    {
        return ($paid ?? self::paid()) ? 'paid' : 'free';
    }

    /** One of the current plan's numbers (PLANS). */
    public static function limit(string $name, ?bool $paid = null): int
    {
        return self::PLANS[self::plan($paid)][$name];
    }

    /**
     * Ask for a forecast, on the paid plan's address with our key when there is one. Null when
     * we're waiting (paused) or can't reach it; $cost gets what the request used. A refused key is
     * noted for the job's report, and the same question goes to the free plan. The key is only
     * ever added here: it isn't in the forecasts' cache keys, and a failure isn't logged with its address.
     */
    public static function ask(array $query, int $timeout, float &$cost): ?Response
    {
        $paid = self::paid();
        if (self::paused($paid)) {
            return null;
        }
        try {
            $response = Http::withHeaders(['User-Agent' => NoaaClient::USER_AGENT])->timeout($timeout)
                ->get($paid ? self::PAID_URL : self::FREE_URL, $query + ($paid ? ['apikey' => config('services.open_meteo.key')] : []));
        } catch (\Throwable $e) {
            // No answer at all: after a few in a row stop asking for five minutes, so a hanging
            // service doesn't hold up every page and the hourly refresh.
            self::store()->add('openmeteo:unanswered', 0, 120);
            if (self::store()->increment('openmeteo:unanswered') >= self::MAX_UNANSWERED) {
                self::pause(300, $paid);
                self::store()->forget('openmeteo:unanswered');
            }
            return null;
        }
        self::store()->forget('openmeteo:unanswered');
        if ($paid && self::refusesKey($response)) {
            self::store()->put('openmeteo:key-refused', 1, self::KEY_RETRY_SECONDS);
            self::store()->put('openmeteo:key-refused:' . Carbon::now('UTC')->format('Ymd'), 1, 259200);
            return self::ask($query, $timeout, $cost);
        }
        $cost += self::record($response, $paid);
        return $response;
    }

    /** "The supplied API key is invalid" (400), "API key required" (401), or a subscription that has lapsed. */
    protected static function refusesKey(Response $response): bool
    {
        return in_array($response->status(), [401, 402, 403], true)
            || ($response->status() === 400 && stripos((string) $response->json('reason'), 'api key') !== false);
    }

    /** Whether the key was refused on a UTC day (default today). */
    public static function keyRefusedOn(?Carbon $day = null): bool
    {
        return (bool) self::store()->get('openmeteo:key-refused:' . ($day ?: Carbon::now('UTC'))->copy()->utc()->format('Ymd'));
    }

    protected static function key(Carbon $day, string $plan): string
    {
        // The free plan's keeps its first name, so a deploy doesn't lose the day's count.
        return 'openmeteo:spent:' . ($plan === 'paid' ? 'paid:' : '') . $day->copy()->utc()->format('Ymd');
    }

    /** Calls spent on a UTC day (default today), on the current plan unless told. */
    public static function spent(?Carbon $day = null, ?bool $paid = null): float
    {
        return ((int) self::store()->get(self::key($day ?: Carbon::now('UTC'), self::plan($paid)), 0)) / 10;
    }

    /** The paid plan's calls in a day's month, up to and including that day. */
    public static function spentInMonth(Carbon $day): float
    {
        $sum = 0.0;
        for ($d = $day->copy()->utc()->startOfMonth(); $d->lte($day->copy()->utc()); $d->addDay()) {
            $sum += self::spent($d, true);
        }
        return $sum;
    }

    /**
     * Count an answered request against today, and return what it cost: its X-RateLimit-Cost, or
     * one call where that isn't given; nothing for one that was refused, which pauses us instead.
     */
    protected static function record(Response $response, bool $paid): float
    {
        if ($response->status() === 429) {
            self::pause((int) $response->header('Retry-After') ?: 60, $paid);
            return 0.0;
        }
        $cost = (float) ($response->header('X-RateLimit-Cost') ?: ($response->successful() ? 1 : 0));
        if ($cost > 0) {
            self::add($cost, $paid);
        }
        return $cost;
    }

    /** Ask nothing for this long. Over an hour means the plan's calls are gone, whatever we counted. */
    protected static function pause(int $seconds, bool $paid): void
    {
        $seconds = max(1, min($seconds, 86400));
        $now = Carbon::now('UTC');
        self::store()->put('openmeteo:paused:' . self::plan($paid), now()->timestamp + $seconds, $seconds);
        if ($seconds > 3600) {
            self::store()->put('openmeteo:refused:' . $now->format('Ymd'), self::spent($now, $paid), 259200);
            $key = self::key($now, self::plan($paid));
            self::store()->put($key, max((int) self::store()->get($key, 0), self::limit('day', $paid) * 10), self::COUNT_SECONDS);
        }
    }

    /** Whether we're waiting for Open-Meteo to take requests again. */
    public static function paused(?bool $paid = null): bool
    {
        return (int) self::store()->get('openmeteo:paused:' . self::plan($paid), 0) > now()->timestamp;
    }

    /** What we'd counted when Open-Meteo said the plan's calls were gone on a UTC day, or null when it hasn't. */
    public static function refusedAt(?Carbon $day = null): ?float
    {
        $at = self::store()->get('openmeteo:refused:' . ($day ?: Carbon::now('UTC'))->copy()->utc()->format('Ymd'));
        return $at === null ? null : (float) $at;
    }

    /** Count a request's cost against today. */
    public static function add(float $cost, ?bool $paid = null): void
    {
        $key = self::key(Carbon::now('UTC'), self::plan($paid));
        self::store()->add($key, 0, self::COUNT_SECONDS);
        self::store()->increment($key, (int) round($cost * 10));
    }

    /**
     * How old a resort's forecast may be before it's fetched again, in seconds; null means
     * don't fetch (today's budget is nearly spent): keep the last one.
     */
    public static function maxAge(bool $priority, bool $closed, int $id, ?float $spent = null, ?bool $paid = null): ?int
    {
        $paid ??= self::paid();
        if ($priority) {
            return self::limit('priority', $paid);
        }
        $spent ??= self::spent(null, $paid);
        if ($spent >= self::limit('priorityOnly', $paid)) {
            return null;
        }
        $base = $closed || $spent >= self::limit('stretch', $paid) ? self::CLOSED_SECONDS : self::limit('quiet', $paid);
        return $base + ($id % 4) * self::limit('stagger', $paid);
    }

    /** A visitor looking at a place gets the priority age: someone's interested. */
    public static function visitorAge(): int
    {
        return self::limit('priority');
    }

    /** How many hours between outlooks for a resort; null means not today. */
    public static function outlookHours(bool $priority, bool $closed, ?float $spent = null, ?bool $paid = null): ?int
    {
        $paid ??= self::paid();
        if ($priority) {
            return self::limit('outlook', $paid);
        }
        $spent ??= self::spent(null, $paid);
        if ($spent >= self::limit('priorityOnly', $paid)) {
            return null;
        }
        return $closed || $spent >= self::limit('stretch', $paid) ? self::OUTLOOK_SLOW_HOURS : self::limit('outlook', $paid);
    }
}
