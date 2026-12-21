<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Arr;
use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * Seeds curated US ski resorts from seeds/resorts.json. Coordinates are the
 * base area; correct them in the backend (Locations > Resorts) as needed.
 * Existing slugs are left untouched so backend edits survive a re-seed.
 * Summits are added by seed_resort_summits, once their columns exist (v1.3.0);
 * the model is skipped because it expects those later columns.
 */
class SeedResorts extends Seeder
{
    public function run()
    {
        $resorts = json_decode(file_get_contents(__DIR__ . '/seeds/resorts.json'), true);

        foreach ($resorts as $data) {
            Db::table('albrightlabs_cantheymakesnow_resorts')->insertOrIgnore(
                Arr::except($data, ['summit_lat', 'summit_lon']) + ['created_at' => now(), 'updated_at' => now()]
            );
        }
    }
}
