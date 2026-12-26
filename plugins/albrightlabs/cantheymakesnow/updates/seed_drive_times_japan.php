<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use October\Rain\Database\Updates\Seeder;
use AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes;

/**
 * Reloads the drive times in data/drive-times, now with Japan's postal areas and resorts
 * (DriveTimes::import replaces both tables). Runs after the Japanese resorts are added.
 */
class SeedDriveTimesJapan extends Seeder
{
    public function run()
    {
        if (app()->runningUnitTests()) {
            return;
        }
        DriveTimes::import();
    }
}
