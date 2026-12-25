<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Illuminate\Console\Command;
use AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes;

/** Reload the drive times from data/drive-times (after re-running docs/drive-times). */
class ImportDriveTimes extends Command
{
    protected $signature = 'ctms:import-drive-times {--dir= : Another folder with origins.csv.gz and times.csv.gz}';

    protected $description = 'Load the drive times (US ZIP and Canadian postal areas to each resort) from data/drive-times';

    public function handle()
    {
        [$origins, $trips] = DriveTimes::import($this->option('dir') ?: null);
        $this->info("Loaded {$origins} areas and {$trips} drive times.");
        return 0;
    }
}
