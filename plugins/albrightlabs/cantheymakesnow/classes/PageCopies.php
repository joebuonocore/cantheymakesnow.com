<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps the site up through a rush. On 2026-12-28 a scraper asked for 2,750 pages in 90 seconds
 * from 2,728 addresses; each takes most of a second to build, the server builds four at a time,
 * and visitors waited nine minutes behind pages nobody wanted any more.
 *
 * Normally this only keeps a copy of each public page it sees built. While the server is swamped
 * (busy()), a page's last copy is served instead of building it again, and when it's overloaded a
 * page without one gets a quick "busy, try again" (503, which search engines retry) rather than a
 * place in a long queue.
 *
 * Copies are safe to share: these pages are the same for everyone (a visitor's own places, passes
 * and units are filled in by the browser), and nothing with a visitor's choices in its address, no
 * emailed link and no signed-in page is ever kept.
 */
class PageCopies
{
    /** How old a copy may be served, and how often a page's copy is replaced, in seconds. */
    const KEEP_SECONDS = 21600;
    const RENEW_SECONDS = 600;
    /** Processes running for each core: past the first, copies are served; past the second, the rest are turned away. */
    const BUSY = 2.0;
    const OVERLOADED = 4.0;

    /** Public pages, the same for everyone. */
    const PATHS = '#^/(|resorts(/[a-z0-9-]+)?|lost-ski-areas(/[a-z0-9-]+){0,2}|passes(/[a-z0-9-]+)?|season(/week/[0-9-]+(/[a-z-]+)?|/awards/[0-9-]+)?'
        . '|(open-now|night-skiing|ski-by-train|most-snowmaking|overnight-parking|uphill-skiing)(/[a-z-]+)?|snow-forecast|snowmaking-forecast|will-it-snow|early-season|compare|trip-planner|my-resorts|features|how-it-works|how-we-did|privacy|embed|sitemap'
        . '|snowmaking-guide|snowmaking-science|snowmaking-history)$#';

    /** How long after the first look the second one is, in microseconds. */
    const LOOK_AGAIN = 200000;

    /** Tests: a load to pretend, in running processes per core, and one for the second look (the same if null). */
    public static ?float $pretend = null;
    public static ?float $pretendAgain = null;

    public function handle(Request $request, Closure $next)
    {
        $key = self::key($request);
        if (!$key) {
            return $next($request);
        }
        $load = self::load();
        if ($load >= self::BUSY) {
            $copy = Cache::get($key);
            if (is_array($copy)) {
                return new Response((string) gzdecode($copy['html']), 200, ['Content-Type' => 'text/html; charset=UTF-8',
                    'Cache-Control' => 'no-cache, private', 'X-Page-Copy' => (string) (time() - $copy['at'])]);
            }
            // Looked at twice: the count jumps for an instant whenever the server's timed jobs start, and that's no reason to turn a visitor away.
            if ($load >= self::OVERLOADED && self::loadAgain() >= self::OVERLOADED) {
                return new Response(self::busyPage(), 503, ['Content-Type' => 'text/html; charset=UTF-8', 'Retry-After' => '30', 'Cache-Control' => 'no-store']);
            }
        }
        $response = $next($request);
        if ($response->getStatusCode() === 200 && str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')
            && is_string($html = $response->getContent()) && str_contains($html, '</html>') && Cache::add($key . ':new', 1, self::RENEW_SECONDS)) {
            Cache::put($key, ['at' => time(), 'html' => gzencode($html, 5)], self::KEEP_SECONDS);
        }
        return $response;
    }

    /** The copy's name, or null for a request whose answer isn't the same for everyone. */
    public static function key(Request $request): ?string
    {
        if (!$request->isMethod('GET') || $request->ajax() || $request->headers->has('X-AJAX-HANDLER') || $request->cookies->has('admin_auth')) {
            return null;
        }
        $path = '/' . trim($request->getPathInfo(), '/');
        // ("cc=fr" is the country menu's version of a page, the same for everyone too.)
        // Only real choices: copies are files, and made-up ones could fill the disk.
        $query = (string) $request->getQueryString();
        $shared = $query === '' || (str_starts_with($query, 'cc=') && isset(Scopes::ALL[substr($query, 3)]));
        return $shared && preg_match(self::PATHS, $path) ? 'page-copy:' . md5($request->getHost() . $path . '?' . $query) : null;
    }

    /** Processes running or waiting for each core, this second; the last minute's average where that can't be read. */
    protected static function load(): float
    {
        if (self::$pretend !== null) {
            return self::$pretend;
        }
        static $cores = null;
        $now = @file_get_contents('/proc/loadavg');
        if (!$now) {
            return 0.0;
        }
        $cores ??= max(1, preg_match_all('/^processor\s*:/m', (string) @file_get_contents('/proc/cpuinfo')));
        return (int) explode('/', explode(' ', $now)[3])[0] / $cores;
    }

    protected static function loadAgain(): float
    {
        if (self::$pretend !== null) {
            return self::$pretendAgain ?? self::$pretend;
        }
        usleep(self::LOOK_AGAIN);
        return self::load();
    }

    protected static function busyPage(): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta http-equiv="refresh" content="30"><title>Busy right now | Can They Make Snow?</title></head>'
            . '<body style="font: 1.1rem/1.6 system-ui, sans-serif; max-width: 34rem; margin: 15vh auto; padding: 0 1.25rem">'
            . '<h1 style="font-size: 1.6rem">The site is very busy right now.</h1><p>This page will try again by itself in 30 seconds.</p></body></html>';
    }
}
