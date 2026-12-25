<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Checking "Should I go?" against what happened: from 9 AM local each resort's rating for
 * the day (and its reasons' kinds) goes into verdict_checks; at 11 AM and 2 PM, for resorts
 * with a lift feed (LiftStatus), how many lifts were open and on hold. ctms:verdict-check
 * reads it back. Hourly.
 */
class LogVerdicts extends Command
{
    const TABLE = 'albrightlabs_cantheymakesnow_verdict_checks';

    protected $signature = 'ctms:log-verdicts';

    protected $description = 'Log each resort\'s "Should I go?" rating for the day and, where it has a lift feed, the lifts open and on hold';

    public function handle()
    {
        $now = Carbon::now('UTC');
        $logged = $checked = 0;
        foreach (Resort::isEnabled()->whereNotNull('last_verdict')->get(['id', 'time_zone', 'last_verdict']) as $resort) {
            $local = $now->copy()->setTimezone($resort->time_zone ?: 'America/New_York');
            $date = $local->toDateString();
            if ($local->hour >= 9 && $local->hour < 16) {
                $day = collect($resort->last_verdict['days'] ?? [])->firstWhere('date', $date);
                if ($day && !DB::table(self::TABLE)->where('resort_id', $resort->id)->where('date', $date)->exists()) {
                    DB::table(self::TABLE)->insert([
                        'resort_id' => $resort->id, 'date' => $date, 'rating' => $day['rating'],
                        'kinds' => implode(',', $day['kinds'] ?? []) ?: null,
                        // The day's forecast lift-hour gust, for learning the mountain's wind limit (WindLimits).
                        'gust_mph' => isset($day['gust']) ? (int) $day['gust'] : null,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $logged++;
                }
            }
            // What the lifts did, late morning and mid-afternoon (a report from the last 90 minutes).
            if (in_array($local->hour, [11, 14], true)) {
                $status = DB::table(LiftStatus::TABLE)->where('resort_id', $resort->id)->where('fetched_at', '>=', $now->copy()->subMinutes(90))->first();
                if ($status && $status->lifts_total) {
                    $holds = count(array_filter(json_decode((string) $status->lifts, true) ?: [], fn ($l) => ($l['s'] ?? null) === 'hold'));
                    $suffix = $local->hour === 11 ? '11' : '14';
                    $checked += DB::table(self::TABLE)->where('resort_id', $resort->id)->where('date', $date)->update([
                        'lifts_total' => $status->lifts_total,
                        "lifts_open_{$suffix}" => $status->lifts_open,
                        "holds_{$suffix}" => $holds,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
        $this->info("Logged {$logged} ratings; added lift reports to {$checked}.");
        return 0;
    }
}
