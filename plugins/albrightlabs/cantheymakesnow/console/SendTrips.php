<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayRatings;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayVerdict;
use AlbrightLabs\CanTheyMakeSnow\Classes\DriveTimes;
use AlbrightLabs\CanTheyMakeSnow\Classes\GoodDays;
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
 * trip coming up and writes when TripWatch says there's something to say: the first look, the whole trip
 * in sight, a change, the last word. Ratings are DayRatings' (nothing is fetched). An email for each trip.
 */
class SendTrips extends Command
{
    protected $signature = 'ctms:send-trips
        {--dry-run : List what would be sent, without sending, recording or deleting anything}
        {--email= : Only this subscriber}
        {--force : Any hour (still once a day, and never once a trip has begun)}';

    protected $description = 'Email the trip watch: a first look, the whole trip in sight, changes and a last word, and delete trips that are over';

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
        $sent = 0;
        foreach ($due as [$sub, $today]) {
            try {
                $trip = $this->look($sub, $today, $ratings, $resorts, $now);
                if (!$trip) {
                    continue;
                }
                if ($trip['step']['kind']) {
                    $email = $this->compose($trip);
                    $this->line(($dryRun ? '[dry run] ' : '') . "{$sub->subscriber->email}: {$email['subject']}");
                    if (!$dryRun) {
                        $this->send($sub->subscriber, $email);
                    }
                    $sent++;
                }
                if (!$dryRun) {
                    $this->remember($sub, $trip['step']['state']);
                }
            } catch (\Throwable $e) {
                $this->error("trip {$sub->id}: {$e->getMessage()}");
                Log::error("Trip {$sub->id} failed", ['exception' => $e]);
            }
        }
        $this->info("Looked at {$due->count()} trips, " . ($dryRun ? 'would send' : 'sent') . " {$sent} emails.");
        return 0;
    }

    /**
     * One trip this evening: 'sub', 'today', 'now', 'dates', 'step' => TripWatch::next(), 'shown' => slugs best first,
     * 'total' => resorts in range with a rating (null for picked ones), 'far' => [slug => miles and minutes], 'passes' =>
     * [slug => TripFacts::passes()] of those an email can name ([] without passes, or for a season we have none for),
     * 'passOnly', 'ratings', 'resorts'; or null when there's nothing to go on yet.
     */
    protected function look(Subscription $sub, string $today, array $ratings, $resorts, Carbon $now): ?array
    {
        [$from, $to] = $sub->tripDates();
        $dates = TripWatch::dates($from, $to);
        $state = $sub->tripState();
        $ids = TripFacts::passSeason($from, $to) ? $this->passIds($sub) : [];
        $passOnly = $sub->trip_pass_only && $ids;
        $passes = [];
        $pass = function (string $slug) use (&$passes, $resorts, $dates, $ids) {
            return $passes[$slug] ??= TripFacts::passes($slug, $resorts[$slug]->state, $dates, [], $ids);
        };
        $far = [];
        $total = null;
        $area = (bool) $sub->area_label;
        if ($area) {
            $far = TripFacts::inRange($resorts, (float) $sub->area_lat, (float) $sub->area_lon, (string) $sub->trip_within) ?? [];
            $off = [];
            if ($passOnly) {
                $far = array_filter($far, fn ($slug) => $pass($slug)['on'], ARRAY_FILTER_USE_KEY);
                $off = array_map(fn ($p) => $p['off'], array_intersect_key($passes, $far));
            }
            $total = count(array_filter(array_keys($far), fn ($slug) => array_intersect_key($ratings[$slug]['days'] ?? [], array_flip($dates))));
            // (By the evening's last run, what's missing is missing.)
            $lastRun = $now->copy()->setTimezone($sub->trip_zone ?: 'America/New_York')->hour >= GoodDays::UNTIL_HOUR - 1;
            $shown = TripWatch::shown($ratings, array_map(fn ($x) => $x['miles'], $far), $dates, $off, $lastRun ? [] : ($state['base'] ?? []));
        } else {
            $shown = array_values(array_filter($sub->tripSlugs(), fn ($s) => $resorts->has($s)));
        }
        $rated = $off = [];
        foreach (array_unique(array_merge($shown, array_keys($state['base'] ?? []))) as $slug) {
            if ($resorts->has($slug)) {
                $rated[$slug] = array_map(fn ($d) => $d[0], $ratings[$slug]['days'] ?? []);
                // Days it's blacked out there. (A resort on none of their passes is one they'd buy a ticket for: every day counts.)
                $off[$slug] = $ids && $pass($slug)['on'] ? $pass($slug)['off'] : [];
            }
        }
        $step = TripWatch::next($state, $rated, $shown, $today, $from, $to, $area, $off, $passOnly);
        $passes = array_intersect_key($passes, $rated);
        return $step ? compact('sub', 'today', 'now', 'dates', 'step', 'shown', 'total', 'far', 'passes', 'passOnly', 'ratings', 'resorts') : null;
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

    /** A rating as an email says it ("Powder", not "Powder day"). */
    protected static function word(?string $rating): string
    {
        return $rating === 'powder' ? 'Powder' : (DayVerdict::RATINGS[$rating] ?? (string) $rating);
    }

    /** The email for one trip, in the subscriber's units (views/mail/trip.htm). */
    public function compose(array $t): array
    {
        ['sub' => $sub, 'step' => $step, 'shown' => $shown, 'today' => $today, 'resorts' => $resorts, 'dates' => $dates, 'passes' => $passes] = $t;
        $u = $sub->subscriber->units === 'c' ? 'c' : 'f';
        $kind = $step['kind'];
        [$from, $to] = $sub->tripDates();
        $name = fn (string $slug) => $resorts[$slug]->name ?? $slug;
        $day = fn (string $d) => Carbon::parse($d)->format('l, M j');
        // "tomorrow", "on Sunday", or "on Sat, Feb 13" when it's a week off and the weekday alone could be today's.
        $on = fn (string $d) => $d === TripWatch::shift($today, 1) ? 'tomorrow' : 'on ' . Carbon::parse($d)->format($d >= TripWatch::shift($today, TripWatch::RATED_DAYS - 1) ? 'D, M j' : 'l');
        // Each day's first reason, where the stored day is the one we're rating by.
        $slugs = array_unique(array_merge($shown, array_column($step['changes'], 'slug')));
        $stored = Resort::isEnabled()->whereIn('slug', $slugs)->get(['slug', 'last_verdict'])->mapWithKeys(fn ($r) => [$r->slug => array_column($r->last_verdict['days'] ?? [], null, 'date')]);
        $why = fn (string $slug, string $d, ?string $rating) => ($s = $stored[$slug][$d] ?? null) && $s['rating'] === $rating ? ($s['reason'][$u] ?? null) : null;

        $rows = [];
        foreach ($shown as $slug) {
            $r = $resorts[$slug];
            $days = $missing = $later = [];
            foreach ($dates as $d) {
                $rated = $t['ratings'][$slug]['days'][$d] ?? null;
                if (!$rated) {
                    // (Past the forecast's reach, or one that hasn't come through.)
                    $d > TripWatch::shift($today, TripWatch::RATED_DAYS) ? $later[] = $d : $missing[] = $d;
                    continue;
                }
                $days[] = ['label' => Carbon::parse($d)->format('D, M j'), 'rating' => $rated[0], 'word' => self::word($rated[0]), 'early' => $rated[2], 'check' => $rated[3],
                    'off' => !empty($passes[$slug]['on']) && in_array($d, $passes[$slug]['off'], true), 'reason' => $why($slug, $d, $rated[0])];
            }
            $far = $t['far'][$slug] ?? null;
            $rows[] = [
                'name' => $r->name, 'state' => $r->state,
                'distance' => !$far || (!$far['miles'] && !$far['minutes']) ? null : ($far['minutes'] !== null ? DriveTimes::label($far['minutes']) . ' drive' : Units::distance($far['miles'], $u)),
                'days' => $days,
                'missing' => $missing ? ($days ? TripFacts::days($missing) . ': no forecast this evening' : 'No forecast this evening') : null,
                'later' => $later ? TripFacts::days($later) . ': no forecast yet' : null,
                'passes' => TripFacts::resort($r, $from, $to, $this->passIds($sub), $t['now'])['passes'],
                'link' => WeekendPicks::tag($r->url . '#should-i-go', 'trip'),
            ];
        }

        $changes = array_map(fn ($c) => [
            'day' => $day($c['date']),
            'text' => $name($c['slug']) . ' is now ' . self::word($c['now']) . ($c['was'] === null ? ', better than the others we told you about' : ', was ' . self::word($c['was'])),
            'off' => $c['off'],
            'reason' => $why($c['slug'], $c['date'], $c['now']),
        ], $step['changes']);
        [$looks, $lead, $aside, $shut] = $this->looks($t, $u, $on, $day, $name);
        // Everything closed: a line for each resort, not for each day.
        if ($shut) {
            $changes = collect($step['changes'])->groupBy('slug')->map(fn ($c, $slug) => ['day' => TripFacts::days($c->pluck('date')->all()), 'text' => $name($slug) . ' is now closed', 'off' => false, 'reason' => null])->values()->all();
        }
        // The change we write for: one on a day their pass works.
        $first = collect($step['changes'])->first(fn ($c) => !$c['off']);
        $more = count($changes) - 1;
        $moved = !$first ? null : ($shut ? $looks : $name($first['slug']) . ' is now ' . self::word($first['now']) . ' ' . $on($first['date'])
            . ($first['was'] ? ', was ' . self::word($first['was']) : '') . ($more ? ", and {$more} more " . ($more === 1 ? 'change' : 'changes') : ''));
        // What's still to come, so nobody thinks the missing days were forgotten.
        $past = array_filter($dates, fn ($d) => $d > TripWatch::shift($from, TripWatch::RATED_DAYS - 1));
        $later = $to > TripWatch::shift($today, TripWatch::RATED_DAYS);
        $next = match (true) {
            !$later || !in_array($kind, ['first', 'last'], true) => null,
            $kind === 'first' && TripWatch::wholeOn($from, $to, $today) !== null => "Each later day gets its first rating a week ahead. We'll write again when the last day has a forecast.",
            $kind === 'first' && !$past => "Each later day gets its first rating a week ahead, and the last word the evening before you go has them all.",
            $kind === 'first' => 'Each later day gets its first rating a week ahead. ' . TripFacts::days($past) . ' only ' . (count($past) === 1 ? 'gets its' : 'get theirs') . " once you're there.",
            default => "The days without a rating get one a week ahead, on each resort's page.",
        };

        return [
            'kind' => $kind,
            'title' => ['first' => 'First look at your trip', 'whole' => 'Your whole trip now has a forecast', 'change' => "Your trip's forecast has changed", 'last' => 'Your trip starts tomorrow'][$kind],
            'subject' => ['first' => 'First look at your trip: ', 'whole' => 'Your whole trip now has a forecast: ', 'change' => 'Your trip: ', 'last' => 'Last word on your trip: '][$kind] . ($kind === 'change' ? $moved : $looks),
            'lead' => $lead,
            'aside' => $aside,
            'next' => $next,
            'dates' => Passes::rangeLabel([$from, $to]),
            'place' => $sub->area_label ? 'within ' . TripFacts::withinText($sub->trip_within, $u) . " of {$sub->area_label}" : 'at ' . ResortHub::listWords(array_map($name, $shown)),
            'best' => !$shut && $t['total'] > count($shown) ? (count($shown) === 1 ? 'The best of ' : 'The best ' . count($shown) . ' of ') . "{$t['total']} resorts" . ($t['passOnly'] ? ' on your passes' : '') . ' with a forecast' : null,
            'changes' => $changes,
            'notCovered' => 'not covered by your ' . (count($this->passIds($sub)) === 1 ? 'pass' : 'passes'),
            'rows' => $rows,
            'url' => WeekendPicks::tag(count($shown) > 1 ? url('compare') . '?r=' . implode(',', $shown) : $resorts[$shown[0]]->url . '#should-i-go', 'trip'),
            'urlText' => count($shown) > 1 ? 'Compare them' : 'See the forecast',
        ];
    }

    /**
     * How the trip looks: [for the subject ("Stowe, Good on Sunday"), for the email's lead, a better day no pass covers (or null), everything's closed].
     * With passes, only days one of them covers can be the best; a better one that isn't is named as that. (When
     * none of the resorts is on their passes, the passes have nothing to say.)
     */
    protected function looks(array $t, string $u, callable $on, callable $day, callable $name): array
    {
        ['sub' => $sub, 'shown' => $shown, 'dates' => $dates, 'passes' => $passes] = $t;
        $mine = (bool) array_filter(array_intersect_key($passes, array_flip($shown)), fn ($p) => $p['on']);
        // The best day, the best one it may not open on, and the best one their passes don't cover.
        $best = $maybe = $not = null;
        $rated = $open = $covered = $coveredOpen = [];
        foreach ($shown as $slug) {
            foreach ($dates as $d) {
                if (!($r = $t['ratings'][$slug]['days'][$d] ?? null)) {
                    continue;
                }
                $works = !$mine || !in_array($d, $passes[$slug]['off'] ?? [], true);
                $rated[$d] = $d;
                $works && $covered[$d] = $d;
                if ($r[0] === 'closed') {
                    continue;
                }
                $open[$d] = $d;
                $works && $coveredOpen[$d] = $d;
                $top = ['rank' => [$r[1], (float) $r[4]], 'slug' => $slug, 'date' => $d, 'rating' => $r[0]];
                $beats = fn ($than) => $r[1] > 0 && (!$than || $top['rank'] > $than['rank']);
                if (!$works) {
                    $not = !$r[3] && $beats($not) ? $top : $not;
                } elseif ($r[3]) {
                    $maybe = $beats($maybe) ? $top : $maybe;
                } else {
                    $best = $beats($best) ? $top : $best;
                }
            }
        }
        $range = fn (array $days) => TripFacts::days($days);
        $top = $best ?: $maybe;
        $far = $sub->area_label ? 'within ' . TripFacts::withinText($sub->trip_within, $u) . " of {$sub->area_label}" : null;
        $places = ResortHub::listWords(array_map($name, $shown));
        $sofar = count($rated) < count($dates) ? ' so far' : '';
        $onDays = fn (array $days) => 'on ' . (count($days) === 1 ? $day(reset($days)) : $range($days));
        $names = $mine ? Subscription::passWords($this->passIds($sub)) : '';
        $one = $mine && count($this->passIds($sub)) === 1;
        $their = $one ? "your {$names}" : 'your passes';

        if (!$open) {
            $subject = $far ? "nothing near {$sub->area_label} is open " . $onDays($rated) : "{$places} " . (count($shown) === 1 ? 'is' : 'are') . ' closed ' . $onDays($rated);
            $lead = !$far ? ucfirst($subject) . '.' : ($t['total'] === 1 ? 'The one resort' : ($t['total'] === 2 ? 'Neither of the two resorts' : "None of the {$t['total']} resorts")) . ($t['passOnly'] ? ' on your passes' : '') . " with a forecast {$far} is " . ($t['total'] === 1 ? 'closed ' : 'open ') . $onDays($rated) . '.'
                . ($t['total'] > count($shown) ? ' These are the nearest.' : '');
            return [$subject, $lead, null, true];
        }
        if ($top) {
            $subject = $name($top['slug']) . ', ' . self::word($top['rating']) . ' ' . $on($top['date']) . ($best ? '' : " if it's open");
            $lead = 'Best day' . $sofar . ': ' . $day($top['date']) . ' at ' . $name($top['slug']) . ', rated ' . self::word($top['rating']) . ($best ? '' : ', but it may not be open that day') . '.';
        } elseif (!$covered) {
            $subject = 'no forecast yet for the days ' . ($one ? 'your pass covers' : 'your passes cover');
            $lead = 'The days ' . ($one ? "{$their} covers" : "{$their} cover") . ' have no forecast yet.';
        } elseif (!$coveredOpen) {
            $subject = 'closed on the days ' . ($one ? 'your pass covers' : 'your passes cover');
            $lead = ($far ? 'Everything we can rate is' : "{$places} " . (count($shown) === 1 ? 'is' : 'are')) . ' closed on the days ' . ($one ? "{$their} covers" : "{$their} cover") . ": {$range($covered)}.";
        } else {
            $subject = 'no day ' . ($mine ? ($one ? 'your pass covers' : 'your passes cover') . ' is ' : '') . 'better than Poor' . $sofar;
            $lead = 'No day ' . ($mine ? ($one ? "{$their} covers" : "{$their} cover") . ' ' : '') . 'is rated better than Poor' . $sofar . '.';
        }
        $aside = null;
        if ($not && $not['rank'][0] >= TripWatch::score('good') && $not['rank'][0] > ($top['rank'][0] ?? 0)) {
            $aside = $name($not['slug']) . ' is rated ' . self::word($not['rating']) . ' on ' . $day($not['date']) . ', but '
                . (!empty($passes[$not['slug']]['on']) ? ($one ? "{$their} doesn't cover it" : 'none of your passes covers it') . ' that day.' : 'it isn\'t on ' . ($one ? $their : 'any of your passes') . '.');
        }
        return [$subject, $lead, $aside, false];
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
