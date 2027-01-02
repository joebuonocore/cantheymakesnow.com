<?php

use AlbrightLabs\CanTheyMakeSnow\Classes\Embed;
use AlbrightLabs\CanTheyMakeSnow\Classes\IndexNow;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortLists;
use AlbrightLabs\CanTheyMakeSnow\Classes\ShareImage;
use AlbrightLabs\CanTheyMakeSnow\Classes\Sitemap;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowReport;
use AlbrightLabs\CanTheyMakeSnow\Classes\Throttle;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscriber;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;
use Illuminate\Support\Facades\Cache;

/**
 * Social share card for a lookup: /share.png?resort=… | ?address=… | ?lat=…&lon=…
 * (add &mode=snow for the "Will it snow?" card). With no query it draws the
 * site-wide card used by the home page.
 * Cached per query for 30 minutes (NOAA's grid is refreshed about hourly).
 */
Route::get('share.png', function () {
    if (!ShareImage::available()) {
        return response('', 404);
    }

    // Only what decides the result, so extra parameters can't force new images.
    $input = SnowReport::canonicalInput(request()->only(['address', 'lat', 'lon', 'resort']));
    // mode=snow draws the "Will it snow?" card for that page's results.
    $snowMode = request('mode') === 'snow' && $input;
    $cacheKey = 'share-png:' . md5(json_encode($input) . ($snowMode ? ':snow' : ''));

    $png = Cache::get($cacheKey);
    if (!$png) {
        if (!$input) {
            $png = (new ShareImage())->renderDefault();
        } else {
            if (!Throttle::attempt('share')) {
                return response('', 429);
            }
            $report = (new SnowReport())->resolve($input['address'] ?? null, $input['lat'] ?? null, $input['lon'] ?? null, $input['resort'] ?? null);
            if (($report['error'] ?? null) === 'rate_limited') {
                return response('', 429);
            }
            if (!$report || isset($report['error'])) {
                return response('', 404);
            }
            $png = $snowMode ? (new ShareImage())->renderSnow($report['result']) : (new ShareImage())->render($report['result']);
        }
        if (!$png) {
            return response('', 404);
        }
        Cache::put($cacheKey, base64_encode($png), $input ? 1800 : 86400);
    } else {
        $png = base64_decode($png);
    }

    return response($png, 200, [
        'Content-Type' => 'image/png',
        'Cache-Control' => 'public, max-age=1800',
    ]);
});

/**
 * Alert confirmation. The emailed, signed link opens the alerts page, whose
 * button posts back to the same URL: email scanners open links, but don't
 * press buttons. The signature stands in for a CSRF token.
 */
Route::post('alerts/confirm/{subscription}', function ($id) {
    $subscription = request()->hasValidSignature(false) ? Subscription::with(['subscriber', 'resort'])->find($id) : null;
    if (!$subscription) {
        return redirect('alerts?expired=1');
    }
    // A fourth trip: one has to go first. (The link still works after that.)
    if ($subscription->isTripTooMany()) {
        return redirect('alerts/manage/' . $subscription->subscriber->token . '?trips=full');
    }
    // (Signed: only the link we sent can ask for the weekend email or good days on top.)
    $subscription->add(request()->query('add'), Subscription::keptPasses(request()->query('with')));
    $subscription->confirm();

    $confirmed = $subscription->resort ? $subscription->resort->slug : ($subscription->isPassNews() ? 'news-' : ($subscription->isTrip() ? 'trip-' : 'area-')) . $subscription->id;
    return redirect('alerts/manage/' . $subscription->subscriber->token . '?' . http_build_query(['confirmed' => $confirmed]));
})->name('ctms.alerts.confirm');

/**
 * RFC 8058 one-click unsubscribe (the List-Unsubscribe header in alert
 * emails). Mail clients POST here; a GET shows the confirm page instead.
 */
Route::match(['get', 'post'], 'alerts/unsubscribe-now/{token}', function ($token) {
    $subscriber = Subscriber::findByToken($token);
    if (request()->isMethod('get')) {
        return redirect('alerts/unsubscribe/' . $token);
    }
    if ($subscriber && !$subscriber->unsubscribed_at) {
        $subscriber->unsubscribed_at = now();
        $subscriber->save();
    }
    return response('Unsubscribed.', 200, ['Content-Type' => 'text/plain']);
});

// robots.txt and favicon.ico are static files in the web root: nginx serves
// those two names itself and would 404 them before they reach the app.

/**
 * The sign-up card's picks for a visitor's saved starting point: {pick: {when, satOver, rows: [{name, state, url, sat, sun}]}} or {pick: null},
 * with none: 200 (miles) when they asked for their passes only (passes: product ids) and no resort on them is that near.
 * Posted, so the place and passes stay out of the request logs; rounded to a tenth of a degree and kept an hour.
 */
Route::post('weekend/picks.json', function () {
    [$lat, $lon] = [request()->input('lat'), request()->input('lon')];
    if (!is_numeric($lat) || !is_numeric($lon) || abs((float) $lat) > 90 || abs((float) $lon) > 180) {
        return response()->json(['error' => 'not_found'], 404);
    }
    [$lat, $lon] = [round((float) $lat, 1), round((float) $lon, 1)];
    $passes = \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::parseProducts(request()->input('passes'));
    sort($passes); // (the same passes in another order: the same answer)
    $key = "weekend-preview:{$lat}:{$lon}" . ($passes ? ':' . implode(',', $passes) : '');
    $kept = Cache::get($key);
    if (!$kept) {
        if (!Throttle::attempt('lookup')) {
            return response()->json(['error' => 'rate_limited'], 429);
        }
        $kept = \AlbrightLabs\CanTheyMakeSnow\Components\Alerts::weekendPreview($lat, $lon, $passes);
        Cache::put($key, $kept, 3600);
    }
    $pick = $kept['pick'];
    $linked = fn ($r) => array_diff_key($r, ['slug' => 1]) + ['url' => \AlbrightLabs\CanTheyMakeSnow\Models\Resort::urlFor($r['slug'])];
    return response()->json(['pick' => $pick ? ['rows' => array_map($linked, $pick['rows'])] + $pick : null] + array_intersect_key($kept, ['none' => 1]), 200, ['Cache-Control' => 'no-store']);
});

/** The newest month's snow awards. */
Route::get('season/awards', function () {
    $newest = \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonAwards::published()[0] ?? null;
    return redirect($newest['url'] ?? url('season')); // (the season so far, until there are any)
});

/** A winner's badge from the monthly snow awards, for the resort's own site (SeasonAwards). */
Route::get('season/awards/{month}/{slug}/{award}.svg', function (string $month, string $slug, string $award) {
    $svg = \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonAwards::badge($month, $slug, $award, app()->environment('local'));
    if ($svg === null) {
        return response('', 404);
    }
    return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'public, max-age=86400', 'Access-Control-Allow-Origin' => '*']);
})->where(['month' => '\d{4}-\d{2}', 'slug' => '[a-z0-9-]+', 'award' => '[a-z0-9-]+']);

Route::get('sitemap.xml', function () {
    return response(Sitemap::xml(), 200, ['Content-Type' => 'application/xml']);
});

/**
 * IndexNow key file: search engines fetch it to confirm our submissions.
 */
Route::get(IndexNow::KEY . '.txt', function () {
    return response(IndexNow::KEY, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
});

/**
 * The embeddable widget: embed.js upgrades <a class="ctms-widget"> links on
 * other sites into a forecast card, using /embed/{slug}.json. Both are open
 * to any origin and read only what's stored on the resort.
 */
Route::get('embed.js', function () {
    $path = themes_path('site/assets/js/embed.js');
    return response(file_get_contents($path), 200, [
        'Content-Type' => 'application/javascript; charset=utf-8',
        'Cache-Control' => 'public, max-age=86400',
        'Access-Control-Allow-Origin' => '*',
    ]);
});

/**
 * "Best on your pass": a product's resorts by new snow, then snowmaking,
 * with blackout dates in the next week (PassPages::best). The visitor's
 * pass lives in their browser, so the page asks for it here: posted, which keeps passes and
 * starting points out of the server's request logs. Cached 10 minutes.
 */
Route::match(['get', 'post'], 'passes/best.json', function () {
    // One product or a comma list (a visitor's passes, up to Passes::MAX_SAVED).
    $ids = \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::parseProducts(request()->input('product'));
    $key = $ids;
    sort($key);
    // Every resort on them, ranked, cached once per set of passes; ?lat=&lon=&radius= (a visitor's
    // starting point, rounded, and a distance from TripPlanner::RADII or 0 for any) is applied after.
    $data = $ids ? Cache::remember('pass-best:v3:' . implode(',', $key), 600, fn () => \AlbrightLabs\CanTheyMakeSnow\Classes\PassPages::best($ids, PHP_INT_MAX)) : null;
    if (!$data) {
        return response()->json(['error' => 'not_found'], 404);
    }
    $lat = request()->input('lat');
    $lon = request()->input('lon');
    $near = is_numeric($lat) && is_numeric($lon) && abs((float) $lat) <= 90 && abs((float) $lon) <= 180;
    $radius = (int) request()->input('radius');
    $radius = in_array($radius, \AlbrightLabs\CanTheyMakeSnow\Classes\TripPlanner::RADII, true) ? $radius : 0;
    // The window, in hours: 24, 48 (the default), 72 or 168 (the next 7 days).
    $window = (int) request()->input('window', 48);
    // Drive time instead of miles: ?unit=h&hours=1..6 (0 or anything else: any distance).
    $minutes = null;
    $hours = 0;
    $driveUnavailable = false;
    if ($near && request()->input('unit') === 'h') {
        if (!Throttle::attempt('lookup')) {
            return response()->json(['error' => 'rate_limited'], 429);
        }
        $hours = in_array((int) request()->input('hours'), \AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes::HOURS, true) ? (int) request()->input('hours') : 0;
        $minutes = \AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes::bySlug((float) $lat, (float) $lon);
        // No ZIP or postal area near enough: miles it is.
        $driveUnavailable = $minutes === null;
    }
    $out = $near
        ? \AlbrightLabs\CanTheyMakeSnow\Classes\PassPages::within($data, round((float) $lat, 2), round((float) $lon, 2), $minutes === null ? $radius : 0, 20, $window, $minutes, $hours * 60)
        : \AlbrightLabs\CanTheyMakeSnow\Classes\PassPages::within($data, null, null, 0, 20, $window);
    if ($driveUnavailable) {
        $out['driveUnavailable'] = true;
    }
    return response()->json($out, 200, ['Cache-Control' => ($near ? 'private' : 'public') . ', max-age=600']);
});

/**
 * A starting point for "Best on your passes": POST q (a town, zip or resort) or lat and lon.
 * Returns {label, lat, lon} rounded to about a mile, or {error}. Nothing is kept; posted so the
 * place stays out of the server's request logs.
 */
Route::post('data/place.json', function () {
    $q = is_string(request()->input('q')) ? mb_substr(trim(request()->input('q')), 0, 120) : '';
    $lat = request()->input('lat');
    $lon = request()->input('lon');
    $coords = is_numeric($lat) && is_numeric($lon);
    $headers = ['Cache-Control' => 'private, no-store'];
    if ($q === '' && !$coords) {
        return response()->json(['error' => 'Type a town, zip code or ski resort.'], 422, $headers);
    }
    if (!Throttle::attempt('lookup')) {
        return response()->json(['error' => SnowReport::errorMessage('rate_limited')], 429, $headers);
    }
    $place = \AlbrightLabs\CanTheyMakeSnow\Classes\AreaResolver::resolve($q, $coords ? (float) $lat : null, $coords ? (float) $lon : null);
    return response()->json($place, isset($place['error']) ? 422 : 200, $headers);
});

/**
 * "Were you there?" (DayVotes): POST resort, date (one the page offered) and answer. Nothing about the
 * visitor is kept. Returns {ok: true, said: "12 skiers said ..." or null}, or {error}.
 */
Route::post('data/went.json', function () {
    $headers = ['Cache-Control' => 'private, no-store'];
    // Only our own page's script sends this header: another site's form can't answer for its visitors.
    if (!request()->ajax() || \AlbrightLabs\CanTheyMakeSnow\Classes\ResortHistory::isBot(request()->userAgent())) {
        return response()->json(['error' => 'not_allowed'], 403, $headers);
    }
    if (!Throttle::attempt('vote')) {
        return response()->json(['error' => 'rate_limited'], 429, $headers);
    }
    [$slug, $date, $answer] = [request()->input('resort'), request()->input('date'), request()->input('answer')];
    $why = \AlbrightLabs\CanTheyMakeSnow\Classes\DayVotes::refused($slug, $date, $answer);
    if ($why) {
        return response()->json(['error' => $why], $why === 'resort' ? 404 : 422, $headers);
    }
    if (!Throttle::vote($slug, $date)) {
        return response()->json(['error' => 'rate_limited'], 429, $headers);
    }
    return response()->json(['ok' => true, 'said' => \AlbrightLabs\CanTheyMakeSnow\Classes\DayVotes::keep($slug, $date, $answer)], 200, $headers);
});

// Drive minutes from a visitor's point (rounded) to each resort within 6 hours, by slug
// (DriveTimes): for sorting saved resorts by drive time. {minutes: null} far from any area.
Route::match(['get', 'post'], 'data/drive.json', function () {
    $lat = request()->input('lat');
    $lon = request()->input('lon');
    if (!is_numeric($lat) || !is_numeric($lon) || abs((float) $lat) > 90 || abs((float) $lon) > 180) {
        return response()->json(['error' => 'bad_point'], 422);
    }
    if (!Throttle::attempt('lookup')) {
        return response()->json(['error' => 'rate_limited'], 429);
    }
    $minutes = \AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes::bySlug((float) $lat, (float) $lon);
    return response()->json(['minutes' => $minutes], 200, ['Cache-Control' => 'private, max-age=3600']);
});

// A resort's runs and lifts for the terrain map (OpenSkiMap; © OpenStreetMap contributors, ODbL).
Route::get('resorts/{slug}/terrain.json', function ($slug) {
    $resort = preg_match('/^[a-z0-9-]{1,80}$/', $slug) ? Resort::isEnabled()->where('slug', $slug)->first(['id']) : null;
    $terrain = $resort ? \AlbrightLabs\CanTheyMakeSnow\Classes\Terrain::forResort($resort->id) : null;
    if (!$terrain) {
        return response()->json(['error' => 'not_found'], 404);
    }
    return response()->json($terrain + ['credit' => '© OpenStreetMap contributors (ODbL), via OpenSkiMap'], 200, ['Cache-Control' => 'public, max-age=86400']);
});

/**
 * Data the pages used to carry inline (about 210 KB on every page): the resort list for the
 * search box (fetched on first use) and the map's points (fetched when the map starts).
 */
Route::get('data/resorts.json', function () {
    $list = Cache::remember('ctms:data:resorts:also', 3600, fn () => \AlbrightLabs\CanTheyMakeSnow\Components\Locations::resortsList()
        ->map(fn ($r) => ['slug' => $r->slug, 'name' => $r->name, 'state' => $r->state] + array_filter(['also' => array_merge(Resort::alsoTyped($r->slug, $r->name), \AlbrightLabs\CanTheyMakeSnow\Classes\Europe::VILLAGES[$r->slug] ?? [])]))->values()->all());
    return response()->json($list, 200, ['Cache-Control' => 'public, max-age=3600']);
});
Route::get('data/map-points.json', function () {
    $points = Cache::remember('ctms:data:map-points', 300, fn () => \AlbrightLabs\CanTheyMakeSnow\Components\Locations::mapPoints(
        \AlbrightLabs\CanTheyMakeSnow\Components\Locations::resortsList(),
        \AlbrightLabs\CanTheyMakeSnow\Components\Locations::locationsList()
    ));
    return response()->json($points, 200, ['Cache-Control' => 'public, max-age=300']);
});

Route::get('embed/{slug}.json', function ($slug) {
    $headers = ['Access-Control-Allow-Origin' => '*', 'Cache-Control' => 'public, max-age=900'];
    $resort = Resort::isEnabled()->where('slug', $slug)->first();
    if (!$resort) {
        return response()->json(['error' => 'not_found'], 404, $headers);
    }
    // Every resort's facts are worked out ahead (ResortLists::warm). In the minutes after a release they may not be:
    // this answer goes without them, soon to be asked for again, and they're worked out once it has gone.
    $facts = app()->runningUnitTests() ? ResortLists::facts() : Cache::get(ResortLists::CACHE); // (read once: it's over a megabyte)
    if (!$facts) {
        $headers['Cache-Control'] = 'public, max-age=60';
        if (Cache::add('embed-facts-asked', 1, 120)) {
            defer(fn () => ResortLists::facts());
        }
    }
    $today = now()->setTimezone($resort->time_zone ?: 'America/New_York')->toDateString();
    return response()->json(Embed::data([
        'facts' => $facts[$resort->slug] ?? null,
        'lifts' => LiftStatus::openBySlug([$resort->slug])[$resort->slug] ?? null,
        'passes' => Cache::remember("embed-passes:{$resort->slug}:{$today}", 3600, fn () => Embed::passes($resort->slug, $today)),
        'slug' => $resort->slug,
        'lat' => (float) $resort->lat,
        'lon' => (float) $resort->lon,
        'name' => $resort->name,
        'state' => $resort->state,
        'stateLabel' => Resort::stateLabel($resort->state),
        'url' => $resort->url,
        'tier' => $resort->last_tier,
        'wetBulbC' => $resort->last_wet_bulb,
        'snow48In' => $resort->last_snow_48h_in,
        'smHours' => $resort->last_sm_hours_48,
        'smNextStart' => $resort->last_sm_next_start,
        'timeZone' => $resort->time_zone,
        'checkedAt' => $resort->last_checked_at,
        'daily' => $resort->last_daily ?: [],
        'verdict' => $resort->last_verdict ?: null,
    ], now()), 200, $headers);
})->where('slug', '[a-z0-9-]+');
