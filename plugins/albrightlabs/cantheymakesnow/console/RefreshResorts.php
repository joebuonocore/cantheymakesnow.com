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
use AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoBudget;
use AlbrightLabs\CanTheyMakeSnow\Classes\OpenMeteoForecast;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayVerdict;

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
        // Open-Meteo resorts: fetched again by priority, season and today's spend (OpenMeteoBudget),
        // up to 50 places in a request before the resorts are worked through one by one.
        $ages = [];
        $points = [];
        foreach ($resorts as $resort) {
            $closed = DayVerdict::seasonClosed(is_array($resort->last_verdict) ? $resort->last_verdict : null);
            $ages[$resort->id] = OpenMeteoBudget::maxAge(isset($first[$resort->id]), $closed, (int) $resort->id);
            if (Resort::countryOf($resort->state) !== 'US') {
                $points[] = [(float) $resort->lat, (float) $resort->lon, null, $ages[$resort->id]];
                if ($resort->summit_lat !== null && $resort->summit_lon !== null) {
                    $points[] = [(float) $resort->summit_lat, (float) $resort->summit_lon, null, $ages[$resort->id]];
                }
            }
        }
        $report->openMeteo()->keep = true;
        $report->openMeteo()->prefetch($points);
        foreach ($resorts as $i => $resort) {
            if ($i > 0 && Resort::countryOf($resort->state) === 'US') {
                usleep(self::PAUSE_MICROSECONDS);
            }
            $report->openMeteo()->maxAge = $ages[$resort->id];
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
        $this->reportRefusal();

        $seconds = round(microtime(true) - $started);
        $summary = ($this->option('priority') ? 'Priority pass: refreshed ' : 'Refreshed ')
            . "{$refreshed} resorts ({$noaa->downloads} new NOAA forecasts, {$noaa->notModified} unchanged"
            . ($report->openMeteo()->cost ? ", Open-Meteo forecasts cost " . round($report->openMeteo()->cost, 1) : '')
            . ($report->openMeteo()->backups ? ", {$report->openMeteo()->backups} from the MET Norway backup" : '') . "), {$errors} errors"
            . ($outlooks ? ", {$outlooks['count']} snow outlooks (Open-Meteo cost {$outlooks['cost']})" : '')
            . ", {$seconds}s";
        $this->info($summary);
        // Logged every run for now, to watch the timing; errors always.
        $errors || $report->openMeteo()->backups ? Log::warning($summary) : Log::info($summary);
        return 0;
    }

    /**
     * Fetch the model snow outlook for resorts whose copy is older than
     * OpenMeteoBudget::outlookHours (the models update about four times a day), store it,
     * and put the models' median beside NOAA's snow in today's snapshots.
     */
    protected function refreshOutlooks(Carbon $now, array $priority = []): array
    {
        $outlook = new SnowOutlook();
        $count = 0;
        $spent = OpenMeteoBudget::spent();
        $due = Resort::isEnabled()
            ->where(fn ($q) => $q->whereNull('last_outlook_at')->orWhere('last_outlook_at', '<', $now->copy()->subHours(OpenMeteoBudget::outlookHours(true, false))))
            ->orderBy('last_outlook_at')->get()
            // Quiet and closed resorts less often (OpenMeteoBudget::outlookHours).
            ->filter(function (Resort $r) use ($now, $priority, $spent) {
                $hours = OpenMeteoBudget::outlookHours(isset($priority[$r->id]), DayVerdict::seasonClosed(is_array($r->last_verdict) ? $r->last_verdict : null), $spent);
                return $hours !== null && (!$r->last_outlook_at || Carbon::parse($r->last_outlook_at)->lt($now->copy()->subHours($hours)));
            })->values();
        foreach ($due as $i => $resort) {
            if (OpenMeteoBudget::paused()) {
                break;
            }
            // Up to 50 places in a request; fetch() below reads what came.
            if ($i % SnowOutlook::BATCH === 0) {
                if ($i && !OpenMeteoBudget::paid()) {
                    sleep(OpenMeteoForecast::FREE_PAUSE_SECONDS); // the free plan's 600 a minute
                }
                $outlook->prefetch($due->slice($i, SnowOutlook::BATCH)->map(fn (Resort $r) => [(float) $r->lat, (float) $r->lon])->values()->all());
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

    /** Once a day each: say so, in the log and by email, when Open-Meteo says our calls are gone or refuses our key. */
    protected function reportRefusal(): void
    {
        $today = Carbon::now('UTC')->format('Ymd');
        $once = fn (string $what) => OpenMeteoBudget::store()->add("openmeteo:{$what}-reported:{$today}", 1, 259200);
        if (OpenMeteoBudget::keyRefusedOn() && $once('key')) {
            $this->tell('Open-Meteo refused our API key, so forecasts are on the free plan for now.',
                "Check the subscription at open-meteo.com and OPEN_METEO_KEY in the site's environment settings. The key is tried again every hour.",
                'Open-Meteo refused our key');
        }
        $counted = OpenMeteoBudget::refusedAt();
        if ($counted !== null && $once('refusal')) {
            $this->tell('Open-Meteo says our calls are used up for now (we had counted ' . number_format(round($counted)) . ' today).',
                "Until it takes requests again (midnight UTC on the free plan), resorts outside the US keep their last forecast for up to 12 hours, then show MET Norway's, which has no snow amounts."
                . "\n\nIf our own count was well under the limit, something else on the server's address is using Open-Meteo, or deploys cleared the saved forecasts.",
                'Open-Meteo\'s limit is reached');
        }
    }

    /** A warning in the log, and an email to the admin with what to do about it. */
    protected function tell(string $line, string $more, string $subject): void
    {
        Log::warning($line);
        if ($admin = config('services.ctms.admin_email')) {
            try {
                \Illuminate\Support\Facades\Mail::raw($line . "\n\n" . $more, fn ($m) => $m->to($admin)->subject('cantheymakesnow.com: ' . $subject));
            } catch (\Throwable $e) {
                Log::warning('Could not email that warning: ' . get_class($e)); // it's in the log either way
            }
        }
    }

    /**
     * Once a day: log yesterday's Open-Meteo total for each plan used, and email the admin if one
     * went past the point where quiet resorts slow down.
     */
    protected function logYesterday(Carbon $now): void
    {
        $yesterday = $now->copy()->utc()->subDay();
        if (!OpenMeteoBudget::store()->add('openmeteo:logged:' . $yesterday->format('Ymd'), 1, 259200)) {
            return;
        }
        foreach ([false, true] as $paid) {
            $spent = OpenMeteoBudget::spent($yesterday, $paid);
            if ($spent <= 0) {
                continue;
            }
            $line = 'Open-Meteo used ' . round($spent) . ($paid ? '' : ' of ' . OpenMeteoBudget::limit('day', false)) . ' calls on ' . $yesterday->toDateString() . ' (UTC)'
                . ($paid ? ', on the paid plan: ' . number_format(round(OpenMeteoBudget::spentInMonth($yesterday))) . ' of ' . number_format(OpenMeteoBudget::MONTHLY_PAID) . ' so far this month' : '') . '.';
            if ($spent < OpenMeteoBudget::limit('stretch', $paid)) {
                Log::info($line);
                continue;
            }
            $this->tell($line, 'Quiet resorts were slowed to every 12 hours past ' . number_format(OpenMeteoBudget::limit('stretch', $paid))
                . ', and only priority resorts were fetched past ' . number_format(OpenMeteoBudget::limit('priorityOnly', $paid))
                . '. If this keeps happening, ' . ($paid ? "it's time for a bigger plan or fewer resorts" : "it's time for Open-Meteo's paid plan or fewer resorts") . ' (docs/international/).',
                'Open-Meteo calls near the limit');
        }
    }
}
