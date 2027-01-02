<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use AlbrightLabs\CanTheyMakeSnow\Classes\TrackRecord;
use AlbrightLabs\CanTheyMakeSnow\Classes\WindLimits;
use AlbrightLabs\CanTheyMakeSnow\Console\LogVerdicts;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Learns each mountain's wind limit from the last 120 days of verdict_checks (WindLimits)
 * and keeps it on the resort for "Should I go?". Weekly.
 */
class LearnWindLimits extends Command
{
    protected $signature = 'ctms:learn-wind-limits';

    protected $description = 'Learn each resort\'s wind limit from forecast gusts and lift holds';

    public function handle()
    {
        $since = now()->subDays(120)->toDateString();
        $set = 0;
        foreach (Resort::isEnabled()->get(['id', 'wind_limit_mph']) as $resort) {
            $rows = DB::table(LogVerdicts::TABLE)->where('resort_id', $resort->id)->where('date', '>=', $since)
                ->get(['rating', 'kinds', 'gust_mph', 'lifts_total', 'lifts_open_11', 'holds_11', 'lifts_open_14', 'holds_14'])->all();
            // (A report that shows a hold on nearly every calm day uses the word for something else: no limit from it.)
            $limit = TrackRecord::misusesHolds($rows) ? null : WindLimits::learn($rows);
            if ($limit !== ($resort->wind_limit_mph === null ? null : (int) $resort->wind_limit_mph)) {
                DB::table($resort->getTable())->where('id', $resort->id)->update(['wind_limit_mph' => $limit]);
            }
            $set += $limit !== null ? 1 : 0;
        }
        $this->info("{$set} resorts have a learned wind limit.");
        return 0;
    }
}
