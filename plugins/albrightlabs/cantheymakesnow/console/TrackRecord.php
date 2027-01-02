<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use AlbrightLabs\CanTheyMakeSnow\Classes\TrackRecord as Record;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

/**
 * Daily: work out How we did (TrackRecord) and keep it. Prints its workings: every count behind every
 * figure, the days and resorts they cover, and what was left out and why. --dry prints without keeping.
 */
class TrackRecord extends Command
{
    protected $signature = 'ctms:track-record {--dry : Print the workings, keep nothing}';

    protected $description = 'Work out how our warnings and forecasts turned out (/how-we-did)';

    public function handle()
    {
        $started = microtime(true);
        $data = $this->option('dry') ? Record::workOut() : Record::keep();

        $this->head('Wind', $data['wind'], "left out because nothing ran and nothing was on hold: {$data['wind']['idle']}, {$data['wind']['idleWarned']} of them with a warning; resorts that have ever shown a hold: {$data['wind']['showed']}");
        $this->figures(['We warned: a lift was on hold' => $data['wind']['warned'], 'We did not: one was anyway' => $data['wind']['calm'], 'On hold: we had warned' => $data['wind']['holds']]);

        $odd = $data['wind']['odd'];
        $slugs = Resort::whereIn('id', array_column($odd, 'resort'))->pluck('slug', 'id');
        $share = fn (array $f) => $f['hits'] . ' of ' . $f['of'] . ($f['pct'] === null ? '' : " ({$f['pct']}%)");
        $this->line('Lift reports left out for using "hold" for something else (on hold on ' . Record::ODD_SHARE * 100 . '% or more of ' . Record::ODD_DAYS . ' or more days we did not warn): '
            . ($odd ? implode(', ', array_map(fn ($o) => $slugs[$o['resort']] . " ({$o['held']} of {$o['of']})", $odd)) : 'none') . '.');
        if ($odd) {
            $all = $data['wind']['withOdd'];
            $this->line("With them in: warned {$share($all['warned'])}, not warned {$share($all['calm'])}, on hold and warned {$share($all['holds'])}.");
        }

        $this->head('New snow', $data['snow'], "{$data['snow']['cases']} resort days compared, {$data['snow']['us']} of them in the US");
        $this->figures($this->ahead('Said 1 in or more: still there at the end', $data['snow']['said']) + $this->ahead('1 in or more at the end: we had said so', $data['snow']['fell'])
            + $this->ahead('Said 6 in or more: still there at the end', $data['snow']['big']));

        $this->head('Snowmaking hours', $data['making']);
        $this->figures($this->ahead('Within 2 h, days with 1 to 23 h in any forecast', $data['making']['mixed']) + $this->ahead('Within 2 h, every day', $data['making']['all']));

        $moves = implode('; ', array_map(fn ($a) => "{$a} ahead {$data['ratings']['up'][$a]} up, {$data['ratings']['down'][$a]} down", Record::AHEAD));
        $this->head('Ratings', $data['ratings'], $moves);
        $this->figures($this->ahead('Same that morning', $data['ratings']['same']));

        $this->head('What skiers said', $data['skiers']);
        $this->figures(['Rated Good or Powder day: said Great or Good' => $data['skiers']['good'], 'Rated Fair: said Great or Good' => $data['skiers']['fair'], 'Rated Poor: said Great or Good' => $data['skiers']['poor']]);

        $left = $data['left'];
        $this->newLine();
        $this->line("Resort days left out of the forecasts: {$left['missing']} without a forecast on each of the three days before, {$left['part']} only partly logged or forecast;"
            . " from the snow, {$left['noSnow']} with no snow amounts; from the snowmaking hours, {$left['natural']} at resorts with no snow guns and {$left['formula']} forecast before the wet-bulb formula changed (before " . Record::WET_BULB_SINCE . ').');
        $summary = ($this->option('dry') ? 'Nothing kept' : "Kept How we did for {$data['on']}") . ', ' . round(microtime(true) - $started, 1) . 's';
        $this->info($summary);
        Log::info($summary);
        return 0;
    }

    protected function head(string $title, array $section, string $more = ''): void
    {
        $this->newLine();
        $this->line("<options=bold>{$title}</>: " . ($section['ready'] ? 'on the page' : 'NOT on the page yet')
            . ($section['from'] ? ". {$section['from']} to {$section['to']}: {$section['days']} different days, {$section['resorts']} resorts" : '. Nothing logged') . ($more ? ". {$more}" : '') . '.');
    }

    /** A row for each days-ahead figure. */
    protected function ahead(string $label, array $figures): array
    {
        $out = [];
        foreach ($figures as $a => $f) {
            $out["{$label}, {$a} ahead"] = $f;
        }
        return $out;
    }

    protected function figures(array $figures): void
    {
        $this->table(['', 'Hits', 'Misses', 'Of', 'Share', 'Days', 'Resorts', 'Busiest day'], array_map(fn ($label, $f) => [
            $label, $f['hits'], $f['misses'], $f['of'], $f['pct'] === null ? 'too few' : "{$f['pct']}%", $f['days'], $f['resorts'], $f['busiest'] ? "{$f['busiest'][0]} ({$f['busiest'][1]})" : '',
        ], array_keys($figures), $figures));
    }
}
