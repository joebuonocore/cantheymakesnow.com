<?php namespace AlbrightLabs\CanTheyMakeSnow\Traits;

use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use AlbrightLabs\CanTheyMakeSnow\Classes\AreaResolver;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayRatings;
use AlbrightLabs\CanTheyMakeSnow\Classes\GoodDays;
use AlbrightLabs\CanTheyMakeSnow\Classes\Hemisphere;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\PassPlanner;
use AlbrightLabs\CanTheyMakeSnow\Classes\Throttle;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripFacts;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripPlanner;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscriber;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;

/**
 * Trip watch in the Alerts component: "Going later than this week?" on the trip planner (what's known
 * about some dates now: onTripLook; and the sign-up: onSubscribeTrip), and the trips on the manage page
 * (onSaveTrips). The emails are SendTrips'. Everything is posted: no place, pass or date of someone's
 * goes into an address.
 */
trait TripAlerts
{
    /** What the form starts with: the days it takes, and the resorts and dates of a pass plan it was opened from (?plan=, PassPlanner). */
    public function tripStart(): array
    {
        $now = Carbon::now(TripPlanner::TIME_ZONE);
        $season = ['starts' => '0000', 'ends' => '9999'];
        $rows = PassPlanner::withResorts(PassPlanner::parse(is_string(request()->query('plan')) ? request()->query('plan') : '', $season));
        $dated = array_values(array_filter($rows, fn ($r) => $r['from'] && $r['from'] > $now->toDateString()));
        // One trip's worth: the first dates in the plan, and the resorts that share them.
        $mine = $dated ? array_filter($rows, fn ($r) => $r['from'] === $dated[0]['from'] && $r['to'] === $dated[0]['to']) : $rows;
        return [
            'min' => $now->copy()->addDay()->toDateString(),
            'max' => max(TripWatch::seasonEnds($now), TripWatch::seasonEnds($now, true)),
            'from' => $dated[0]['from'] ?? null,
            'to' => $dated ? min($dated[0]['to'], TripWatch::shift($dated[0]['from'], TripWatch::MAX_DAYS - 1)) : null,
            'resorts' => array_map(fn ($r) => ['slug' => $r['slug'], 'name' => $r['name'], 'state' => Resort::stateLabel($r['state'])], array_slice(array_values($mine), 0, TripWatch::MAX_RESORTS)),
        ];
    }

    /** A pass plan's trips still to come (PassPlanner rows): one for each set of dates, as ['label' => "Feb 13–16", 'plan' => the ?plan= of its resorts]. */
    public function tripsInPlan(array $rows): array
    {
        $today = Passes::today();
        $sets = [];
        foreach ($rows as $r) {
            if (!empty($r['from']) && $r['from'] > $today) {
                $sets["{$r['from']}..{$r['to']}"][] = $r;
            }
        }
        ksort($sets);
        return array_values(array_map(fn ($set) => ['label' => Passes::rangeLabel([$set[0]['from'], $set[0]['to']]), 'plan' => PassPlanner::serialize($set)], $sets));
    }

    /** What's known about a trip now, as the form's answer: {ok, html} or {ok: false, message}. */
    public function onTripLook()
    {
        if (!Throttle::attempt('lookup')) {
            return $this->reply(false, 'Too many requests from your connection. Please try again in a minute.');
        }
        $trip = $this->tripFromPost();
        if (isset($trip['error'])) {
            return $this->reply(false, $trip['error']);
        }
        return ['ok' => true, 'html' => $this->controller->renderPartial('trip-known', ['trip' => $this->knownNow($trip)])];
    }

    /** Sign up for a trip's emails. Double opt-in, and the same careful answers as every alert (onSubscribe). */
    public function onSubscribeTrip()
    {
        if (self::text('website') !== '') {
            return $this->reply(true, 'Almost done. Check your inbox for a link to confirm.');
        }
        $email = trim(self::text('email'));
        if (Validator::make(['email' => $email], ['email' => 'required|email|max:254|not_regex:/["<>]/'])->fails()) {
            return $this->reply(false, 'Please enter a valid email address.');
        }
        if (!Throttle::subscribe()) {
            return $this->reply(false, 'Too many signups from your connection. Please try again later.');
        }
        $trip = $this->tripFromPost();
        if (isset($trip['error'])) {
            return $this->reply(false, $trip['error']);
        }
        if (!TripWatch::canWrite(Carbon::now(), $trip['zone'], $trip['from'])) {
            return $this->reply(false, "That's too soon for an email: see the planner above for the next few days.");
        }

        $subscriber = Subscriber::firstOrNew(['email' => strtolower($email)]);
        if (!$subscriber->exists) {
            $subscriber->units = post('units') === 'c' ? 'c' : 'f';
            $subscriber->save();
        }
        // A link that stops within the day says when. (The same answer whoever asks, so it says nothing about who's signed up.)
        $until = TripWatch::until($trip['zone'], $trip['from']);
        $until = $until->lt(now()->addDay()) ? TripWatch::clockWords($until, now(), $trip['zone']) : null;
        $done = $this->reply(true, "Almost done. Check {$subscriber->email} for a link to confirm." . ($until ? " It works until {$until}." : ''));
        $failed = $this->reply(false, "We couldn't send the confirmation email just now. Please try again in a few minutes.");

        // The same days at the same place, asked for again: the same watch.
        $trips = $subscriber->subscriptions()->trips()->get();
        $same = $trips->first(fn ($s) => $s->tripDates() === [$trip['from'], $trip['to']] && ($trip['area']
            ? [(float) $s->area_lat, (float) $s->area_lon, $s->trip_within] === [(float) $trip['area']['lat'], (float) $trip['area']['lon'], $trip['within']]
            : !$s->area_label && !array_diff($s->tripSlugs(), $trip['slugs']) && !array_diff($trip['slugs'], $s->tripSlugs())));
        $on = $subscriber->unsubscribed_at ? 0 : $trips->whereNotNull('confirmed_at')->count();
        $active = $same && $same->confirmed_at && !$subscriber->unsubscribed_at;
        if ($active || $on >= TripWatch::MAX_TRIPS) {
            $sent = $this->sendOnce("manage:{$subscriber->id}", 'albrightlabs.cantheymakesnow::mail.manage', $subscriber, [
                'resort' => $active ? $same->placeLabel() : null, 'limit' => $active ? null : TripWatch::MAX_TRIPS, 'trips' => true, 'manageUrl' => $subscriber->manageUrl(),
            ]);
            return $sent ? $done : $failed;
        }
        if (!$same && $subscriber->subscriptions()->whereNull('confirmed_at')->count() >= self::MAX_PENDING) {
            return $done;
        }

        $sub = $same ?: new Subscription();
        $sub->subscriber_id = $subscriber->id;
        $sub->resort_id = null;
        $sub->snowmaking = $sub->powder = false;
        [$sub->trip_from, $sub->trip_to, $sub->trip_zone] = [$trip['from'], $trip['to'], $trip['zone']];
        $sub->trip_slugs = $trip['area'] ? null : implode(',', $trip['slugs']);
        [$sub->area_label, $sub->area_lat, $sub->area_lon] = $trip['area'] ? [$trip['area']['label'], $trip['area']['lat'], $trip['area']['lon']] : [null, null, null];
        $sub->trip_within = $trip['area'] ? $trip['within'] : null;
        $sub->trip_pass_only = $trip['passOnly'];
        $sub->passes = $trip['passes'] ? implode(',', $trip['passes']) : null;
        $sub->trip_state = null;
        $sub->confirmed_at = null;
        $sub->updated_at = now();
        $sub->save();

        return $this->sendOnce("confirm:{$sub->id}", 'albrightlabs.cantheymakesnow::mail.confirm', $subscriber, [
            'resort' => $sub->placeLabel(),
            'what' => $sub->describe(),
            'confirmUrl' => $sub->confirmUrl(),
            'until' => $until,
            'days' => max(1, intdiv($sub->confirmUntil()->timestamp - now()->timestamp + 300, 86400)),
        ]) ? $done : $failed;
    }

    /** The manage page's trip form: new dates (the watch starts over), and units where there's no other form for them. */
    public function onSaveTrips()
    {
        $subscriber = $this->subscriberFromPost();
        if (in_array(post('units'), ['f', 'c'], true)) {
            $subscriber->units = post('units');
            $subscriber->save();
        }
        $problems = [];
        foreach ($subscriber->subscriptions()->trips()->whereNotNull('confirmed_at')->get() as $sub) {
            [$from, $to] = array_map(fn ($k) => is_string($d = post("trips.{$sub->id}.{$k}")) ? trim($d) : '', ['from', 'to']);
            if (($from === '' && $to === '') || [$from, $to] === $sub->tripDates()) {
                continue;
            }
            $south = $this->tripIsSouthern($sub);
            $problem = TripWatch::problem($from, $to, Carbon::now($sub->trip_zone), $south)
                ?: (TripWatch::canWrite(Carbon::now(), $sub->trip_zone, $from) ? null : "That's too soon for an email.");
            if ($problem) {
                $problems[] = ucfirst($sub->tripLabel()) . ", wasn't changed. {$problem}";
                continue;
            }
            [$sub->trip_from, $sub->trip_to] = [$from, $to];
            // From the start, with a new first look; still at most one email a day.
            $sub->trip_state = json_encode(array_filter(['sent' => $sub->tripState()['sent'] ?? null])) ?: null;
            $sub->save();
        }
        return $this->refreshManage($subscriber, $problems ? implode(' ', $problems) : 'Saved.');
    }

    /** The manage page's trips: soonest first, each with what we'll send next. */
    protected function prepareTrips($confirmed): void
    {
        $now = Carbon::now();
        $this->page['tripsFull'] = get('trips') === 'full';
        $this->page['tripSubscriptions'] = $confirmed->filter(fn ($s) => $s->isTrip())->sortBy('trip_from')->values()->map(function ($sub) use ($now) {
            [$from, $to] = $sub->tripDates();
            $local = $now->copy()->setTimezone($sub->trip_zone);
            $names = Resort::isEnabled()->whereIn('slug', $sub->tripSlugs())->get(['slug', 'name', 'state'])->sortBy(fn ($r) => array_search($r->slug, $sub->tripSlugs()))->values();
            $day = fn (string $d) => Carbon::parse($d)->format('l, M j');
            $told = $sub->tripState();
            $evening = $local->hour < GoodDays::UNTIL_HOUR - 1 && ($told['sent'] ?? '') !== $local->toDateString() ? 'this evening' : 'tomorrow evening';
            $next = match (TripWatch::stage($local->toDateString(), $from, $to)) {
                'far' => 'The first look comes on ' . $day(TripWatch::firstLook($from)) . ', when the forecast reaches your first day.',
                'near' => $evening !== 'this evening' && empty($told['stage']) && TripWatch::shift($local->toDateString(), 2) === $from ? 'The last word comes tomorrow evening.'
                    : (empty($told['stage']) ? "The first look comes {$evening}" : (empty($told['whole']) && TripWatch::wholeOn($from, $to, (string) ($told['sent'] ?? '')) ? "We'll write when every day has a forecast, or if a day's rating changes" : "We'll write if a day's rating changes"))
                        . ', and the last word on ' . $day(TripWatch::shift($from, -1)) . '.',
                'last' => ($told['stage'] ?? null) === 'last' ? "That was the last word. Have a good trip." : 'The last word comes this evening.',
                default => "Your trip has begun, so we've nothing more to send.",
            };
            // Every resort they picked has gone from the site: nothing will be sent, and it runs out by itself.
            $empty = !$sub->area_label && $names->isEmpty();
            return ['id' => $sub->id, 'empty' => $empty, 'days' => Passes::rangeLabel([$from, $to]), 'from' => $from, 'to' => $to,
                'resorts' => $names->map(fn ($r) => ['name' => $r->label, 'url' => $r->url])->all(), 'gone' => count($sub->tripSlugs()) - $names->count(),
                'area' => $sub->area_label, 'within' => $sub->trip_within, 'passes' => $sub->passNames(), 'passOnly' => (bool) $sub->trip_pass_only,
                'next' => $next, 'deleted' => $day(TripWatch::shift($to, 1)),
                'min' => min($from, $local->copy()->addDay()->toDateString()), 'max' => TripWatch::seasonEnds($local, $this->tripIsSouthern($sub))];
        });
    }

    protected function tripIsSouthern(Subscription $sub): bool
    {
        return (bool) preg_match('#^(Australia/|Pacific/Auckland)#', (string) $sub->trip_zone);
    }

    /**
     * The trip a form posted: from, to, slugs or area (label, lat, lon) and within, zone, passes, passOnly;
     * or ['error' => message].
     */
    protected function tripFromPost(): array
    {
        $within = in_array(self::text('within'), TripWatch::WITHIN, true) ? self::text('within') : '100';
        $slugs = $area = null;
        $columns = ['id', 'slug', 'name', 'state', 'lat', 'lon', 'time_zone'];
        if (self::text('where') === 'near') {
            $area = $this->tripArea();
            if (isset($area['error'])) {
                return $area;
            }
            $resorts = Resort::isEnabled()->get($columns);
            $nearest = $resorts->sortBy(fn ($r) => ($r->lat - $area['lat']) ** 2 + (($r->lon - $area['lon']) * cos(deg2rad($area['lat']))) ** 2)->first();
            $range = TripFacts::inRange($resorts, $area['lat'], $area['lon'], $within);
            if ($range === null) {
                return ['error' => "Drive times aren't available this far from a town. Pick a distance instead."];
            }
            if (!$range) {
                return ['error' => 'No ski resort we track is within ' . TripFacts::withinText($within, post('units') === 'c' ? 'c' : 'f') . " of {$area['label']}. Try a wider distance."];
            }
        } else {
            $slugs = array_slice(array_values(array_unique(array_filter(explode(',', self::text('resorts')), fn ($s) => preg_match('/^[a-z0-9-]{1,80}$/', $s)))), 0, TripWatch::MAX_RESORTS);
            $found = $slugs ? Resort::isEnabled()->whereIn('slug', $slugs)->get($columns)->keyBy('slug') : collect();
            $slugs = array_values(array_filter($slugs, fn ($s) => $found->has($s)));
            if (!$slugs) {
                return ['error' => 'Pick a resort, or a town to look near.'];
            }
            $nearest = $found->get($slugs[0]);
            $resorts = collect($slugs)->map(fn ($s) => $found->get($s));
            $range = null;
        }
        $zone = $nearest->time_zone ?: TripPlanner::TIME_ZONE;
        [$from, $to] = [self::text('from'), self::text('to')];
        if ($problem = TripWatch::problem($from, $to, Carbon::now($zone), Hemisphere::southern($nearest->state))) {
            return ['error' => $problem];
        }
        // Their passes: this season's, or the trip's own when that's a later one.
        $passes = Passes::parseProducts(self::text('passes'), Carbon::parse("{$from} 12:00", Passes::TIME_ZONE));
        return compact('from', 'to', 'slugs', 'area', 'within', 'zone', 'resorts', 'range', 'passes') + ['passOnly' => $area && $passes && self::text('pass_only') !== ''];
    }

    /** Where a trip is near: the place we found for the form's last look, sealed (so a name in our emails is never someone's own words), or one to look up. */
    protected function tripArea(): array
    {
        if (self::text('area') !== '') {
            try {
                $area = json_decode(decrypt(self::text('area'), false), true);
            } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
                $area = null;
            }
            return isset($area['label'], $area['lat'], $area['lon']) ? $area : ['error' => 'Please look up your trip again.'];
        }
        $place = mb_substr(trim(self::text('place')), 0, 120);
        $point = is_numeric(post('lat')) && is_numeric(post('lon'));
        if ($place === '' && !$point) {
            return ['error' => 'Enter a town, or pick your resorts.'];
        }
        return AreaResolver::named($place, $point ? (float) post('lat') : null, $point ? (float) post('lon') : null);
    }

    /** How many resorts near a place are shown, and how many are looked at to find them. */
    const NEAREST = 6;
    const LOOKED_AT = 40;

    /** What the page shows for a trip (partials/trip-known.htm). */
    protected function knownNow(array $trip): array
    {
        $now = Carbon::now('UTC');
        $dates = TripWatch::dates($trip['from'], $trip['to']);
        $resorts = $trip['resorts']->keyBy('slug');
        $ratings = DayRatings::all();
        $rows = $closed = [];
        $total = 0;
        // A season whose passes we don't have yet: every resort, each saying so, rather than none.
        $unknown = $trip['passOnly'] && !TripFacts::passSeason($trip['from'], $trip['to']);
        $trip['passOnly'] = $trip['passOnly'] && !$unknown;
        foreach ($trip['range'] === null ? array_fill_keys($trip['slugs'], null) : $trip['range'] as $slug => $far) {
            $r = $resorts->get($slug);
            if ($trip['passOnly'] && !TripFacts::passes($slug, $r->state, $dates, [], $trip['passes'])['on']) {
                continue;
            }
            $total++;
            if (count($rows) >= self::NEAREST || $total > self::LOOKED_AT) {
                continue;
            }
            $facts = TripFacts::resort($r, $trip['from'], $trip['to'], $trip['passes'], $now);
            if ($far && count($facts['shut']) === count($dates)) {
                $closed[] = $r->name;
                continue;
            }
            $days = array_values(array_filter(DayRatings::days($slug, $now, $ratings), fn ($d) => in_array($d['date'], $dates, true)));
            $rows[] = $facts + ['slug' => $slug, 'name' => $r->name, 'state' => $r->state, 'url' => $r->url, 'far' => $far, 'days' => $days];
        }
        $rated = array_unique(array_merge(...array_map(fn ($r) => array_column($r['days'], 'date'), $rows ?: [['days' => []]])));
        $first = TripWatch::firstLook($trip['from']);
        $local = $now->copy()->setTimezone($trip['zone']);
        $today = $local->toDateString();
        $evening = $local->hour < GoodDays::UNTIL_HOUR - 1;
        return [
            'from' => $trip['from'], 'to' => $trip['to'], 'count' => count($dates), 'label' => Passes::rangeLabel([$trip['from'], $trip['to']]),
            'near' => $trip['area']['label'] ?? null, 'within' => $trip['within'], 'passOnly' => $trip['passOnly'], 'passUnknown' => $unknown, 'passes' => $trip['passes'],
            'sealed' => $trip['area'] ? encrypt(json_encode(array_intersect_key($trip['area'], ['label' => 1, 'lat' => 1, 'lon' => 1])), false) : null,
            'rows' => $rows, 'total' => $total, 'looked' => min($total, self::LOOKED_AT), 'closed' => $closed,
            'rated' => $rated ? TripFacts::days($rated) : null, 'ratedAll' => count($rated) === count($dates),
            'firstLook' => $first > $today ? Carbon::parse($first)->format('l, F j') : null,
            // The evening of the first email when it's that soon; when that's also the last, there's one.
            'start' => $evening ? 'this evening' : 'tomorrow evening',
            'once' => TripWatch::shift($today, $evening ? 1 : 2) >= $trip['from'],
            'whole' => TripWatch::wholeOn($trip['from'], $trip['to'], max($first, TripWatch::shift($today, $evening ? 0 : 1))) !== null,
            'canWrite' => TripWatch::canWrite($now, $trip['zone'], $trip['from']),
            'lastWord' => Carbon::parse(TripWatch::shift($trip['from'], -1))->format('l, F j'),
            'deleted' => Carbon::parse(TripWatch::shift($trip['to'], 1))->format('F j'),
        ];
    }
}
