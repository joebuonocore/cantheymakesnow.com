<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use October\Rain\Database\Updates\Seeder;
use AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes;

/**
 * Reloads the drive times in data/drive-times, now with the resorts of seeds/resorts-2027.json
 * (added by docs/drive-times/add-resorts.py). Runs after those resorts are added.
 */
class SeedDriveTimes2027 extends Seeder
{
    public function run()
    {
        if (app()->runningUnitTests()) {
            return;
        }
        DriveTimes::import();
    }
}
