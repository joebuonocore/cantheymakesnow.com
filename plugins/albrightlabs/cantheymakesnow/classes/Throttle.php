<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Per-visitor rate limits for work that costs money (Google geocoding), hits
 * NOAA on a cache miss (arbitrary coordinates) or draws a share image. Limits are per minute.
 *
 * Behind a proxy or CDN, set CLIENT_IP_HEADER (e.g. CF-Connecting-IP) so
 * visitors aren't all counted as the proxy's address.
 */
class Throttle
{
    const LIMITS = [
        'lookup' => 60,
        'geocode' => 20,
        'subscribe' => 5,
        'share' => 30,
        'correction' => 5,
        'vote' => 3,
    ];

    /**
     * Count one attempt. Returns false when the visitor is over the limit.
     */
    public static function attempt(string $name): bool
    {
        return RateLimiter::attempt('ctms:' . $name . ':' . self::visitor(), self::LIMITS[$name], fn () => true, 60);
    }

    /**
     * Longer limits on top of the per-minute ones: per visitor per hour and per day, and for the whole
     * site per day (so one visitor, or many, can't use up a quota such as Google's or Open-Meteo's).
     */
    const HOURLY = ['geocode' => 60, 'lookup' => 120, 'subscribe' => 10];
    const DAILY = ['lookup' => 600, 'geocode' => 200, 'correction' => 10, 'subscribe' => 20, 'vote' => 30];
    const DAILY_SITE = ['geocode' => 800, 'correction' => 50, 'lookup' => 6000, 'subscribe' => 500, 'vote' => 3000];

    public static function attemptLong(string $name): bool
    {
        if (isset(self::HOURLY[$name]) && !RateLimiter::attempt('ctms:' . $name . ':hour:' . self::visitor(), self::HOURLY[$name], fn () => true, 3600)) {
            return false;
        }
        if (isset(self::DAILY[$name]) && !RateLimiter::attempt('ctms:' . $name . ':day:' . self::visitor(), self::DAILY[$name], fn () => true, 86400)) {
            return false;
        }
        return !isset(self::DAILY_SITE[$name]) || RateLimiter::attempt('ctms:' . $name . ':day:site', self::DAILY_SITE[$name], fn () => true, 86400);
    }

    /** A forecast for coordinates we haven't kept: every limit at once. */
    public static function lookup(): bool
    {
        return self::attempt('lookup') && self::attemptLong('lookup');
    }

    /** Every limit on sign-ups at once: each one sends an email to an address nobody has confirmed. */
    public static function subscribe(): bool
    {
        return self::attempt('subscribe') && self::attemptLong('subscribe');
    }

    /** Answers about one day at one resort ("Were you there?") from one connection, for as long as it's asked about (2 PM to the next midnight but one: 35 hours when the clocks go back). */
    const SAME_DAY = 3;
    const SAME_DAY_SECONDS = 126000;

    /**
     * Every limit on those answers past the per-minute one: too few for one person to make up the five that show
     * a line (DayVotes). Counted under a keyed hash, so an address and a resort are never written down together.
     */
    public static function vote(string $slug, string $date): bool
    {
        $key = 'ctms:vote:same:' . hash_hmac('sha256', self::visitor() . "|{$slug}|{$date}", (string) config('app.key'));
        return RateLimiter::attempt($key, self::SAME_DAY, fn () => true, self::SAME_DAY_SECONDS) && self::attemptLong('vote');
    }

    /** Who a limit counts: an IPv4 address, or an IPv6 connection's whole /64 (it can use any address in it). */
    public static function visitor(): string
    {
        $ip = self::clientIp();
        $packed = str_contains($ip, ':') ? @inet_pton($ip) : false;
        if ($packed && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return inet_ntop(substr($packed, 12)); // an IPv4 address, written as IPv6
        }
        return $packed && strlen($packed) === 16 ? bin2hex(substr($packed, 0, 8)) : $ip;
    }

    public static function clientIp(): string
    {
        $header = config('services.ctms.client_ip_header');
        if ($header && ($value = request()->header($header))) {
            return trim(explode(',', $value)[0]);
        }
        return (string) request()->ip();
    }
}
