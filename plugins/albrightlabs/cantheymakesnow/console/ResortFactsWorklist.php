<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours;
use AlbrightLabs\CanTheyMakeSnow\Classes\NightSkiing;
use AlbrightLabs\CanTheyMakeSnow\Classes\SeasonStatus;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * The resorts the twice-monthly resort-facts run should check (docs/resort-facts/RUN.md),
 * most urgent first: planned openings or closings in the next 30 days, then resorts with no
 * lift hours, then no season dates, then entries not checked in 60 days. Written as JSON for
 * the run, which proposes changes; nothing here changes the data files.
 */
class ResortFactsWorklist extends Command
{
    const SOON_DAYS = 30;
    const STALE_DAYS = 60;

    protected $signature = 'ctms:resort-facts-worklist
        {--out= : Write the worklist here (JSON); otherwise print it}
        {--limit=120 : Most resorts in one run}';

    protected $description = 'List the resorts the resort-facts run should check, most urgent first';

    public function handle()
    {
        $today = Carbon::now('America/New_York')->startOfDay();
        $soon = $today->copy()->addDays(self::SOON_DAYS)->toDateString();
        $stale = $today->copy()->subDays(self::STALE_DAYS)->toDateString();
        $hoursChecked = LiftHours::all()['checked'] ?? null;
        $noNight = NightSkiing::all()['none'] ?? [];
        $rows = [];
        foreach (Resort::isEnabled()->orderBy('name')->get(['slug', 'name', 'state', 'profile']) as $r) {
            $hours = LiftHours::forSlug($r->slug);
            $night = NightSkiing::forSlug($r->slug);
            $season = SeasonStatus::planned($r->slug);
            $need = [];
            $dates = array_filter([$season['opens'] ?? null, $season['closes'] ?? null]);
            if (array_filter($dates, fn ($d) => $d >= $today->toDateString() && $d <= $soon)) {
                $need[] = 'season-soon';
            }
            if (!$hours) {
                $need[] = 'hours';
            }
            if (empty($season['opens']) || empty($season['closes'])) {
                $need[] = 'season';
            }
            $checked = $season['checked'] ?? $hoursChecked;
            if (!$need && $checked && $checked < $stale) {
                $need[] = 'stale';
            }
            if (!$need) {
                continue;
            }
            $profile = is_array($r->profile) ? $r->profile : (json_decode((string) $r->profile, true) ?: []);
            $rows[] = [
                'slug' => $r->slug,
                'name' => $r->name,
                'where' => Resort::SUBDIVISION_NAMES[$r->state] ?? $r->state,
                'country' => Resort::countryOf($r->state),
                'website' => $profile['wikidata']['website'] ?? $profile['website'] ?? null,
                'need' => $need,
                // Night skiing: unless it's known, or known not to run (night-skiing.json "none").
                'checkNight' => $night === null && !isset($noNight[$r->slug]),
                'current' => ['hours' => $hours, 'night' => $night, 'season' => $season],
            ];
        }
        $rank = ['season-soon' => 0, 'hours' => 1, 'season' => 2, 'stale' => 3];
        usort($rows, fn ($a, $b) => [$rank[$a['need'][0]], $a['name']] <=> [$rank[$b['need'][0]], $b['name']]);
        $rows = array_slice($rows, 0, max(1, (int) $this->option('limit')));
        $json = json_encode(['made' => $today->toDateString(), 'resorts' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($out = $this->option('out')) {
            file_put_contents($out, $json . "\n");
            $this->info(count($rows) . " resorts to check, written to {$out}.");
        } else {
            $this->line($json);
        }
        return 0;
    }
}
