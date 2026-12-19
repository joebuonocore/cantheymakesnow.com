<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use AlbrightLabs\CanTheyMakeSnow\Classes\PassCheck;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;

/**
 * Weekly: check the pass websites that publish their data in a form we can
 * read (Ikon, Indy, Mountain Collective) against our data file (PassCheck).
 * Unchanged moves the pass's "checked" date on the site to today; a change
 * emails CTMS_ADMIN_EMAIL once, naming what changed. Two failed fetches in a
 * row email too, in case a source moved. Epic is checked by hand.
 */
class CheckPasses extends Command
{
    protected $signature = 'ctms:check-passes
        {--pass= : Check only this pass (ikon, indy or mountain-collective)}
        {--dry-run : Fetch and compare, but save and send nothing}';

    protected $description = 'Check the pass websites for changes to the pass data';

    public function handle()
    {
        $season = Passes::current();
        if (!$season) {
            $this->warn('No pass data.');
            return 0;
        }
        $now = Carbon::now('UTC');
        $only = $this->option('pass');
        // The dates in the file itself (Passes moves them forward with these checks).
        $file = json_decode((string) @file_get_contents(dirname(__DIR__) . "/data/passes/{$season['season']}.json"), true) ?: [];
        $fileChecked = array_column($file['passes'] ?? [], 'checkedOn', 'id');
        foreach (array_keys(PassCheck::SOURCES) as $passId) {
            if (($only && $only !== $passId) || !isset($season['passes'][$passId])) {
                continue;
            }
            $pass = $season['passes'][$passId];
            $row = (array) (DB::table(PassCheck::TABLE)->where('season', $season['season'])->where('pass_id', $passId)->first() ?? []) ?: null;
            try {
                $snapshot = PassCheck::fetch($passId, $season['season']);
            } catch (\Throwable $e) {
                $failures = ($row['failures'] ?? 0) + 1;
                $this->error("{$pass['name']}: couldn't read ({$e->getMessage()})");
                Log::warning("Pass check: couldn't read {$pass['name']}: {$e->getMessage()}");
                if (!$this->option('dry-run')) {
                    $this->save($season['season'], $passId, $row, ['failures' => $failures, 'last_error' => mb_substr($e->getMessage(), 0, 1000), 'checked_at' => $now], $now);
                    if ($failures === 2) {
                        $this->email("Pass check: can't read the {$pass['name']} data", [
                            "The weekly pass check couldn't read the {$pass['name']}'s published data two weeks running:",
                            '',
                            $e->getMessage(),
                            '',
                            'Source: ' . PassCheck::SOURCES[$passId],
                            "Its \"checked\" date on the site stays where it is until the check works again; the source may have moved.",
                        ]);
                    }
                }
                continue;
            }

            [$event, $next] = PassCheck::next($row, $snapshot, $fileChecked[$passId] ?? null, $now);
            $this->line("{$pass['name']}: {$event}");
            if ($this->option('dry-run')) {
                if ($row && $row['verified_snapshot'] && $event !== 'same') {
                    foreach (PassCheck::diff(json_decode($row['verified_snapshot'], true) ?: [], $snapshot) as $line) {
                        $this->line('  ' . $line);
                    }
                }
                continue;
            }
            $this->save($season['season'], $passId, $row, $next, $now);
            if ($event === 'changed') {
                $since = $row['verified_at'] ? Carbon::parse($row['verified_at'])->setTimezone(Passes::TIME_ZONE)->format('M j, Y') : 'the last check';
                $this->email("Pass data changed: {$pass['name']} (" . str_replace('-', '–', $season['season']) . ')', array_merge([
                    "The {$pass['name']}'s published data has changed since it last matched ours on {$since}:",
                    '',
                ], PassCheck::diff(json_decode($row['verified_snapshot'] ?? '[]', true) ?: [], $snapshot), [
                    '',
                    'Source: ' . PassCheck::SOURCES[$passId],
                    "Until data/passes/{$season['season']}.json is updated, the site keeps showing the last date the data matched. Update the file and set this pass's checkedOn to the day you did; the next weekly check then takes the new version as matched.",
                ]));
                Log::info("Pass check: {$pass['name']} changed");
            }
        }
        return 0;
    }

    protected function save(string $season, string $passId, ?array $row, array $values, Carbon $now): void
    {
        if ($row) {
            DB::table(PassCheck::TABLE)->where('id', $row['id'])->update($values + ['updated_at' => $now]);
        } else {
            DB::table(PassCheck::TABLE)->insert($values + ['season' => $season, 'pass_id' => $passId, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    protected function email(string $subject, array $lines): void
    {
        $to = config('services.ctms.admin_email');
        if (!$to) {
            Log::warning("Pass check: CTMS_ADMIN_EMAIL isn't set, so this wasn't emailed: {$subject}");
            $this->warn("CTMS_ADMIN_EMAIL isn't set; not emailed: {$subject}");
            return;
        }
        Mail::raw(implode("\n", $lines), function ($message) use ($to, $subject) {
            $message->to($to)->subject($subject);
        });
        $this->info("Emailed: {$subject}");
    }
}
