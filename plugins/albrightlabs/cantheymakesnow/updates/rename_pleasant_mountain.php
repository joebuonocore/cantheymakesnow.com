<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * Shawnee Peak (Maine) has been Pleasant Mountain again since 2022. Its page keeps its address.
 */
class RenamePleasantMountain extends Seeder
{
    public function run()
    {
        Db::table('albrightlabs_cantheymakesnow_resorts')->where('slug', 'shawnee-peak')->update(['name' => 'Pleasant Mountain', 'updated_at' => now()]);
    }
}
