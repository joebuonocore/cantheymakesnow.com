<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * Austria, Switzerland, France and Italy (2026-12): seeds/resorts-europe.json, ski areas at the
 * size rule (2 or more lifts and 100 m or more of vertical), from OpenSkiMap and checked one by
 * one that they run this winter (docs/international/europe). Bases are the lowest lift a run
 * comes down to. Existing slugs are left untouched.
 */
class SeedResortsEurope extends Seeder
{
    public function run()
    {
        $resorts = json_decode(file_get_contents(__DIR__ . '/seeds/resorts-europe.json'), true);
        foreach (array_chunk($resorts, 200) as $part) {
            Db::table('albrightlabs_cantheymakesnow_resorts')->insertOrIgnore(array_map(
                fn ($data) => $data + ['is_enabled' => true, 'created_at' => now(), 'updated_at' => now()], $part
            ));
        }
    }
}
