<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use AlbrightLabs\CanTheyMakeSnow\Classes\NoaaClient;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowReport;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHistory;

/**
 * Just after each hour: recompute every resort not yet checked this hour, so
 * "can they make snow right now", the snowmaking window and the totals are
 * this hour's on every page without anyone looking the resort up. NOAA
 * updates a grid only a few times a day, and NoaaClient asks "has it
 * changed?" (a 304 costs no download), so most resorts are recomputed from
 * the forecast we already have, moved on to the new hour.
 *
 * With --priority (every 15 minutes): only resorts whose answer may change
 * soon (Resort::isPriority) and not checked in the last PRIORITY_MINUTES,
 * so a new NOAA forecast shows within about 15 minutes where it matters.
 *
 * Uses NOAA only (no Google calls). A resort whose lookup fails keeps its
 * last known conditions.
 */
class RefreshResorts extends Command
{
    protected $signature = 'ctms:refresh-resorts
        {--all : Refresh every enabled resort, however recently it was checked}
        {--priority : Only resorts whose answer may change soon, not checked in the last 14 minutes}
        {--dry-run : List the resorts that would be refreshed}';

    protected $description = 'Refresh stored snowmaking and snowfall forecasts for resorts';

    /** With --priority: resorts checked within this many minutes are skipped. */
    const PRIORITY_MINUTES = 14;

    /**
     * Pause between resorts, to keep the burst of NOAA requests polite.
     */
    const PAUSE_MICROSECONDS = 250000;

    public function handle()
    {
        $started = microtime(true);
        $now = Carbon::now();
        $priority = Resort::priorityIds($now->copy()->utc());
        $query = Resort::isEnabled()->orderBy('last_checked_at')->orderBy('slug');
        if ($this->option('priority')) {
            $query->whereIn('id', $priority ?: [0])
                ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<', $now->copy()->subMinutes(self::PRIORITY_MINUTES)));
        } elseif (!$this->option('all')) {
            // Not yet checked this hour (by a visitor, the alerts job or an earlier run).
            // A null time zone means the resort was last checked before snowfall was stored.
            $hour = $now->copy()->startOfHour();
            $query->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<', $hour)->orWhereNull('time_zone'));
        }
        // Priority resorts first, so they're current soonest; then the longest unchecked.
        $first = array_flip($priority);
        $resorts = $query->get()->sortBy(fn (Resort $r) => isset($first[$r->id]) ? 0 : 1)->values();

        if ($this->option('dry-run')) {
            foreach ($resorts as $resort) {
                $this->line($resort->slug);
            }
            $this->info("[dry run] {$resorts->count()} resorts would be refreshed");
            return 0;
        }

        $noaa = new NoaaClient(false);
        $report = new SnowReport(null, $noaa);
        $refreshed = 0;
        $errors = 0;
        foreach ($resorts as $i => $resort) {
            if ($i > 0) {
                usleep(self::PAUSE_MICROSECONDS);
            }
            // Oldest first, so without this one bad forecast would block every run at the same resort.
            try {
                $lookup = $report->resolve(null, null, null, $resort->slug);
                if (!$lookup || isset($lookup['error'])) {
                    $errors++;
                    $this->warn("{$resort->slug}: " . ($lookup['error'] ?? 'no result'));
                    continue;
                }
                $resort->newQuery()->whereKey($resort->getKey())->update(Resort::conditionsFrom($lookup['result']) + ['last_checked_at' => Carbon::now()]);
                ResortHistory::record($resort->id, $lookup['result']);
                $refreshed++;
            } catch (\Throwable $e) {
                $errors++;
                $this->error("{$resort->slug}: {$e->getMessage()}");
                Log::error('Resort refresh failed', ['resort' => $resort->slug, 'exception' => $e]);
            }
        }

        $seconds = round(microtime(true) - $started);
        $summary = ($this->option('priority') ? 'Priority pass: refreshed ' : 'Refreshed ')
            . "{$refreshed} resorts ({$noaa->downloads} new NOAA forecasts, {$noaa->notModified} unchanged), {$errors} errors, {$seconds}s";
        $this->info($summary);
        // Logged every run for now, to watch the timing; errors always.
        $errors ? Log::warning($summary) : Log::info($summary);
        return 0;
    }
}
