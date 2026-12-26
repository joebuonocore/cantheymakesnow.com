<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use AlbrightLabs\CanTheyMakeSnow\Classes\NoaaClient;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowReport;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHistory;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowOutlook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoBudget;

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

    /** The model snow outlook (SnowOutlook) is fetched again after this long. */
    const OUTLOOK_HOURS = 6;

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
            // Open-Meteo resorts: fetched again by priority, season and today's spend (OpenMeteoBudget).
            $closed = (($resort->last_verdict['days'][0]['rating'] ?? null) === 'closed');
            $report->openMeteo()->maxAge = OpenMeteoBudget::maxAge(isset($first[$resort->id]), $closed, (int) $resort->id);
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

        $outlooks = $this->option('priority') ? null : $this->refreshOutlooks($now, array_flip($priority));
        $this->logYesterday($now);

        $seconds = round(microtime(true) - $started);
        $summary = ($this->option('priority') ? 'Priority pass: refreshed ' : 'Refreshed ')
            . "{$refreshed} resorts ({$noaa->downloads} new NOAA forecasts, {$noaa->notModified} unchanged"
            . ($report->openMeteo()->cost ? ", Open-Meteo forecasts cost " . round($report->openMeteo()->cost, 1) : '') . "), {$errors} errors"
            . ($outlooks ? ", {$outlooks['count']} snow outlooks (Open-Meteo cost {$outlooks['cost']})" : '')
            . ", {$seconds}s";
        $this->info($summary);
        // Logged every run for now, to watch the timing; errors always.
        $errors ? Log::warning($summary) : Log::info($summary);
        return 0;
    }

    /**
     * Fetch the model snow outlook for resorts whose copy is older than
     * OUTLOOK_HOURS (the models update about four times a day), store it,
     * and put the models' median beside NOAA's snow in today's snapshots.
     */
    protected function refreshOutlooks(Carbon $now, array $priority = []): array
    {
        $outlook = new SnowOutlook();
        $count = 0;
        $spent = OpenMeteoBudget::spent();
        $due = Resort::isEnabled()
            ->where(fn ($q) => $q->whereNull('last_outlook_at')->orWhere('last_outlook_at', '<', $now->copy()->subHours(self::OUTLOOK_HOURS)))
            ->orderBy('last_outlook_at')->get()
            // Quiet and closed resorts less often (OpenMeteoBudget::outlookHours).
            ->filter(function (Resort $r) use ($now, $priority, $spent) {
                $hours = OpenMeteoBudget::outlookHours(isset($priority[$r->id]), ($r->last_verdict['days'][0]['rating'] ?? null) === 'closed', $spent);
                return $hours !== null && (!$r->last_outlook_at || Carbon::parse($r->last_outlook_at)->lt($now->copy()->subHours($hours)));
            })->values();
        foreach ($due as $i => $resort) {
            if ($i > 0) {
                usleep(self::PAUSE_MICROSECONDS);
            }
            // At the lodge point's terrain height, like the forecast itself.
            $days = $outlook->fetch((float) $resort->lat, (float) $resort->lon, null);
            if (!$days) {
                continue;
            }
            $resort->newQuery()->whereKey($resort->getKey())->update(['last_outlook' => json_encode($days), 'last_outlook_at' => $now]);
            $issued = $now->copy()->setTimezone($resort->time_zone ?: 'America/New_York')->toDateString();
            foreach ($days as $date => $day) {
                DB::table(ResortHistory::SNAPSHOTS)->where('resort_id', $resort->id)->where('issued_on', $issued)
                    ->where('target_date', $date)->whereNull('model_snow_in')->update(['model_snow_in' => $day['median']]);
            }
            $count++;
        }
        return ['count' => $count, 'cost' => round($outlook->cost, 1)];
    }

    /**
     * Once a day: log yesterday's Open-Meteo total, and email the admin if it came near the
     * free allowance (OpenMeteoBudget::STRETCH_AT).
     */
    protected function logYesterday(Carbon $now): void
    {
        $yesterday = $now->copy()->utc()->subDay();
        if (!Cache::add('openmeteo:logged:' . $yesterday->format('Ymd'), 1, 259200)) {
            return;
        }
        $spent = OpenMeteoBudget::spent($yesterday);
        $line = 'Open-Meteo used ' . round($spent) . ' of ' . OpenMeteoBudget::DAILY_LIMIT . ' calls on ' . $yesterday->toDateString() . ' (UTC).';
        Log::info($line);
        $admin = config('services.ctms.admin_email');
        if ($spent >= OpenMeteoBudget::STRETCH_AT && $admin) {
            \Illuminate\Support\Facades\Mail::raw($line . "\n\nQuiet resorts were slowed to every 12 hours past " . OpenMeteoBudget::STRETCH_AT
                . ', and only priority resorts were fetched past ' . OpenMeteoBudget::PRIORITY_ONLY_AT
                . ". If this keeps happening, it's time for Open-Meteo's paid plan or fewer resorts (docs/international/).",
                fn ($m) => $m->to($admin)->subject('cantheymakesnow.com: Open-Meteo calls near the free limit'));
        }
    }
}
