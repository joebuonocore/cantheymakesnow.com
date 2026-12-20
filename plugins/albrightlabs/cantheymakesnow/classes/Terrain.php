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
        return array_filter([
            'n' => $p['name'] ?? null,
            'd' => $park ? 'park' : (self::DIFFICULTY[$p['difficulty'] ?? ''] ?? null),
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
            'n' => $p['name'] ?? null, 't' => $p['liftType'] ?? null, 'l' => $line,
            'o' => is_numeric($p['occupancy'] ?? null) ? (int) $p['occupancy'] : null,
            'd' => is_bool($p['detachable'] ?? null) ? $p['detachable'] : null,
            'b' => ($p['bubble'] ?? null) === true ? true : null,
        ], fn ($v) => $v !== null);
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
