<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use AlbrightLabs\CanTheyMakeSnow\Classes\Hemisphere;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours;
use AlbrightLabs\CanTheyMakeSnow\Classes\NightSkiing;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHub;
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
        {--limit=40 : Most resorts in one run (runs of about 30 to 40 finish reliably)}
        {--country= : Only this country\'s resorts (US, CA, JP, AU, NZ, or ANZ for both)}
        {--slugs= : Only these resorts (comma-separated slugs), whatever they need}
        {--all-seasons : Include resorts out of season (by default each hemisphere\'s resorts are checked in its season months, unless facts are missing)}';

    protected $description = 'List the resorts the resort-facts run should check, most urgent first';

    public function handle()
    {
        $today = Carbon::now('America/New_York')->startOfDay();
        $soon = $today->copy()->addDays(self::SOON_DAYS)->toDateString();
        $stale = $today->copy()->subDays(self::STALE_DAYS)->toDateString();
        $hoursChecked = LiftHours::all()['checked'] ?? null;
        $codes = $this->option('country') ? Resort::countryCodes($this->option('country')) : null;
        $only = $this->option('slugs') ? array_flip(array_filter(array_map('trim', explode(',', $this->option('slugs'))))) : null;
        $noNight = NightSkiing::all()['none'] ?? [];
        $rows = [];
        $query = Resort::isEnabled()->orderBy('name')
            ->when($codes, fn ($q) => $q->whereIn('state', $codes))
            ->when($only, fn ($q) => $q->whereIn('slug', array_keys($only)));
        foreach ($query->get(['slug', 'name', 'state', 'profile']) as $r) {
            $hours = LiftHours::forSlug($r->slug);
            $night = NightSkiing::forSlug($r->slug);
            $season = SeasonStatus::recorded($r->slug);
            $need = [];
            $dates = array_filter([$season['opens'] ?? null, SeasonStatus::planned($r->slug)['closes'] ?? null]);
            // (Still waiting to open, however old the notice: its page can only say "check first" until someone looks.)
            if (!empty(SeasonStatus::thisWinter($season, $today, Hemisphere::southern($r->state))['waiting']) || array_filter($dates, fn ($d) => $d >= $today->toDateString() && $d <= $soon)) {
                $need[] = 'season-soon';
            }
            if (!$hours) {
                $need[] = 'hours';
            }
            if (empty($season['opens']) || empty($season['closes'])) {
                $need[] = 'season';
            }
            $checked = $season['checked'] ?? $hoursChecked;
            // Stale facts are rechecked in the resort's own season months (Hemisphere).
            $inSeason = $this->option('all-seasons') || in_array($today->month, Hemisphere::months(Hemisphere::southern($r->state)), true);
            if (!$need && $checked && $checked < $stale && $inSeason) {
                $need[] = 'stale';
            }
            if ($only && !$need) {
                $need[] = 'asked';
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
                // Approved by hand first (false: it has none of its own any more).
                'website' => (ResortHub::overrides($r->slug)['website'] ?? $profile['wikidata']['website'] ?? $profile['website'] ?? null) ?: null,
                'need' => $need,
                'checked' => $checked,
                // Night skiing: unless it's known, or known not to run (night-skiing.json "none").
                'checkNight' => $night === null && !isset($noNight[$r->slug]),
                'current' => ['hours' => $hours, 'night' => $night, 'season' => $season],
            ];
        }
        $rank = ['season-soon' => 0, 'hours' => 1, 'season' => 2, 'stale' => 3, 'asked' => 4];
        // Longest unchecked first, so hills still waiting to open don't keep the rest from their turn.
        usort($rows, fn ($a, $b) => [$rank[$a['need'][0]], (string) $a['checked'], $a['name']] <=> [$rank[$b['need'][0]], (string) $b['checked'], $b['name']]);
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
