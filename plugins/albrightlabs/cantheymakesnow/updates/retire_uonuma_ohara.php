<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/** Uonuma Ohara (Niigata) closed for good after the 2018-19 season. Resort::RETIRED sends its page to Niigata's. */
class RetireUonumaOhara extends Seeder
{
    public function run()
    {
        Db::table('albrightlabs_cantheymakesnow_resorts')->where('slug', 'uonuma-ohara')->update(['is_enabled' => false, 'updated_at' => now()]);
    }
}
