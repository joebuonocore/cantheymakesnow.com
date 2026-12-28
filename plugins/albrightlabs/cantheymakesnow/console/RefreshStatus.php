<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use AlbrightLabs\CanTheyMakeSnow\Classes\Hemisphere;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Every 30 minutes: live lift and trail status for the resorts with a feed
 * (LiftStatus), only between 6 AM and 6 PM at the resort unless --all. The
 * season's first day with a lift open is kept as its opening day, from the
 * first season we watch from its start (2027-28 for most).
 */
class RefreshStatus extends Command
{
    protected $signature = 'ctms:refresh-status
        {--all : Any time of day}
        {--resort= : Only this resort (slug)}';

    protected $description = 'Refresh live lift and trail status from the resorts\' feeds';

    public function handle()
    {
        $sources = LiftStatus::sources();
        if ($this->option('resort')) {
            $sources = array_intersect_key($sources, [$this->option('resort') => true]);
        }
        $resorts = Resort::isEnabled()->whereIn('slug', array_keys($sources))->get(['id', 'slug', 'name', 'time_zone'])->keyBy('slug');
        $now = Carbon::now('UTC');
        $done = $failed = $skipped = 0;
        foreach ($sources as $slug => $source) {
            $resort = $resorts->get($slug);
            if (!$resort) {
                continue;
            }
            $local = $now->copy()->setTimezone($resort->time_zone ?: 'America/New_York');
            // Daytime only, and in Australia and New Zealand only in their season (April to November):
            // their summer pages list bike lifts, or nothing.
            $south = LiftStatus::south($local);
            if (!$this->option('all') && ($local->hour < 6 || $local->hour >= 18 || ($south && !in_array($local->month, Hemisphere::SOUTH_MONTHS, true)))) {
                $skipped++;
                continue;
            }
            $row = DB::table(LiftStatus::TABLE)->where('resort_id', $resort->id)->first();
            try {
                $status = LiftStatus::fetch($source);
                [$liftsOpen, $liftsTotal] = LiftStatus::counts($status['lifts']);
                [$trailsOpen, $trailsTotal] = LiftStatus::counts($status['trails']);
                if (!$liftsTotal) {
                    throw new \RuntimeException('No lifts in the feed');
                }
                DB::table(LiftStatus::TABLE)->updateOrInsert(['resort_id' => $resort->id], [
                    'source' => $source['source'],
                    'lifts' => json_encode($status['lifts']),
                    'trails' => json_encode($status['trails']),
                    'lifts_open' => $liftsOpen,
                    'lifts_total' => $liftsTotal,
                    'trails_open' => $trailsTotal ? $trailsOpen : null,
                    'trails_total' => $trailsTotal ?: null,
                    'reported_at' => $status['reportedAt'],
                    'fetched_at' => $now,
                    'failures' => 0,
                    'last_error' => null,
                    'updated_at' => $now,
                    'created_at' => $row->created_at ?? $now,
                ]);
                // An opening day only counts when we were already watching before the season began
                // (July 1; in the south June 1); started mid-season, the first open day we see isn't the real one.
                $seasonStart = Carbon::parse(substr(LiftStatus::season($local), 0, 4) . ($south ? '-06-01' : '-07-01'), $local->getTimezone());
                if ($liftsOpen > 0 && $row && Carbon::parse($row->created_at)->lt($seasonStart)
                    && $local->toDateString() >= SeasonStatus::liftsCountFrom(SeasonStatus::planned($resort->slug)['opens'] ?? null, $local, $south)) {
                    DB::table(LiftStatus::OPENINGS)->insertOrIgnore([
                        'resort_id' => $resort->id, 'season' => LiftStatus::season($local), 'opened_on' => $local->toDateString(),
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                // The day's log of what was open, for lift and terrain alerts (LiftAlerts).
                \AlbrightLabs\CanTheyMakeSnow\Classes\LiftAlerts::record($resort->id, $local->toDateString(), $status['lifts'], $status['trails'], $now);
                $done++;
                $this->line(sprintf('%-28s lifts %d/%d, trails %s', $resort->name, $liftsOpen, $liftsTotal, $trailsTotal ? "{$trailsOpen}/{$trailsTotal}" : '-'));
            } catch (\Throwable $e) {
                $failed++;
                $this->warn("{$resort->name}: {$e->getMessage()}");
                if ($row) {
                    DB::table(LiftStatus::TABLE)->where('id', $row->id)->update(['failures' => $row->failures + 1, 'last_error' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => $now]);
                }
            }
            usleep(300000);
        }
        $this->info("Status: {$done} refreshed, {$failed} failed, {$skipped} outside 6 AM to 6 PM.");
        Log::info("Lift status: {$done} refreshed, {$failed} failed, {$skipped} outside hours");
        return 0;
    }
}
