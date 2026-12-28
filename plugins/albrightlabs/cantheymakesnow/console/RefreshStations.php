<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use AlbrightLabs\CanTheyMakeSnow\Classes\StationReadings;

/**
 * Twice an hour: the latest weather station readings in Japan, Canada, Austria and
 * Switzerland, for "nearest station" and snow on the ground (StationReadings). A country that can't be read keeps its
 * last readings, which stop showing after two hours.
 */
class RefreshStations extends Command
{
    protected $signature = 'ctms:refresh-stations';

    protected $description = 'Save the latest weather station readings in Japan, Canada, Austria and Switzerland';

    public function handle()
    {
        $failed = 0;
        foreach (array_keys(StationReadings::MAX_KM) as $country) {
            try {
                $this->info("{$country}: " . StationReadings::refresh($country) . ' stations');
            } catch (\Throwable $e) {
                $failed++;
                $this->warn("{$country}: {$e->getMessage()}");
                Log::warning("Station readings for {$country} failed: {$e->getMessage()}");
            }
        }
        return $failed === count(StationReadings::MAX_KM) ? 1 : 0;
    }
}
