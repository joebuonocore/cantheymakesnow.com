<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Illuminate\Support\Facades\DB;

/**
 * A resort's runs and lifts for the terrain map (from OpenSkiMap, via
 * ctms:import-terrain; © OpenStreetMap contributors, ODbL). Stored compact:
 *
 * - run: n name, d difficulty (easy, intermediate, advanced, expert,
 *   freeride, park), g grooming, s snowmaking (true when tagged), l lines
 *   [[lon, lat, elevation m], ...] (several for a run in pieces), or a area
 *   ring for runs mapped as areas;
 * - lift: n name, t type (chair_lift, gondola, t-bar, magic_carpet...), l line, and where
 *   OpenStreetMap has them o seats per carrier, d detachable (true/false), b bubble.
 */
class Terrain
{
    const TABLE = 'albrightlabs_cantheymakesnow_resort_terrain';

    /** OpenSkiMap's difficulties, as North American trail ratings. */
    const DIFFICULTY = [
        'novice' => 'easy',
        'easy' => 'easy',
        'intermediate' => 'intermediate',
        'advanced' => 'advanced',
        'expert' => 'expert',
        'freeride' => 'freeride',
        'extreme' => 'expert',
    ];

    /** A lift's name as the map has it, tidied. */
    public static function liftName(string $name): ?string
    {
        // A tag typed into the name on the map: "Baby Bois Méan (ESseasonal:summer=no".
        $name = trim(preg_replace('/\s*\([^)]*$/u', '', $name));
        // South Tyrol's names come twice: "Rotwand - Croda Rossa, Rotwand, Croda Rossa".
        $parts = preg_split('/\s*,\s*/u', $name);
        $rest = array_filter(array_slice($parts, 1), fn ($part) => $part !== '' && mb_stripos($parts[0], $part) === false);
        return implode(', ', [$parts[0], ...$rest]) ?: null;
    }

    /** In the Alps runs are green, blue, red and black: a red is their intermediate, not our blue. */
    const ALPINE_DIFFICULTY = ['novice' => 'green', 'easy' => 'blue', 'intermediate' => 'red', 'advanced' => 'black', 'expert' => 'black', 'extreme' => 'black', 'freeride' => 'freeride'];

    public static function run(array $feature): ?array
    {
        $p = $feature['properties'] ?? [];
        $g = $feature['geometry'] ?? [];
        $lines = match ($g['type'] ?? '') {
            'LineString' => [$g['coordinates']],
            'MultiLineString' => $g['coordinates'],
            default => [],
        };
        $area = in_array($g['type'] ?? '', ['Polygon', 'MultiPolygon'], true)
            ? ResortHub::compactLine($g['type'] === 'Polygon' ? ($g['coordinates'][0] ?? []) : ($g['coordinates'][0][0] ?? []))
            : null;
        $lines = array_values(array_filter(array_map([ResortHub::class, 'compactLine'], $lines), fn ($l) => count($l) > 1));
        if (!$lines && !$area) {
            return null;
        }
        $park = in_array('snow_park', $p['uses'] ?? [], true) && !in_array('downhill', $p['uses'] ?? [], true);
        $ratings = in_array($p['places'][0]['iso3166_1Alpha2'] ?? '', Europe::COUNTRIES, true) ? self::ALPINE_DIFFICULTY : self::DIFFICULTY;
        return array_filter([
            'n' => $p['name'] ?? null,
            'd' => $park ? 'park' : ($ratings[$p['difficulty'] ?? ''] ?? null),
            'g' => $p['grooming'] ?? null,
            's' => !empty($p['snowmaking']) ? true : null,
            'l' => $lines ?: null,
            'a' => $area,
        ], fn ($v) => $v !== null);
    }

    public static function lift(array $feature): ?array
    {
        $g = $feature['geometry'] ?? [];
        if (($g['type'] ?? '') !== 'LineString') {
            return null;
        }
        $line = ResortHub::compactLine($g['coordinates']);
        if (count($line) < 2) {
            return null;
        }
        $p = $feature['properties'] ?? [];
        // Seats per carrier, detachable grips and bubbles (OpenStreetMap aerialway:* tags), for LiftCensus.
        return array_filter([
            'n' => isset($p['name']) ? self::liftName($p['name']) : null, 't' => $p['liftType'] ?? null, 'l' => $line,
            'o' => is_numeric($p['occupancy'] ?? null) ? (int) $p['occupancy'] : null,
            'd' => is_bool($p['detachable'] ?? null) ? $p['detachable'] : null,
            'b' => ($p['bubble'] ?? null) === true ? true : null,
        ], fn ($v) => $v !== null);
    }

    /** Is a mapped run or lift in use? Closed, planned and half-built ones are on the map too, some only by name: "Col Saurel (fermé)". */
    public static function working(array $feature): bool
    {
        return ($feature['properties']['status'] ?? 'operating') === 'operating'
            && !preg_match('/\((?:progetto|(?:en )?projet|fermée?|chius[oa]|dismess[oa]|geplant|stillgelegt|hors service)\)/iu', (string) ($feature['properties']['name'] ?? ''));
    }

    /**
     * Which of the resorts that share one mapped area a run or lift belongs to (Tignes and Val
     * d'Isère): the one whose village is nearest its lowest point. $villages: resort id => [lat, lon].
     */
    public static function nearestVillage(array $feature, array $villages): int
    {
        $line = $feature['geometry']['coordinates'] ?? [];
        while (is_array($line[0][0] ?? null)) {
            $line = array_merge(...array_values($line)); // several lines, or an area's outline
        }
        usort($line, fn ($a, $b) => ($a[2] ?? 0) <=> ($b[2] ?? 0));
        [$lon, $lat] = $line[0] ?? [0, 0];
        uasort($villages, fn ($a, $b) => ResortHub::km($lat, $lon, $a[0], $a[1]) <=> ResortHub::km($lat, $lon, $b[0], $b[1]));
        return array_key_first($villages);
    }

    /** The resort a run or lift is nearest, by either end of it and the resort's base or summit, or null past $km. $places: id => [[lat, lon], ...]. */
    public static function nearestResort(array $feature, array $places, float $km = 3.0): ?int
    {
        $line = $feature['geometry']['coordinates'] ?? [];
        while (is_array($line[0][0] ?? null)) {
            $line = array_merge(...array_values($line));
        }
        $best = null;
        foreach (array_filter([$line[0] ?? null, end($line) ?: null]) as [$lon, $lat]) {
            foreach ($places as $id => $points) {
                foreach ($points as [$pLat, $pLon]) {
                    // (A degree of latitude is 111 km: skip the far ones cheaply.)
                    if (abs($lat - $pLat) * 111 <= $km && ($d = ResortHub::km($lat, $lon, $pLat, $pLon)) <= $km) {
                        [$best, $km] = [$id, $d];
                    }
                }
            }
        }
        return $best;
    }

    /** One run's or lift's part of a resort's stats, in ResortHub::skiAreaFacts()'s shape, for ResortHub::mergeStats(). */
    public static function tally(array $feature, string $kind): array
    {
        $p = $feature['properties'] ?? [];
        $line = $feature['geometry']['coordinates'] ?? [];
        $heights = is_array($line[0] ?? null) && !is_array($line[0][0] ?? null) ? array_filter(array_column($line, 2), 'is_numeric') : [];
        $span = $heights ? ['topFt' => (int) round(max($heights) / ResortHub::M_PER_FT), 'bottomFt' => (int) round(min($heights) / ResortHub::M_PER_FT)] : [];
        if ($kind === 'lifts') {
            return ['lifts' => [$p['liftType'] ?? 'other' => 1], 'liftCount' => 1] + $span;
        }
        $km = 0.0;
        if ($heights) {
            for ($i = 1; $i < count($line); $i++) {
                $km += ResortHub::km($line[$i - 1][1], $line[$i - 1][0], $line[$i][1], $line[$i][0]);
            }
        }
        return ['runs' => [$p['difficulty'] ?? 'other' => 1], 'runCount' => 1, 'kmBy' => [$p['difficulty'] ?? 'other' => $km]] + $span;
    }

    /** A resort's runs and lifts, or null when it has none. */
    public static function forResort(int $resortId): ?array
    {
        $row = DB::table(self::TABLE)->where('resort_id', $resortId)->first();
        if (!$row) {
            return null;
        }
        return [
            'runs' => json_decode((string) $row->runs, true) ?: [],
            'lifts' => json_decode((string) $row->lifts, true) ?: [],
            'imported' => $row->source_date,
        ];
    }

    /** Whether a resort has a terrain map (cheap, for the page). */
    public static function has(int $resortId): bool
    {
        return DB::table(self::TABLE)->where('resort_id', $resortId)->exists();
    }
}
