<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Lost ski areas (R10): closed US and Canadian ski areas (from Skimap.org's
 * list via OpenSkiMap, imported by ctms:import-lost-ski-areas), listed by
 * state or province at /lost-ski-areas/{state}. An area gets a page of its own
 * (/lost-ski-areas/{state}/{area}) only when there's something to say: a
 * history, or at least MIN_MAPPED runs and lifts mapped in OpenStreetMap.
 */
class LostSkiAreas
{
    const TABLE = 'albrightlabs_cantheymakesnow_lost_ski_areas';
    const MIN_MAPPED = 3;

    /** States with lost ski areas but no open resort we cover. */
    const EXTRA_NAMES = ['AR' => 'Arkansas', 'GA' => 'Georgia', 'KS' => 'Kansas', 'KY' => 'Kentucky', 'NE' => 'Nebraska', 'RI' => 'Rhode Island', 'TX' => 'Texas'];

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

    public static function name(string $code): string
    {
        return Resort::SUBDIVISION_NAMES[$code] ?? self::EXTRA_NAMES[$code] ?? $code;
    }

    public static function slug(string $code): string
    {
        return strtolower(str_replace(' ', '-', self::name($code)));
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

    /** /lost-ski-areas: every state with its count, and every area for the map. */
    public static function index(): array
    {
        $rows = DB::table(self::TABLE)->orderBy('name')->get();
        $states = [];
        foreach ($rows->groupBy('state') as $code => $areas) {
            $states[] = ['code' => $code, 'name' => self::name($code), 'country' => Resort::countryOf($code) ?: (isset(self::EXTRA_NAMES[$code]) ? 'US' : 'CA'),
                'url' => self::url($code), 'count' => $areas->count(), 'pages' => $areas->filter([self::class, 'hasPage'])->count()];
        }
        usort($states, fn ($a, $b) => [$a['country'] !== 'US', $a['name']] <=> [$b['country'] !== 'US', $b['name']]);
        return [
            'total' => $rows->count(),
            'states' => $states,
            'pins' => $rows->map(fn ($r) => self::pin($r))->values()->all(),
        ];
    }

    /** A state's list, nearest open resort and its live answer for each. Null if it has none. */
    public static function state(string $code): ?array
    {
        $rows = DB::table(self::TABLE)->where('state', $code)->orderBy('name')->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $resorts = self::openResorts();
        $nearest = [];
        foreach ($rows as $row) {
            $nearest[$row->id] = self::nearest($row, $resorts, 1)[0] ?? null;
        }
        $live = SnowBoard::forSlugs(array_unique(array_filter(array_map(fn ($n) => $n['slug'] ?? null, $nearest))));
        $areas = $rows->map(fn ($row) => self::row($row) + ['nearest' => self::withAnswer($nearest[$row->id], $live)])->values()->all();
        return [
            'code' => $code,
            'name' => self::name($code),
            'url' => self::url($code),
            'resortsUrl' => isset(Resort::SUBDIVISION_NAMES[$code]) && Resort::isEnabled()->where('state', $code)->exists() ? Resort::stateUrl($code) : null,
            'areas' => $areas,
            'pages' => count(array_filter($areas, fn ($a) => $a['url'])),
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
        $heights = [];
        foreach ($terrain['lifts'] as $lift) {
            foreach ($lift['l'] ?? [] as $p) {
                if (isset($p[2])) {
                    $heights[] = $p[2];
                }
            }
        }
        $verticalFt = count($heights) > 1 ? (int) round((max($heights) - min($heights)) * 3.28084 / 10) * 10 : null;
        return self::row($row) + [
            'stateName' => self::name($code),
            'stateUrl' => self::url($code),
            'history' => json_decode((string) $row->history, true) ?: null,
            'terrain' => $terrain['runs'] || $terrain['lifts'] ? $terrain : null,
            'verticalFt' => $verticalFt && $verticalFt >= 50 ? $verticalFt : null,
            'nearby' => array_map(fn ($n) => self::withAnswer($n, $live), $nearest),
        ];
    }

    /** A state's list URL when it has lost ski areas, else null (for links from state pages). */
    public static function stateUrlIfAny(string $code): ?string
    {
        return DB::table(self::TABLE)->where('state', $code)->exists() ? self::url($code) : null;
    }

    /** Every area with a page, for the sitemap. */
    public static function pageUrls(): array
    {
        return DB::table(self::TABLE)->orderBy('state')->orderBy('slug')->get()
            ->filter([self::class, 'hasPage'])->map(fn ($r) => self::url($r->state, $r->slug))->values()->all();
    }

    /** Every state's list, for the sitemap. */
    public static function stateUrls(): array
    {
        return DB::table(self::TABLE)->distinct()->orderBy('state')->pluck('state')->map(fn ($code) => self::url($code))->all();
    }

    protected static function row(object $row): array
    {
        $links = [];
        if ($row->skimap_id) {
            $links[] = ['Trail maps on Skimap.org', 'https://skimap.org/skiareas/view/' . rawurlencode($row->skimap_id)];
        }
        foreach (json_decode((string) $row->websites, true) ?: [] as $site) {
            $host = preg_replace('/^(www|m)\./', '', (string) parse_url($site, PHP_URL_HOST));
            if ($host && !preg_match('/facebook|youtu|instagram|twitter/', $host)) {
                $links[] = [self::SITES[$host] ?? $host, $site];
            }
        }
        return [
            'name' => $row->name,
            'slug' => $row->slug,
            'state' => $row->state,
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
            ->map(fn ($r) => ['slug' => $r->slug, 'name' => $r->name, 'state' => $r->state, 'lat' => (float) $r->lat, 'lon' => (float) $r->lon, 'url' => $r->url])->all();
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
