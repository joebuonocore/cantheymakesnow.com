<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * Echo Valley (Nagano) hasn't run since the 2020-21 season and its web address now belongs to an
 * unrelated company, so it's no longer listed. Resort::RETIRED sends its page to Nagano's.
 */
class RetireEchoValley extends Seeder
{
    public function run()
    {
        Db::table('albrightlabs_cantheymakesnow_resorts')->where('slug', 'echo-valley')->update(['is_enabled' => false, 'updated_at' => now()]);
    }
}
