<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use October\Rain\Database\Updates\Seeder;
use AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes;

/** Loads the drive times shipped in data/drive-times (DriveTimes::import). */
class SeedDriveTimes extends Seeder
{
    public function run()
    {
        // Tests build their own small tables; a million rows per test run is too many.
        if (app()->runningUnitTests()) {
            return;
        }
        DriveTimes::import();
    }
}
