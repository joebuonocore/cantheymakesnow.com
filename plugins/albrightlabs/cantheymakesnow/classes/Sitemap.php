<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * The site's public pages: the one list behind sitemap.xml, the /sitemap
 * page and IndexNow. A test fails if an indexable theme page is missing.
 */
class Sitemap
{
    /**
     * Every public page except state and resort pages (which come from the
     * database), by section: path => name.
     */
    const PAGES = [
        'Forecasts' => [
            '/' => 'Home',
            '/snow-forecast' => 'Snow forecast',
            '/snowmaking-forecast' => 'Snowmaking forecast',
            '/will-it-snow' => 'Will it snow?',
            '/early-season' => 'Early-season watch',
            '/season' => 'Snowmaking season',
        ],
        'Find a resort' => [
            '/open-now' => 'Ski resorts open now',
            '/night-skiing' => 'Night skiing',
            '/ski-by-train' => 'Ski by train or bus',
            '/most-snowmaking' => 'Most snowmaking',
            '/overnight-parking' => 'Overnight parking at ski resorts',
            '/uphill-skiing' => 'Uphill skiing at ski resorts',
        ],
        'Tools' => [
            '/trip-planner' => 'Trip planner',
            '/compare' => 'Compare resorts',
            '/passes' => 'Season passes',
            '/passes/planner' => 'Pass planner',
            '/alerts' => 'Email alerts',
            '/embed' => 'Widget for your website',
        ],
        'Guides & about' => [
            '/snowmaking-guide' => 'Snowmaking guide',
            '/snowmaking-science' => 'The science of snowmaking',
            '/snowmaking-history' => 'History of snowmaking',
            '/lost-ski-areas' => 'Lost ski areas',
            '/how-it-works' => 'How it works',
            '/how-we-did' => 'How we did',
            '/features' => 'Features',
            '/privacy' => 'Privacy',
            '/sitemap' => 'Sitemap',
        ],
    ];

    /** Pages (besides state and resort pages) whose content changes with the forecast. */
    const FORECAST_PATHS = ['/', '/snow-forecast', '/snowmaking-forecast', '/early-season', '/season', '/open-now'];

    /**
     * Every public page: the pages above, the resort directory, each region
     * and state with resorts and each enabled resort.
     */
    public static function urls(): array
    {
        $paths = array_merge(...array_map('array_keys', array_values(self::PAGES)));
        return array_merge(self::absolute([...$paths, '/resorts']), self::passUrls(), self::regionUrls(), self::stateUrls(), self::resortUrls(),
            self::listUrls(), LostSkiAreas::stateUrls(), LostSkiAreas::pageUrls(), array_column(SeasonWeek::allWeeks(), 'url'), array_column(SeasonAwards::published(), 'url'));
    }

    /**
     * The pages that change with the forecast, for the daily IndexNow ping
     * and the sitemap's dates.
     */
    public static function forecastUrls(): array
    {
        // A new week's State of the season page, for the two days after it's complete.
        $newWeek = [];
        foreach (array_keys(SeasonWeek::COUNTRIES) as $country) {
            $latest = SeasonWeek::latest(null, $country);
            if ($latest && \Carbon\Carbon::parse($latest['end'])->addDays(3)->gte(\Carbon\Carbon::now('America/New_York')->startOfDay())) {
                $newWeek[] = $latest['url'];
            }
        }
        // And a new month's snow awards.
        $awards = SeasonAwards::published()[0] ?? null;
        if ($awards && \Carbon\Carbon::parse($awards['month'] . '-01')->addMonth()->addDays(3)->gte(\Carbon\Carbon::now('America/New_York')->startOfDay())) {
            $newWeek[] = $awards['url'];
        }
        return array_merge(self::absolute(self::FORECAST_PATHS), self::regionUrls(), self::stateUrls(), self::resortUrls(), $newWeek);
    }

    protected static function absolute(array $paths): array
    {
        return array_map(fn ($path) => rtrim(url('/'), '/') . $path, $paths);
    }

    /**
     * Season pass pages (/passes/ikon), for the passes this season's data covers.
     */
    public static function passUrls(): array
    {
        return self::absolute(array_map(fn ($id) => '/passes/' . $id, array_keys(Passes::current()['passes'] ?? [])));
    }

    /** The "which resorts" pages for the other parts of the world (/night-skiing/japan); North America's are in PAGES. */
    public static function listUrls(): array
    {
        return array_values(array_diff(array_keys(ResortLists::pages()), array_map(fn ($t) => ResortLists::url($t), array_keys(ResortLists::TOPICS))));
    }

    /**
     * Region pages (/resorts/northeast), for regions with at least one enabled resort.
     */
    public static function regionUrls(): array
    {
        return array_column(Resort::activeRegions(), 'url');
    }

    /**
     * State pages, for states with at least one enabled resort.
     */
    public static function stateUrls(): array
    {
        return Resort::isEnabled()->distinct()->orderBy('state')->pluck('state')
            ->map(fn ($code) => Resort::stateUrl($code))
            ->all();
    }

    /**
     * The enabled resort pages, by slug.
     */
    public static function resortUrls(): array
    {
        return Resort::isEnabled()->orderBy('slug')->pluck('slug')
            ->map(fn ($slug) => Resort::urlFor($slug))
            ->all();
    }

    /**
     * When each forecast page last got new data: [url => Carbon]. Other
     * pages have no date, rather than a made-up one.
     */
    protected static function updated(): array
    {
        $shared = self::absolute(self::FORECAST_PATHS);
        $dates = [];
        foreach (Resort::isEnabled()->whereNotNull('last_checked_at')->get(['slug', 'state', 'last_checked_at']) as $resort) {
            $regions = array_map([Resort::class, 'regionUrl'], Resort::regionsOf($resort->state));
            foreach ([$resort->url, $resort->state_url, ...$regions, ...$shared] as $url) {
                $dates[$url] = max($dates[$url] ?? null, $resort->last_checked_at);
            }
        }
        // A week's page is final the morning after it ends (the overnight rollup).
        foreach (SeasonWeek::allWeeks() as $week) {
            $dates[$week['url']] = \Carbon\Carbon::parse($week['end'], 'America/New_York')->addDay()->setTime(6, 0);
        }
        foreach (SeasonAwards::published() as $month) {
            $dates[$month['url']] = \Carbon\Carbon::parse($month['month'] . '-01', 'UTC')->addMonth()->setTime(18, 0);
        }
        return $dates;
    }

    public static function xml(): string
    {
        $updated = self::updated();
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach (self::urls() as $url) {
            $lastmod = isset($updated[$url]) ? '<lastmod>' . $updated[$url]->toAtomString() . '</lastmod>' : '';
            $xml .= '  <url><loc>' . e($url) . '</loc>' . $lastmod . '</url>' . "\n";
        }
        return $xml . '</urlset>' . "\n";
    }
}
