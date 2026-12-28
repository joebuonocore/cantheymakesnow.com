<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use AlbrightLabs\CanTheyMakeSnow\Classes\AlertRules;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts;
use AlbrightLabs\CanTheyMakeSnow\Classes\AreaAlerts;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftAlerts;
use AlbrightLabs\CanTheyMakeSnow\Classes\NoaaClient;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowReport;
use AlbrightLabs\CanTheyMakeSnow\Classes\Units;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeatherService;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHistory;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscriber;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;

/**
 * Hourly: check the forecast for every resort with active subscriptions,
 * and every area alert against the resorts' stored forecasts, and email each
 * subscriber one message covering everything new for them.
 * Uses cached NOAA data only (no Google calls). Run with --dry-run to see
 * what would be sent without sending or recording anything.
 */
class SendAlerts extends Command
{
    /** The most resorts one "powder near you" email lists, the biggest storms first: a wide circle in the Alps holds hundreds. */
    const AREA_LINES = 25;

    protected $signature = 'ctms:send-alerts
        {--dry-run : List alerts without sending or recording them}
        {--resort= : Only this resort slug}
        {--email= : Only this subscriber}
        {--force : Ignore quiet hours and spacing (for testing; still records what was sent)}';

    protected $description = 'Email snowmaking and powder alerts to subscribers';

    const LAST_RUN_KEY = 'ctms:alerts:last_run';

    protected AlertRules $rules;
    protected WeatherService $weather;

    public function handle()
    {
        $this->rules = new AlertRules();
        $this->weather = new WeatherService();
        $now = Carbon::now('UTC');
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        // Links in emails come from APP_URL when run from the scheduler.
        if (app()->environment('production') && preg_match('#//(localhost|127\.0\.0\.1)#', (string) config('app.url'))) {
            Log::warning('APP_URL points at localhost; alert email links will be wrong.');
            $this->warn('APP_URL points at localhost; alert email links will be wrong.');
        }

        $query = Subscription::active()->whereNotNull('resort_id')->with(['subscriber', 'resort']);
        if ($slug = $this->option('resort')) {
            $query->whereHas('resort', fn ($q) => $q->where('slug', $slug));
        }
        if ($email = $this->option('email')) {
            $query->whereHas('subscriber', fn ($q) => $q->where('email', strtolower($email)));
        }
        $subscriptions = $query->get();

        $stats = ['at' => $now->toIso8601String(), 'resorts' => 0, 'subscriptions' => $subscriptions->count(), 'alerts' => 0, 'emails' => 0, 'errors' => 0, 'quiet' => 0];
        $bySubscriber = [];
        $report = new SnowReport(null, new NoaaClient(false));

        foreach ($subscriptions->groupBy('resort_id') as $resortSubscriptions) {
            $resort = $resortSubscriptions->first()->resort;
            $stats['resorts']++;

            try {
                // The full resort lookup, so base and summit are both checked.
                $lookup = $report->resolve(null, null, null, $resort->slug);
                if (!$lookup || isset($lookup['error'])) {
                    $this->warn("{$resort->slug}: " . ($lookup['error'] ?? 'no result'));
                    $stats['errors']++;
                    continue;
                }
                $result = $lookup['result'];
                $this->recordConditions($resort, $result, $now, $dryRun);

                $timeZone = $result['timeZone'];
                if (!$force && $this->rules->isQuietHours($now, $timeZone)) {
                    $stats['quiet']++;
                    continue;
                }

                foreach ($resortSubscriptions as $subscription) {
                    $hit = $this->evaluate($subscription, $result, $now, $force);
                    if ($hit) {
                        $bySubscriber[$subscription->subscriber_id][] = $hit + ['subscription' => $subscription, 'resort' => $resort, 'timeZone' => $timeZone];
                        $stats['alerts']++;
                    }
                }
            } catch (\Throwable $e) {
                $this->logFailure("resort {$resort->slug}", $e, $stats);
            }
        }

        // Area alerts (--resort limits the run to one resort, so they're skipped then).
        if (!$this->option('resort')) {
            $this->evaluateAreas($bySubscriber, $stats, $now, $force);
        }

        foreach ($bySubscriber as $hits) {
            $subscriber = $hits[0]['subscription']->subscriber;
            try {
                $email = $this->compose($subscriber, $hits, $now);
                $this->line(($dryRun ? '[dry run] ' : '') . "{$subscriber->email}: {$email['subject']}");
                if ($dryRun) {
                    continue;
                }
                $this->send($subscriber, $email);
                $this->record($subscriber, $hits, $now);
                $stats['emails']++;
            } catch (\Throwable $e) {
                $stats['errors']++;
                Log::error('Alert email failed', ['subscriber' => $subscriber->id, 'error' => $e->getMessage()]);
                $this->error("{$subscriber->email}: {$e->getMessage()}");
            }
        }

        $summary = "Alerts: {$stats['resorts']} resorts, {$stats['subscriptions']} subscriptions, {$stats['alerts']} alerts, {$stats['emails']} emails, {$stats['errors']} errors, {$stats['quiet']} in quiet hours";
        $this->info(($dryRun ? '[dry run] ' : '') . $summary);
        if (!$dryRun) {
            Cache::put(self::LAST_RUN_KEY, $stats, 7 * 86400);
            Log::info($summary);
        }
        return 0;
    }

    /**
     * One resort or area failing is logged and skipped, so everyone else still gets theirs.
     */
    protected function logFailure(string $what, \Throwable $e, array &$stats): void
    {
        $stats['errors']++;
        $this->error("{$what}: {$e->getMessage()}");
        Log::error("Alerts: {$what} failed", ['exception' => $e]);
    }

    /**
     * Area powder alerts, from each resort's stored storm (kept fresh by
     * ctms:refresh-resorts). Quiet hours follow the biggest storm's resort.
     */
    protected function evaluateAreas(array &$bySubscriber, array &$stats, Carbon $now, bool $force): void
    {
        $query = Subscription::active()->areas()->where('powder', true)->with('subscriber');
        if ($email = $this->option('email')) {
            $query->whereHas('subscriber', fn ($q) => $q->where('email', strtolower($email)));
        }
        $areas = $query->get();
        if ($areas->isEmpty()) {
            return;
        }
        $stats['subscriptions'] += $areas->count();

        // Open for the season: a storm at a closed hill isn't a powder day.
        $resorts = Resort::isEnabled()->whereNotNull('last_storm_in')->get()
            ->reject(fn (Resort $r) => \AlbrightLabs\CanTheyMakeSnow\Classes\DayVerdict::notOpen(is_array($r->last_verdict) ? $r->last_verdict : null))->values()->map(fn (Resort $r) => [
            'slug' => $r->slug,
            'name' => $r->name,
            'state' => $r->state,
            'url' => $r->url,
            'lat' => (float) $r->lat,
            'lon' => (float) $r->lon,
            'stormIn' => $r->last_storm_in,
            'stormStart' => $r->last_storm_start,
            'stormEnd' => $r->last_storm_end,
            'timeZone' => $r->time_zone ?: 'America/New_York',
            'checkedAt' => $r->last_checked_at,
        ])->all();

        foreach ($areas as $sub) {
            try {
                // Limited to the subscriber's passes: only resorts one of them covers.
                $access = $sub->passIds() ? \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::combinedAccess($sub->passIds(), $now) : null;
                $candidates = $access === null ? $resorts : array_values(array_filter($resorts, fn ($r) => isset($access[$r['slug']])));
                $storms = AreaAlerts::storms((float) $sub->area_lat, (float) $sub->area_lon, (int) $sub->area_radius_mi, $candidates, $now);
                $powder = $this->rules->powderAlert(
                    $storms,
                    (int) $sub->powder_threshold_in,
                    $force ? null : $sub->last_powder_start,
                    $force ? null : $sub->last_powder_end,
                    $force || $sub->last_powder_in === null ? null : (float) $sub->last_powder_in,
                    $force ? null : $sub->last_powder_sent_at,
                    $now
                );
                if (!$powder) {
                    continue;
                }
                $timeZone = $powder['storm']['resort']['timeZone'];
                if (!$force && $this->rules->isQuietHours($now, $timeZone)) {
                    $stats['quiet']++;
                    continue;
                }
                $bySubscriber[$sub->subscriber_id][] = [
                    'powder' => $powder,
                    'area' => AreaAlerts::qualifying($storms, (int) $sub->powder_threshold_in, $now),
                    'subscription' => $sub,
                    'timeZone' => $timeZone,
                    'access' => $access,
                ];
                $stats['alerts']++;
            } catch (\Throwable $e) {
                $this->logFailure("area alert {$sub->id}", $e, $stats);
            }
        }
    }

    /**
     * Which alerts (if any) one subscription should get from this report.
     */
    protected function evaluate(Subscription $sub, array $result, Carbon $now, bool $force): ?array
    {
        $hit = [];

        if ($sub->snowmaking && !SnowmakingFacts::natural($sub->resort->slug ?? null)) {
            // Base and summit each get a say; the earliest qualifying window wins.
            $zones = $result['zones'] ?? ['here' => $result];
            foreach ($zones as $key => $zone) {
                $window = $this->rules->snowmakingAlert(
                    $zone['windowList'] ?? [],
                    $sub->snowmaking_min_tier,
                    $force ? null : $sub->last_snowmaking_start,
                    $force ? null : $sub->last_snowmaking_end,
                    $force ? null : $sub->last_snowmaking_sent_at,
                    $now
                );
                if ($window && (!isset($hit['snowmaking']) || $window['start']->timestamp < $hit['snowmaking']['start']->timestamp)) {
                    $hit['snowmaking'] = $window + ['zone' => count($zones) > 1 ? strtolower($zone['label']) : null];
                }
            }
        }

        if ($sub->powder && !empty($result['snow']['storms'])) {
            $powder = $this->rules->powderAlert(
                $result['snow']['storms'],
                (int) $sub->powder_threshold_in,
                $force ? null : $sub->last_powder_start,
                $force ? null : $sub->last_powder_end,
                $force || $sub->last_powder_in === null ? null : (float) $sub->last_powder_in,
                $force ? null : $sub->last_powder_sent_at,
                $now
            );
            if ($powder) {
                $hit['powder'] = $powder;
            }
        }

        // Lifts or new terrain open (resorts with a status feed): late morning, once a day.
        if ($sub->lifts && ($force || LiftAlerts::inWindow($now, $result['timeZone']))) {
            $today = $now->copy()->setTimezone($result['timeZone'])->toDateString();
            if ($force || (string) $sub->last_lifts_sent_on !== $today) {
                $alert = LiftAlerts::newlyOpen((int) $sub->resort_id, $today);
                if ($alert) {
                    $hit['lifts'] = $alert + ['date' => $today];
                }
            }
        }

        return $hit ?: null;
    }

    /**
     * Subject and per-resort lines for one subscriber, in their units and
     * each resort's local time.
     */
    protected function compose(Subscriber $subscriber, array $hits, Carbon $now): array
    {
        $u = $subscriber->units === 'c' ? 'c' : 'f';
        $items = [];
        $subjects = [];

        foreach ($hits as $hit) {
            if (isset($hit['area'])) {
                [$items[], $subjects[]] = $this->composeArea($hit, $u, $now);
                continue;
            }
            $resort = $hit['resort'];
            $localNow = $now->copy()->setTimezone($hit['timeZone']);
            $local = fn (Carbon $t) => $this->weather->relativeTime($t->copy()->setTimezone($hit['timeZone']), $localNow);
            $lines = [];

            if (isset($hit['powder'])) {
                $storm = $hit['powder']['storm'];
                $amount = Units::snow(round($storm['totalIn']), $u);
                $lines[] = $hit['powder']['update']
                    ? "Powder update: now {$amount} of new snow expected (was " . Units::snow(round($hit['powder']['previousIn']), $u) . "), {$local($storm['start'])} – {$local($storm['end'])}."
                    : "Powder: {$amount} of new snow expected, {$local($storm['start'])} – {$local($storm['end'])}.";
                $subjects[] = "❄ Powder at {$resort->name}: {$amount} by {$local($storm['end'])}";
            }

            if (isset($hit['snowmaking'])) {
                $window = $hit['snowmaking'];
                $coldest = Units::temp($window['coldestWetBulbC'], $u);
                $at = $window['zone'] ? " at the {$window['zone']}" : '';
                $lines[] = $window['start']->timestamp <= $now->timestamp
                    ? "They can make snow{$at} now, until {$local($window['end'])} (coldest wet-bulb {$coldest})."
                    : "Snowmaking window{$at}: {$local($window['start'])} – {$local($window['end'])} (coldest wet-bulb {$coldest}).";
                $subjects[] = "Snowmaking " . ($window['start']->timestamp <= $now->timestamp ? 'now' : $local($window['start'])) . " at {$resort->name}" . ($window['zone'] ? " ({$window['zone']})" : '');
            }

            if (isset($hit['lifts'])) {
                $lines = array_merge($lines, LiftAlerts::lines($hit['lifts']));
                $subjects[] = $hit['lifts']['opening'] ? "Lifts running again at {$resort->name}" : "Newly open today at {$resort->name}";
            }

            $items[] = [
                'resort' => $resort->label,
                'lines' => $lines,
                // Only lift news: straight to Lifts and trails.
                'url' => \AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks::tag($resort->url . (isset($hit['lifts']) && !isset($hit['powder']) && !isset($hit['snowmaking']) ? '#lifts' : ''), 'alert'),
            ];
        }

        $places = array_values(array_unique(array_map(fn ($h) => isset($h['area']) ? $h['subscription']->area_label : $h['resort']->name, $hits)));
        $subject = count($subjects) <= 2
            ? implode(' · ', $subjects)
            : 'Snow alerts for ' . implode(count($places) > 2 ? ', ' : ' and ', array_slice($places, 0, 2)) . (count($places) > 2 ? ' and more' : '');

        return ['subject' => $subject, 'items' => $items];
    }

    /**
     * One area alert: every resort in the area with a storm at or above the
     * threshold, each in its own local time. Returns [item, subject].
     */
    protected function composeArea(array $hit, string $u, Carbon $now): array
    {
        $sub = $hit['subscription'];
        $lines = [];
        foreach ($hit['area'] as $storm) {
            $resort = $storm['resort'];
            $localNow = $now->copy()->setTimezone($resort['timeZone']);
            $local = fn (Carbon $t) => $this->weather->relativeTime($t->copy()->setTimezone($resort['timeZone']), $localNow);
            $line = "{$resort['name']}, " . \AlbrightLabs\CanTheyMakeSnow\Models\Resort::stateLabel($resort['state']) . ": " . Units::snow(round($storm['totalIn']), $u) . " of new snow, {$local($storm['start'])} – {$local($storm['end'])}.";
            // On passes: say when the day after the storm starts is blacked out on them.
            $day = $storm['start']->copy()->setTimezone($resort['timeZone'])->toDateString();
            foreach ((array) ($hit['access'][$resort['slug'] ?? '']['blackouts'] ?? []) as [$from, $to]) {
                if ($day >= $from && $day <= $to) {
                    $line .= in_array($day, $hit['access'][$resort['slug'] ?? '']['notValid'] ?? [], true) ? ' Not valid on your pass that day.' : ' Blacked out on your pass that day.';
                    break;
                }
            }
            $lines[] = $line;
            if (count($lines) === self::AREA_LINES && ($more = count($hit['area']) - self::AREA_LINES) > 0) {
                $lines[] = "And {$more} more " . ($more === 1 ? 'resort' : 'resorts') . ' with enough snow coming: see the full forecast.';
                break;
            }
        }

        $top = $hit['powder']['storm'];
        $amount = Units::snow(round($top['totalIn']), $u);
        $subject = $hit['powder']['update']
            ? "Powder update near {$sub->area_label}: now {$amount} at {$top['resort']['name']}"
            : "\u{2744} Powder near {$sub->area_label}: {$amount} at {$top['resort']['name']}";

        return [[
            'resort' => 'Within ' . Subscription::radius((int) $sub->area_radius_mi, $u) . " of {$sub->area_label}" . ($sub->passNames() ? " on your {$sub->passNames()}" : ''),
            'lines' => $lines,
            'url' => \AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks::tag(url('snow-forecast'), 'alert'),
        ], $subject];
    }

    protected function send(Subscriber $subscriber, array $email): void
    {
        $oneClick = url('alerts/unsubscribe-now/' . $subscriber->token);
        Mail::send('albrightlabs.cantheymakesnow::mail.alert', [
            'subject' => $email['subject'],
            'items' => $email['items'],
            'manageUrl' => $subscriber->manageUrl(),
            'unsubscribeUrl' => $subscriber->unsubscribeUrl(),
        ], function ($message) use ($subscriber, $oneClick) {
            $message->to($subscriber->email);
            $headers = $message->getHeaders();
            $headers->addTextHeader('List-Unsubscribe', "<{$oneClick}>");
            $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        });
    }

    /**
     * Remember what was sent so the same window or storm isn't repeated.
     */
    protected function record(Subscriber $subscriber, array $hits, Carbon $now): void
    {
        foreach ($hits as $hit) {
            $sub = $hit['subscription'];
            if (isset($hit['snowmaking'])) {
                $sub->last_snowmaking_start = $hit['snowmaking']['start'];
                $sub->last_snowmaking_end = $hit['snowmaking']['end'];
                $sub->last_snowmaking_sent_at = $now;
            }
            if (isset($hit['lifts'])) {
                $sub->last_lifts_sent_on = $hit['lifts']['date'];
            }
            if (isset($hit['powder'])) {
                $sub->last_powder_start = $hit['powder']['storm']['start'];
                $sub->last_powder_end = $hit['powder']['storm']['end'];
                $sub->last_powder_in = round($hit['powder']['storm']['totalIn'], 1);
                $sub->last_powder_sent_at = $now;
            }
            $sub->save();
        }
        $subscriber->last_emailed_at = $now;
        $subscriber->save();
    }

    /**
     * Keep the resort's stored conditions and hourly log fresh while we have the forecast anyway.
     */
    protected function recordConditions($resort, array $result, Carbon $now, bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }
        $resort->newQuery()->whereKey($resort->getKey())->update(Resort::conditionsFrom($result) + ['last_checked_at' => $now]);
        ResortHistory::record($resort->id, $result, $now);
    }
}
