<?php namespace AlbrightLabs\CanTheyMakeSnow\Classes;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Drive time in hours, beside miles: no-traffic drive times from every US ZIP area and
 * Canadian postal area to each resort within 6 hours, computed from OpenStreetMap
 * (ODbL) with OSRM, once (docs/drive-times), shipped in data/drive-times and loaded on
 * deploy. A visitor's point (rounded) is matched to the nearest area within SNAP_MILES,
 * plus an allowance for the gap; farther than that, there's no drive time.
 */
class DriveTimes
{
    const ORIGINS = 'albrightlabs_cantheymakesnow_drive_origins';
    const TIMES = 'albrightlabs_cantheymakesnow_drive_times';
    /** The hours visitors can pick (0: any distance). */
    const HOURS = [1, 2, 3, 4, 5, 6];
    const SNAP_MILES = 25;
    /** The gap from the visitor's point to the area's centre, driven at this speed, with roads 1.3 times longer. */
    const SNAP_MPH = 35;

    /**
     * Minutes from a point to each resort within 6 hours, by slug, or null when no area is
     * within SNAP_MILES (or none are loaded). Cached a day per rounded point.
     */
    public static function bySlug(float $lat, float $lon): ?array
    {
        $lat = round($lat, 2);
        $lon = round($lon, 2);
        return Cache::remember("drive:{$lat}:{$lon}", 86400, function () use ($lat, $lon) {
            $origin = self::nearest($lat, $lon);
            if (!$origin) {
                return null;
            }
            $extra = (int) round($origin['miles'] * 1.3 / self::SNAP_MPH * 60);
            return DB::table(self::TIMES)->join((new Resort())->getTable() . ' as r', 'r.id', '=', self::TIMES . '.resort_id')
                ->where('origin_id', $origin['id'])->pluck('minutes', 'r.slug')
                ->map(fn ($m) => (int) $m + $extra)->all();
        }) ?: null;
    }

    /** The nearest area to a point within SNAP_MILES: ['id', 'code', 'miles'], or null. */
    public static function nearest(float $lat, float $lon): ?array
    {
        $dLat = self::SNAP_MILES / 69.0;
        $dLon = self::SNAP_MILES / max(1.0, 69.0 * cos(deg2rad($lat)));
        $best = null;
        foreach (DB::table(self::ORIGINS)->whereBetween('lat', [$lat - $dLat, $lat + $dLat])->whereBetween('lon', [$lon - $dLon, $lon + $dLon])->get() as $o) {
            $miles = AreaAlerts::distanceMi($lat, $lon, (float) $o->lat, (float) $o->lon);
            if ($miles <= self::SNAP_MILES && (!$best || $miles < $best['miles'])) {
                $best = ['id' => (int) $o->id, 'code' => $o->code, 'miles' => $miles];
            }
        }
        return $best;
    }

    /** "2 h 40 min", "45 min". */
    public static function label(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return $h ? $h . ' h' . ($m ? ' ' . $m . ' min' : '') : $m . ' min';
    }

    /**
     * Load data/drive-times (origins.csv.gz, times.csv.gz) into the tables, replacing what's
     * there. Resorts are matched by slug; ones not found are skipped. Returns [origins, trips].
     */
    public static function import(?string $dir = null): array
    {
        $dir = $dir ?: __DIR__ . '/../data/drive-times';
        if (!is_file("{$dir}/origins.csv.gz") || !is_file("{$dir}/times.csv.gz")) {
            return [0, 0];
        }
        $ids = Resort::pluck('id', 'slug')->all();
        // Loaded into spare tables and swapped in at the end, so visitors keep the old times until the
        // new ones are all there, and a load that's cut off changes nothing. (Tests: SQLite, in place.)
        $spare = DB::getDriverName() === 'mysql' ? '_new' : '';
        foreach ([self::ORIGINS, self::TIMES] as $table) {
            if ($spare) {
                DB::statement("DROP TABLE IF EXISTS `{$table}_new`, `{$table}_old`");
                DB::statement("CREATE TABLE `{$table}_new` LIKE `{$table}`");
            } else {
                DB::table($table)->truncate();
            }
        }
        $origins = $trips = 0;
        foreach ([['origins.csv.gz', self::ORIGINS], ['times.csv.gz', self::TIMES]] as [$file, $table]) {
            $in = gzopen("{$dir}/{$file}", 'r');
            gzgets($in); // the header
            $batch = [];
            while (($line = gzgets($in)) !== false) {
                $c = str_getcsv(trim($line));
                if ($table === self::ORIGINS) {
                    $batch[] = ['id' => (int) $c[0], 'code' => $c[1], 'country' => $c[2], 'lat' => (float) $c[3], 'lon' => (float) $c[4]];
                    $origins++;
                } elseif (isset($ids[$c[0]])) {
                    $batch[] = ['origin_id' => (int) $c[1], 'resort_id' => $ids[$c[0]], 'minutes' => (int) $c[2]];
                    $trips++;
                }
                if (count($batch) >= 2000) {
                    DB::table($table . $spare)->insert($batch);
                    $batch = [];
                }
            }
            if ($batch) {
                DB::table($table . $spare)->insert($batch);
            }
            gzclose($in);
        }
        if ($spare) {
            [$o, $m] = [self::ORIGINS, self::TIMES];
            DB::statement("RENAME TABLE `{$o}` TO `{$o}_old`, `{$o}_new` TO `{$o}`, `{$m}` TO `{$m}_old`, `{$m}_new` TO `{$m}`");
            DB::statement("DROP TABLE `{$o}_old`, `{$m}_old`");
        }
        Cache::flush();
        return [$origins, $trips];
    }
}
