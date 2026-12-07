<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use October\Rain\Database\Updates\Migration;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeatherService;

/**
 * Wet-bulb now accounts for air pressure at the forecast's elevation instead
 * of Stull's sea-level formula. Recalculate the logged hours that stored
 * their temperature and humidity (base at the resort's base elevation,
 * summit at its summit elevation), then rebuild every season day and the
 * season bests. Older hours without temperature and humidity keep the value
 * they were logged with.
 */
return new class extends Migration
{
    public function up()
    {
        $weather = new WeatherService();
        $elevations = DB::table('albrightlabs_cantheymakesnow_resorts')->get(['id', 'base_elev_ft', 'summit_elev_ft'])->keyBy('id');
        $metres = fn ($ft) => $ft === null ? null : $ft / 3.28084;

        DB::table(SeasonHistory::TABLE)
            ->where(fn ($q) => $q->whereNotNull('base_temp_c')->orWhereNotNull('summit_temp_c'))
            ->orderBy('id')
            ->chunkById(2000, function ($rows) use ($weather, $elevations, $metres) {
                foreach ($rows as $row) {
                    $resort = $elevations[$row->resort_id] ?? null;
                    $set = [];
                    if ($row->base_temp_c !== null && $row->base_rh !== null) {
                        $set['base_wet_bulb'] = round($weather->calculateWetBulb((float) $row->base_temp_c, (float) $row->base_rh, $metres($resort->base_elev_ft ?? null)), 2);
                    }
                    if ($row->summit_temp_c !== null && $row->summit_rh !== null) {
                        $set['summit_wet_bulb'] = round($weather->calculateWetBulb((float) $row->summit_temp_c, (float) $row->summit_rh, $metres($resort->summit_elev_ft ?? $resort->base_elev_ft ?? null)), 2);
                    }
                    if ($set) {
                        DB::table(SeasonHistory::TABLE)->where('id', $row->id)->update($set);
                    }
                }
            });

        Artisan::call('ctms:rollup', ['--all' => true]);
    }

    public function down()
    {
        // The Stull values aren't kept; a rollback leaves the recalculated hours.
    }
};
