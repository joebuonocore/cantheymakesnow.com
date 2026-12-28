<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use AlbrightLabs\CanTheyMakeSnow\Classes\LostSkiAreas;
use AlbrightLabs\CanTheyMakeSnow\Classes\NoaaClient;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHub;
use AlbrightLabs\CanTheyMakeSnow\Classes\Terrain;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Lost ski areas (R10), monthly: the closed downhill ski areas in the US,
 * Canada, Japan, Australia and New Zealand from OpenSkiMap (abandoned or disused; the list comes from
 * Skimap.org), with any runs and lifts mapped in OpenStreetMap and the short
 * histories in data/lost-histories.json (keyed by OpenSkiMap ID).
 */
class ImportLostSkiAreas extends Command
{
    protected $signature = 'ctms:import-lost-ski-areas
        {--skip-terrain : Only the list (not the runs and lifts files)}';

    protected $description = 'Import closed ski areas in the US, Canada, Japan, Australia and New Zealand from OpenSkiMap';

    public function handle()
    {
        $areas = $this->areas();
        if (count($areas) < 100) {
            // A partial download shouldn't empty the pages.
            $this->error('Only ' . count($areas) . ' closed ski areas read; nothing saved.');
            return 1;
        }
        $terrain = $this->option('skip-terrain') ? null : $this->terrain(array_keys($areas));
        $histories = LostSkiAreas::histories();

        $now = Carbon::now();
        $slugs = [];
        $existing = DB::table(LostSkiAreas::TABLE)->pluck('slug', 'openskimap_id')->all();
        foreach ($areas as $id => $a) {
            // Slugs stay put once given (except ones made before "/" counted as a word break, which
            // the page redirects from); new ones are the name, then the state when taken.
            $slug = $existing[$id] ?? null;
            if ($slug && $slug === Str::slug($a['name']) && $slug !== LostSkiAreas::slugFor($a['name'])) {
                $slug = null;
            }
            if (!$slug) {
                $base = LostSkiAreas::slugFor($a['name']) ?: 'ski-area';
                $slug = $base;
                for ($n = 2; in_array($slug, $slugs, true) || (in_array($slug, $existing, true) && array_search($slug, $existing, true) !== $id); $n++) {
                    $slug = $n === 2 ? $base . '-' . (strlen($a['state']) === 2 && in_array(LostSkiAreas::country($a['state']), ['US', 'CA'], true) ? strtolower($a['state']) : LostSkiAreas::slug($a['state'])) : "{$base}-{$n}";
                }
            }
            $slugs[] = $slug;
            $row = [
                'slug' => $slug,
                'name' => $a['name'],
                'state' => $a['state'],
                'locality' => $a['locality'],
                'lat' => $a['lat'],
                'lon' => $a['lon'],
                'skimap_id' => $a['skimap'],
                'websites' => $a['websites'] ? json_encode($a['websites']) : null,
                'history' => isset($histories[$id]) ? json_encode($histories[$id]) : null,
                'updated_at' => $now,
            ];
            if ($terrain !== null) {
                $t = $terrain[$id] ?? ['runs' => [], 'lifts' => []];
                $row += [
                    'lift_count' => count($t['lifts']),
                    'run_count' => count($t['runs']),
                    'terrain' => $t['runs'] || $t['lifts'] ? json_encode($t) : null,
                ];
            }
            DB::table(LostSkiAreas::TABLE)->updateOrInsert(['openskimap_id' => $id], $row + ['created_at' => $now]);
        }
        // Areas no longer listed as closed (reopened, merged or removed) go.
        DB::table(LostSkiAreas::TABLE)->whereNotIn('openskimap_id', array_keys($areas))->delete();

        $pages = count(array_filter(DB::table(LostSkiAreas::TABLE)->get()->all(), [LostSkiAreas::class, 'hasPage']));
        $this->info(count($areas) . ' closed ski areas, ' . count($histories) . " with a history, {$pages} with a page of their own.");
        Log::info('Lost ski areas: ' . count($areas) . " imported, {$pages} pages");
        return 0;
    }

    /** OpenSkiMap's closed downhill ski areas in the countries we cover, by ID. */
    protected function areas(): array
    {
        $stream = fopen(ResortHub::OPENSKIMAP . 'ski_areas.geojson', 'r', false, stream_context_create(['http' => ['user_agent' => NoaaClient::USER_AGENT, 'timeout' => 120]]));
        if (!$stream) {
            throw new \RuntimeException("Couldn't download OpenSkiMap's ski areas");
        }
        $areas = [];
        $names = LostSkiAreas::names();
        while (($line = fgets($stream)) !== false) {
            if (!str_starts_with($line, '{"geometry"') || !preg_match(ResortHub::OPENSKIMAP_OURS, $line)) {
                continue;
            }
            $feature = json_decode(rtrim(trim($line), ','), true);
            $p = $feature['properties'] ?? [];
            if (!in_array('downhill', $p['activities'] ?? [], true) || !in_array($p['status'] ?? '', ['abandoned', 'disused'], true) || empty($p['name'])) {
                continue;
            }
            $place = $p['places'][0] ?? [];
            $state = Resort::codeFromIso((string) ($place['iso3166_2'] ?? ''));
            [$lon, $lat] = $this->centre($feature) ?? [null, null];
            if (!$state || $lat === null) {
                continue;
            }
            $areas[$p['id']] = [
                // Skimap.org's list carries notes like "(Not Arctic Valley)"; they aren't part of the name.
                'name' => $names[$p['id']] ?? LostSkiAreas::readableName(trim(preg_replace('/\s*\((not|formerly not|not to be confused|downhill)\b[^)]*\)\s*$/i', '', $p['name']))),
                'state' => $state,
                'locality' => $place['localized']['en']['locality'] ?? null,
                'lat' => round($lat, 6),
                'lon' => round($lon, 6),
                'skimap' => collect($p['sources'] ?? [])->firstWhere('type', 'skimap.org')['id'] ?? null,
                'websites' => array_values(array_filter((array) ($p['websites'] ?? []), fn ($w) => is_string($w) && preg_match('#^https?://#', $w))),
            ];
        }
        fclose($stream);
        return $areas;
    }

    /** [lon, lat] for a ski area: its map centre, or its point, or its outline's first point. */
    protected function centre(array $feature): ?array
    {
        $centre = $feature['properties']['viewportHint']['center'] ?? null;
        if (is_array($centre) && count($centre) >= 2) {
            return [(float) $centre[0], (float) $centre[1]];
        }
        $g = $feature['geometry'] ?? [];
        $c = $g['coordinates'] ?? null;
        return match ($g['type'] ?? '') {
            'Point' => [(float) $c[0], (float) $c[1]],
            'Polygon' => isset($c[0][0]) ? [(float) $c[0][0][0], (float) $c[0][0][1]] : null,
            'MultiPolygon' => isset($c[0][0][0]) ? [(float) $c[0][0][0][0], (float) $c[0][0][0][1]] : null,
            default => null,
        };
    }

    /** The runs and lifts mapped at these ski areas, whatever their status: [id => ['runs', 'lifts']]. */
    protected function terrain(array $ids): array
    {
        $wanted = array_flip($ids);
        $out = [];
        foreach (['runs' => [Terrain::class, 'run'], 'lifts' => [Terrain::class, 'lift']] as $file => $make) {
            $stream = fopen(ResortHub::OPENSKIMAP . $file . '.geojson', 'r', false, stream_context_create(['http' => ['user_agent' => NoaaClient::USER_AGENT, 'timeout' => 300]]));
            if (!$stream) {
                throw new \RuntimeException("Couldn't download OpenSkiMap's {$file}");
            }
            while (($line = fgets($stream)) !== false) {
                if (!str_starts_with($line, '{"geometry"') || !preg_match(ResortHub::OPENSKIMAP_OURS, $line)) {
                    continue;
                }
                $feature = json_decode(rtrim(trim($line), ','), true);
                foreach ($feature['properties']['skiAreas'] ?? [] as $area) {
                    $id = $area['properties']['id'] ?? '';
                    // (Funiculars near a closed area are railways still running, not old ski lifts.)
                    if (isset($wanted[$id]) && ($item = $make($feature)) && ($item['t'] ?? null) !== 'funicular') {
                        $out[$id][$file][] = $item;
                    }
                }
            }
            fclose($stream);
        }
        return array_map(fn ($t) => ['runs' => $t['runs'] ?? [], 'lifts' => $t['lifts'] ?? []], $out);
    }
}
