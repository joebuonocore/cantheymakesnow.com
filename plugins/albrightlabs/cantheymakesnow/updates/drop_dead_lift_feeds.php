<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * Two lift feeds that stopped saying anything: RED Mountain's leaves every status blank and
 * Sasquatch's is an old one from before the hill was renamed. Both read as "all closed" on days
 * the hills were open, so their readings go, and the resorts go by their published dates and hours.
 */
class DropDeadLiftFeeds extends Seeder
{
    public function run()
    {
        $ids = Db::table('albrightlabs_cantheymakesnow_resorts')->whereIn('slug', ['red-mountain-resort', 'sasquatch-mountain-resort'])->pluck('id');
        Db::table('albrightlabs_cantheymakesnow_resort_status')->whereIn('resort_id', $ids)->delete();
        Db::table('albrightlabs_cantheymakesnow_resort_status_days')->whereIn('resort_id', $ids)->delete();
    }
}
