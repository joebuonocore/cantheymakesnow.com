<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayVerdict;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowBoard;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripPlanner;
use AlbrightLabs\CanTheyMakeSnow\Classes\Units;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;

/**
 * The Thursday "where to ski this weekend" email, for area subscribers who ticked it:
 * the best resorts within their distance (on their passes, if they chose that) for
 * Friday to Sunday. Runs hourly on Thursdays (and Friday UTC, for the Americas' west); each
 * subscription gets it once, from 4 PM Thursday where it is (WeekendPicks::due).
 */
class SendWeekend extends Command
{
    protected $signature = 'ctms:send-weekend
        {--dry-run : List what would be sent, without sending or recording it}
        {--email= : Only this subscriber}
        {--force : Send now, whatever the day, even if it already went out}';

    protected $description = 'Email the Thursday "where to ski this weekend" picks to area subscribers who asked for them';

    public function handle()
    {
        $now = Carbon::now('UTC');
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        $query = Subscription::active()->areas()->where('weekend', true)->with('subscriber');
        if ($email = $this->option('email')) {
            $query->whereHas('subscriber', fn ($q) => $q->where('email', strtolower($email)));
        }
        $subs = $query->get();
        if ($subs->isEmpty()) {
            $this->info('No weekend subscribers.');
            return 0;
        }

        $resorts = self::resorts(Resort::isEnabled()->get());

        $sent = 0;
        foreach ($subs as $sub) {
            $area = ['lat' => (float) $sub->area_lat, 'lon' => (float) $sub->area_lon, 'radius' => (int) $sub->area_radius_mi];
            // Thursday at 4 PM where they are: the nearest resort's time zone.
            $timeZone = TripPlanner::timeZone($resorts, $area);
            $today = $now->copy()->setTimezone($timeZone)->toDateString();
            if (!$force && (!WeekendPicks::due($now, $timeZone) || (string) $sub->last_weekend_sent_on === $today)) {
                continue;
            }
            $dates = WeekendPicks::dates($now, $timeZone);
            try {
                $combined = $sub->passIds() ? Passes::combinedAccess($sub->passIds(), $now) : null;
                $picks = WeekendPicks::pick($resorts, $area, $dates, $combined === null ? null : array_map(fn ($c) => $c['blackouts'], $combined));
                if (!$picks) {
                    $this->line("{$sub->subscriber->email}: no resorts with a current forecast near {$sub->area_label}");
                    continue;
                }
                // A midweek pass isn't blacked out at the weekend: it isn't valid then.
                foreach ($picks as $i => $p) {
                    foreach (['sat', 'sun'] as $k) {
                        if ($p[$k]) {
                            $picks[$i][$k]['notValid'] = in_array($p[$k]['date'] ?? null, $combined[$p['slug'] ?? '']['notValid'] ?? [], true);
                        }
                    }
                }
                $email = $this->compose($sub, $picks, $dates);
                $this->line("{$sub->subscriber->email}: {$email['subject']}");
                if ($dryRun) {
                    continue;
                }
                $this->send($sub, $email);
                $sub->last_weekend_sent_on = $today;
                $sub->save();
                $sent++;
            } catch (\Throwable $e) {
                $this->error("weekend email {$sub->id}: {$e->getMessage()}");
                Log::error("Weekend email {$sub->id} failed", ['exception' => $e]);
            }
        }
        $this->info(($dryRun ? 'Would send' : 'Sent') . " to " . ($dryRun ? $subs->count() : $sent) . ' subscriptions.');
        return 0;
    }

    /** Resort models as the picks need them (WeekendPicks::pick). */
    public static function resorts($resorts): array
    {
        $cutoff = Carbon::now()->subHours(SnowBoard::FRESH_HOURS);
        return $resorts->map(fn (Resort $r) => [
            'slug' => $r->slug, 'name' => $r->name, 'state' => $r->state, 'url' => $r->url, 'lat' => (float) $r->lat, 'lon' => (float) $r->lon, 'timeZone' => $r->time_zone,
            // (No word that it has opened: not somewhere to send people. One that opens on Saturday is, though it's closed today.)
            'fresh' => $r->last_checked_at && $r->last_checked_at->gte($cutoff) && !DayVerdict::unconfirmed(is_array($r->last_verdict) ? $r->last_verdict : null),
            'daily' => $r->last_daily ?: [],
            'verdict' => is_array($r->last_verdict) ? ($r->last_verdict['days'] ?? []) : [],
        ])->all();
    }

    /** The subject and the resorts, in the subscriber's units. */
    public function compose(Subscription $sub, array $picks, array $dates): array
    {
        $u = $sub->subscriber->units === 'c' ? 'c' : 'f';
        $snowDay = fn (?array $d, string $name) => $name . ' ' . ($d === null ? 'n/a' : (($d['snowIn'] ?? null) === null ? 'no amount yet' : Units::snow((float) $d['snowIn'], $u)));
        $smDay = fn (?array $d, string $name) => $name . ' ' . ($d === null ? 'n/a' : $d['smHours'] . ' h');
        $rateDay = fn (?array $d, string $name) => $d && !empty($d['rating']) ? $name . ' ' . (DayVerdict::RATINGS[$d['rating']] ?? $d['rating']) : null;
        $passNames = $sub->passNames();
        $rows = [];
        foreach ($picks as $p) {
            $out = array_values(array_filter([$p['sat'], $p['sun']], fn ($d) => $d && !empty($d['blackedOut'])));
            $off = count(array_filter($out, fn ($d) => !empty($d['notValid'])));
            $rows[] = [
                'name' => $p['name'],
                'state' => $p['state'],
                'distance' => $p['distanceMi'] === null ? null : Units::distance($p['distanceMi'], $u),
                // "Should I go?" for Saturday and Sunday, where the resort has a rating: each day's for the table, and in words.
                'days' => array_map(fn ($d) => ['rating' => $d['rating'] ?? null, 'off' => empty($d['blackedOut']) ? null : (empty($d['notValid']) ? 'Blackout' : 'Not valid')], ['sat' => $p['sat'], 'sun' => $p['sun']]),
                'rateLine' => implode(' · ', array_filter([$rateDay($p['sat'], 'Saturday'), $rateDay($p['sun'], 'Sunday')])) ?: null,
                // (Amounts reach about three days ahead: before Thursday there may be none at all, said once.)
                'snowLine' => array_filter([$p['fri'], $p['sat'], $p['sun']], fn ($d) => ($d['snowIn'] ?? null) !== null)
                    ? implode(' · ', [$snowDay($p['fri'], 'Fri'), $snowDay($p['sat'], 'Sat'), $snowDay($p['sun'], 'Sun')]) : 'no amounts yet',
                'smLine' => SnowmakingFacts::natural($p['slug'] ?? null) ? null : implode(' · ', [$smDay($p['fri'], 'Fri'), $smDay($p['sat'], 'Sat'), $smDay($p['sun'], 'Sun')]),
                'bestLine' => $p['best'] ? 'Best day: ' . Carbon::parse($p['best']['date'])->format('l') : null,
                'blackoutLine' => $out ? ($off === count($out) ? 'Not valid ' : ($off ? 'Not covered ' : 'Blacked out ')) . implode(' and ', array_map(fn ($d) => Carbon::parse($d['date'])->format('l'), $out)) . ' on your ' . $passNames : null,
                'link' => WeekendPicks::tag($p['url'], 'weekend'),
            ];
        }
        $top = $picks[0];
        // Its new snow; else its cold hours; else how the better day is rated.
        $rated = collect([$top['sat'], $top['sun']])->filter(fn ($d) => !empty($d['rating']) && empty($d['blackedOut']))->sortByDesc(fn ($d) => DayVerdict::SCORES[$d['rating']] ?? 0)->first();
        $lead = $top['snowIn'] >= 0.1 ? Units::snow($top['snowIn'], $u) . ' of new snow' : ($top['smHours'] ? $top['smHours'] . ' h cold enough to make snow'
            : ($rated ? 'rated ' . (DayVerdict::RATINGS[$rated['rating']] ?? $rated['rating']) : null));
        $plan = url('trip-planner') . '?' . http_build_query(array_filter([
            'lat' => (float) $sub->area_lat, 'lon' => (float) $sub->area_lon, 'radius' => (int) $sub->area_radius_mi,
            'from' => $dates['sat'], 'to' => $dates['sun'], 'pass' => $sub->passes,
        ]));
        return [
            'subject' => "Where to ski this weekend near {$sub->area_label}: {$top['name']}" . ($lead ? ", {$lead}" : ''),
            'rows' => $rows,
            'place' => $sub->area_label,
            'radius' => Subscription::radius((int) $sub->area_radius_mi, $u),
            'passNames' => $passNames,
            'weekend' => Carbon::parse($dates['sat'])->format('M j') . ' and ' . Carbon::parse($dates['sun'])->format(Carbon::parse($dates['sat'])->month === Carbon::parse($dates['sun'])->month ? 'j' : 'M j'),
            'planUrl' => WeekendPicks::tag($plan, 'weekend'),
        ];
    }

    protected function send(Subscription $sub, array $email): void
    {
        $subscriber = $sub->subscriber;
        $oneClick = url('alerts/unsubscribe-now/' . $subscriber->token);
        Mail::send('albrightlabs.cantheymakesnow::mail.weekend', $email + [
            'manageUrl' => $subscriber->manageUrl(),
            'unsubscribeUrl' => $subscriber->unsubscribeUrl(),
        ], function ($message) use ($subscriber, $oneClick) {
            $message->to($subscriber->email);
            $headers = $message->getHeaders();
            $headers->addTextHeader('List-Unsubscribe', "<{$oneClick}>");
            $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        });
        $subscriber->last_emailed_at = Carbon::now();
        $subscriber->save();
    }
}
