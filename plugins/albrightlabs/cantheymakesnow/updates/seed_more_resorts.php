<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * Adds resorts that were appended to seeds/resorts.json after the first
 * seed, with their summits. Existing slugs are left untouched, so backend
 * edits survive (and a fresh install, already seeded in full, is unchanged).
 */
class SeedMoreResorts extends Seeder
{
    public function run()
    {
        $resorts = json_decode(file_get_contents(__DIR__ . '/seeds/resorts.json'), true);

        foreach ($resorts as $data) {
            Db::table('albrightlabs_cantheymakesnow_resorts')->insertOrIgnore(
                $data + ['created_at' => now(), 'updated_at' => now()]
            );
        }
    }
}
