<?php namespace AlbrightLabs\CanTheyMakeSnow\Components;

use AlbrightLabs\CanTheyMakeSnow\Classes\AreaResolver;
use AlbrightLabs\CanTheyMakeSnow\Classes\CompareFacts;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\PassPages;
use AlbrightLabs\CanTheyMakeSnow\Classes\PassPlanner;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory;
use AlbrightLabs\CanTheyMakeSnow\Classes\Sitemap;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowBoard;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingHistory;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeatherService;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripPlanner;
use Carbon\Carbon;
use AlbrightLabs\CanTheyMakeSnow\Classes\Units;
use AlbrightLabs\CanTheyMakeSnow\Models\Location;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

use Cms\Classes\ComponentBase;

/**
 * Locations Component
 *
 * @link https://docs.octobercms.com/3.x/extend/cms-components.html
 */
class Locations extends ComponentBase
{
    /** Elevation the snowmaking guide's wet-bulb chart is worked out for. */
    const CHART_ELEVATION_FT = 3000;

    public function componentDetails()
    {
        return [
            'name' => 'Locations Component',
            'description' => 'Looked-up cities and curated resorts for the map and search.'
        ];
    }

    /**
     * @link https://docs.octobercms.com/3.x/element/inspector-types.html
     */
    public function defineProperties()
    {
        return [];
    }

    /** What a correction can be about (the select on resort pages). */
    const CORRECTION_FIELDS = ['opened' => 'Year opened', 'rules' => 'Parking, camping or house rules', 'owner' => 'Owner or operator', 'trails' => 'Trails', 'lifts' => 'Lifts', 'links' => 'Website or links', 'map' => 'Terrain map', 'status' => 'Lift and trail status', 'other' => 'Something else'];

    /**
     * "Suggest a correction" on a resort page: saved, and emailed to the
     * admin address. A filled-in "website" field is a bot (it's hidden).
     */
    public function onSuggestCorrection()
    {
        $reply = fn (bool $ok, string $message) => ['ok' => $ok, 'message' => $message];
        // Posted arrays (where a string belongs) count as empty rather than erroring.
        $text = fn (string $key) => is_string(post($key)) ? (string) post($key) : '';
        if (trim($text('website')) !== '') {
            return $reply(true, 'Thanks! We\'ll take a look.');
        }
        $field = $text('field');
        $message = trim($text('message'));
        $email = trim($text('email'));
        $resort = Resort::isEnabled()->where('slug', $text('resort'))->first();
        if (!$resort || !isset(self::CORRECTION_FIELDS[$field])) {
            return $reply(false, 'Something went wrong. Please reload the page and try again.');
        }
        if (mb_strlen($message) < 5 || mb_strlen($message) > 1000) {
            return $reply(false, 'Please say what\'s wrong (up to 1,000 characters).');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $reply(false, 'That email address doesn\'t look right. It\'s optional, so you can leave it out.');
        }
        if (!\AlbrightLabs\CanTheyMakeSnow\Classes\Throttle::attempt('correction') || !\AlbrightLabs\CanTheyMakeSnow\Classes\Throttle::attemptLong('correction')) {
            return $reply(false, 'Too many corrections from your connection. Please try again later.');
        }
        \Illuminate\Support\Facades\DB::table('albrightlabs_cantheymakesnow_corrections')->insert([
            'resort_id' => $resort->id, 'field' => $field, 'message' => $message, 'email' => $email ?: null,
            'ip_hash' => hash('sha256', \AlbrightLabs\CanTheyMakeSnow\Classes\Throttle::clientIp() . config('app.key')),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($to = config('services.ctms.admin_email')) {
            try {
                \Illuminate\Support\Facades\Mail::raw(implode("\n", [
                    "A correction for {$resort->name} ({$resort->url}):",
                    '',
                    'About: ' . self::CORRECTION_FIELDS[$field],
                    '',
                    $message,
                    '',
                    $email ? "From: {$email}" : 'No email given.',
                ]), function ($m) use ($to, $resort, $email) {
                    $m->to($to)->subject("Correction suggested: {$resort->name}");
                    if ($email) {
                        $m->replyTo($email);
                    }
                });
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Correction email failed: ' . $e->getMessage());
            }
        }
        return $reply(true, 'Thanks! We\'ll check it and fix the page.');
    }

    /**
     * Enabled resorts grouped by state or province: US states A–Z, then
     * Canadian provinces A–Z, for the resort directory. Returns [['code' =>
     * 'VT', 'name' => 'Vermont', 'country' => 'US', 'url' => state page, 'resorts' => Resort[]], ...].
     */
    public function resortsByState(): array
    {
        return Resort::isEnabled()->orderBy('name')->get(['id', 'slug', 'name', 'state', 'base_elev_ft', 'summit_elev_ft']) // (without its forecast)
            ->groupBy('state')
            ->map(fn ($resorts, $code) => ['code' => $code, 'name' => Resort::SUBDIVISION_NAMES[$code] ?? $code, 'country' => Resort::countryOf($code), 'url' => Resort::stateUrl($code), 'resorts' => $resorts])
            ->sortBy(fn ($g) => Resort::countryRank($g['country']) . $g['name'])
            ->values()
            ->all();
    }

    /**
     * The site's pages by section, for /sitemap (Sitemap::PAGES). State and
     * resort pages come from resortsByState().
     */
    public function sitemapPages(): array
    {
        // Each season pass page sits under "Season passes" (/passes).
        $pages = [];
        foreach (Sitemap::PAGES as $section => $paths) {
            foreach ($paths as $path => $name) {
                $pages[$section][$path] = $name;
                // And each "which resorts" page's versions for the other parts of the world.
                foreach (\AlbrightLabs\CanTheyMakeSnow\Classes\ResortLists::pages() as $url => $title) {
                    if (str_starts_with($url, url($path) . '/') && $path !== '/') {
                        $pages[$section][parse_url($url, PHP_URL_PATH)] = $title;
                    }
                }
                if ($path === '/passes') {
                    foreach (Passes::current()['passes'] ?? [] as $id => $pass) {
                        $pages[$section]['/passes/' . $id] = $pass['name'];
                    }
                }
            }
        }
        return $pages;
    }

    /**
     * Lost ski areas for /sitemap (so it lists every page sitemap.xml does): 'lists', each state's
     * own list, and 'pages', the areas with a page of their own grouped by state (US first), each
     * group headed by its state's list (its page, or its part of the index for states with few).
     */
    public function sitemapLostSkiAreas(): array
    {
        $index = \AlbrightLabs\CanTheyMakeSnow\Classes\LostSkiAreas::index();
        $groups = array_values(array_filter(array_merge($index['states'], $index['small']), fn ($s) => $s['pages']));
        usort($groups, fn ($a, $b) => [Resort::countryRank($a['country']), $a['name']] <=> [Resort::countryRank($b['country']), $b['name']]);
        return [
            'lists' => array_map(fn ($s) => ['name' => $s['name'], 'url' => $s['url']], $index['states']),
            'pages' => array_map(fn ($s) => ['name' => $s['name'], 'url' => \AlbrightLabs\CanTheyMakeSnow\Classes\LostSkiAreas::stateListUrl($s['code'], $s['count']), 'pages' => $s['pages']], $groups),
        ];
    }

    /** /passes: the passes side by side (PassPages::overview). */
    public function passesOverview(): array
    {
        return PassPages::overview(request()->query());
    }

    /**
     * The pass finder on /passes: the visitor's resorts from ?r=slug,slug,
     * plus ?add=slug, plus the resorts nearest ?near= (or lat/lon) within
     * ?radius= miles, up to PassPages::FINDER_MAX; then PassPages::finder().
     * Returns ['slugs', 'finder' (null with no resorts), 'query', 'error', 'groups'].
     */
    public function passFinder(): array
    {
        $q = fn ($key) => is_string(request()->query($key)) ? trim(request()->query($key)) : '';
        $valid = fn ($s) => (bool) preg_match('/^[a-z0-9-]{1,80}$/', $s);
        $slugs = array_values(array_unique(array_filter(explode(',', $q('r')), $valid)));
        if ($valid($q('add'))) {
            $slugs[] = $q('add');
        }
        $radius = in_array((int) $q('radius'), TripPlanner::RADII, true) ? (int) $q('radius') : 100;
        // Or a drive time: ?radius=h3 (hours, as on the trip planner).
        $hours = preg_match('/^h([1-6])$/', $q('radius'), $h) ? (int) $h[1] : 0;
        $query = ['near' => mb_substr($q('near'), 0, 120), 'radius' => $radius, 'hours' => $hours];
        $error = null;
        if ($query['near'] !== '' || (is_numeric($q('lat')) && is_numeric($q('lon')))) {
            $place = AreaResolver::resolve($query['near'], is_numeric($q('lat')) ? (float) $q('lat') : null, is_numeric($q('lon')) ? (float) $q('lon') : null);
            if (isset($place['error'])) {
                $error = $place['error'];
            } else {
                $minutes = $hours ? \AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes::bySlug((float) $place['lat'], (float) $place['lon']) : null;
                if ($hours && $minutes === null) {
                    $error = "Drive times aren't available this far from a town. Pick a distance in miles instead.";
                    $nearby = [];
                } elseif ($hours) {
                    $nearby = collect($minutes)->filter(fn ($m) => $m <= $hours * 60)->sort()->keys()->all();
                    $enabled = Resort::isEnabled()->whereIn('slug', $nearby)->pluck('slug')->all();
                    $nearby = array_values(array_intersect($nearby, $enabled));
                } else {
                    $nearby = Resort::isEnabled()->get(['slug', 'lat', 'lon'])
                        ->map(fn ($r) => ['slug' => $r->slug, 'mi' => \AlbrightLabs\CanTheyMakeSnow\Classes\AreaAlerts::distanceMi($place['lat'], $place['lon'], (float) $r->lat, (float) $r->lon)])
                        ->filter(fn ($r) => $r['mi'] <= $radius)->sortBy('mi')->pluck('slug')->all();
                }
                $slugs = array_merge($slugs, $nearby);
                if (!$nearby && !$error) {
                    $within = $hours ? ($hours === 1 ? "an hour's drive" : "{$hours} hours' drive") : "{$radius} miles";
                    $error = "No resorts we track are within {$within} of {$place['label']}. Try a wider distance.";
                }
            }
        }
        $slugs = array_slice(array_values(array_unique($slugs)), 0, PassPages::FINDER_MAX);
        $finder = $slugs ? PassPages::finder($slugs) : null;
        return [
            'slugs' => $finder ? array_column($finder['resorts'], 'slug') : [],
            'finder' => $finder && $finder['resorts'] ? $finder : null,
            'query' => $query,
            // Where "near" turned out to be, to offer as their starting point.
            'place' => isset($place['label']) ? $place : null,
            'error' => $error,
            'groups' => $this->resortsByState(),
            'max' => PassPages::FINDER_MAX,
        ];
    }

    /**
     * The pass planner (/passes/planner): the plan from ?plan=, every product against it
     * (PassPlanner), and what the form needs (resorts by state, the season's dates).
     */
    public function passPlanner(): array
    {
        $season = Passes::current();
        $plan = is_string(request()->query('plan')) ? request()->query('plan') : '';
        $rows = PassPlanner::withResorts(PassPlanner::parse($plan, $season));
        $checked = array_filter(array_column($season['passes'] ?? [], 'checkedOn'));
        return [
            'rows' => $rows,
            'plan' => $rows ? PassPlanner::evaluate($rows) : null,
            'serialized' => PassPlanner::serialize($rows),
            'groups' => $this->resortsByState(),
            'season' => PassPages::seasonLabel($season),
            'starts' => max($season['starts'] ?? '', Passes::today()),
            'ends' => $season['ends'] ?? '',
            'max' => PassPlanner::MAX_ROWS,
            'checkedOn' => $checked ? min($checked) : null,
        ];
    }

    /**
     * The most-checked resorts and whether they can make snow now, for the home page.
     */
    public function popularResorts(int $limit = 12, string|array|null $state = null): array
    {
        return SnowBoard::popular($limit, null, $state);
    }

    /**
     * A country's state or province codes ('US', 'CA'), for the country
     * switch's per-country lists (Resort::countryCodes()).
     */
    public function countryCodes(string $country): array
    {
        return Resort::countryCodes($country);
    }

    /** The country switch's choices this page renders (Scopes), and the states their rows cover. */
    public function scopes(): array
    {
        return \AlbrightLabs\CanTheyMakeSnow\Classes\Scopes::all();
    }

    public function scopeCodes(): array
    {
        return \AlbrightLabs\CanTheyMakeSnow\Classes\Scopes::codes();
    }

    /**
     * Resorts ranked by new snow (optionally in one state), for the snow
     * forecast page, the home page and state pages.
     */
    public function snowBoard(string|array|null $state = null): array
    {
        return SnowBoard::build(null, $state);
    }

    /**
     * The resorts named in ?r= (comma-separated slugs, or r[]=), for /compare: ['rows' => SnowBoard::compare(),
     * 'days' => SnowBoard::compareDays(), 'best' => CompareFacts::bestDay(), 'facts' => CompareFacts::forSlugs(),
     * 'left' => how many of those named aren't shown (not ours, or past the fourth)].
     */
    public function compare(): array
    {
        $r = request()->query('r');
        // Only plain strings (r[][]=… nests arrays).
        $slugs = array_filter(is_array($r) ? $r : explode(',', is_string($r) ? $r : ''), 'is_string');
        $slugs = array_values(array_unique(array_filter(array_map('trim', $slugs), fn ($s) => $s !== '')));
        $rows = SnowBoard::compare($slugs);
        $days = SnowBoard::compareDays($rows);
        return ['rows' => $rows, 'days' => $days, 'best' => CompareFacts::bestDay($days, $rows),
            'facts' => CompareFacts::forSlugs(array_column($rows, 'slug')), 'left' => count($slugs) - count($rows)];
    }

    /**
     * The trip planner (/trip-planner): the form's choices, and when the
     * query names an area (?near= town, or lat/lon, with radius; or
     * ?state=VT) and days (?from=&to=), the ranked resorts.
     * The days start from today where the area is (TripPlanner::timeZone).
     * Returns ['days', 'states', 'query', 'area', 'results', 'error'].
     */
    public function tripPlan(): array
    {
        $q = fn ($key) => is_string(request()->query($key)) ? trim(request()->query($key)) : '';
        $query = [
            'near' => mb_substr($q('near'), 0, 120),
            'lat' => $q('lat'), 'lon' => $q('lon'),
            'radius' => in_array((int) $q('radius'), TripPlanner::RADII, true) ? (int) $q('radius') : TripPlanner::DEFAULT_RADIUS,
            // Or a drive time: ?radius=h3 (hours, DriveTimes::HOURS).
            'hours' => preg_match('/^h([1-6])$/', $q('radius'), $h) ? (int) $h[1] : 0,
            'state' => array_key_exists(strtoupper($q('state')), Resort::SUBDIVISION_NAMES) ? strtoupper($q('state')) : '',
            // Season pass products (?pass=ikon-base, or a visitor's passes ?pass=ikon,indy-base):
            // only their resorts, with the days every covering pass is blacked out marked.
            'pass' => implode(',', Passes::parseProducts($q('pass'))),
        ];
        $withDays = function (array $query, string $timeZone = TripPlanner::TIME_ZONE) use ($q): array {
            $days = TripPlanner::days(Carbon::now('UTC'), $timeZone);
            $query['from'] = TripPlanner::pickDay($q('from'), $days, 0);
            $query['to'] = max($query['from'], TripPlanner::pickDay($q('to'), $days, 2));
            return ['days' => $days, 'query' => $query];
        };
        $passIds = $query['pass'] === '' ? [] : explode(',', $query['pass']);
        $passes = array_map(fn ($id) => ['id' => $id, 'name' => Passes::product($id)['product']['name']], $passIds);
        $combined = $passIds ? Passes::combinedAccess($passIds) : null;
        $names = array_column($passes, 'name', 'id');
        $plan = $withDays($query) + ['states' => $this->resortsByState(), 'area' => null, 'results' => [], 'error' => null,
            // The first pass (as before), all of them, how to name them in a sentence, and which cover each resort.
            'pass' => $passes[0] ?? null, 'passes' => $passes,
            'passLabel' => count($passes) > 1 ? 'passes' : ($passes[0]['name'] ?? ''),
            'onPasses' => $combined && count($passes) > 1 ? array_map(fn ($c) => implode(' or ', array_map(fn ($id) => $names[$id], $c['products'])), $combined) : [],
            'blackedOut' => [], 'closed' => [], 'closedSouth' => false];

        if ($query['state']) {
            $area = ['state' => $query['state'], 'label' => Resort::whereName($query['state'])];
        } elseif ($query['near'] !== '' || (is_numeric($query['lat']) && is_numeric($query['lon']))) {
            $place = AreaResolver::resolve($query['near'], is_numeric($query['lat']) ? (float) $query['lat'] : null, is_numeric($query['lon']) ? (float) $query['lon'] : null);
            if (isset($place['error'])) {
                return ['error' => $place['error']] + $plan;
            }
            $area = ['lat' => $place['lat'], 'lon' => $place['lon'], 'radius' => $query['radius'], 'place' => $place['label'], 'label' => "within {$query['radius']} miles of {$place['label']}"];
            if ($query['hours']) {
                $minutes = \AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes::bySlug((float) $place['lat'], (float) $place['lon']);
                if ($minutes === null) {
                    return ['error' => "Drive times aren't available this far from a town. Pick a distance in miles instead."] + $plan;
                }
                $words = $query['hours'] === 1 ? "an hour's drive" : "{$query['hours']} hours' drive";
                $area = ['lat' => $place['lat'], 'lon' => $place['lon'], 'radius' => 0, 'minutes' => $minutes, 'maxMinutes' => $query['hours'] * 60,
                    'place' => $place['label'], 'label' => "within {$words} of {$place['label']}"];
            }
        } else {
            return $plan;
        }

        $cutoff = Carbon::now()->subHours(SnowBoard::FRESH_HOURS);
        $resorts = Resort::isEnabled()->get()->map(fn (Resort $r) => [
            'slug' => $r->slug, 'name' => $r->name, 'state' => $r->state, 'url' => $r->url, 'lat' => (float) $r->lat, 'lon' => (float) $r->lon, 'timeZone' => $r->time_zone,
            'fresh' => $r->last_checked_at && $r->last_checked_at->gte($cutoff),
            'daily' => $r->last_daily ?: [],
            'verdict' => is_array($r->last_verdict) ? ($r->last_verdict['days'] ?? []) : [],
        ])->all();
        $plan = $withDays($query, TripPlanner::timeZone($resorts, $area)) + $plan;
        $chosen = array_values(array_filter(array_column($plan['days'], 'date'), fn ($d) => $d >= $plan['query']['from'] && $d <= $plan['query']['to']));

        $results = TripPlanner::rank($resorts, $area, $chosen, $combined === null ? null : array_map(fn ($c) => $c['blackouts'], $combined), $blackedOut, $closed);
        // Closed for the season on every chosen day (Australia and New Zealand in their summer): said so, not "none".
        $closedSouth = $closed && !array_filter($closed, fn ($c) => !$c['south']);
        return ['area' => $area, 'results' => $results, 'blackedOut' => $blackedOut, 'closed' => $closed, 'closedSouth' => $closedSouth] + $plan;
    }

    /**
     * The early-season snowmaking watch (SeasonHistory::watch()).
     */
    public function seasonWatch(): array
    {
        return SeasonHistory::watch();
    }

    /**
     * Resorts with the best snow conditions right now, for the snow forecast page.
     */
    public function bestBoard(string|array|null $state = null): array
    {
        return SnowBoard::best(null, $state);
    }

    /**
     * Resorts ranked by snowmaking hours in the next 48 (optionally in one state).
     */
    public function snowmakingBoard(string|array|null $state = null): array
    {
        return SnowBoard::snowmaking(null, $state);
    }

    /** The time zone most resorts of a country-switch choice keep, for "As of 10:57 PM CET". */
    public function boardZone(string|array|null $codes): string
    {
        return SnowBoard::zone($codes);
    }

    /**
     * The history of snowmaking timeline (SnowmakingHistory::build()).
     * $textCites: source ids the page cites before the timeline.
     */
    public function snowmakingHistory(array $textCites = []): array
    {
        return SnowmakingHistory::build($textCites);
    }

    /**
     * The snowmaking guide's chart: wet-bulb and snowmaking tier for air
     * temperatures from 20°F to 40°F (every 2°F) and humidity from 30% to
     * 100%, from the same formula as every forecast on the site, at
     * CHART_ELEVATION_FT (a typical Eastern base).
     */
    public function wetBulbChart(): array
    {
        $weather = new WeatherService();
        $elevationM = self::CHART_ELEVATION_FT / 3.28084;
        $humidities = range(30, 100, 10);
        $rows = [];
        foreach (range(20, 40, 2) as $airF) {
            $airC = ($airF - 32) * 5 / 9;
            $cells = [];
            foreach ($humidities as $rh) {
                $wetBulbC = $weather->calculateWetBulb($airC, $rh, $elevationM);
                $cells[] = ['rh' => $rh, 'wetBulbC' => $wetBulbC, 'tier' => $weather->snowmakingTier($wetBulbC)['tier']];
            }
            $rows[] = ['airC' => $airC, 'cells' => $cells];
        }
        return ['humidities' => $humidities, 'rows' => $rows, 'elevationFt' => self::CHART_ELEVATION_FT];
    }

    /**
     * The national snowmaking index for /season (SeasonHistory::index()).
     */
    public function seasonIndex(string|array|null $state = null): array
    {
        return SeasonHistory::index(null, $state);
    }

    /**
     * Season leaderboards, nationally or for one state (SeasonHistory::leaders()).
     */
    public function seasonLeaders(string|array|null $state = null, int $limit = 10): array
    {
        return SeasonHistory::leaders($state, $limit);
    }

    /**
     * A dated, quotable summary of a state's board, or every resort's.
     */
    public function boardSummary(string|array|null $state = null, ?string $label = null): ?string
    {
        return SnowBoard::summary($state, null, $label);
    }

    /** Every resort's season facts today, by slug (ResortLists::facts), for the state page table. */
    public function seasonFacts(): array
    {
        return \AlbrightLabs\CanTheyMakeSnow\Classes\ResortLists::facts();
    }

    /**
     * Every resort in a state with its stored forecast, for the state page table.
     */
    public function stateResorts(string|array $state): array
    {
        return SnowBoard::stateResorts($state);
    }

    /**
     * Every resort and checked town for the map, with its last known snowmaking tier and when it
     * was checked (ISO 8601, or null). Resorts also carry their 48-hour new snow, pre-formatted in
     * both unit systems for the map's snow mode. (/data/map-points.json; the map fetches it when
     * it starts, so pages don't carry it.)
     */
    public static function mapPoints($resorts, $locations): array
    {
        $points = [];

        foreach ($resorts as $resort) {
            $points[] = [
                'type' => 'resort',
                'slug' => $resort->slug,
                'state' => $resort->state,
                'country' => Resort::countryOf($resort->state),
                'label' => $resort->name . ', ' . Resort::stateLabel($resort->state),
                'lat' => (float) $resort->lat,
                'lng' => (float) $resort->lon,
                'tier' => \AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts::natural($resort->slug) ? null : $resort->last_tier,
                // No snow guns: no colour for them, and its card says so.
                'natural' => \AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts::natural($resort->slug),
                'checkedAt' => $resort->last_checked_at ? $resort->last_checked_at->toIso8601String() : null,
                'snow48' => $resort->last_snow_48h_in === null ? null : [
                    'in' => (float) $resort->last_snow_48h_in,
                    'f' => Units::snow((float) $resort->last_snow_48h_in, 'f'),
                    'c' => Units::snow((float) $resort->last_snow_48h_in, 'c'),
                ],
            ];
        }

        foreach ($locations as $location) {
            $points[] = [
                'type' => 'city',
                'label' => "{$location->city}, {$location->state}",
                'lat' => (float) $location->lat,
                'lng' => (float) $location->lon,
                'tier' => $location->last_tier,
                'checkedAt' => $location->last_looked_up_at ? $location->last_looked_up_at->toIso8601String() : null,
            ];
        }

        return $points;
    }

    public static function resortsList()
    {
        return Resort::isEnabled()
            ->orderBy('name')
            ->get(['slug', 'name', 'state', 'lat', 'lon', 'last_wet_bulb', 'last_tier', 'last_checked_at', 'last_snow_48h_in']);
    }

    public static function locationsList()
    {
        return Location::whereNotNull('lat')
            ->whereNotNull('lon')
            ->orderByDesc('lookups')
            ->limit(500)
            ->get(['city', 'state', 'lat', 'lon', 'lookups', 'last_wet_bulb', 'last_tier', 'last_looked_up_at']);
    }
}
