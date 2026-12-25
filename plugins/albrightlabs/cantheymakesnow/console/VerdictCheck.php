<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * How often "Should I go?" was right, from verdict_checks (LogVerdicts): for days with a
 * lift report, by rating (were most lifts turning?) and by reason (did wind days see holds?).
 */
class VerdictCheck extends Command
{
    protected $signature = 'ctms:verdict-check {--days=30 : How many days back}';

    protected $description = 'Report how often the "Should I go?" ratings matched what the lift feeds showed';

    public function handle()
    {
        $since = Carbon::now()->subDays((int) $this->option('days'))->toDateString();
        $rows = DB::table(LogVerdicts::TABLE)->where('date', '>=', $since)->whereNotNull('lifts_total')->get();
        if ($rows->isEmpty()) {
            $this->info('No days with a lift report yet.');
            return 0;
        }
        $mostOpen = fn ($r) => $r->lifts_open_11 !== null && $r->lifts_open_11 >= 0.75 * $r->lifts_total;
        $held = fn ($r) => ($r->holds_11 ?? 0) > 0 || ($r->holds_14 ?? 0) > 0;
        $kinds = fn ($r) => explode(',', (string) $r->kinds);

        $this->line("Days with a lift report since {$since}: {$rows->count()}");
        $table = [];
        foreach (['powder', 'good', 'fair', 'poor'] as $rating) {
            $set = $rows->where('rating', $rating);
            if ($set->count()) {
                $table[] = [ucfirst($rating), $set->count(), self::pct($set->filter($mostOpen)->count(), $set->count()), self::pct($set->filter($held)->count(), $set->count())];
            }
        }
        $wind = $rows->filter(fn ($r) => in_array('wind', $kinds($r), true));
        $calm = $rows->reject(fn ($r) => in_array('wind', $kinds($r), true));
        $table[] = ['Wind in the reasons', $wind->count(), self::pct($wind->filter($mostOpen)->count(), $wind->count()), self::pct($wind->filter($held)->count(), $wind->count())];
        $table[] = ['No wind in the reasons', $calm->count(), self::pct($calm->filter($mostOpen)->count(), $calm->count()), self::pct($calm->filter($held)->count(), $calm->count())];
        $this->table(['Days rated', 'Days', '3/4 of lifts open at 11', 'A lift on hold'], $table);
        return 0;
    }

    protected static function pct(int $n, int $of): string
    {
        return $of ? round($n / $of * 100) . "% ({$n})" : '–';
    }
}
