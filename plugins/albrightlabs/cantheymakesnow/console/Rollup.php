<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonHistory;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Hourly: roll the hourly log up into local days (resort_days) and each
 * resort's season bests (resorts.season_stats), for the season page,
 * leaderboards and resort pages. Only today and yesterday change once a
 * resort has days; a resort with none (new, or the first run after the
 * deploy) gets its whole season.
 */
class Rollup extends Command
{
    protected $signature = 'ctms:rollup
        {--all : Rebuild every day of the season, not just today and yesterday}';

    protected $description = 'Roll the hourly forecast log up into daily totals and season bests';

    public function handle()
    {
        $now = Carbon::now('UTC');
        $withDays = DB::table(SeasonHistory::DAYS_TABLE)->distinct()->pluck('resort_id')->flip();
        $resorts = Resort::isEnabled()->get(['id', 'slug', 'state', 'time_zone']);
        $done = 0;
        $errors = 0;

        foreach ($resorts as $resort) {
            try {
                $timeZone = $resort->time_zone ?: 'America/New_York';
                // Each hemisphere's own season (Australia and New Zealand from April 1).
                $start = SeasonHistory::seasonStart($now, \AlbrightLabs\CanTheyMakeSnow\Classes\Hemisphere::southern($resort->state));
                $rows = DB::table(SeasonHistory::TABLE)
                    ->where('resort_id', $resort->id)
                    ->whereBetween('hour', [$start, $now])
                    ->orderBy('hour')
                    ->get(['hour', 'base_wet_bulb', 'summit_wet_bulb', 'snow_in'])
                    ->map(fn ($r) => [
                        'hour' => Carbon::parse($r->hour, 'UTC'),
                        'base' => $r->base_wet_bulb === null ? null : (float) $r->base_wet_bulb,
                        'summit' => $r->summit_wet_bulb === null ? null : (float) $r->summit_wet_bulb,
                        'snow' => $r->snow_in === null ? null : (float) $r->snow_in,
                    ])->all();

                $days = SeasonHistory::days($rows, $timeZone);
                if (!$this->option('all') && isset($withDays[$resort->id])) {
                    $yesterday = $now->copy()->setTimezone($timeZone)->subDay()->toDateString();
                    $days = array_filter($days, fn ($d) => $d['date'] >= $yesterday);
                }
                if ($days) {
                    DB::table(SeasonHistory::DAYS_TABLE)->upsert(
                        array_map(fn ($d) => $d + ['resort_id' => $resort->id, 'created_at' => $now, 'updated_at' => $now], array_values($days)),
                        ['resort_id', 'date'],
                        ['sm_hours', 'great_hours', 'coldest_wb', 'snow_in', 'hours_logged', 'updated_at']
                    );
                }

                $stats = SeasonHistory::seasonStats($rows, $timeZone);
                $resort->newQuery()->whereKey($resort->id)->update(['season_stats' => $stats === null ? null : json_encode($stats)]);
                $done++;
            } catch (\Throwable $e) {
                $errors++;
                $this->error("{$resort->slug}: {$e->getMessage()}");
                Log::error('Rollup failed', ['resort' => $resort->slug, 'exception' => $e]);
            }
        }

        // Pages that cached the season before this run show the new totals straight away.
        SeasonHistory::bumpCacheVersion();

        $summary = "Rolled up {$done} resorts, {$errors} errors";
        $this->info($summary);
        Log::info($summary);
        return $errors && !$done ? 1 : 0;
    }
}
