<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayRatings;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayVerdict;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\ResortHub;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripFacts;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch;
use AlbrightLabs\CanTheyMakeSnow\Classes\Units;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscriber;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;

/**
 * Trip watch, hourly: deletes the trips that are over, then, where it's early evening, looks at each
 * trip coming up and writes when TripWatch says there's something to say: the first look, a change, the
 * last word. Ratings are DayRatings' (nothing is fetched). Trips of one person's that are due in the
 * same hour share one email.
 */
class SendTrips extends Command
{
    protected $signature = 'ctms:send-trips
        {--dry-run : List what would be sent, without sending, recording or deleting anything}
        {--email= : Only this subscriber}
        {--force : Any hour (still once a day, and never once a trip has begun)}';

    protected $description = 'Email the trip watch: a first look, changes and a last word, and delete trips that are over';

    public function handle()
    {
        $now = Carbon::now('UTC');
        $dryRun = (bool) $this->option('dry-run');
        if (!$dryRun && ($ended = Subscription::endTrips($now))) {
            $this->info("{$ended} trips are over: deleted.");
        }

        $query = Subscription::active()->trips()->with('subscriber');
        if ($email = $this->option('email')) {
            $query->whereHas('subscriber', fn ($q) => $q->where('email', strtolower($email)));
        }
        // Only those whose evening it is, and whose first day is near enough to have a rating.
        $due = $query->get()->map(function (Subscription $sub) use ($now) {
            $zone = $sub->trip_zone ?: 'America/New_York';
            $today = $this->option('force') ? $now->copy()->setTimezone($zone)->toDateString() : TripWatch::evening($now, $zone);
            return [$sub, $today];
        })->filter(fn ($d) => $d[1] && in_array(TripWatch::stage($d[1], ...$d[0]->tripDates()), ['near', 'last'], true));
        if ($due->isEmpty()) {
            $this->info('No trips to look at.');
            return 0;
        }

        $ratings = DayRatings::all();
        $resorts = Resort::isEnabled()->get(['id', 'slug', 'name', 'state', 'lat', 'lon', 'time_zone'])->keyBy('slug');
        $mail = [];
        foreach ($due as [$sub, $today]) {
            try {
                $trip = $this->look($sub, $today, $ratings, $resorts, $now);
                if (!$trip) {
                    continue;
                }
                if ($trip['step']['kind']) {
                    $mail[$sub->subscriber_id][] = $trip;
                } elseif (!$dryRun) {
                    $this->remember($sub, $trip['step']['state']);
                }
            } catch (\Throwable $e) {
                $this->error("trip {$sub->id}: {$e->getMessage()}");
                Log::error("Trip {$sub->id} failed", ['exception' => $e]);
            }
        }

        $sent = 0;
        foreach ($mail as $trips) {
            $subscriber = $trips[0]['sub']->subscriber;
            try {
                $email = $this->compose($subscriber, $trips);
                $this->line(($dryRun ? '[dry run] ' : '') . "{$subscriber->email}: {$email['subject']}");
                if ($dryRun) {
                    continue;
                }
                $this->send($subscriber, $email);
                foreach ($trips as $t) {
                    $this->remember($t['sub'], $t['step']['state']);
                }
                $sent++;
            } catch (\Throwable $e) {
                $this->error("{$subscriber->email}: {$e->getMessage()}");
                Log::error('Trip email failed', ['subscriber' => $subscriber->id, 'exception' => $e]);
            }
        }
        $this->info("Looked at {$due->count()} trips, " . ($dryRun ? 'would send ' . count($mail) : "sent {$sent}") . ' emails.');
        return 0;
    }

    /**
     * One trip this evening: ['sub', 'today', 'step' => TripWatch::next(), 'shown' => slugs best first, 'total' =>
     * resorts in range with a rating (null for picked ones), 'far' => [slug => miles and minutes], 'ratings', 'resorts', 'now'],
     * or null when there's nothing to go on yet.
     */
    protected function look(Subscription $sub, string $today, array $ratings, $resorts, Carbon $now): ?array
    {
        [$from, $to] = $sub->tripDates();
        $dates = TripWatch::dates($from, $to);
        $far = [];
        $total = null;
        $area = (bool) $sub->area_label;
        if ($area) {
            $far = TripFacts::inRange($resorts, (float) $sub->area_lat, (float) $sub->area_lon, (string) $sub->trip_within) ?? [];
            $off = [];
            if ($sub->trip_pass_only) {
                foreach ($far as $slug => $x) {
                    $pass = TripFacts::passes($slug, $resorts[$slug]->state, $dates, [], $this->passIds($sub));
                    if ($pass['on']) {
                        $off[$slug] = $pass['off'];
                    }
                }
                $far = array_intersect_key($far, $off);
            }
            $total = count(array_filter(array_keys($far), fn ($slug) => array_intersect_key($ratings[$slug]['days'] ?? [], array_flip($dates))));
            $shown = TripWatch::best($ratings, array_map(fn ($x) => $x['miles'], $far), $dates, $off);
        } else {
            $shown = array_values(array_filter($sub->tripSlugs(), fn ($s) => $resorts->has($s)));
        }
        $rated = [];
        foreach (array_unique(array_merge($shown, array_keys($sub->tripState()['base'] ?? []))) as $slug) {
            if ($resorts->has($slug)) {
                $rated[$slug] = array_map(fn ($d) => $d[0], $ratings[$slug]['days'] ?? []);
            }
        }
        $step = TripWatch::next($sub->tripState(), $rated, $shown, $today, $from, $to, $area);
        return $step ? compact('sub', 'today', 'step', 'shown', 'total', 'far', 'ratings', 'resorts', 'now') : null;
    }

    /** Their passes, in the season the trip is in. */
    protected function passIds(Subscription $sub): array
    {
        return Passes::parseProducts($sub->passes, Carbon::parse($sub->tripDates()[0] . ' 12:00', Passes::TIME_ZONE));
    }

    /** Only while the trip still has the dates we looked at: they can be changed on the manage page meanwhile. */
    protected function remember(Subscription $sub, array $state): void
    {
        [$from, $to] = $sub->tripDates();
        Subscription::whereKey($sub->id)->whereDate('trip_from', $from)->whereDate('trip_to', $to)->update(['trip_state' => json_encode($state)]);
    }

    /** One email for the trips of one person's that are due: 'subject' and 'trips' (section()). */
    public function compose(Subscriber $subscriber, array $trips): array
    {
        $u = $subscriber->units === 'c' ? 'c' : 'f';
        $sections = array_map(fn ($t) => $this->section($t, $u), $trips);
        return [
            'subject' => count($sections) === 1 ? $sections[0]['subject'] : 'Your trips: ' . implode(' · ', array_column($sections, 'short')),
            'trips' => $sections,
        ];
    }

    protected function section(array $t, string $u): array
    {
        ['sub' => $sub, 'step' => $step, 'shown' => $shown, 'today' => $today, 'resorts' => $resorts] = $t;
        [$from, $to] = $sub->tripDates();
        $dates = TripWatch::dates($from, $to);
        $tomorrow = TripWatch::shift($today, 1);
        $word = fn (?string $rating) => $rating === 'powder' ? 'Powder' : (DayVerdict::RATINGS[$rating] ?? (string) $rating);
        $on = fn (string $d) => $d === $tomorrow ? 'tomorrow' : 'on ' . Carbon::parse($d)->format('l');
        $name = fn (string $slug) => $resorts[$slug]->name ?? $slug;
        // Each day's first reason, where the stored day is the one we're rating by.
        $slugs = array_unique(array_merge($shown, array_column($step['changes'], 'slug')));
        $stored = Resort::isEnabled()->whereIn('slug', $slugs)->get(['slug', 'last_verdict'])->mapWithKeys(fn ($r) => [$r->slug => array_column($r->last_verdict['days'] ?? [], null, 'date')]);
        $why = fn (string $slug, string $d, ?string $rating) => ($day = $stored[$slug][$d] ?? null) && $day['rating'] === $rating ? ($day['reason'][$u] ?? null) : null;

        $rows = [];
        // The best day, and the best of those the resort may not open on.
        $best = $maybe = null;
        $closed = true;
        foreach ($shown as $slug) {
            $r = $resorts[$slug];
            $facts = TripFacts::resort($r, $from, $to, $this->passIds($sub), $t['now']);
            $days = $missing = $later = [];
            foreach ($dates as $d) {
                $day = $t['ratings'][$slug]['days'][$d] ?? null;
                if (!$day) {
                    // (Past the forecast's reach, or one that hasn't come through.)
                    $d > TripWatch::shift($today, TripWatch::RATED_DAYS) ? $later[] = $d : $missing[] = $d;
                    continue;
                }
                [$rating, $score, $early, $check, $new] = $day;
                $days[] = ['label' => Carbon::parse($d)->format('D, M j'), 'rating' => $rating, 'word' => $word($rating), 'early' => $early, 'check' => $check, 'reason' => $why($slug, $d, $rating)];
                $closed = $closed && $rating === 'closed';
                $rank = [$score, (float) $new];
                $top = $check ? $maybe : $best;
                if ($rating !== 'closed' && $score > 0 && (!$top || $rank > $top['rank'])) {
                    $top = ['rank' => $rank, 'slug' => $slug, 'date' => $d, 'rating' => $rating];
                    $check ? $maybe = $top : $best = $top;
                }
            }
            $far = $t['far'][$slug] ?? null;
            $rows[] = [
                'name' => $r->name, 'state' => $r->state,
                'distance' => !$far ? null : ($far['minutes'] !== null ? \AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes::label($far['minutes']) . ' drive' : Units::distance($far['miles'], $u)),
                'days' => $days,
                'missing' => $missing ? ($days ? TripFacts::days($missing) . ': no forecast this evening' : 'No forecast this evening') : null,
                'later' => $later ? TripFacts::days($later) . ': no forecast yet' : null,
                'passes' => $facts['passes'],
                'link' => WeekendPicks::tag($r->url . '#should-i-go', 'trip'),
            ];
        }

        $changes = array_map(fn ($c) => [
            'day' => Carbon::parse($c['date'])->format('l, M j'),
            'text' => $c['was'] === null ? $name($c['slug']) . ' is now ' . $word($c['now']) . ', better than the others we told you about' : $name($c['slug']) . ' is now ' . $word($c['now']) . ', was ' . $word($c['was']),
            'reason' => $why($c['slug'], $c['date'], $c['now']),
        ], $step['changes']);
        $top = $best ?: $maybe;
        $looks = $top ? $name($top['slug']) . ', ' . $word($top['rating']) . ' ' . $on($top['date']) . ($best ? '' : " if it's open") : ($closed ? 'closed on the days we can see' : 'no day better than Poor so far');
        $first = $step['changes'][0] ?? null;
        $moved = $first ? $name($first['slug']) . ' is now ' . $word($first['now']) . ' ' . $on($first['date']) . ($first['was'] ? ', was ' . $word($first['was']) : '') . (count($changes) > 1 ? ', and ' . (count($changes) - 1) . ' more ' . (count($changes) === 2 ? 'change' : 'changes') : '') : null;
        $place = $sub->area_label ? 'within ' . TripFacts::withinText($sub->trip_within, $u) . " of {$sub->area_label}" : 'at ' . ResortHub::listWords(array_map($name, $shown));

        return [
            'kind' => $step['kind'],
            'title' => ['first' => 'First look at your trip', 'change' => "Your trip's forecast has changed", 'last' => 'Your trip starts tomorrow'][$step['kind']],
            'subject' => ['first' => 'First look at your trip: ', 'change' => 'Your trip: ', 'last' => 'Last word on your trip: '][$step['kind']] . ($step['kind'] === 'change' ? $moved : $looks),
            'short' => ($step['kind'] === 'change' ? $moved : $looks) . ' (' . Passes::rangeLabel([$from, $to]) . ')',
            'dates' => Passes::rangeLabel([$from, $to]),
            'place' => $place,
            'best' => $t['total'] !== null && $t['total'] > count($shown) ? (count($shown) === 1 ? 'The best of ' : 'The best ' . count($shown) . ' of ') . "{$t['total']} resorts" . ($sub->trip_pass_only ? ' on your passes' : '') . ' with a forecast' : null,
            'changes' => $changes,
            'rows' => $rows,
            'url' => WeekendPicks::tag(count($shown) > 1 ? url('compare') . '?r=' . implode(',', $shown) : $resorts[$shown[0]]->url . '#should-i-go', 'trip'),
            'urlText' => count($shown) > 1 ? 'Compare them' : 'See the forecast',
        ];
    }

    protected function send(Subscriber $subscriber, array $email): void
    {
        $oneClick = url('alerts/unsubscribe-now/' . $subscriber->token);
        Mail::send('albrightlabs.cantheymakesnow::mail.trip', $email + [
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
