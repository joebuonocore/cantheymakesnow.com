<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * Adds the Canadian resorts in seeds/resorts-canada.json (Release C,
 * forecast by Open-Meteo). The country comes from the province code
 * (Resort::countryOf), so the file's "country" field isn't stored. Existing
 * slugs are left untouched, so backend edits survive.
 */
class SeedCanadaResorts extends Seeder
{
    public function run()
    {
        $resorts = json_decode(file_get_contents(__DIR__ . '/seeds/resorts-canada.json'), true);

        foreach ($resorts as $data) {
            unset($data['country']);
            Db::table('albrightlabs_cantheymakesnow_resorts')->insertOrIgnore(
                $data + ['is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }
}
