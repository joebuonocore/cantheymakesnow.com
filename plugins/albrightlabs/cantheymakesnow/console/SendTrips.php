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
                // The evening the trip's last day gets its first rating, which an evening hill's does later than 5: look again each hour.
                $waits = !$trip['step']['kind'] && !$trip['lastRun'] && empty($sub->tripState()['whole']) && TripWatch::firstLook($sub->tripDates()[1]) === $today;
                if (!$dryRun && !$waits) {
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
     * One trip this evening: 'sub', 'today', 'now', 'dates', 'lastRun' => no run after this one today, 'step' => TripWatch::next(), 'shown' => slugs best first,
     * 'about' => the slugs the email speaks for (all in range that have a rating; the picked ones), 'total' => how many in range
     * have one (null for picked ones), 'far' => [slug => miles and minutes], 'passes' => their pass ids ([] for a season we
     * have none for), 'mine' => one of them covers a day of the trip somewhere, 'off' => [slug => dates none covers] and 'on' =>
     * slugs on one of them (both only when 'mine'), 'passOnly', 'ratings', 'resorts'; or null when there's nothing to go on yet.
     */
    protected function look(Subscription $sub, string $today, array $ratings, $resorts, Carbon $now): ?array
    {
        [$from, $to] = $sub->tripDates();
        $dates = TripWatch::dates($from, $to);
        $state = $sub->tripState();
        $passes = TripFacts::passSeason($from, $to) ? $this->passIds($sub) : [];
        $passOnly = $sub->trip_pass_only && $passes;
        $area = (bool) $sub->area_label;
        $far = $area ? (TripFacts::inRange($resorts, (float) $sub->area_lat, (float) $sub->area_lon, (string) $sub->trip_within) ?? []) : [];
        $slugs = $area ? array_keys($far) : array_values(array_filter($sub->tripSlugs(), fn ($s) => $resorts->has($s)));

        // Which days their passes work, at everything the email speaks for.
        $cover = $passes ? array_combine($slugs, array_map(fn ($s) => TripFacts::passes($s, $resorts[$s]->state, $dates, [], $passes), $slugs)) : [];
        $on = array_keys(array_filter($cover, fn ($p) => $p['on']));
        if ($passOnly && $on) {
            $slugs = $on;
            $far = array_intersect_key($far, array_flip($on));
        }
        $passOnly = $passOnly && $on;
        $off = array_map(fn ($p) => $p['off'], array_intersect_key($cover, array_flip($slugs)));
        $mine = (bool) array_filter($off, fn ($d) => count($d) < count($dates));
        if (!$mine) {
            // No day of it on a pass: they're going anyway, so every day counts, as without one. (The email says so once.)
            [$off, $on] = [[], []];
        }

        $about = array_values(array_filter($slugs, fn ($s) => array_intersect_key($ratings[$s]['days'] ?? [], array_flip($dates))));
        $shown = $slugs;
        // (By the evening's last run, what's missing is missing.)
        $lastRun = $now->copy()->setTimezone($sub->trip_zone ?: 'America/New_York')->hour >= GoodDays::UNTIL_HOUR - 1;
        if ($area) {
            $shown = TripWatch::shown($ratings, array_map(fn ($x) => $x['miles'], $far), $dates, $off, $lastRun ? [] : ($state['base'] ?? []));
        }
        $total = $area ? count($about) : null;
        $rated = [];
        foreach (array_unique(array_merge($shown, array_keys($state['base'] ?? []))) as $slug) {
            if ($resorts->has($slug)) {
                $rated[$slug] = array_map(fn ($d) => $d[0], $ratings[$slug]['days'] ?? []);
            }
        }
        // A day it's blacked out is never the reason we write. (Where none of their passes works they'd buy a ticket: every day counts.)
        $blackouts = array_intersect_key($off, array_flip($on));
        // Near a place, the best there is on each day their passes cover, and on any they could buy a ticket for.
        $order = array_values(array_unique(array_merge($shown, $about)));
        $tops = $area ? ['*covered' => TripWatch::tops($ratings, $order, $dates, $off)] + ($mine && count($on) < count($slugs) ? ['*any' => TripWatch::tops($ratings, $order, $dates, $blackouts)] : []) : [];
        $step = TripWatch::next($state, $rated, $shown, $today, $from, $to, $area, $blackouts, $passOnly && $mine, $tops);
        return $step ? compact('sub', 'today', 'now', 'dates', 'lastRun', 'step', 'shown', 'about', 'total', 'far', 'passes', 'mine', 'off', 'on', 'passOnly', 'ratings', 'resorts') : null;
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
        ['sub' => $sub, 'step' => $step, 'shown' => $shown, 'today' => $today, 'resorts' => $resorts, 'dates' => $dates, 'passes' => $passes, 'off' => $off, 'on' => $onPass] = $t;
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
            // How far its own forecast reaches tonight: an evening hill's, a day less than most on the days it opens late.
            $reach = $t['ratings'][$slug]['days'] ?? [] ? max(array_keys($t['ratings'][$slug]['days'])) : TripWatch::shift($today, TripWatch::RATED_DAYS);
            foreach ($dates as $d) {
                $rated = $t['ratings'][$slug]['days'][$d] ?? null;
                if (!$rated) {
                    // (Past the forecast's reach, or one that hasn't come through.)
                    $d > $reach ? $later[] = $d : $missing[] = $d;
                    continue;
                }
                $days[] = ['label' => Carbon::parse($d)->format('D, M j'), 'rating' => $rated[0], 'word' => self::word($rated[0]), 'early' => $rated[2], 'check' => $rated[3],
                    'off' => in_array($slug, $onPass, true) && in_array($d, $off[$slug], true), 'reason' => $why($slug, $d, $rated[0])];
            }
            $far = $t['far'][$slug] ?? null;
            $rows[] = [
                'name' => $r->name, 'state' => $r->state,
                'distance' => !$far || (!$far['miles'] && !$far['minutes']) ? null : ($far['minutes'] !== null ? DriveTimes::label($far['minutes']) . ' drive' : Units::distance($far['miles'], $u)),
                'days' => $days,
                'missing' => $missing ? ($days ? TripFacts::days($missing) . ': no forecast this evening' : 'No forecast this evening') : null,
                'later' => $later ? TripFacts::days($later) . ': no forecast yet' : null,
                'passes' => TripFacts::resort($r, $from, $to, $passes ?: $this->passIds($sub), $t['now'])['passes'],
                'link' => WeekendPicks::tag($r->url . '#should-i-go', 'trip'),
            ];
        }

        // (Listed by day; the subject keeps the one we write for first.)
        $byDay = collect($step['changes'])->sortBy('date')->values();
        $changes = $byDay->map(fn ($c) => [
            'day' => $day($c['date']),
            'text' => $name($c['slug']) . ' is now ' . self::word($c['now']) . ($c['was'] !== null ? ', was ' . self::word($c['was'])
                : ', the best that day' . ($t['mine'] && $c['top'] === '*covered' ? (count($passes) === 1 ? ' your pass covers' : ' your passes cover') : '') . " near {$sub->area_label}"),
            'off' => $c['off'],
            'reason' => $why($c['slug'], $c['date'], $c['now']),
        ])->all();
        [$looks, $lead, $aside, $shut] = $this->looks($t, $u, $on, $day, $name);
        // Everything closed: a line for each resort, not for each day.
        if ($shut) {
            $changes = $byDay->groupBy('slug')->map(fn ($c, $slug) => ['day' => TripFacts::days($c->pluck('date')->all()), 'text' => $name($slug) . ' is now closed', 'off' => false, 'reason' => null])->values()->all();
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
            $kind === 'first' && TripWatch::wholeOn($from, $to, $today) !== null => "Each later day gets its first rating about a week ahead. We'll write again when the last day has a forecast.",
            $kind === 'first' && !$past => "Each later day gets its first rating about a week ahead. We'll write again if one changes, and the evening before you go.",
            $kind === 'first' => 'Each later day gets its first rating about a week ahead. ' . TripFacts::days($past) . ' only ' . (count($past) === 1 ? 'gets its' : 'get theirs') . " once you're there.",
            default => "The days without a rating get one about a week ahead, on each resort's page.",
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
            'notCovered' => 'not covered by your ' . (count($passes) === 1 ? 'pass' : 'passes'),
            // What this trip's owner gets, for the footer.
            'hasWhole' => count($dates) > 1 && count($dates) < TripWatch::RATED_DAYS,
            'moves' => count($dates) === 1 ? 'its rating changes' : "a day's rating changes",
            'rows' => $rows,
            'url' => WeekendPicks::tag(count($shown) > 1 ? url('compare') . '?r=' . implode(',', $shown) : $resorts[$shown[0]]->url . '#should-i-go', 'trip'),
            'urlText' => count($shown) > 1 ? 'Compare them' : 'See the forecast',
        ];
    }

    /**
     * How the trip looks: [for the subject ("Stowe, Good on Sunday"), for the email's lead, what their passes change (or null),
     * everything's closed]. All of it is worked out over everything the email speaks for ('about'), not only the resorts it shows.
     * With passes, only days one of them covers can be the best; a better one that isn't is named as that. When none
     * of the trip's days is covered, that's said, and the best day is the best there is.
     */
    protected function looks(array $t, string $u, callable $on, callable $day, callable $name): array
    {
        ['sub' => $sub, 'shown' => $shown, 'dates' => $dates, 'ratings' => $ratings, 'mine' => $mine, 'off' => $off, 'passes' => $passes] = $t;
        // (Of equal days, one at a resort we show.)
        $about = array_values(array_unique(array_merge($shown, $t['about'])));
        $best = TripWatch::topDay($ratings, $about, $dates, $off);
        $any = $mine ? TripWatch::topDay($ratings, $about, $dates) : null;
        $rated = $open = $covered = $coveredOpen = [];
        foreach ($about as $slug) {
            foreach (array_intersect_key($ratings[$slug]['days'] ?? [], array_flip($dates)) as $d => $r) {
                $works = !in_array($d, $off[$slug] ?? [], true);
                $rated[$d] = $d;
                $works && $covered[$d] = $d;
                $r[0] !== 'closed' && $open[$d] = $d;
                $works && $r[0] !== 'closed' && $coveredOpen[$d] = $d;
            }
        }
        $sofar = count($rated) < count($dates) ? ' so far' : '';
        $onDays = fn (array $days) => 'on ' . (count($days) === 1 ? $day(reset($days)) : TripFacts::days($days));
        $far = $sub->area_label ? 'within ' . TripFacts::withinText($sub->trip_within, $u) . " of {$sub->area_label}" : null;
        $places = ResortHub::listWords(array_map($name, $shown));
        $are = count($shown) === 1 ? 'is' : 'are';
        $one = count($passes) === 1;
        $their = $one ? 'your ' . Passes::product($passes[0], Carbon::parse("{$dates[0]} 12:00", Passes::TIME_ZONE))['product']['name'] : 'your passes';
        $cover = $one ? 'your pass covers' : 'your passes cover';

        $aside = null;
        if ($passes && !$mine) {
            $where = $far ? 'at any resort in range' : (count($shown) === 1 ? 'there' : (count($shown) === 2 ? 'at either resort' : 'at any of these resorts'));
            $aside = ($one ? ucfirst($their) . " doesn't cover " : 'None of your passes covers ') . (count($dates) === 1 ? 'that day' : 'any of these days') . " {$where}.";
        }
        if (!$open) {
            $subject = $far ? "nothing near {$sub->area_label} is open " . $onDays($rated) : "{$places} {$are} closed " . $onDays($rated);
            $lead = !$far ? ucfirst($subject) . '.' : ($t['total'] === 1 ? 'The one resort' : ($t['total'] === 2 ? 'Neither of the two resorts' : "None of the {$t['total']} resorts")) . ($t['passOnly'] ? ' on your passes' : '') . " with a forecast {$far} is " . ($t['total'] === 1 ? 'closed ' : 'open ') . $onDays($rated) . '.'
                . ($t['total'] > count($shown) ? ' These are the nearest.' : '');
            return [$subject, $lead, $aside, true];
        }
        if ($best) {
            $subject = $name($best['slug']) . ', ' . self::word($best['rating']) . ' ' . $on($best['date']) . ($best['check'] ? " if it's open" : '');
            $lead = 'Best day' . ($mine ? ($one ? ' your pass covers' : ' your passes cover') : '') . $sofar . ': ' . $day($best['date']) . ' at ' . $name($best['slug']) . ', rated ' . self::word($best['rating']) . ($best['check'] ? ', but it may not be open that day' : '') . '.';
        } elseif (!$covered) {
            $subject = "no forecast yet for the days {$cover}";
            $lead = 'The days ' . ($one ? "{$their} covers" : "{$their} cover") . ' have no forecast yet.';
        } elseif (!$coveredOpen) {
            $subject = "closed on the days {$cover}";
            $lead = ($far ? 'Every resort in range is' : "{$places} {$are}") . ' closed on the days ' . ($one ? "{$their} covers" : "{$their} cover") . ': ' . TripFacts::days($covered) . '.';
        } else {
            $subject = 'no day ' . ($mine ? "{$cover} is " : '') . 'better than Poor' . $sofar;
            $lead = 'No day ' . ($mine ? ($one ? "{$their} covers" : "{$their} cover") . ' ' : '') . 'is rated better than Poor' . $sofar . ($far ? ' at any resort in range' : '') . '.';
        }
        if ($any && !$any['check'] && $any['rank'][0] >= TripWatch::score('good') && $any['rank'][0] > ($best['rank'][0] ?? 0)) {
            $aside = $name($any['slug']) . ' is rated ' . self::word($any['rating']) . ' on ' . $day($any['date']) . ', but '
                . (in_array($any['slug'], $t['on'], true) ? ($one ? "{$their} doesn't cover it" : 'none of your passes covers it') . ' that day.' : "it isn't on " . ($one ? $their : 'any of your passes') . '.');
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
