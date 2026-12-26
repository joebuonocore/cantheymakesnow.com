<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * Adds the Japanese resorts in seeds/resorts-japan.json (2026-12, forecast by Open-Meteo).
 * Each has its lodge point (the lowest lift bottom) and top-lift point with their heights,
 * from OpenSkiMap, and the Asia/Tokyo time zone. The state column holds our two-letter
 * prefecture code (Resort::PREFECTURE_NAMES). Existing slugs are left untouched, so
 * backend edits survive.
 */
class SeedJapanResorts extends Seeder
{
    public function run()
    {
        $resorts = json_decode(file_get_contents(__DIR__ . '/seeds/resorts-japan.json'), true);

        foreach ($resorts as $data) {
            Db::table('albrightlabs_cantheymakesnow_resorts')->insertOrIgnore(
                $data + ['is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }
}
