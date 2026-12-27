<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps Open-Meteo inside its free allowance (10,000 calls a day, 600 a minute; memory note
 * international-and-outlook): a running total of each request's X-RateLimit-Cost per UTC
 * day, and how often each resort is fetched again.
 *
 * - Priority resorts (Resort::priorityIds: most looked up this week, subscribed, or about to
 *   change): every 2 hours, the outlook every 6.
 * - The rest: every 6 hours, the outlook every 12. The models only update every 3 to 6 hours.
 * - Closed for the season: every 12 hours, the outlook every 24.
 * - Past STRETCH_AT in a day, quiet resorts wait 12 hours; past PRIORITY_ONLY_AT, only
 *   priority resorts are fetched and the rest keep their last forecast.
 *
 * Quiet resorts' times are staggered by id, so they don't all come due in the same hour.
 *
 * The count is in its own cache store ('kept', config/cache.php): a deploy clears the default
 * one, which would start the day's count again from 0.
 */
class OpenMeteoBudget
{
    const DAILY_LIMIT = 10000;
    const STRETCH_AT = 8000;
    const PRIORITY_ONLY_AT = 9300;

    const PRIORITY_SECONDS = 7200;
    const QUIET_SECONDS = 21600;
    const CLOSED_SECONDS = 43200;

    /** Forecasts are kept this long, so a quiet resort's last one is there to fall back on. */
    const KEEP_SECONDS = 172800;

    /** A visitor looking at a resort gets the priority age: someone's interested. */
    const VISITOR_SECONDS = self::PRIORITY_SECONDS;

    /** Where the counts are kept, through deploys. */
    public static function store(): \Illuminate\Contracts\Cache\Repository
    {
        return Cache::store('kept');
    }

    protected static function key(Carbon $day): string
    {
        return 'openmeteo:spent:' . $day->copy()->utc()->format('Ymd');
    }

    /** Calls spent on a UTC day (default today). */
    public static function spent(?Carbon $day = null): float
    {
        return ((int) self::store()->get(self::key($day ?: Carbon::now('UTC')), 0)) / 10;
    }

    /** Count a request's cost (its X-RateLimit-Cost) against today. */
    public static function add(float $cost): void
    {
        $key = self::key(Carbon::now('UTC'));
        self::store()->add($key, 0, 259200);
        self::store()->increment($key, (int) round($cost * 10));
    }

    /**
     * How old a resort's forecast may be before it's fetched again, in seconds; null means
     * don't fetch (today's budget is nearly spent): keep the last one.
     */
    public static function maxAge(bool $priority, bool $closed, int $id, ?float $spent = null): ?int
    {
        if ($priority) {
            return self::PRIORITY_SECONDS;
        }
        $spent ??= self::spent();
        if ($spent >= self::PRIORITY_ONLY_AT) {
            return null;
        }
        $base = $closed || $spent >= self::STRETCH_AT ? self::CLOSED_SECONDS : self::QUIET_SECONDS;
        return $base + ($id % 4) * 1800;
    }

    /** How many hours between outlooks for a resort; null means not today. */
    public static function outlookHours(bool $priority, bool $closed, ?float $spent = null): ?int
    {
        if ($priority) {
            return 6;
        }
        $spent ??= self::spent();
        if ($spent >= self::PRIORITY_ONLY_AT) {
            return null;
        }
        return $closed || $spent >= self::STRETCH_AT ? 24 : 12;
    }
}
