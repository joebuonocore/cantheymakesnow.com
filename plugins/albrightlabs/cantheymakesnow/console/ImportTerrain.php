<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use AlbrightLabs\CanTheyMakeSnow\Classes\NoaaClient;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHub;
use AlbrightLabs\CanTheyMakeSnow\Classes\Terrain;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Monthly, after ctms:import-ski-areas: each resort's runs and lifts from
 * OpenSkiMap (© OpenStreetMap contributors, ODbL), for the terrain map.
 * Streams runs.geojson (~870 MB) and lifts.geojson (~120 MB) line by line
 * (one feature per line) without saving them, keeps the features in our
 * resorts' ski areas, simplifies each line to about 5 m and saves them in
 * resort_terrain.
 */
class ImportTerrain extends Command
{
    protected $signature = 'ctms:import-terrain
        {--resort= : Only this resort (slug)}
        {--lifts-only : Only the lifts (keeps each resort\'s runs; skips the 870 MB runs file)}';

    protected $description = "Import each resort's runs and lifts from OpenSkiMap";

    public function handle()
    {
        $query = Resort::isEnabled()->whereNotNull('ids');
        $only = $this->option('resort') ? (clone $query)->where('slug', $this->option('resort'))->first(['id', 'ids']) : null;
        if ($this->option('resort')) {
            // With one resort, the others that share its mapped area too: each keeps the runs nearest it.
            $area = $only->ids['openskimap'] ?? '';
            $query->where(fn ($q) => $q->where('slug', $this->option('resort'))->when(!empty($only->ids['village']) && $area, fn ($q) => $q->orWhere('ids', 'like', '%' . $area . '%')));
        }
        $areaToResort = [];
        // Resorts that are parts of one mapped area, by it: resort id => village (data/resort-ids.json).
        $shared = [];
        foreach ($query->get(['id', 'ids']) as $resort) {
            if (!empty($resort->ids['village']) && !empty($resort->ids['openskimap'])) {
                $shared[$resort->ids['openskimap']][$resort->id] = $resort->ids['village'];
            }
            // A resort the map has in parts gets every part's runs and lifts (openskimapAlso).
            foreach (array_filter(array_merge([$resort->ids['openskimap'] ?? null], (array) ($resort->ids['openskimapAlso'] ?? []))) as $area) {
                $areaToResort[$area] = $resort->id;
            }
        }
        if (!$areaToResort) {
            $this->warn('No resorts matched to ski areas yet (run ctms:import-ski-areas).');
            return 0;
        }
        $this->shared = $shared;
        $runs = [];
        $lifts = [];
        $liftsOnly = (bool) $this->option('lifts-only');
        if (!$liftsOnly) {
            $this->stream('runs', function (array $f, array $resortIds) use (&$runs) {
                $p = $f['properties'];
                if (!array_intersect($p['uses'] ?? [], ['downhill', 'snow_park', 'sled']) || !Terrain::working($f)) {
                    return;
                }
                if (!in_array('downhill', $p['uses'] ?? [], true) && !in_array('snow_park', $p['uses'] ?? [], true)) {
                    return;
                }
                $run = Terrain::run($f);
                if ($run) {
                    foreach ($resortIds as $id) {
                        $runs[$id][] = $run;
                    }
                    $this->count($f, 'runs', $resortIds);
                }
            }, $areaToResort);
        }
        $this->stream('lifts', function (array $f, array $resortIds) use (&$lifts) {
            if (!Terrain::working($f) || ($f['properties']['access'] ?? null) === 'private') {
                return;
            }
            $lift = Terrain::lift($f);
            if ($lift) {
                foreach ($resortIds as $id) {
                    $lifts[$id][] = $lift;
                }
                $this->count($f, 'lifts', $resortIds);
            }
        }, $areaToResort);

        $now = Carbon::now();
        $saved = 0;
        // A part's totals are its own share's, not the whole area's.
        foreach ($liftsOnly ? [] : $this->tallies as $resortId => $stats) {
            $resort = Resort::find($resortId);
            // (Rounded only now: hundreds of short runs would drift.)
            $by = $stats['kmBy'] ?? [];
            $resort->profile = ['stats' => array_filter(['runKm' => round(array_sum($by), 1), 'kmBy' => array_map(fn ($km) => round($km, 2), $by)]) + $stats] + (array) $resort->profile;
            $resort->forceSave();
        }
        $ids = array_merge(array_values($areaToResort), ...array_map('array_keys', array_values($shared)));
        foreach (array_unique($ids) as $resortId) {
            if ($liftsOnly) {
                // The runs stay as they were; only resorts that already have terrain are updated.
                $l = $lifts[$resortId] ?? [];
                $saved += DB::table(Terrain::TABLE)->where('resort_id', $resortId)->update([
                    'lifts' => json_encode($l),
                    'imported_at' => $now,
                    'updated_at' => $now,
                ]);
                continue;
            }
            $r = $runs[$resortId] ?? [];
            $l = $lifts[$resortId] ?? [];
            if (!$r && !$l) {
                DB::table(Terrain::TABLE)->where('resort_id', $resortId)->delete();
                continue;
            }
            DB::table(Terrain::TABLE)->updateOrInsert(['resort_id' => $resortId], [
                'runs' => json_encode($r),
                'lifts' => json_encode($l),
                'stats' => json_encode(['runs' => count($r), 'lifts' => count($l)]),
                'source_date' => $now->toDateString(),
                'imported_at' => $now,
                'updated_at' => $now,
                'created_at' => $now,
            ]);
            $saved++;
        }
        $this->info(($liftsOnly ? "Saved lifts for {$saved} resorts (" : "Saved runs and lifts for {$saved} resorts (" . array_sum(array_map('count', $runs)) . ' runs, ') . array_sum(array_map('count', $lifts)) . ' lifts).');
        Log::info("Terrain: runs and lifts for {$saved} resorts");
        return 0;
    }

    /** Areas several resorts share (area id => resort id => village), and what each has got so far. */
    protected array $shared = [];
    protected array $tallies = [];

    protected function count(array $feature, string $kind, array $resortIds): void
    {
        $parts = array_replace([], ...array_values($this->shared));
        foreach ($resortIds as $id) {
            if (isset($parts[$id])) {
                $this->tallies[$id] = ResortHub::mergeStats($this->tallies[$id] ?? [], Terrain::tally($feature, $kind));
            }
        }
    }

    /** Each feature in one of our ski areas: $each(feature, [resort ids]). */
    protected function stream(string $file, callable $each, array $areaToResort): void
    {
        $stream = fopen(ResortHub::OPENSKIMAP . $file . '.geojson', 'r', false, stream_context_create(['http' => ['user_agent' => NoaaClient::USER_AGENT, 'timeout' => 300]]));
        if (!$stream) {
            throw new \RuntimeException("Couldn't download OpenSkiMap's {$file}");
        }
        $lines = 0;
        $kept = 0;
        while (($line = fgets($stream)) !== false) {
            if (!str_starts_with($line, '{"geometry"') || !preg_match(ResortHub::OPENSKIMAP_OURS, $line)) {
                continue;
            }
            $lines++;
            $feature = json_decode(rtrim(trim($line), ','), true);
            $resortIds = [];
            foreach ($feature['properties']['skiAreas'] ?? [] as $area) {
                $id = $area['properties']['id'] ?? '';
                if (isset($this->shared[$id])) {
                    $resortIds[] = Terrain::nearestVillage($feature, $this->shared[$id]);
                } elseif (isset($areaToResort[$id])) {
                    $resortIds[] = $areaToResort[$id];
                }
            }
            if ($resortIds) {
                $kept++;
                $each($feature, array_unique($resortIds));
            }
        }
        fclose($stream);
        $this->line("{$file}: {$kept} of {$lines} US, Canadian, Alpine, Japanese, Australian and New Zealand features are at our resorts");
    }
}
