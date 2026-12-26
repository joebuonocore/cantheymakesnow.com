<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * The rest of Japan (2026-12): the ski areas in seeds/resorts-japan-2.json, every one at North
 * America's bar (2 or more lifts, 100 m or more of vertical, on OpenSkiMap) that said it's
 * operating this winter. Lodge and top-lift points and heights from OpenSkiMap's lifts, as in
 * seed_japan_resorts.php. Existing slugs are left untouched, so backend edits survive.
 */
class SeedJapanResorts2 extends Seeder
{
    public function run()
    {
        $resorts = json_decode(file_get_contents(__DIR__ . '/seeds/resorts-japan-2.json'), true);

        foreach ($resorts as $data) {
            Db::table('albrightlabs_cantheymakesnow_resorts')->insertOrIgnore(
                $data + ['is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }
}
