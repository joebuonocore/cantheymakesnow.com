<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * The resorts we were missing in every country (2026-12): seeds/resorts-2027.json, ski areas at
 * the size rule (2 or more lifts and 100 m or more of vertical on ski lifts, sightseeing
 * ropeways aside; open to the public; running this winter), from OpenSkiMap and checked against
 * the resorts' own sites (docs/international/missing-resorts.json). Existing slugs are left
 * untouched.
 */
class SeedResorts2027 extends Seeder
{
    public function run()
    {
        $resorts = json_decode(file_get_contents(__DIR__ . '/seeds/resorts-2027.json'), true);

        foreach ($resorts as $data) {
            Db::table('albrightlabs_cantheymakesnow_resorts')->insertOrIgnore(
                $data + ['is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }
}
