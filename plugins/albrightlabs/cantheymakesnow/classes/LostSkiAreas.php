<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Lost ski areas (R10): closed ski areas in the US, Canada, Japan, Australia and New Zealand
 * (from Skimap.org's list via OpenSkiMap, imported by ctms:import-lost-ski-areas).
 *  - /lost-ski-areas: a map, every state's count, every area with a page, and
 *    the areas of states with fewer than MIN_STATE (listed there, not on a page
 *    of their own).
 *  - /lost-ski-areas/{state}: a state's list (MIN_STATE or more areas).
 *  - /lost-ski-areas/{state}/{area}: only when there's something to say: a
 *    history, or at least MIN_MAPPED runs and lifts mapped in OpenStreetMap
 *    (shown as facts: the lifts by name and type, runs by difficulty, heights).
 */
class LostSkiAreas
{
    const TABLE = 'albrightlabs_cantheymakesnow_lost_ski_areas';
    const MIN_MAPPED = 3;
    const MIN_STATE = 3;

    /** States, prefectures and regions with lost ski areas but no open resort we cover (outside the US and Canada, by ISO code). */
    const EXTRA_NAMES = ['AR' => 'Arkansas', 'GA' => 'Georgia', 'KS' => 'Kansas', 'KY' => 'Kentucky', 'NE' => 'Nebraska', 'RI' => 'Rhode Island', 'TX' => 'Texas',
        'JP-08' => 'Ibaraki', 'JP-11' => 'Saitama', 'JP-14' => 'Kanagawa', 'JP-22' => 'Shizuoka', 'JP-24' => 'Mie', 'JP-26' => 'Kyoto', 'JP-29' => 'Nara',
        'JP-35' => 'Yamaguchi', 'JP-36' => 'Tokushima', 'JP-37' => 'Kagawa', 'JP-40' => 'Fukuoka', 'NZ-WTC' => 'West Coast',
        'AT-9' => 'Vienna', 'FR-22' => 'Côtes-d\'Armor', 'FR-33' => 'Gironde', 'FR-44' => 'Loire-Atlantique', 'FR-69' => 'Rhône', 'FR-71' => 'Saône-et-Loire',
        'FR-76' => 'Seine-Maritime', 'FR-83' => 'Var', 'IT-77' => 'Basilicata'];
    const COUNTRY_NAMES = ['US' => 'United States', 'CA' => 'Canada', 'JP' => 'Japan', 'AU' => 'Australia', 'NZ' => 'New Zealand',
        'AT' => 'Austria', 'CH' => 'Switzerland', 'FR' => 'France', 'IT' => 'Italy'];
    /** States with lost ski areas but no resorts, linked from the region page they sit in. */
    const EXTRA_REGIONS = ['KY' => 'southeast', 'GA' => 'southeast', 'RI' => 'northeast', 'KS' => 'midwest', 'NE' => 'midwest',
        'JP-08' => 'kanto', 'JP-11' => 'kanto', 'JP-14' => 'kanto', 'JP-22' => 'chubu', 'JP-24' => 'western-japan', 'JP-26' => 'western-japan', 'JP-29' => 'western-japan',
        'JP-35' => 'western-japan', 'JP-36' => 'western-japan', 'JP-37' => 'western-japan', 'JP-40' => 'western-japan', 'NZ-WTC' => 'new-zealand',
        'AT-9' => 'austria', 'FR-22' => 'france', 'FR-33' => 'france', 'FR-44' => 'france', 'FR-69' => 'france', 'FR-71' => 'france', 'FR-76' => 'france', 'FR-83' => 'france', 'IT-77' => 'italy'];

    /** History sites, by host, for the links on each area. */
    const SITES = [
        'nelsap.org' => 'New England Lost Ski Areas Project',
        'coloradoskihistory.com' => 'Colorado Ski History',
        'newenglandskihistory.com' => 'New England Ski History',
        'dcski.com' => 'DCSki',
        'mwlsap.org' => 'Midwest Lost Ski Areas Project',
        'alsap.org' => 'Alaska Lost Ski Areas Project',
        'fs.usda.gov' => 'US Forest Service',
    ];

    /** Lift types as words. */
    const LIFT_TYPES = [
        'chair_lift' => 'chairlift', 'gondola' => 'gondola', 'mixed_lift' => 'chairlift and gondola', 'cable_car' => 'aerial tram',
        't-bar' => 'T-bar', 'j-bar' => 'J-bar', 'platter' => 'platter', 'drag_lift' => 'surface lift', 'rope_tow' => 'rope tow',
        'magic_carpet' => 'carpet', 'funicular' => 'funicular',
    ];

    public static function name(string $code): string
    {
        return Resort::SUBDIVISION_NAMES[$code] ?? self::EXTRA_NAMES[$code] ?? $code;
    }

    /** Beside a name: the code for a US state or Canadian province ("VT"), else as resorts there show it ("Nagano"). */
    public static function label(string $code): string
    {
        return isset(self::EXTRA_NAMES[$code]) && str_contains($code, '-') ? self::EXTRA_NAMES[$code] : Resort::stateLabel($code);
    }

    /** A code's country: from the extras' own prefix, else as for resorts. */
    public static function country(string $code): string
    {
        return preg_match('/^(JP|AU|NZ|AT|CH|FR|IT)-/', $code, $m) ? $m[1] : (isset(Resort::PROVINCE_NAMES[$code]) || (!isset(Resort::SUBDIVISION_NAMES[$code]) && !isset(self::EXTRA_NAMES[$code])) ? 'CA' : Resort::countryOf($code));
    }

    /** The names we give areas whose name on the map is only in Japanese or badly translated, by OpenSkiMap ID. */
    public static function names(): array
    {
        $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/lost-names.json'), true);
        return array_filter((array) ($json['areas'] ?? []), fn ($n) => is_string($n) && $n !== '');
    }

    /** "ごりん高原スキー場, Gorin Kogen" as "Gorin Kogen (ごりん高原スキー場)": the name people can read first. */
    public static function readableName(string $name): string
    {
        if (preg_match('/^([^A-Za-z]*[\x{3040}-\x{30ff}\x{4e00}-\x{9fff}][^,]*),\s*([^,]*[A-Za-z][^,]*)$/u', $name, $m)) {
            return trim($m[2]) . ' (' . trim($m[1]) . ')';
        }
        return $name;
    }

    public static function slug(string $code): string
    {
        return Europe::SLUGS[$code] ?? Str::slug(self::name($code));
    }

    /** An area's slug: its first name only ("A / B" and "A (B/C)" become "a"). */
    public static function slugFor(string $name): string
    {
        return Str::slug(trim(preg_split('#\s*(?:/|\()\s*#', $name)[0]) ?: $name);
    }

    /**
     * The name for titles and headings: the first of several names ("A / B", "A (B/C)"),
     * with "ski area" added unless the name says what it is.
     */
    public static function displayName(string $name): string
    {
        $first = trim(preg_split('#\s*(?:/|\()\s*#', $name)[0]) ?: $name;
        return preg_match('/\b(ski|area|resort|bowl|basin|slopes?|hills?|tow|club|park|lodge)\b/i', $first) ? $first : "{$first} Ski Area";
    }

    public static function codeForSlug(string $slug): ?string
    {
        foreach (array_keys(Resort::SUBDIVISION_NAMES + self::EXTRA_NAMES) as $code) {
            if (self::slug($code) === $slug) {
                return $code;
            }
        }
        return null;
    }

    public static function url(?string $code = null, ?string $area = null): string
    {
        return rtrim(url('/'), '/') . '/lost-ski-areas' . ($code ? '/' . self::slug($code) : '') . ($area ? '/' . $area : '');
    }

    /** Where a state's list is: its own page, or its section of the index when it has few areas. */
    public static function stateListUrl(string $code, ?int $count = null): string
    {
        $count ??= DB::table(self::TABLE)->where('state', $code)->count();
        return $count >= self::MIN_STATE ? self::url($code) : self::url() . '#' . self::slug($code);
    }

    /** Histories in our own words, keyed by OpenSkiMap ID: {text, source}. */
    public static function histories(): array
    {
        $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/lost-histories.json'), true);
        return array_filter((array) ($json['areas'] ?? []), fn ($h) => !empty($h['text']) && preg_match('#^https://#', $h['source'] ?? ''));
    }

    /** Whether an area has a page of its own. */
    public static function hasPage(object $row): bool
    {
        return !empty($row->history) || (!empty($row->terrain) && $row->lift_count + $row->run_count >= self::MIN_MAPPED);
    }

    /**
     * /lost-ski-areas: states with their own lists (and counts), the areas with a page of their own
     * by state, the areas of states with few, and every area for the map.
     */
    public static function index(): array
    {
        $rows = DB::table(self::TABLE)->orderBy('name')->get();
        $states = [];
        $small = [];
        foreach ($rows->groupBy('state') as $code => $areas) {
            $entry = ['code' => $code, 'name' => self::name($code), 'slug' => self::slug($code), 'country' => self::country($code), 'count' => $areas->count(),
                'pages' => $areas->filter([self::class, 'hasPage'])->map(fn ($r) => ['name' => self::displayName($r->name), 'url' => self::url($r->state, $r->slug)])->values()->all()];
            if ($areas->count() >= self::MIN_STATE) {
                $states[] = $entry + ['url' => self::url($code)];
            } else {
                $small[] = $entry + ['areas' => $areas->map(fn ($r) => self::row($r))->values()->all()];
            }
        }
        $order = fn ($a, $b) => [Resort::countryRank($a['country']), $a['name']] <=> [Resort::countryRank($b['country']), $b['name']];
        usort($states, $order);
        usort($small, $order);
        return [
            'total' => $rows->count(),
            'pageCount' => $rows->filter([self::class, 'hasPage'])->count(),
            'countries' => array_intersect_key(self::COUNTRY_NAMES, array_flip(array_merge(array_column($states, 'country'), array_column($small, 'country')))),
            'states' => $states,
            'small' => $small,
            // With each area's country, so the map frames the one chosen in the switch.
            'pins' => $rows->map(fn ($r) => self::pin($r) + ['c' => strtolower(self::country($r->state))])->values()->all(),
        ];
    }

    /** A state's list, nearest open resort and its live answer for each. Null if it has too few for a page. */
    public static function state(string $code): ?array
    {
        $rows = DB::table(self::TABLE)->where('state', $code)->orderBy('name')->get();
        if ($rows->count() < self::MIN_STATE) {
            return null;
        }
        $resorts = self::openResorts();
        $nearest = [];
        foreach ($rows as $row) {
            $nearest[$row->id] = self::nearest($row, $resorts, 1)[0] ?? null;
        }
        $live = SnowBoard::forSlugs(array_unique(array_filter(array_map(fn ($n) => $n['slug'] ?? null, $nearest))));
        $areas = $rows->map(fn ($row) => self::row($row) + ['nearest' => self::withAnswer($nearest[$row->id], $live)])->values()->all();
        $siteHosts = array_unique(array_merge(...array_map(fn ($a) => array_column($a['links'], 0), $areas)));
        return [
            'code' => $code,
            'name' => self::name($code),
            'url' => self::url($code),
            'resortsUrl' => isset(Resort::SUBDIVISION_NAMES[$code]) && Resort::isEnabled()->where('state', $code)->exists() ? Resort::stateUrl($code) : null,
            'areas' => $areas,
            'pages' => count(array_filter($areas, fn ($a) => $a['url'])),
            // History sites that cover this state (they know of more areas than this list).
            'historySites' => array_values(array_filter($siteHosts, fn ($s) => in_array($s, self::SITES, true) && $s !== 'US Forest Service')),
            'pins' => $rows->map(fn ($r) => self::pin($r))->values()->all(),
        ];
    }

    /** One area's page, or null when it has none. */
    public static function area(string $code, string $slug): ?array
    {
        $row = DB::table(self::TABLE)->where('state', $code)->where('slug', $slug)->first();
        if (!$row || !self::hasPage($row)) {
            return null;
        }
        $nearest = self::nearest($row, self::openResorts(), 3);
        $live = SnowBoard::forSlugs(array_column($nearest, 'slug'));
        $terrain = json_decode((string) $row->terrain, true) ?: ['runs' => [], 'lifts' => []];
        $count = DB::table(self::TABLE)->where('state', $code)->count();
        return self::row($row) + [
            'displayName' => self::displayName($row->name),
            'stateName' => self::name($code),
            'stateUrl' => self::stateListUrl($code, $count),
            'history' => json_decode((string) $row->history, true) ?: null,
            'terrain' => $terrain['runs'] || $terrain['lifts'] ? $terrain : null,
            'facts' => self::terrainFacts($terrain),
            'nearby' => array_map(fn ($n) => self::withAnswer($n, $live), $nearest),
            'nearbyLost' => self::nearbyWithPages($row, 3),
        ];
    }

    /** For an old slug (made from the whole name, before slugs used the first name): the area's current URL, or its state's list when it has no page of its own (one redirect, not two); or null. */
    public static function movedTo(string $code, string $slug): ?string
    {
        foreach (DB::table(self::TABLE)->where('state', $code)->get() as $row) {
            if (Str::slug($row->name) === $slug && $row->slug !== $slug) {
                return self::hasPage($row) ? self::url($row->state, $row->slug) : self::stateListUrl($row->state);
            }
        }
        return null;
    }

    /** Where an area without a page of its own is listed, or null for one we don't know. */
    public static function listedAt(string $code, string $slug): ?string
    {
        return DB::table(self::TABLE)->where('state', $code)->where('slug', $slug)->exists() ? self::stateListUrl($code) : null;
    }

    /**
     * What's still mapped, as facts in the page itself: the lifts by name and type, runs by
     * difficulty, and the top and bottom of the mapped lifts and runs (feet).
     */
    public static function terrainFacts(array $terrain): array
    {
        $heights = [];
        foreach (array_merge($terrain['lifts'] ?? [], $terrain['runs'] ?? []) as $item) {
            foreach (array_merge([$item['l'] ?? []], $item['l'] ?? []) as $line) {
                foreach ((array) $line as $p) {
                    if (is_array($p) && isset($p[2]) && is_numeric($p[2])) {
                        $heights[] = (float) $p[2];
                    }
                }
            }
        }
        $lifts = [];
        foreach ($terrain['lifts'] ?? [] as $lift) {
            $type = self::LIFT_TYPES[$lift['t'] ?? ''] ?? null;
            $lifts[] = ['name' => $lift['n'] ?? null, 'type' => $type];
        }
        $named = array_filter($lifts, fn ($l) => $l['name']);
        $byRating = [];
        foreach (ResortHub::RATINGS + ResortHub::ALPINE_RATINGS as $key => [$label]) {
            $n = count(array_filter($terrain['runs'] ?? [], fn ($r) => ($r['d'] ?? null) === $key));
            if ($n) {
                $byRating[] = ['label' => $label, 'n' => $n];
            }
        }
        $top = $heights ? (int) round(max($heights) * 3.28084 / 10) * 10 : null;
        $bottom = $heights ? (int) round(min($heights) * 3.28084 / 10) * 10 : null;
        return [
            'lifts' => $named ? array_values($named) : [],
            'unnamedLifts' => count($lifts) - count($named),
            'liftTypes' => array_count_values(array_filter(array_column($lifts, 'type'))),
            'runsByRating' => $byRating,
            'top' => $top,
            'bottom' => $bottom,
            'verticalFt' => $top !== null && $top - $bottom >= 50 ? $top - $bottom : null,
        ];
    }

    /** Every area with a page, for the sitemap. */
    public static function pageUrls(): array
    {
        return DB::table(self::TABLE)->orderBy('state')->orderBy('slug')->get()
            ->filter([self::class, 'hasPage'])->map(fn ($r) => self::url($r->state, $r->slug))->values()->all();
    }

    /** Every state's own list, for the sitemap. */
    public static function stateUrls(): array
    {
        return DB::table(self::TABLE)->select('state')->groupBy('state')->havingRaw('count(*) >= ?', [self::MIN_STATE])->orderBy('state')
            ->pluck('state')->map(fn ($code) => self::url($code))->all();
    }

    /** The lost-area lists for a region's states without resorts: [['name', 'url']]. */
    public static function extraForRegion(?string $region): array
    {
        $out = [];
        foreach (self::EXTRA_REGIONS as $code => $slug) {
            if ($slug === $region && ($url = self::stateUrlIfAny($code))) {
                $out[] = ['name' => self::EXTRA_NAMES[$code], 'url' => $url];
            }
        }
        return $out;
    }

    /** A state's list (its page, or its part of the index) when it has lost ski areas, else null. */
    public static function stateUrlIfAny(string $code): ?string
    {
        $count = DB::table(self::TABLE)->where('state', $code)->count();
        return $count ? self::stateListUrl($code, $count) : null;
    }

    /** A state's areas that have a page of their own (for links from its resort page). */
    public static function statePages(string $code): array
    {
        return DB::table(self::TABLE)->where('state', $code)->orderBy('name')->get()->filter([self::class, 'hasPage'])
            ->map(fn ($r) => ['name' => self::displayName($r->name), 'url' => self::url($r->state, $r->slug)])->values()->all();
    }

    protected static function row(object $row): array
    {
        $links = [];
        if ($row->skimap_id) {
            $links[] = ['Trail maps on Skimap.org', 'https://skimap.org/skiareas/view/' . rawurlencode($row->skimap_id)];
        }
        foreach (json_decode((string) $row->websites, true) ?: [] as $site) {
            $host = preg_replace('/^(www|m)\./', '', (string) parse_url($site, PHP_URL_HOST));
            // Only the history sites we know: these links come from OpenStreetMap, which anyone can edit.
            if (isset(self::SITES[$host]) && preg_match('#^https?://#', $site)) {
                $links[] = [self::SITES[$host], $site];
            }
        }
        return [
            'name' => $row->name,
            'slug' => $row->slug,
            'state' => $row->state,
            'stateLabel' => self::label($row->state),
            'locality' => $row->locality,
            'url' => self::hasPage($row) ? self::url($row->state, $row->slug) : null,
            'hasHistory' => !empty($row->history),
            'lifts' => (int) $row->lift_count,
            'runs' => (int) $row->run_count,
            'links' => $links,
            'lat' => (float) $row->lat,
            'lon' => (float) $row->lon,
        ];
    }

    protected static function pin(object $row): array
    {
        return ['n' => $row->name, 'lat' => round((float) $row->lat, 4), 'lon' => round((float) $row->lon, 4), 'u' => self::hasPage($row) ? self::url($row->state, $row->slug) : null];
    }

    protected static function openResorts(): array
    {
        return Resort::isEnabled()->get(['slug', 'name', 'state', 'lat', 'lon'])
            ->map(fn ($r) => ['slug' => $r->slug, 'name' => $r->name, 'state' => $r->state, 'stateLabel' => self::label($r->state), 'lat' => (float) $r->lat, 'lon' => (float) $r->lon, 'url' => $r->url])->all();
    }

    /** The open resorts nearest an area, with distance in miles. */
    protected static function nearest(object $row, array $resorts, int $count): array
    {
        foreach ($resorts as &$resort) {
            $resort['mi'] = (int) round(ResortHub::km((float) $row->lat, (float) $row->lon, $resort['lat'], $resort['lon']) / 1.609344);
        }
        unset($resort);
        usort($resorts, fn ($a, $b) => $a['mi'] <=> $b['mi']);
        return array_slice($resorts, 0, $count);
    }

    /** Other lost ski areas with a page of their own, nearest first. */
    protected static function nearbyWithPages(object $row, int $count): array
    {
        $others = DB::table(self::TABLE)->where('id', '!=', $row->id)->get()->filter([self::class, 'hasPage'])
            ->map(fn ($r) => ['name' => self::displayName($r->name), 'state' => $r->state, 'stateLabel' => self::label($r->state), 'url' => self::url($r->state, $r->slug),
                'mi' => (int) round(ResortHub::km((float) $row->lat, (float) $row->lon, (float) $r->lat, (float) $r->lon) / 1.609344)])
            ->sortBy('mi')->take($count)->values()->all();
        return $others;
    }

    /** A nearby resort with its live answer ("can make snow now"), when its forecast is fresh. */
    protected static function withAnswer(?array $resort, array $live): ?array
    {
        if (!$resort) {
            return null;
        }
        $row = $live[$resort['slug']] ?? null;
        return $resort + ['yes' => $row && $row['fresh'] ? in_array($row['tier'], ['ideal', 'great', 'marginal'], true) : null];
    }
}
