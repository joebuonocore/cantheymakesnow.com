<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use AlbrightLabs\CanTheyMakeSnow\Classes\NoaaClient;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHub;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Monthly: match each resort to its OpenSkiMap ski area (IDs in other
 * sources, run and lift statistics), then look up its Wikidata facts (year
 * opened, operator, owner, website, Wikipedia article). Saved on the resort
 * as `ids` and `profile`. data/resort-ids.json overrides a match
 * ("slug": {"openskimap": "id"}, or false for "no ski area"), and "openskimapAlso" lists the
 * other areas of a resort the map has in parts (one ticket, one resort).
 */
class ImportSkiAreas extends Command
{
    protected $signature = 'ctms:import-ski-areas
        {--skip-wikidata : Only OpenSkiMap}
        {--wikidata-only : Only Wikidata (the resorts are already matched)}
        {--dry-run : Show the matches without saving}';

    protected $description = 'Match resorts to OpenSkiMap ski areas and Wikidata, and save their profile facts';

    /** data/resort-ids.json: per-resort overrides (an OpenSkiMap ski area, an approved website, a status feed). */
    protected array $overrides = [];

    public function handle()
    {
        $this->overrides = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/resort-ids.json'), true) ?: [];
        $today = Carbon::now()->toDateString();
        if ($this->option('wikidata-only')) {
            $this->wikidata(Resort::isEnabled()->get(), $today);
            $this->reportHeldWebsites();
            return 0;
        }
        $areas = $this->skiAreas();
        $this->info(count($areas) . ' US, Canadian, Alpine, Japanese, Australian and New Zealand downhill ski areas in OpenSkiMap');
        $overrides = $this->overrides;
        $byId = array_column($areas, null, 'id');

        $resorts = Resort::isEnabled()->get();
        $matched = 0;
        $unmatched = [];
        foreach ($resorts as $resort) {
            $override = $overrides[$resort->slug]['openskimap'] ?? null;
            if ($override === false) {
                $area = null;
            } elseif ($override && isset($byId[$override])) {
                $area = $byId[$override] + ['km' => null, 'similarity' => null];
            } else {
                $area = ResortHub::pick($resort->only(['name', 'lat', 'lon', 'summit_lat', 'summit_lon']), $areas);
            }
            $ids = array_diff_key((array) $resort->ids, array_flip(['openskimap', 'openskimapAlso', 'skimap', 'osm', 'village']));
            $profile = (array) $resort->profile;
            $oldWebsite = $profile['website'] ?? null;
            $oldStats = $profile['stats'] ?? null;
            unset($profile['skiArea'], $profile['stats'], $profile['website']);
            // Wikidata facts and when we last searched stay until the Wikidata step redoes them.
            if ($area) {
                $matched++;
                $facts = ResortHub::skiAreaFacts($area['properties']);
                $ids = $facts['ids'] + $ids;
                $profile['skiArea'] = ['id' => $area['id'], 'name' => $area['name'], 'km' => $area['km'], 'checked' => $today];
                $also = array_values(array_filter((array) ($overrides[$resort->slug]['openskimapAlso'] ?? []), fn ($id) => isset($byId[$id])));
                $profile['stats'] = array_reduce($also, fn ($stats, $id) => ResortHub::mergeStats($stats, ResortHub::skiAreaFacts($byId[$id]['properties'])['stats']), $facts['stats']);
                if ($also) {
                    $ids['openskimapAlso'] = $also;
                }
                // One of several resorts in a mapped area, or one given more than its own area has: its totals come from the terrain import.
                if (!empty($overrides[$resort->slug]['village']) || ($oldStats && ($profile['statsFrom'] ?? null) === 'terrain')) {
                    $profile['stats'] = $oldStats;
                }
                [$profile['website'], $held] = ResortHub::reviewWebsite($oldWebsite, $facts['website'], $overrides[$resort->slug]['website'] ?? null);
                if ($held) {
                    $this->heldWebsites[] = "{$resort->name}: OpenStreetMap now says {$facts['website']} (showing {$oldWebsite})";
                }
                if ($this->option('dry-run') || $this->getOutput()->isVerbose()) {
                    $this->line(sprintf('%-40s → %s (%s km, names %s)', $resort->name, $area['name'], $area['km'] ?? 'override', $area['similarity'] ?? '-'));
                }
            } else {
                $unmatched[] = "{$resort->name} ({$resort->state})";
            }
            // Overrides for other sources (mtnpowder and the like) always win.
            $ids = array_merge($ids, array_filter((array) ($overrides[$resort->slug] ?? []), fn ($v, $k) => !in_array($k, ['openskimap', 'openskimapAlso', 'website'], true) && $v, ARRAY_FILTER_USE_BOTH));
            $resort->ids = array_filter($ids) ?: null;
            $resort->profile = array_filter($profile) ?: null;
            if (!$this->option('dry-run')) {
                $resort->forceSave();
            }
        }
        $this->info("Matched {$matched} of {$resorts->count()} resorts to an OpenSkiMap ski area.");
        if ($unmatched) {
            $this->warn('No ski area: ' . implode('; ', $unmatched));
        }
        Log::info("Ski areas: matched {$matched} of {$resorts->count()} resorts");

        if (!$this->option('skip-wikidata') && !$this->option('dry-run')) {
            $this->wikidata(Resort::isEnabled()->get(), $today);
        }
        $this->reportHeldWebsites();
        return 0;
    }

    /** Website links that moved to another site, held for a person to check. */
    protected array $heldWebsites = [];

    protected function reportHeldWebsites(): void
    {
        if (!$this->heldWebsites) {
            return;
        }
        $text = "These resorts' official-website links changed to a different site in OpenStreetMap or Wikidata. "
            . "The old link still shows. To accept a new one, add \"website\": \"<url>\" for the resort in data/resort-ids.json.\n\n- "
            . implode("\n- ", $this->heldWebsites);
        Log::warning('Ski areas: website changes held for review', ['changes' => $this->heldWebsites]);
        $this->warn($text);
        if ($admin = config('services.ctms.admin_email')) {
            try {
                \Illuminate\Support\Facades\Mail::raw($text, fn ($m) => $m->to($admin)->subject('cantheymakesnow.com: resort website links to check'));
            } catch (\Throwable $e) {
                Log::error('Held websites email failed', ['error' => $e->getMessage()]);
            }
        }
    }

    /** OpenSkiMap's US, Canadian, Alpine, Japanese, Australian and New Zealand downhill ski areas: [id, name, shape, properties]. */
    protected function skiAreas(): array
    {
        $stream = fopen(ResortHub::OPENSKIMAP . 'ski_areas.geojson', 'r', false, stream_context_create(['http' => ['user_agent' => NoaaClient::USER_AGENT, 'timeout' => 120]]));
        if (!$stream) {
            throw new \RuntimeException("Couldn't download OpenSkiMap's ski areas");
        }
        $areas = [];
        while (($line = fgets($stream)) !== false) {
            if (!str_starts_with($line, '{"geometry"') || !preg_match(ResortHub::OPENSKIMAP_OURS, $line)) {
                continue;
            }
            $feature = json_decode(rtrim(trim($line), ','), true);
            $p = $feature['properties'] ?? [];
            if (!in_array('downhill', $p['activities'] ?? [], true) || in_array($p['status'] ?? 'operating', ['abandoned', 'disused'], true)) {
                continue;
            }
            $areas[] = ['id' => $p['id'], 'name' => (string) ($p['name'] ?? ''), 'shape' => ResortHub::shape($feature['geometry'] ?? []), 'properties' => $p];
        }
        fclose($stream);
        return $areas;
    }

    /**
     * Wikidata: find an item for resorts without one (a ski resort within
     * MATCH_KM with a matching name), then read each item's facts.
     */
    protected function wikidata($resorts, string $today): void
    {
        $http = fn () => Http::withHeaders(['User-Agent' => NoaaClient::USER_AGENT])->timeout(30);
        $found = 0;
        $failures = 0;
        $recently = Carbon::now()->subDays(60)->toDateString();
        foreach ($resorts as $resort) {
            // Searched lately without a match: not again yet (the query service is slow and shared).
            if (!empty($resort->ids['wikidata']) || ($resort->profile['wikidataSearched'] ?? '') >= $recently) {
                continue;
            }
            if ($failures >= 3) {
                $this->warn("Wikidata's query service isn't answering; the rest wait for the next run.");
                break;
            }
            $query = 'SELECT ?item ?itemLabel ?dist WHERE { SERVICE wikibase:around { ?item wdt:P625 ?loc . '
                . 'bd:serviceParam wikibase:center "Point(' . (float) $resort->lon . ' ' . (float) $resort->lat . ')"^^geo:wktLiteral . '
                . 'bd:serviceParam wikibase:radius "' . ResortHub::MATCH_KM . '" . bd:serviceParam wikibase:distance ?dist } '
                . '?item wdt:P31 wd:Q130003 . SERVICE wikibase:label { bd:serviceParam wikibase:language "en". } } ORDER BY ?dist LIMIT 5';
            try {
                $response = $http()->get('https://query.wikidata.org/sparql', ['query' => $query, 'format' => 'json']);
            } catch (\Throwable $e) {
                $response = null;
            }
            usleep(500000);
            if (!$response || !$response->successful()) {
                $failures++;
                continue;
            }
            $failures = 0;
            $resort->profile = array_merge((array) $resort->profile, ['wikidataSearched' => $today]);
            $resort->forceSave();
            foreach ($response->json('results.bindings') ?? [] as $row) {
                $label = $row['itemLabel']['value'] ?? '';
                if (ResortHub::nameSimilarity($resort->name, $label) >= 0.5) {
                    $resort->ids = array_merge((array) $resort->ids, ['wikidata' => basename($row['item']['value'])]);
                    $resort->forceSave();
                    $found++;
                    break;
                }
            }
        }
        $this->info("Wikidata: found {$found} more items by location.");

        $byItem = [];
        foreach ($resorts as $resort) {
            if (!empty($resort->ids['wikidata'])) {
                $byItem[$resort->ids['wikidata']][] = $resort;
            }
        }
        $entities = $this->entities(array_keys($byItem), 'claims|sitelinks/urls');
        $related = [];
        foreach ($entities as $entity) {
            foreach (['P137', 'P127'] as $prop) {
                foreach ($entity['claims'][$prop] ?? [] as $claim) {
                    if ($id = $claim['mainsnak']['datavalue']['value']['id'] ?? null) {
                        $related[$id] = true;
                    }
                }
            }
        }
        $labels = array_map(fn ($e) => $e['labels']['en']['value'] ?? null, $this->entities(array_keys($related), 'labels'));
        $withFacts = 0;
        foreach ($byItem as $item => $list) {
            $e = $entities[$item] ?? null;
            if (!$e) {
                continue;
            }
            $first = fn ($prop) => $e['claims'][$prop][0]['mainsnak']['datavalue']['value'] ?? null;
            $names = fn ($prop) => array_values(array_unique(array_filter(array_map(fn ($c) => $labels[$c['mainsnak']['datavalue']['value']['id'] ?? ''] ?? null, $e['claims'][$prop] ?? []))));
            $inception = $first('P571');
            $facts = array_filter([
                'id' => $item,
                'opened' => is_array($inception) && preg_match('/^\+(\d{4})/', $inception['time'] ?? '', $m) && ($inception['precision'] ?? 0) >= 9 ? (int) $m[1] : null,
                'operator' => $names('P137') ?: null,
                'owner' => $names('P127') ?: null,
                'website' => is_string($first('P856')) ? $first('P856') : null,
                'wikipedia' => $e['sitelinks']['enwiki']['url'] ?? null,
                'checked' => $today,
            ]);
            $withFacts += count($facts) > 2 ? 1 : 0;
            foreach ($list as $resort) {
                $resortFacts = $facts;
                $old = $resort->profile['wikidata']['website'] ?? null;
                [$website, $held] = ResortHub::reviewWebsite($old, $facts['website'] ?? null, $this->overrides[$resort->slug]['website'] ?? null);
                if ($held) {
                    $this->heldWebsites[] = "{$resort->name}: Wikidata now says {$facts['website']} (showing {$old})";
                }
                $resortFacts['website'] = $website;
                $resort->profile = array_merge((array) $resort->profile, ['wikidata' => array_filter($resortFacts)]);
                $resort->forceSave();
            }
        }
        $this->info(count($byItem) . " resorts have a Wikidata item; {$withFacts} with facts.");
        Log::info('Ski areas: ' . count($byItem) . ' resorts with Wikidata items');
    }

    /** Wikidata entities by id (50 per request). */
    protected function entities(array $ids, string $props): array
    {
        $out = [];
        foreach (array_chunk($ids, 50) as $chunk) {
            try {
                $response = Http::withHeaders(['User-Agent' => NoaaClient::USER_AGENT])->timeout(30)
                    ->get('https://www.wikidata.org/w/api.php', ['action' => 'wbgetentities', 'ids' => implode('|', $chunk), 'props' => $props, 'languages' => 'en', 'format' => 'json']);
                $out += $response->successful() ? ($response->json('entities') ?? []) : [];
            } catch (\Throwable $e) {
                $this->warn('Wikidata API: ' . $e->getMessage());
            }
            usleep(300000);
        }
        return $out;
    }
}
