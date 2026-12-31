<?php namespace AlbrightLabs\CanTheyMakeSnow\Components;

use Carbon\Carbon;
use Cms\Classes\ComponentBase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Session;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory;
use AlbrightLabs\CanTheyMakeSnow\Classes\ShareImage;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowReport;
use AlbrightLabs\CanTheyMakeSnow\Models\Location;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHistory;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowOutlook;

/**
 * WeatherData Component
 *
 * Runs a lookup (address, coordinates or resort) through SnowReport and
 * exposes a single `result` (or `lookupError`) to the theme's `result`
 * partial. Used both on page load (shareable GET URLs) and through the
 * onLookup AJAX handler, and records lookups for the map.
 *
 * @link https://docs.octobercms.com/3.x/extend/cms-components.html
 */
class WeatherData extends ComponentBase
{
    const LOOKUP_DEDUPE_SECONDS = 1800;
    /** How often page views add to a resort's hourly log (each entry covers the next 3 hours too). */
    const RECORD_SECONDS = 600;

    protected SnowReport $report;

    public function init()
    {
        $this->report = new SnowReport();
    }

    public function componentDetails()
    {
        return [
            'name' => 'Weather Data Component',
            'description' => 'Retrieves weather data based on coordinates or addresses, and calculates the wet-bulb temperature.'
        ];
    }

    public function defineProperties()
    {
        return [
            'mode' => [
                'title' => 'Mode',
                'description' => "'snow' leads results with whether it will snow (the Will it snow? page); otherwise with snowmaking.",
                'type' => 'dropdown',
                'default' => 'snowmaking',
                'options' => ['snowmaking' => 'Snowmaking', 'snow' => 'Will it snow?'],
            ],
        ];
    }

    protected function snowFirst(): bool
    {
        return $this->property('mode') === 'snow';
    }

    public function onRun()
    {
        $slug = $this->param('slug');

        // Old shared links (/?resort=slug) move permanently to the resort's own page.
        if (!$slug && is_string(get('resort')) && ($resort = Resort::isEnabled()->where('slug', get('resort'))->first())) {
            return Redirect::to($resort->url, 301);
        }

        // /resorts/vermont is the state page, not a resort.
        if ($slug && ($state = Resort::stateCodeForSlug($slug))) {
            return $this->runStatePage([$state]);
        }

        // A resort that has closed for good: its state's or prefecture's page instead.
        // And a region's old address goes to its new one.
        if ($slug && ($moved = Resort::RETIRED[$slug] ?? Resort::MOVED[mb_strtolower($slug)] ?? null)) {
            return Redirect::to(Resort::stateUrl($moved), 301);
        }
        // A region's code: /resorts/ch-vs is Valais. (Google found some while the Alps were being released.)
        if ($slug && ($code = Resort::stateCodeForCode($slug))) {
            return Redirect::to(Resort::stateUrl($code), 301);
        }

        // /resorts/northeast is a region: its states together, as one page.
        if ($slug && ($region = Resort::regionForSlug($slug))) {
            return $this->runStatePage($region['codes'], $region);
        }

        // /resorts?states=NY,VT: several states on one page, for sharing. One
        // state goes to its own page; nothing usable leaves the directory.
        if (!$slug && $this->page->url === '/resorts' && get('states') !== null) {
            $codes = Resort::statesFromInput(get('states'));
            $withResorts = $codes ? Resort::isEnabled()->whereIn('state', $codes)->distinct()->pluck('state')->all() : [];
            $codes = array_values(array_filter($codes, fn ($code) => in_array($code, $withResorts, true)));
            if (count($codes) === 1) {
                return Redirect::to(Resort::stateUrl($codes[0]), 301);
            }
            if ($codes) {
                return $this->runStatePage($codes);
            }
        }

        $this->page['resortPage'] = (bool) $slug;
        $this->page['snowFirst'] = $this->snowFirst();
        $result = $this->runLookup(get('address'), get('lat'), get('lon'), $slug ?: get('resort'));

        if ($slug && !$result) {
            if (($this->page['lookupError']['code'] ?? 'resort_not_found') === 'resort_not_found') {
                $this->controller->setStatusCode(404);
                return $this->controller->run('404');
            }
            // NOAA is down, not the page: a 404 here would drop resorts from search results.
            $this->controller->setStatusCode(503);
            $this->controller->setResponseHeader('Retry-After', '600');
        }
    }

    /**
     * AJAX lookup. Updates the `result` partial and returns data the
     * browser needs to keep the URL, title and map in sync.
     */
    public function onLookup()
    {
        $slug = $this->param('slug');
        $this->page['resortPage'] = $slug && !Resort::stateCodeForSlug($slug) && !Resort::regionForSlug($slug);
        $this->page['snowFirst'] = $this->snowFirst();
        $result = $this->runLookup(post('address'), post('lat'), post('lon'), post('resort'));

        return [
            'ok' => (bool) $result,
            'shareUrl' => $result['shareUrl'] ?? null,
            'pageTitle' => $result ? ($this->snowFirst() ? $this->report->snowMetaTitle($result) : $this->report->metaTitle($result)) : null,
            'pin' => $result ? ['lat' => $result['pinLat'], 'lng' => $result['pinLon'], 'tier' => SnowmakingFacts::natural($result['resort']['slug'] ?? null) ? null : $result['answer']['tier'], 'resort' => $result['resort']['name'] ?? null] : null,
        ];
    }

    /**
     * Resolve the request into a result or an error and publish it to the page.
     * Returns the result array, or null when there is nothing to show.
     */
    protected function runLookup($address, $lat, $lon, $resortSlug = null): ?array
    {
        $this->page['query'] = is_string($address) ? trim($address) : null;
        $this->page['result'] = null;
        $this->page['lookupError'] = null;

        $report = $this->report->resolve($address, $lat, $lon, $resortSlug);
        if (!$report) {
            return null;
        }
        if (isset($report['error'])) {
            $this->page['lookupError'] = ['code' => $report['error'], 'message' => SnowReport::errorMessage($report['error'])];
            return null;
        }

        $result = $report['result'];
        if ($this->snowFirst()) {
            // Results stay on this page (resorts too) and fold into its canonical.
            $query = $report['resort'] ? ['address' => $report['resort']->label] : $result['query'];
            $result['shareUrl'] = url('will-it-snow') . '?' . http_build_query($query);
        }
        $this->page['result'] = $result;
        $this->page['query'] = $report['address'] ?: ($result['spot'] ?? $result['place']);
        // Search results get a stable title; link previews get the live YES/NO.
        $this->page->meta_title = $this->report->pageTitle($result);
        $this->page['ogTitle'] = $this->report->metaTitle($result);
        $this->page->meta_description = $this->report->metaDescription($result);
        $this->page['faq'] = $this->snowFirst() ? [] : $this->report->resortFaq($result);
        $this->page['jsonLd'] = $this->structuredData($result, $this->page['faq']);
        $this->page['shareImage'] = ShareImage::available() ? url('share.png') . '?' . http_build_query($result['query']) : null;
        if ($this->snowFirst()) {
            $this->page->meta_title = $this->report->snowPageTitle($result);
            $this->page['ogTitle'] = $this->report->snowMetaTitle($result);
            $this->page->meta_description = $this->report->snowMetaDescription($result);
            $this->page['jsonLd'] = null;
            $this->page['canonicalUrl'] = 'https://cantheymakesnow.com/will-it-snow';
            $this->page['shareImage'] = ShareImage::available() ? url('share.png') . '?' . http_build_query($result['query'] + ['mode' => 'snow']) : null;
        }

        // An out-of-date or partial forecast (NOAA trouble) mustn't be stored as just checked.
        if (!$result['degraded']) {
            $report['resort'] ? $this->recordResortLookup($report['resort'], $result) : $this->recordLookup($result);
        }
        $this->page['season'] = $report['resort'] && !$this->snowFirst() ? SeasonHistory::forResort($report['resort']) : null;
        // The model snow outlook past NOAA's snow amounts (stored by the hourly job).
        $this->page['snowOutlook'] = $report['resort'] && !$this->snowFirst()
            ? SnowOutlook::forPage($report['resort']->last_outlook, $result['daily'] ?? [], $result['timeZone'] ?? 'America/New_York', Carbon::now('UTC'))
            : [];

        return $result;
    }

    /**
     * A state's page, a region's (/resorts/northeast), or several states
     * together (/resorts?states=NY,VT): the resorts ranked and listed (theme
     * partial state-board), with a title, description, canonical and
     * breadcrumbs. 404 for a state with no resorts. The several-states view
     * is for sharing, so it's noindex (its links are still followed); state
     * and region pages are indexed.
     */
    protected function runStatePage(array $codes, ?array $region = null)
    {
        // Only states that have resorts get a table (a region may list others).
        $withResorts = Resort::isEnabled()->whereIn('state', $codes)->distinct()->pluck('state')->all();
        $codes = array_values(array_filter($codes, fn ($c) => in_array($c, $withResorts, true)));
        usort($codes, fn ($a, $b) => strcmp(Resort::SUBDIVISION_NAMES[$a] ?? $a, Resort::SUBDIVISION_NAMES[$b] ?? $b));
        $count = $codes ? Resort::isEnabled()->whereIn('state', $codes)->count() : 0;
        if (!$count) {
            $this->controller->setStatusCode(404);
            return $this->controller->run('404');
        }

        $multi = count($codes) > 1;
        $code = $codes[0];
        $name = $region ? $region['name'] : Resort::statesName($codes);
        // Before "ski resorts": "Rocky Mountain ski resorts".
        $label = $region['label'] ?? $name;
        $url = $region ? Resort::regionUrl($region['slug']) : ($multi ? Resort::statesUrl($codes) : Resort::stateUrl($code));
        // The regions above it: Japan, then Tohoku, above Iwate; Japan above Tohoku.
        $parents = Resort::regionSteps($region ? array_filter([$region['parent'] ?? null]) : ($multi ? [] : Resort::regionsOf($code)));
        $this->page['resortPage'] = false;
        $this->page['statePage'] = [
            'code' => $code, 'codes' => $codes, 'multi' => $multi, 'name' => $name, 'label' => $label, 'url' => $url, 'count' => $count,
            'where' => $region ? $region['where'] : ($multi ? $name : Resort::whereName($code)),
            // NOAA for US states, Open-Meteo for Canadian provinces, both when mixed.
            'sourceName' => implode(' and ', array_unique(array_map(fn ($c) => Resort::countryOf($c) === 'US' ? 'NOAA' : 'Open-Meteo', $codes))),
            'region' => $region ? $region['slug'] : null,
            // Lost ski areas in the region's states without resorts (Kentucky, Rhode Island...).
            'lostExtra' => $region ? \AlbrightLabs\CanTheyMakeSnow\Classes\LostSkiAreas::extraForRegion($region['slug']) : [],
            'parents' => $parents,
            // A country's regions, on its page (Japan's links Hokkaido, Tohoku, Kanto...).
            'regions' => $region && in_array($region['slug'], array_column(Resort::REGIONS, 'parent'), true)
                ? array_values(array_filter(Resort::groupsFor(Resort::countryOf($code)), fn ($g) => array_intersect($g['codes'], $codes))) : [],
            'states' => array_map(fn ($c) => ['code' => $c, 'name' => Resort::SUBDIVISION_NAMES[$c], 'url' => Resort::stateUrl($c)], $codes),
        ];
        if ($region) {
            $this->page['canonicalUrl'] = 'https://cantheymakesnow.com/resorts/' . $region['slug'];
        } elseif ($multi) {
            $this->page['canonicalUrl'] = 'https://cantheymakesnow.com/resorts?states=' . implode(',', $codes);
        } else {
            $this->page['canonicalUrl'] = 'https://cantheymakesnow.com/resorts/' . Resort::stateSlug($code);
        }
        $this->page['noindex'] = $multi && !$region;
        $this->page->meta_title = "{$label} Ski Resorts: Snow Report & Snow Forecast | Can They Make Snow?";
        // Name the best-known resorts (most looked up), so the snippet matches searches for them.
        $names = Resort::isEnabled()->whereIn('state', $codes)->popular()->limit(3)->pluck('name')->all();
        if ($count > 3) {
            $names[] = ($count - 3) . ' more';
        }
        $last = array_pop($names);
        $listed = $names ? implode(', ', $names) . " and {$last}" : $last;
        $this->page->meta_description = "{$label} ski resort snow report and forecast for {$listed}: " . ($count === 1 ? 'whether it' : 'which') . " can make snow right now, snowmaking hours and new snow over the next 48 hours, live from " . implode(' and ', array_unique(array_map(fn ($c) => Resort::countryOf($c) === 'US' ? 'NOAA' : 'Open-Meteo', $codes))) . ".";

        if ($multi && !$region) {
            return;
        }
        // Questions about skiing there, answered from its resorts: shown on the page and as FAQ data.
        $this->page['stateFaq'] = $faq = \AlbrightLabs\CanTheyMakeSnow\Classes\ResortLists::answers($codes, $this->page['statePage']['where']);
        $home = rtrim(url('/'), '/') . '/';
        // Ski resorts › (Regions ›) State: each state page sits under its regions.
        $trail = [['name' => 'Can They Make Snow?', 'item' => $home], ['name' => 'Ski resorts', 'item' => $home . 'resorts']];
        foreach ($parents as $parent) {
            $trail[] = ['name' => $parent['name'], 'item' => $parent['url']];
        }
        $trail[] = ['name' => $name, 'item' => $url];
        $this->page['jsonLd'] = [
            '@context' => 'https://schema.org',
            '@graph' => [
                ['@type' => 'CollectionPage', 'name' => "{$label} ski resorts: snow and snowmaking forecast", 'url' => $url],
                ['@type' => 'BreadcrumbList', 'itemListElement' => array_map(
                    fn ($step, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $step['name'], 'item' => $step['item']],
                    $trail, array_keys($trail)
                )],
                ...self::faqData($faq),
            ],
        ];
    }

    /** The rest of a resort's data, each only where its page shows it: links, usual lift hours in season, night skiing and snowmaking. */
    protected static function resortData(array $r): array
    {
        $facts = $r['seasonFacts'] ?? null;
        $links = array_values(array_map(fn ($l) => $l[1], array_filter($r['profile']['links'] ?? [], fn ($l) => in_array($l[0], ['Official website', 'Wikipedia'], true))));
        $names = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];
        $dates = $facts ? \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonFacts::dates($facts) : [];
        // (Hours only for one that's open, or from the day it plans to open: a week with no dates reads as "open now".)
        $kind = $facts ? \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonFacts::open($facts) : null;
        $tell = in_array($kind, ['running', 'idle', 'open', 'maybe', 'shut'], true) || ($kind === 'not-yet' && ($dates['opens'] ?? '') > $facts['date']);
        $hours = $tell && $r['liftHours'] ? array_map(fn ($w) => ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => array_map(fn ($d) => $names[$d], $w['days']), 'opens' => $w['opens'], 'closes' => $w['closes']]
            + array_filter(['validFrom' => $dates['opens'] ?? null, 'validThrough' => $dates['closes'] ?? null]), \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::usualWeek($facts['entry'])) : [];
        $has = array_filter(['Night skiing' => !empty($r['nightSkiing']) ? true : null, 'Snowmaking' => isset($r['snowmakingFacts']['none']) ? !$r['snowmakingFacts']['none'] : null], fn ($v) => $v !== null);
        return array_filter([
            'sameAs' => $links,
            'openingHoursSpecification' => $hours,
            'amenityFeature' => array_map(fn ($k, $v) => ['@type' => 'LocationFeatureSpecification', 'name' => $k, 'value' => $v], array_keys($has), $has),
        ]);
    }

    /** FAQ data for the questions a page shows, so the two can't drift: a list of one, or empty. */
    protected static function faqData(array $faq): array
    {
        return $faq ? [['@type' => 'FAQPage', 'mainEntity' => array_map(fn ($item) => ['@type' => 'Question', 'name' => $item['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['a']]], $faq)]] : [];
    }

    /**
     * schema.org data for a resort page: the ski resort and its breadcrumb trail.
     */
    protected function structuredData(array $result, array $faq = []): ?array
    {
        if (empty($result['resort'])) {
            return null;
        }
        $r = $result['resort'];
        $home = rtrim(url('/'), '/') . '/';

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                [
                    '@type' => 'SkiResort',
                    'name' => $r['name'],
                    'url' => $r['url'],
                    'address' => ['@type' => 'PostalAddress', 'addressRegion' => Resort::stateLabel($r['state']), 'addressCountry' => $r['country'] ?? 'US'],
                    'geo' => ['@type' => 'GeoCoordinates', 'latitude' => $result['pinLat'], 'longitude' => $result['pinLon']]
                        + (!empty($r['baseFt']) ? ['elevation' => round($r['baseFt'] / 3.28084) . ' m'] : []),
                ] + self::resortData($r),
                [
                    '@type' => 'BreadcrumbList',
                    // Ski resorts › (Regions ›) State › Resort.
                    'itemListElement' => array_map(
                        fn ($step, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $step[0], 'item' => $step[1]],
                        $trail = [
                            ['Can They Make Snow?', $home],
                            ['Ski resorts', $home . 'resorts'],
                            ...array_map(fn ($region) => [$region['name'], $region['url']], $r['regions'] ?? []),
                            [$r['stateName'], $r['stateUrl']],
                            [$r['name'], $r['url']],
                        ],
                        array_keys($trail)
                    ),
                ],
                ...self::faqData($faq),
            ],
        ];
    }

    /**
     * Count a lookup against the city/state and keep its map pin current.
     * A city is counted once per visitor session per LOOKUP_DEDUPE_SECONDS.
     */
    protected function recordLookup(array $result)
    {
        if (!$result['city'] || !$result['state']) {
            return;
        }

        $sessionKey = 'cantheymakesnow.recent_lookups';
        $locationKey = "{$result['city']}|{$result['state']}";
        $recent = array_filter(
            (array) Session::get($sessionKey, []),
            fn ($at) => $at > time() - self::LOOKUP_DEDUPE_SECONDS
        );

        $pin = ['lat' => $result['pinLat'], 'lon' => $result['pinLon']];
        $attributes = ['city' => $result['city'], 'state' => $result['state']];
        try {
            $location = Location::firstOrCreate($attributes, $pin);
        } catch (QueryException $e) {
            // Lost a race with a concurrent first lookup of the same city.
            $location = Location::where($attributes)->first();
        }

        if (!$location) {
            return;
        }

        $updates = [];
        if ($result['hasCityCoords'] || is_null($location->lat) || is_null($location->lon)) {
            $updates = $pin;
        }

        $query = Location::whereKey($location->getKey());
        if (isset($recent[$locationKey])) {
            $query->update($updates + ['last_looked_up_at' => Carbon::now()] + $this->conditions($result));
        } else {
            $query->increment('lookups', 1, $updates + ['last_looked_up_at' => Carbon::now()] + $this->conditions($result));
            $recent[$locationKey] = time();
        }

        Session::put($sessionKey, $recent);
    }

    /**
     * Count a resort lookup (once per session per LOOKUP_DEDUPE_SECONDS)
     * and remember its latest conditions (for the map and boards) and hours (for the log).
     */
    protected function recordResortLookup(Resort $resort, array $result)
    {
        $sessionKey = 'cantheymakesnow.recent_resorts';
        $recent = array_filter(
            (array) Session::get($sessionKey, []),
            fn ($at) => $at > time() - self::LOOKUP_DEDUPE_SECONDS
        );

        $conditions = Resort::conditionsFrom($result) + ['last_checked_at' => Carbon::now()];
        $query = Resort::whereKey($resort->getKey());
        if (isset($recent[$resort->slug])) {
            $query->update($conditions);
        } else {
            $query->increment('lookups', 1, $conditions);
            ResortHistory::countLookup($resort->id, $resort->time_zone, Request::userAgent());
            $recent[$resort->slug] = time();
        }
        // The scheduled refreshes keep the hourly log; page views add to it, but not on every one of a rush.
        if (Cache::add("ctms:recorded:{$resort->id}", 1, self::RECORD_SECONDS)) {
            ResortHistory::record($resort->id, $result);
        }

        Session::put($sessionKey, $recent);
    }

    protected function conditions(array $result): array
    {
        return [
            'last_wet_bulb' => round($result['answer']['wetBulbC'], 2),
            'last_tier' => $result['answer']['tier'],
        ];
    }

}
