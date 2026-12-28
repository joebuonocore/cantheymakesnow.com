<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use October\Rain\Database\Updates\Seeder;
use AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes;

/**
 * Reloads the drive times in data/drive-times, now with the resorts of seeds/resorts-europe.json
 * (docs/drive-times/europe-matrix.py). Runs after those resorts are added.
 */
class SeedDriveTimesEurope extends Seeder
{
    public function run()
    {
        if (app()->runningUnitTests()) {
            return;
        }
        DriveTimes::import();
    }
}
