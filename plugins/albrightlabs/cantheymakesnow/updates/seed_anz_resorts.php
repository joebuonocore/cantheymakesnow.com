<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * Australia and New Zealand (2026-12): the ski areas in seeds/resorts-anz.json, at North
 * America's bar (2 or more lifts, 100 m or more of vertical, on OpenSkiMap), forecast by
 * Open-Meteo. The state column holds our two-letter state or region code
 * (Resort::AU_STATE_NAMES, NZ_REGION_NAMES). Existing slugs are left untouched.
 */
class SeedAnzResorts extends Seeder
{
    public function run()
    {
        $resorts = json_decode(file_get_contents(__DIR__ . '/seeds/resorts-anz.json'), true);

        foreach ($resorts as $data) {
            Db::table('albrightlabs_cantheymakesnow_resorts')->insertOrIgnore(
                $data + ['is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }
}
