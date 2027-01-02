<?php namespace AlbrightLabs\CanTheyMakeSnow;

use Backend;
use Cms\Classes\Content;
use Cms\Classes\Layout;
use Cms\Classes\Page;
use Cms\Classes\Partial;
use AlbrightLabs\CanTheyMakeSnow\Classes\ShareImage;
use AlbrightLabs\CanTheyMakeSnow\Classes\Units;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use System\Classes\PluginBase;

/**
 * Plugin Information File
 *
 * @link https://docs.octobercms.com/3.x/extend/system/plugins.html
 */
class Plugin extends PluginBase
{
    /**
     * pluginDetails about this plugin.
     */
    public function pluginDetails()
    {
        return [
            'name' => 'CanTheyMakeSnow',
            'description' => 'A base plugin for cantheymakesnow.com that tracks lookup locations.',
            'author' => 'Albright Labs LLC',
            'icon' => 'icon-snowflake'
        ];
    }

    /**
     * register method, called when the plugin is first registered.
     */
    public function register()
    {
        $this->registerConsoleCommand('ctms.send-alerts', \AlbrightLabs\CanTheyMakeSnow\Console\SendAlerts::class);
        $this->registerConsoleCommand('ctms.send-weekend', \AlbrightLabs\CanTheyMakeSnow\Console\SendWeekend::class);
        $this->registerConsoleCommand('ctms.send-good-days', \AlbrightLabs\CanTheyMakeSnow\Console\SendGoodDays::class);
        $this->registerConsoleCommand('ctms.send-trips', \AlbrightLabs\CanTheyMakeSnow\Console\SendTrips::class);
        $this->registerConsoleCommand('ctms.log-verdicts', \AlbrightLabs\CanTheyMakeSnow\Console\LogVerdicts::class);
        $this->registerConsoleCommand('ctms.verdict-check', \AlbrightLabs\CanTheyMakeSnow\Console\VerdictCheck::class);
        $this->registerConsoleCommand('ctms.learn-wind-limits', \AlbrightLabs\CanTheyMakeSnow\Console\LearnWindLimits::class);
        $this->registerConsoleCommand('ctms.resort-facts-worklist', \AlbrightLabs\CanTheyMakeSnow\Console\ResortFactsWorklist::class);
        $this->registerConsoleCommand('ctms.import-drive-times', \AlbrightLabs\CanTheyMakeSnow\Console\ImportDriveTimes::class);
        $this->registerConsoleCommand('ctms.prune-cache', \AlbrightLabs\CanTheyMakeSnow\Console\PruneCache::class);
        $this->registerConsoleCommand('ctms.send-pass-news', \AlbrightLabs\CanTheyMakeSnow\Console\SendPassNews::class);
        $this->registerConsoleCommand('ctms.indexnow', \AlbrightLabs\CanTheyMakeSnow\Console\SubmitIndexNow::class);
        $this->registerConsoleCommand('ctms.refresh-resorts', \AlbrightLabs\CanTheyMakeSnow\Console\RefreshResorts::class);
        $this->registerConsoleCommand('ctms.rollup', \AlbrightLabs\CanTheyMakeSnow\Console\Rollup::class);
        $this->registerConsoleCommand('ctms.check-passes', \AlbrightLabs\CanTheyMakeSnow\Console\CheckPasses::class);
        $this->registerConsoleCommand('ctms.import-ski-areas', \AlbrightLabs\CanTheyMakeSnow\Console\ImportSkiAreas::class);
        $this->registerConsoleCommand('ctms.season-awards', \AlbrightLabs\CanTheyMakeSnow\Console\SeasonAwards::class);
        $this->registerConsoleCommand('ctms.import-terrain', \AlbrightLabs\CanTheyMakeSnow\Console\ImportTerrain::class);
        $this->registerConsoleCommand('ctms.import-lost-ski-areas', \AlbrightLabs\CanTheyMakeSnow\Console\ImportLostSkiAreas::class);
        $this->registerConsoleCommand('ctms.import-hostels', \AlbrightLabs\CanTheyMakeSnow\Console\ImportHostels::class);
        $this->registerConsoleCommand('ctms.refresh-stations', \AlbrightLabs\CanTheyMakeSnow\Console\RefreshStations::class);
        $this->registerConsoleCommand('ctms.track-record', \AlbrightLabs\CanTheyMakeSnow\Console\TrackRecord::class);
        $this->registerConsoleCommand('ctms.refresh-status', \AlbrightLabs\CanTheyMakeSnow\Console\RefreshStatus::class);
    }

    /**
     * registerSchedule: check alerts hourly, refresh every resort's forecast
     * just after the hour and the changeable ones every 15 minutes between,
     * roll the log up into days and season bests at ten to, and ping
     * IndexNow daily (the host already runs
     * `php artisan schedule:run` every minute).
     */
    public function registerSchedule($schedule)
    {
        $schedule->command('ctms:send-alerts')->hourly()->withoutOverlapping(30);
        // The Thursday "where to ski this weekend" email (opt-in, area subscribers).
        $schedule->command('ctms:send-weekend')->hourlyAt(5)->days([4, 5])->timezone('UTC')->withoutOverlapping(30);
        // Good-day alerts: hourly, each subscription checked between 5 and 9 PM its local time (GoodDays).
        $schedule->command('ctms:send-good-days')->hourlyAt(10)->withoutOverlapping(30);
        // Trip watch: hourly, each trip looked at once between 5 and 9 PM where it is (TripWatch).
        $schedule->command('ctms:send-trips')->hourlyAt(15)->withoutOverlapping(30);
        // "Should I go?" against the lift feeds: the day's rating from 9 AM, lifts at 11 AM and 2 PM (local).
        $schedule->command('ctms:log-verdicts')->hourlyAt(45)->withoutOverlapping(20);
        // Each mountain's wind limit from the logged gusts and lift holds.
        $schedule->command('ctms:learn-wind-limits')->weeklyOn(1, '6:30')->timezone('America/New_York');
        // Pass sale alerts (on sale, price rises, sales ending), from the pass data.
        $schedule->command('ctms:send-pass-news')->dailyAt('10:00')->timezone('America/New_York')->withoutOverlapping(30);
        // Just after the hour, so every resort shows this hour's answer (RefreshResorts).
        $schedule->command('ctms:refresh-resorts')->hourlyAt(2)->withoutOverlapping(50);
        // Between the hourly runs: resorts whose answer may change soon (near the
        // snowmaking line, snow due, most viewed), if not checked in the last 14 minutes.
        $schedule->command('ctms:refresh-resorts --priority')->cron('17,32,47 * * * *')->withoutOverlapping(14);
        $schedule->command('ctms:rollup')->hourlyAt(50)->withoutOverlapping(40);
        // Who's open, their hours, nights and dates, for state pages and the "which resorts" lists.
        $schedule->call(fn () => \AlbrightLabs\CanTheyMakeSnow\Classes\ResortLists::warm())->name('ctms-resort-facts')->everyTenMinutes()->withoutOverlapping(5);
        // How we did (/how-we-did): yesterday is over everywhere we rate by then.
        $schedule->command('ctms:track-record')->dailyAt('10:25')->withoutOverlapping(60);
        $schedule->command('ctms:season-awards')->hourlyAt(55)->withoutOverlapping(20);
        $schedule->command('ctms:indexnow')->dailyAt('11:00');
        $schedule->command('ctms:prune-cache')->dailyAt('08:40')->withoutOverlapping(30);
        // The latest weather station readings in Japan, Canada, Austria and Switzerland (StationReadings).
        $schedule->command('ctms:refresh-stations')->cron('12,42 * * * *')->withoutOverlapping(20);
        // Live lift and trail status (only 6 AM to 6 PM at each resort; RefreshStatus).
        $schedule->command('ctms:refresh-status')->cron('8,38 * * * *')->withoutOverlapping(25);
        // Monthly: resort profiles (OpenSkiMap ski areas, Wikidata), then their runs and lifts.
        $schedule->command('ctms:import-ski-areas')->monthlyOn(3, '4:10')->timezone('America/New_York')->withoutOverlapping(120)->runInBackground();
        $schedule->command('ctms:import-terrain')->monthlyOn(3, '5:40')->timezone('America/New_York')->withoutOverlapping(120)->runInBackground();
        // Lost ski areas (R10): the closed ones, with any mapped runs and lifts.
        $schedule->command('ctms:import-lost-ski-areas')->monthlyOn(3, '6:40')->timezone('America/New_York')->withoutOverlapping(120)->runInBackground();
        // Mondays: have the pass websites changed their data (PassCheck)?
        // Unconfirmed alert sign-ups are deleted once their link has expired.
        $schedule->call(fn () => \AlbrightLabs\CanTheyMakeSnow\Models\Subscription::prunePending())->dailyAt('04:20')->timezone('America/New_York')->name('ctms:prune-pending')->withoutOverlapping();
        $schedule->command('ctms:check-passes')->weeklyOn(1, '9:15')->timezone('America/New_York');
    }

    /**
     * boot method, called right before the request route.
     */
    public function boot()
    {
        // Copies of public pages, for when the server is swamped (PageCopies).
        if (!$this->app->runningInConsole() || $this->app->runningUnitTests()) {
            $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->prependMiddleware(\AlbrightLabs\CanTheyMakeSnow\Classes\PageCopies::class);
        }

        // The CMS's visit log is off (config/dashboard.php): browsers that got its cookie before January 2, 2027 drop it.
        \Event::listen('cms.page.display', function () {
            if (request()->cookies->has('oc_clid')) {
                \Cookie::queue(\Cookie::forget('oc_clid'));
            }
        });

        // Forge deploys each release into its own folder but shares storage/,
        // and October keys compiled Twig templates by theme path alone. A copy
        // compiled from the previous release just before the switch looks
        // newer than the new release's files, so it kept being served. Keying
        // by release folder too means every release compiles its own.
        $release = substr(md5(base_path()), 0, 8);
        foreach ([Page::class, Layout::class, Partial::class, Content::class] as $class) {
            $class::extend(function ($object) use ($release) {
                $object->bindEvent('cmsObject.getTwigCacheKey', fn ($key) => "{$key}@{$release}");
            });
        }
    }

    /**
     * registerComponents used by the frontend.
     */
    public function registerComponents()
    {
        return [
            'AlbrightLabs\CanTheyMakeSnow\Components\WeatherData' => 'WeatherData',
            'AlbrightLabs\CanTheyMakeSnow\Components\Locations' => 'Locations',
            'AlbrightLabs\CanTheyMakeSnow\Components\Alerts' => 'Alerts',
        ];
    }

    /**
     * registerMailLayouts: branded layout used by every email this plugin sends.
     */
    public function registerMailLayouts()
    {
        return [
            'ctms' => 'albrightlabs.cantheymakesnow::mail.layout-ctms',
        ];
    }

    /**
     * registerMailTemplates: alert emails and the opt-in/manage messages.
     */
    public function registerMailTemplates()
    {
        return [
            'albrightlabs.cantheymakesnow::mail.confirm',
            'albrightlabs.cantheymakesnow::mail.manage',
            'albrightlabs.cantheymakesnow::mail.alert',
            'albrightlabs.cantheymakesnow::mail.trip',
        ];
    }

    /**
     * registerMarkupTags: `temp`, `snow`, `snowRange`, `speed`,
     * `height`, `distance` and `area` render a value in both unit systems; the theme shows one via the
     * html[data-units] attribute. `tempSvg` does the same with <tspan>s for
     * use inside SVG <text>. Output is numeric only. The second unit sits in
     * " (" and ")" that are never shown (.u-x), so search snippets, AI
     * assistants and copied text read "28°F (−2°C)", not "28°F−2°C".
     */
    public function registerMarkupTags()
    {
        $both = fn (callable $format) => '<span class="t"><span class="u-f">' . e($format('f')) . '</span>'
            . '<span class="u-x"> (</span><span class="u-c">' . e($format('c')) . '</span><span class="u-x">)</span></span>';

        return [
            'functions' => [
                // The country switch: its choices, in the menu's groups.
                'countryChoices' => fn () => array_map([\AlbrightLabs\CanTheyMakeSnow\Classes\Scopes::class, 'get'], array_keys(\AlbrightLabs\CanTheyMakeSnow\Classes\Scopes::ALL)),
                'countryMenu' => fn () => array_map(fn ($keys) => array_map([\AlbrightLabs\CanTheyMakeSnow\Classes\Scopes::class, 'get'], $keys), \AlbrightLabs\CanTheyMakeSnow\Classes\Scopes::MENU),
                'pagePartial' => fn () => \AlbrightLabs\CanTheyMakeSnow\Classes\Scopes::partial(),
                'arrivedWith' => fn () => \AlbrightLabs\CanTheyMakeSnow\Classes\Scopes::requested()[0],
                // Site-wide card for pages without a lookup result (null if it can't be drawn).
                'defaultShareImage' => fn () => ShareImage::available() ? url('share.png') : null,
                // Every state and province with an enabled resort, by name, for the footer's links.
                'resortStates' => fn () => collect(Resort::activeStates())
                    ->map(fn ($code) => ['name' => Resort::SUBDIVISION_NAMES[$code] ?? $code, 'country' => Resort::countryOf($code), 'url' => Resort::stateUrl($code)])
                    ->sortBy('name')->values()->all(),
                // Regions with an enabled resort (Resort::REGIONS), for the footer and directory.
                'resortRegions' => fn () => Resort::activeRegions(),
                // The next day's rating beside a resort in a list: "Sat Good" (NextDay), or nothing.
                'ratingPill' => [fn ($slug) => \AlbrightLabs\CanTheyMakeSnow\Classes\NextDay::pill((string) $slug), 'options' => ['is_safe' => ['html']]],
                // A row of the overnight parking and uphill lists, in words.
                'rule' => fn ($row) => \AlbrightLabs\CanTheyMakeSnow\Classes\SkiCulture::listed((array) $row),
                'findLinks' => fn () => \AlbrightLabs\CanTheyMakeSnow\Classes\ResortLists::footer(),
                // This season's pass products, grouped by pass, for the "your pass" pickers.
                'passChoices' => fn () => \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::choices(),
                // Season strips (Nov–Apr, blackout days shaded): for a list of ranges, or for a whole product.
                'passStrip' => fn ($ranges) => ($season = \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::current())
                    ? \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::strip((array) $ranges, $season, \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::today()) : null,
                'productStrip' => fn ($productId) => \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::productStrip((string) $productId),
                // "90% of trails have snowmaking" for a resort slug, or null (SnowmakingFacts).
                'snowmakingLine' => fn ($slug) => \AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts::shortLine((string) $slug),
                'snowmakingFacts' => fn ($slug) => \AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts::forSlug((string) $slug),
                // Lost ski areas (R10): a state's list, when it has any.
                'lostSkiAreasUrl' => fn ($code) => \AlbrightLabs\CanTheyMakeSnow\Classes\LostSkiAreas::stateUrlIfAny((string) $code),
                'lostSkiAreaPages' => fn ($code) => \AlbrightLabs\CanTheyMakeSnow\Classes\LostSkiAreas::statePages((string) $code),
                // State of the season: every completed week, newest first (/season).
                'seasonWeeks' => fn ($country = 'NA') => \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonWeek::weeks(null, (string) $country),
                // Resort pages: ratings that moved since yesterday, and our record there (TrackRecord, DayVotes).
                'ratingsMoved' => fn ($slug, $days) => \AlbrightLabs\CanTheyMakeSnow\Classes\TrackRecord::moved((string) $slug, (array) $days),
                'dayHours' => fn ($slug, $date, $state = null) => \AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours::dayText((string) $slug, (string) $date, $state),
                'recordAt' => fn ($slug) => \AlbrightLabs\CanTheyMakeSnow\Classes\TrackRecord::at((string) $slug),
                // Snow awards: every month that has them, newest first (/season).
                'seasonAwards' => fn () => \AlbrightLabs\CanTheyMakeSnow\Classes\SeasonAwards::published(),
            ],
            'filters' => [
                // A resort's state shown beside its name: "VT", "BC", or a prefecture's name ("Hokkaido").
                'stateLabel' => fn ($code) => Resort::stateLabel($code),
                // The country switch's code for a state, province or prefecture: "us", "ca" or "jp".
                'cc' => fn ($code) => strtolower(Resort::countryOf($code)),
                'temp' => fn ($celsius, $decimals = 0) => $celsius === null ? ''
                    : $both(fn ($u) => Units::temp($celsius, $u, $decimals)),
                'tempSvg' => fn ($celsius, $decimals = 0) => $celsius === null ? ''
                    : '<tspan class="u-f">' . Units::temp($celsius, 'f', $decimals) . '</tspan>'
                        . '<tspan class="u-x"> (</tspan><tspan class="u-c">' . Units::temp($celsius, 'c', $decimals) . '</tspan><tspan class="u-x">)</tspan>',
                'snow' => fn ($inches) => $inches === null ? ''
                    : $both(fn ($u) => Units::snow($inches, $u)),
                'snowText' => fn ($inches, $system = 'f') => $inches === null ? '' : Units::snow($inches, $system),
                'snowRange' => fn ($range) => empty($range) ? ''
                    : $both(fn ($u) => Units::snowRange($range['lo'], $range['hi'], $u)),
                'speed' => fn ($mph) => $mph === null ? ''
                    : $both(fn ($u) => Units::speed($mph, $u)),
                // Heights (feet stored), distances (miles) and areas (acres; `area(total)` for "600 of 1,509 acres").
                'height' => fn ($feet) => $feet === null ? '' : $both(fn ($u) => Units::height($feet, $u)),
                'distance' => fn ($miles) => $miles === null ? '' : $both(fn ($u) => Units::distance($miles, $u)),
                'runLength' => fn ($miles) => $miles === null ? '' : $both(fn ($u) => Units::length($miles, $u)),
                // A distance someone picked, as the menus round it: "100 miles", "160 km" (site.js radiusText).
                'radius' => fn ($miles) => $both(fn ($u) => $u === 'f' ? "{$miles} miles" : (int) (round($miles * 0.1609344) * 10) . ' km'),
                'area' => fn ($acres, $of = null) => $acres === null ? '' : $both(fn ($u) => Units::area($acres, $u, $of)),
                // A price in its own currency: {{ 77800|money('JPY') }} is ¥77,800.
                'money' => fn ($amount, $currency = 'USD') => $amount === null ? '' : Units::money((float) $amount, $currency),
                // The unit of a rendered height, distance or area set small, for headline figures.
                'unitSmall' => fn ($html) => preg_replace('#([\d.,]+) (ft|m|mi|km|acres?|ha)</span>#', '$1<small> $2</small></span>', (string) $html),
                // Both at once, for attributes and other plain text: "3,882 ft (1,183 m)".
                'heightText' => fn ($feet) => $feet === null ? '' : Units::height($feet, 'f') . ' (' . Units::height($feet, 'c') . ')',
                // Text from outside (lift names, a typed place) in Markdown emails: no URLs, and the
                // characters that make links and images escaped, so it can't become a link or a picture.
                'md' => fn ($text) => preg_replace('/([\\\\`\[\]!])/', '\\\\$1', trim(preg_replace('#\b(?:https?://|www\.)\S+#i', '', (string) $text))),
                // An equation, typeset (Formula).
                'formula' => [fn ($text) => \AlbrightLabs\CanTheyMakeSnow\Classes\Formula::html((string) $text), 'options' => ['is_safe' => ['html']]],
                // JSON for <script> blocks: < > and & as \u escapes, so no value from outside (a name with
                // "<!--" or "</script>") can end the block or change how the page parses.
                'jsonScript' => fn ($value) => json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP),
            ],
        ];
    }

    /**
     * registerNavigation used by the backend.
     */
    public function registerNavigation()
    {
        return [
            'locations' => [
                'label' => 'Locations',
                'url' => Backend::url('albrightlabs/cantheymakesnow/resorts'),
                'icon' => 'icon-snowflake-o',
                // The site's own mark (same as favicon.svg).
                'iconSvg' => 'plugins/albrightlabs/cantheymakesnow/assets/images/logo.svg',
                'permissions' => ['albrightlabs.cantheymakesnow'],
                'order' => 500,
                'sideMenu' => [
                    'resorts' => [
                        'label' => 'Resorts',
                        'icon' => 'icon-area-chart',
                        'url' => Backend::url('albrightlabs/cantheymakesnow/resorts'),
                        'permissions' => ['albrightlabs.cantheymakesnow'],
                    ],
                    'locations' => [
                        'label' => 'Locations',
                        'icon' => 'icon-map-marker',
                        'url' => Backend::url('albrightlabs/cantheymakesnow/locations'),
                        'permissions' => ['albrightlabs.cantheymakesnow'],
                    ],
                ],
            ],
            'subscribers' => [
                'label' => 'Subscribers',
                'url' => Backend::url('albrightlabs/cantheymakesnow/subscribers'),
                'icon' => 'icon-users',
                'iconSvg' => 'plugins/albrightlabs/cantheymakesnow/assets/images/subscribers.png',
                'permissions' => ['albrightlabs.cantheymakesnow'],
                'order' => 501,
            ],
        ];
    }

    /**
     * registerPermissions used by the backend.
     */
    public function registerPermissions()
    {
        return [
            'albrightlabs.cantheymakesnow' => [
                'tab' => 'CanTheyMakeSnow',
                'label' => 'Manage locations, resorts and subscribers',
            ],
        ];
    }
}
