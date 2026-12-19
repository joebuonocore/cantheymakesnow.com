<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * Adds the resorts in seeds/resorts-passes.json: those on the Epic, Ikon,
 * Indy or Mountain Collective passes (2026–27) that we didn't track yet,
 * so every pass resort has a forecast. Same convention as the other seeds
 * (lodge point for the forecast, published base elevation, summit point);
 * the country comes from the state or province code. Existing slugs are
 * left untouched, so backend edits survive.
 */
class SeedPassResorts extends Seeder
{
    public function run()
    {
        $resorts = json_decode(file_get_contents(__DIR__ . '/seeds/resorts-passes.json'), true);

        foreach ($resorts as $data) {
            unset($data['country']);
            Db::table('albrightlabs_cantheymakesnow_resorts')->insertOrIgnore(
                $data + ['is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }
}
