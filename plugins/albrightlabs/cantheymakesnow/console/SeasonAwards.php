<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonAwards as Awards;

/**
 * Hourly, after the rollup: settle the snow awards of a month that has just ended (SeasonAwards::settle).
 * One small query, and nothing more, the rest of the month.
 */
class SeasonAwards extends Command
{
    protected $signature = 'ctms:season-awards';

    protected $description = 'Work out and keep the snow awards of a completed month';

    public function handle()
    {
        $added = Awards::settle();
        if ($added) {
            Log::info('Snow awards settled: ' . implode(', ', $added));
        }
        $this->info($added ? 'Settled ' . implode(', ', $added) . '.' : 'Nothing to settle.');
        return 0;
    }
}
