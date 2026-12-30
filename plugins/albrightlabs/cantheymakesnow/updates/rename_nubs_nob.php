<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * Nub's Nob (Michigan) writes its name with an apostrophe. Its page keeps its address.
 */
class RenameNubsNob extends Seeder
{
    public function run()
    {
        Db::table('albrightlabs_cantheymakesnow_resorts')->where('slug', 'nubs-nob')->update(['name' => "Nub's Nob", 'updated_at' => now()]);
    }
}
