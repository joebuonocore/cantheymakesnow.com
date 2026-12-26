<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use October\Rain\Database\Updates\Seeder;
use AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes;

/**
 * Reloads the drive times in data/drive-times, now with the rest of Japan's resorts and with
 * Australia's and New Zealand's towns and resorts (DriveTimes::import replaces both tables).
 * Runs after those resorts are added.
 */
class SeedDriveTimesMore extends Seeder
{
    public function run()
    {
        if (app()->runningUnitTests()) {
            return;
        }
        DriveTimes::import();
    }
}
