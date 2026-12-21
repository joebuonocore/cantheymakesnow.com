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
    ];

    /**
     * Count one attempt. Returns false when the visitor is over the limit.
     */
    public static function attempt(string $name): bool
    {
        return RateLimiter::attempt('ctms:' . $name . ':' . self::clientIp(), self::LIMITS[$name], fn () => true, 60);
    }

    /**
     * Longer limits on top of the per-minute ones: per visitor per hour, and for the whole
     * site per day (so one visitor, or many, can't use up a daily quota such as Google's).
     */
    const HOURLY = ['geocode' => 60];
    const DAILY_SITE = ['geocode' => 800, 'correction' => 50];

    public static function attemptLong(string $name): bool
    {
        if (isset(self::HOURLY[$name]) && !RateLimiter::attempt('ctms:' . $name . ':hour:' . self::clientIp(), self::HOURLY[$name], fn () => true, 3600)) {
            return false;
        }
        return !isset(self::DAILY_SITE[$name]) || RateLimiter::attempt('ctms:' . $name . ':day:site', self::DAILY_SITE[$name], fn () => true, 86400);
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
