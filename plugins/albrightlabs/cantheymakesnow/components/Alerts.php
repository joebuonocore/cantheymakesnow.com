<?php namespace AlbrightLabs\CanTheyMakeSnow\Components;

use Carbon\Carbon;
use Cms\Classes\ComponentBase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use AlbrightLabs\CanTheyMakeSnow\Classes\AreaResolver;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayRatings;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayVerdict;
use AlbrightLabs\CanTheyMakeSnow\Classes\Nearby;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\Throttle;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscriber;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks;
use AlbrightLabs\CanTheyMakeSnow\Classes\TripPlanner;
use AlbrightLabs\CanTheyMakeSnow\Classes\AreaAlerts;
use AlbrightLabs\CanTheyMakeSnow\Console\SendWeekend;

/**
 * Alerts Component
 *
 * Email alert signup on resort results (onSubscribe), area powder alerts
 * (onSubscribeArea) and the /alerts page: manage subscriptions by token, and
 * confirm before unsubscribing. Every new subscription is confirmed by its
 * own emailed link, so nobody can be signed up without their say-so.
 */
class Alerts extends ComponentBase
{
    use \AlbrightLabs\CanTheyMakeSnow\Traits\TripAlerts; // trips to watch: sign-up and the manage page

    const RESEND_SECONDS = 600;

    /** At most this many sign-up emails an hour to one address, however many resorts or areas. */
    const MAILS_PER_ADDRESS_HOUR = 6;

    /** Unconfirmed sign-ups an address can have at once. */
    const MAX_PENDING = 10;

    public function componentDetails()
    {
        return [
            'name' => 'Alerts',
            'description' => 'Snowmaking and powder email alert signup and management.',
        ];
    }

    public function defineProperties()
    {
        return [];
    }

    public function onRun()
    {
        $action = $this->param('action');
        $this->page['linkExpired'] = (bool) get('expired');
        if ($action === 'confirm') {
            // Show the confirm button; pressing it posts to this same signed URL (routes.php).
            $subscription = request()->hasValidSignature(false) ? Subscription::with(['subscriber', 'resort'])->find($this->param('token')) : null;
            $this->page['alertsAction'] = $subscription ? 'confirm' : null;
            $this->page['subscription'] = $subscription;
            // A link that adds the weekend email or good days to alerts already on (Subscription::confirmUrl): what it adds, in words.
            $this->page['adding'] = $subscription && $subscription->confirmed_at ? $subscription->describeAdd(get('add'), Subscription::keptPasses(get('with'))) : null;
            if ($subscription && !$subscription->confirmed_at) {
                $subscription->add(get('add'), Subscription::keptPasses(get('with'))); // (not on any more: the button starts all of it, so the page names all of it; nothing is saved here)
            }
            $this->page['linkExpired'] = !$subscription;
            return;
        }
        if (!in_array($action, ['manage', 'unsubscribe'], true)) {
            return;
        }

        $subscriber = Subscriber::findByToken($this->param('token'));
        $this->page['alertsAction'] = $subscriber ? $action : 'invalid';
        $this->page['subscriber'] = $subscriber;
        $this->page['confirmedLabel'] = $subscriber && is_string(get('confirmed')) ? $this->confirmedLabel($subscriber, get('confirmed')) : null;
        $this->prepareManage($subscriber);
        $this->page->meta_title = 'Your alerts · Can They Make Snow?';
    }

    /** Big towns whose weekend picks stand for each part of the world on the sign-up card; the first is /alerts' sample. */
    const TOWNS = ['us' => ['label' => 'Boston, MA', 'lat' => 42.36, 'lon' => -71.06], 'eu' => ['label' => 'Munich', 'lat' => 48.14, 'lon' => 11.58], 'jp' => ['label' => 'Tokyo', 'lat' => 35.68, 'lon' => 139.77]];
    const TOWN_RADIUS = 200;

    /**
     * A place's picks for the coming weekend (WeekendPicks::pick), its days, and its time zone, from the resorts
     * around it only. With $passIds, as the email does it: only resorts on them, without the days they're blacked out.
     */
    public static function weekendNear(float $lat, float $lon, array $passIds = [], int $radius = self::TOWN_RADIUS): array
    {
        $tall = $radius / 62.5; // (degrees, with a little to spare)
        $wide = $tall / max(0.3, cos(deg2rad($lat)));
        $resorts = SendWeekend::resorts(Resort::isEnabled()->whereBetween('lat', [$lat - $tall, $lat + $tall])->whereBetween('lon', [$lon - $wide, $lon + $wide])->get());
        $area = ['lat' => $lat, 'lon' => $lon, 'radius' => $radius];
        $timeZone = TripPlanner::timeZone($resorts, $area);
        $dates = WeekendPicks::dates(\Carbon\Carbon::now('UTC'), $timeZone);
        $access = $passIds ? Passes::combinedAccess($passIds) : null;
        $picks = WeekendPicks::pick($resorts, $area, $dates, $access === null ? null : array_map(fn ($a) => $a['blackouts'], $access));
        return [$access === null ? $picks : WeekendPicks::markNotValid($picks, $access), $dates, $timeZone];
    }

    /**
     * How far the weekend email looks when nobody picked a distance: 200 miles, or 300 where the nearest resort (the
     * nearest on $passIds, where there are some) is further. [that radius, miles to that resort (null without one)].
     */
    public static function reach(float $lat, float $lon, array $passIds = []): array
    {
        $on = $passIds ? Passes::combinedAccess($passIds) : null;
        $nearest = Resort::isEnabled()->toBase()->get(['slug', 'lat', 'lon'])->filter(fn ($r) => $on === null || isset($on[$r->slug]))
            ->min(fn ($r) => AreaAlerts::distanceMi($lat, $lon, (float) $r->lat, (float) $r->lon));
        return [$nearest > self::TOWN_RADIUS ? max(Subscription::RADII) : self::TOWN_RADIUS, $nearest];
    }

    /**
     * The sign-up card's preview for a visitor's own place (routes.php): 'pick' (WeekendPicks::preview() or null), and
     * with passes that have no resort in reach, 'none' => that reach in miles, so the card can say so.
     */
    public static function weekendPreview(float $lat, float $lon, array $passIds = []): array
    {
        [$radius, $nearest] = self::reach($lat, $lon, $passIds);
        if ($passIds && ($nearest === null || $nearest > $radius)) {
            return ['pick' => null, 'none' => $radius];
        }
        [$picks, , $timeZone] = self::weekendNear($lat, $lon, $passIds, $radius);
        return ['pick' => WeekendPicks::preview($picks, Carbon::now('UTC'), $timeZone)];
    }

    /** "Should I go?" on a resort's page, and then: the hills nearby rated higher on the same days (Nearby::find). $verdict: the page's own (DayVerdict::build). */
    public function nearby($verdict, $slug, $lat, $lon): ?array
    {
        $kept = DayVerdict::stored(is_array($verdict) ? $verdict : null)['days'] ?? [];
        return $kept && is_numeric($lat) && is_numeric($lon) ? Nearby::find((string) $slug, (float) $lat, (float) $lon, $kept, DayRatings::all()) : null;
    }

    /** The sign-up card's preview for each of TOWNS ('us' => WeekendPicks::preview(), 'town', and its point, for the same on a visitor's passes), without those that have none. Worked out once an hour. */
    public function weekendTeasers(): array
    {
        return array_filter(Cache::remember('weekend-previews', 3600, fn () => array_map(function ($town) {
            [$picks, , $timeZone] = self::weekendNear($town['lat'], $town['lon']);
            $preview = WeekendPicks::preview($picks, \Carbon\Carbon::now('UTC'), $timeZone);
            return $preview ? $preview + ['town' => preg_replace('/,.*/', '', $town['label']), 'lat' => $town['lat'], 'lon' => $town['lon']] : null;
        }, self::TOWNS)));
    }

    /**
     * What Thursday's "where to ski this weekend" email would say today for a sample town, for people deciding
     * whether to sign up: SendWeekend::compose() (subject, rows, weekend), or null when there's nothing to
     * pick from. Worked out once an hour.
     */
    public function weekendSample(): ?array
    {
        return Cache::remember('weekend-email-sample', 3600, function () {
            $town = self::TOWNS['us'];
            [$picks, $dates, $timeZone] = self::weekendNear($town['lat'], $town['lon']);
            if (!$picks) {
                return ['email' => null];
            }
            $sub = new Subscription();
            $sub->setRelation('subscriber', new Subscriber());
            [$sub->area_label, $sub->area_lat, $sub->area_lon, $sub->area_radius_mi] = [$town['label'], $town['lat'], $town['lon'], self::TOWN_RADIUS];
            $email = (new SendWeekend())->compose($sub, $picks, $dates);
            // Shown any day of the week, so only the days it has numbers for: on a Tuesday none has its snow yet, on a Saturday Friday is over.
            $known = fn (?string $line) => implode(' · ', array_filter(explode(' · ', (string) $line), fn ($part) => $part !== '' && !preg_match('/ (n\/a|no amount yet)$|^no amounts yet$/', $part))) ?: null;
            foreach ($email['rows'] as &$row) {
                [$row['snowLine'], $row['smLine']] = [$known($row['snowLine']), $known($row['smLine'])];
            }
            unset($row);
            // (On a Saturday, one without a rating is over, not still to come.)
            $email['satOver'] = \Carbon\Carbon::now($timeZone)->isSaturday();
            // The same rows as the site's table shows them (partials/weekend-table.htm).
            $email['table'] = array_map(fn ($r, $p) => [
                'name' => $r['name'], 'state' => Resort::stateLabel($r['state']) . ($r['distance'] ? "\u{A0}·\u{A0}" . str_replace(' ', "\u{A0}", $r['distance']) : ''), 'url' => $p['url'], 'sat' => $r['days']['sat']['rating'], 'sun' => $r['days']['sun']['rating'],
                'more' => array_values(array_filter([$r['snowLine'] ? 'New snow: ' . $r['snowLine'] : null, $r['smLine'] ? 'Cold enough to make snow: ' . $r['smLine'] : null, $r['bestLine']])),
            ], $email['rows'], $picks);
            return ['email' => $email];
        })['email'];
    }

    /**
     * Signup from a resort result. Always answers with a message for the
     * form; never reveals whether an address is already subscribed beyond
     * "check your inbox".
     */
    public function onSubscribe()
    {
        $data = [
            'email' => trim(self::text('email')),
            'resort' => self::text('resort'),
            'snowmaking' => (bool) post('snowmaking'),
            'snowmaking_min_tier' => self::text('snowmaking_min_tier') ?: 'marginal',
            'powder' => (bool) post('powder'),
            'powder_threshold_in' => (int) post('powder_threshold_in', 6),
            'lifts' => (bool) post('lifts'),
            'good_days' => Subscription::parseGoodDays(self::text('good_days')),
            'units' => post('units') === 'c' ? 'c' : 'f',
        ];
        // The one-field form under "Should I go?" asks for good days and nothing else.
        $card = (bool) post('only_good');

        // The hidden "website" field is only ever filled in by bots: say the usual thing, do nothing.
        if (self::text('website') !== '') {
            return $this->reply(true, 'Almost done. Check your inbox for a link to confirm.');
        }
        $validator = Validator::make($data, [
            'email' => 'required|email|max:254|not_regex:/["<>]/',
            'resort' => 'required',
            'snowmaking_min_tier' => 'in:' . implode(',', Subscription::SNOWMAKING_TIERS),
            'powder_threshold_in' => 'in:' . implode(',', Subscription::POWDER_THRESHOLDS),
        ]);
        if ($validator->fails()) {
            return $this->reply(false, 'Please enter a valid email address.');
        }
        $resort = Resort::isEnabled()->where('slug', $data['resort'])->first();
        if (!$resort) {
            return $this->reply(false, 'Alerts are only available for ski resorts.');
        }
        // No snowmaking alerts where there are no snow guns; lift alerts only where we read a status feed.
        $data['snowmaking'] = $data['snowmaking'] && !SnowmakingFacts::natural($resort->slug);
        $data['lifts'] = $data['lifts'] && isset(LiftStatus::sources()[$resort->slug]);
        if (!$data['snowmaking'] && !$data['powder'] && !$data['lifts'] && !$data['good_days']) {
            return $this->reply(false, 'Pick at least one kind of alert.');
        }
        // Good days that skip the ones their passes are blacked out: kept with the alert, only the passes that cover this resort.
        $passes = $data['good_days'] && ($ids = Passes::parseProducts(self::text('passes'))) ? Passes::combinedAccess($ids)[$resort->slug]['products'] ?? [] : [];
        if (!Throttle::subscribe()) {
            return $this->reply(false, 'Too many signups from your connection. Please try again later.');
        }

        $subscriber = Subscriber::firstOrNew(['email' => strtolower($data['email'])]);
        if (!$subscriber->exists) {
            $subscriber->units = $data['units'];
            $subscriber->save();
        }

        $subscription = Subscription::where(['subscriber_id' => $subscriber->id, 'resort_id' => $resort->id])->first() ?: new Subscription();
        $subscription->subscriber_id = $subscriber->id;
        $subscription->resort_id = $resort->id;
        $inbox = "Check {$subscriber->email} for a link to confirm.";

        $active = $subscription->exists && $subscription->confirmed_at && !$subscriber->unsubscribed_at;
        // Good days (or more of them) added to alerts they already get here: a link that adds just that.
        if ($active && $data['good_days'] && !$data['snowmaking'] && !$data['powder'] && !$data['lifts']
            && array_diff(explode(',', $data['good_days']), $subscription->goodDays())) {
            $add = Subscription::addGood($data['good_days']);
            $sent = $this->sendOnce("add:{$subscription->id}:{$add}:" . implode(',', $passes), 'albrightlabs.cantheymakesnow::mail.confirm', $subscriber, [
                'resort' => $resort->label, 'what' => $subscription->describeAdd($add, implode(',', $passes)), 'confirmUrl' => $subscription->confirmUrl($add, $passes), 'days' => Subscription::CONFIRM_LINK_DAYS,
            ]);
            return $sent ? $this->reply(true, "Almost done. {$inbox}") : $this->reply(false, "We couldn't send email just now. Please try again in a few minutes.");
        }
        // Already confirmed: don't let anyone change someone else's settings;
        // send the owner their manage link instead.
        if ($active) {
            $sent = $this->sendOnce("manage:{$subscriber->id}", 'albrightlabs.cantheymakesnow::mail.manage', $subscriber, [
                'resort' => $resort->label,
                'manageUrl' => $subscriber->manageUrl(),
            ]);
            if (!$sent) {
                return $this->reply(false, "We couldn't send email just now. Please try again in a few minutes.");
            }
            return $this->reply(true, "Almost done. {$inbox}");
        }

        if (!$subscription->exists && $subscriber->subscriptions()->whereNull('confirmed_at')->count() >= self::MAX_PENDING) {
            return $this->reply(true, "Almost done. {$inbox}");
        }
        // Asked for within the hour and not confirmed yet (ASKED): the page has two forms, and the one-field one adds its
        // good days to what the other asked for. The full form is the whole choice.
        $adds = $card && $subscription->exists && !$subscription->confirmed_at && Cache::get(Subscription::ASKED . $subscription->id);
        $subscription->fill(array_intersect_key($data, array_flip($adds ? ['good_days'] : ['snowmaking', 'snowmaking_min_tier', 'powder', 'powder_threshold_in', 'lifts', 'good_days'])));
        if (!$adds) {
            $subscription->passes = implode(',', $passes) ?: null;
        }
        $subscription->confirmed_at = null;
        $subscription->updated_at = now();
        $subscription->save();
        Cache::put(Subscription::ASKED . $subscription->id, $card ? 'card' : 'form', 3600);

        // (Asked for something else since: the new words go out too.)
        $sent = $this->sendOnce("confirm:{$subscription->id}:" . md5($subscription->describe()), 'albrightlabs.cantheymakesnow::mail.confirm', $subscriber, [
            'resort' => $resort->label,
            'what' => $subscription->describe(),
            'confirmUrl' => $subscription->confirmUrl(),
            'days' => Subscription::CONFIRM_LINK_DAYS,
        ]);
        if (!$sent) {
            return $this->reply(false, "We couldn't send the confirmation email just now. Please try again in a few minutes.");
        }

        return $this->reply(true, "Almost done. {$inbox}");
    }

    /**
     * Area powder alert signup: "email me when any resort within 200 miles
     * of this place is forecast for 6 inches". The place is a resort name,
     * the visitor's coordinates (rounded) or a town we geocode.
     */
    public function onSubscribeArea()
    {
        $data = [
            'email' => trim(self::text('email')),
            'place' => trim(self::text('place')),
            // 'auto': the weekend email's card, which doesn't ask (200 miles, or 300 where the nearest resort is further).
            'area_radius_mi' => ($auto = self::text('radius') === 'auto') ? 200 : (int) post('radius', 200),
            'powder_threshold_in' => (int) post('powder_threshold_in', 6),
            'units' => post('units') === 'c' ? 'c' : 'f',
        ];
        if (self::text('website') !== '') {
            return $this->reply(true, 'Almost done. Check your inbox for a link to confirm.');
        }
        $validator = Validator::make($data, [
            'email' => 'required|email|max:254|not_regex:/["<>]/',
            'place' => 'max:120',
            'area_radius_mi' => 'in:' . implode(',', Subscription::RADII),
            'powder_threshold_in' => 'in:' . implode(',', Subscription::POWDER_THRESHOLDS),
        ]);
        if ($validator->fails()) {
            return $this->reply(false, 'Please enter a valid email address.');
        }
        $hasCoords = is_numeric(post('lat')) && is_numeric(post('lon'));
        if (!$data['place'] && !$hasCoords) {
            return $this->reply(false, 'Enter a town or use your location.');
        }
        // Powder alerts (on unless unticked), good-day alerts and the Thursday weekend email (opt-in).
        $powder = post('powder') === null ? true : (bool) self::text('powder');
        $weekend = (bool) self::text('weekend');
        $goodDays = Subscription::parseGoodDays(self::text('good_days'));
        if (!$powder && !$weekend && !$goodDays) {
            return $this->reply(false, 'Tick at least one: powder alerts, good ski days or the weekend email.');
        }
        if (!Throttle::subscribe()) {
            return $this->reply(false, 'Too many signups from your connection. Please try again later.');
        }

        $passes = Passes::parseProducts(self::text('passes'));
        $area = AreaResolver::named($data['place'], $hasCoords ? (float) post('lat') : null, $hasCoords ? (float) post('lon') : null);
        if (isset($area['error'])) {
            return $this->reply(false, $area['error']);
        }
        // Somewhere with no resort in reach would confirm and then never hear from us: say so now.
        [$far, $nearest] = self::reach($area['lat'], $area['lon'], $passes);
        if ($auto) {
            $data['area_radius_mi'] = $far;
        }
        if ($nearest === null || $nearest > $data['area_radius_mi']) {
            $within = Subscription::radius($data['area_radius_mi'], $data['units']);
            $any = $passes ? self::reach($area['lat'], $area['lon'])[1] : null;
            if ($any !== null && $any <= $data['area_radius_mi']) {
                return $this->reply(false, "No resort on your " . Subscription::passWords($passes) . " is within {$within} of {$area['label']}. Untick the pass box to get every resort.");
            }
            return $this->reply(false, "No ski resort we track is within {$within} of {$area['label']}. Try " . ($data['area_radius_mi'] < max(Subscription::RADII) ? 'a wider distance.' : 'a town nearer the mountains.'));
        }

        $subscriber = Subscriber::firstOrNew(['email' => strtolower($data['email'])]);
        if (!$subscriber->exists) {
            $subscriber->units = $data['units'];
            $subscriber->save();
        }
        $inbox = "Check {$subscriber->email} for a link to confirm.";

        $subscription = Subscription::areas()->where([
            'subscriber_id' => $subscriber->id,
            'area_lat' => $area['lat'],
            'area_lon' => $area['lon'],
        ])->first();
        $confirmedAreas = $subscriber->subscriptions()->areas()->whereNotNull('confirmed_at')->count();

        $active = $subscription && $subscription->confirmed_at && !$subscriber->unsubscribed_at;
        // The weekend email added to alerts they already get for that place: a link that adds just that.
        if ($active && $weekend && !$subscription->weekend && !$powder && !$goodDays) {
            // (One choice of resorts for all the alerts at a place: theirs cover any, so this one will too, whatever the card had ticked.)
            $any = self::text('passes') !== '' && !$subscription->passIds() ? ', at any resort there like your other alerts, not only on your passes' : '';
            $sent = $this->sendOnce("add-weekend:{$subscription->id}:" . ($any ? 'any' : ''), 'albrightlabs.cantheymakesnow::mail.confirm', $subscriber, [
                'resort' => $subscription->placeLabel(), 'what' => $subscription->describeWeekend() . $any, 'confirmUrl' => $subscription->confirmUrl('weekend'), 'days' => Subscription::CONFIRM_LINK_DAYS,
            ]);
            return $sent ? $this->reply(true, "Almost done. {$inbox}") : $this->reply(false, "We couldn't send email just now. Please try again in a few minutes.");
        }
        // Already confirmed, or at the limit: send the owner their manage link instead.
        if ($active || (!$subscription && $confirmedAreas >= Subscription::MAX_AREAS)) {
            $sent = $this->sendOnce("manage:{$subscriber->id}", 'albrightlabs.cantheymakesnow::mail.manage', $subscriber, [
                'resort' => $active ? $subscription->placeLabel() : $area['label'],
                'limit' => $active ? null : Subscription::MAX_AREAS,
                'manageUrl' => $subscriber->manageUrl(),
            ]);
            if (!$sent) {
                return $this->reply(false, "We couldn't send email just now. Please try again in a few minutes.");
            }
            return $this->reply(true, "Almost done. {$inbox}");
        }

        if (!$subscription && $subscriber->subscriptions()->whereNull('confirmed_at')->count() >= self::MAX_PENDING) {
            return $this->reply(true, "Almost done. {$inbox}");
        }
        // Asked for within the hour and not confirmed yet (ASKED): the page has two forms, and the second adds to the
        // first. The card asks for one email only, so the rest stays. The full form is the whole choice, except that
        // leaving the weekend email unticked there doesn't undo the card's.
        $asked = $subscription && !$subscription->confirmed_at ? Cache::get(Subscription::ASKED . $subscription->id) : null;
        $card = $auto || ($asked === 'card' && !$weekend);
        $weekend = $weekend || $card;
        if ($asked && $auto) {
            [$powder, $goodDays] = [(bool) $subscription->powder, $subscription->good_days];
            // (One limit for the whole place: the full form's, where it asked for more than this email.)
            $passes = $powder || $goodDays ? $subscription->passIds() : $passes;
            [$data['area_radius_mi'], $data['powder_threshold_in']] = [$subscription->area_radius_mi, $subscription->powder_threshold_in];
        }
        $subscription = $subscription ?: new Subscription();
        $subscription->subscriber_id = $subscriber->id;
        $subscription->resort_id = null;
        $subscription->area_label = $area['label'];
        $subscription->area_lat = $area['lat'];
        $subscription->area_lon = $area['lon'];
        $subscription->area_radius_mi = $data['area_radius_mi'];
        $subscription->snowmaking = false;
        $subscription->powder = $powder;
        $subscription->weekend = $weekend;
        $subscription->good_days = $goodDays;
        $subscription->powder_threshold_in = $data['powder_threshold_in'];
        // Only resorts on the visitor's saved passes, when they ask for that (sent from the browser).
        $subscription->passes = $passes ? implode(',', $passes) : null;
        $subscription->confirmed_at = null;
        $subscription->updated_at = now();
        $subscription->save();
        Cache::put(Subscription::ASKED . $subscription->id, $card ? 'card' : 'form', 3600);

        // (Asked for something more since: the new words go out too.)
        $sent = $this->sendOnce("confirm:{$subscription->id}:" . md5($subscription->placeLabel() . $subscription->describe()), 'albrightlabs.cantheymakesnow::mail.confirm', $subscriber, [
            'resort' => $subscription->placeLabel(),
            'what' => $subscription->describe(),
            'confirmUrl' => $subscription->confirmUrl(),
            'days' => Subscription::CONFIRM_LINK_DAYS,
        ]);
        if (!$sent) {
            return $this->reply(false, "We couldn't send the confirmation email just now. Please try again in a few minutes.");
        }

        return $this->reply(true, "Almost done. {$inbox}");
    }

    /**
     * Pass sale alerts: email when the chosen passes go on sale, before prices rise and
     * before sales end (SendPassNews). Double opt-in like every other alert.
     */
    public function onSubscribePassNews()
    {
        $email = trim(self::text('email'));
        if (self::text('website') !== '') {
            return $this->reply(true, 'Almost done. Check your inbox for a link to confirm.');
        }
        $validator = Validator::make(['email' => $email], ['email' => 'required|email|max:254|not_regex:/["<>]/']);
        if ($validator->fails()) {
            return $this->reply(false, 'Please enter a valid email address.');
        }
        $ids = array_values(array_intersect(explode(',', self::text('passes')), self::newsPassChoices()));
        if (!$ids) {
            return $this->reply(false, 'Pick at least one pass.');
        }
        if (!Throttle::subscribe()) {
            return $this->reply(false, 'Too many signups from your connection. Please try again later.');
        }

        $subscriber = Subscriber::firstOrNew(['email' => strtolower($email)]);
        if (!$subscriber->exists) {
            $subscriber->units = post('units') === 'c' ? 'c' : 'f';
            $subscriber->save();
        }
        $inbox = "Check {$subscriber->email} for a link to confirm.";

        // One pass-news subscription per address. Already confirmed: send the owner their manage
        // link (where they can tick more passes) rather than change it for whoever typed the address.
        $subscription = $subscriber->subscriptions()->passNews()->first();
        if ($subscription && $subscription->confirmed_at && !$subscriber->unsubscribed_at) {
            $sent = $this->sendOnce("manage:{$subscriber->id}", 'albrightlabs.cantheymakesnow::mail.manage', $subscriber, [
                'resort' => $subscription->placeLabel(),
                'limit' => null,
                'manageUrl' => $subscriber->manageUrl(),
            ]);
            return $sent ? $this->reply(true, "Almost done. {$inbox}") : $this->reply(false, "We couldn't send email just now. Please try again in a few minutes.");
        }
        if (!$subscription && $subscriber->subscriptions()->whereNull('confirmed_at')->count() >= self::MAX_PENDING) {
            return $this->reply(true, "Almost done. {$inbox}");
        }

        $subscription = $subscription ?: new Subscription();
        $subscription->subscriber_id = $subscriber->id;
        $subscription->resort_id = null;
        $subscription->snowmaking = false;
        $subscription->powder = false;
        $subscription->pass_news = implode(',', $ids);
        $subscription->confirmed_at = null;
        $subscription->updated_at = now();
        $subscription->save();

        $sent = $this->sendOnce("confirm:{$subscription->id}", 'albrightlabs.cantheymakesnow::mail.confirm', $subscriber, [
            'resort' => $subscription->placeLabel(),
            'what' => $subscription->describe(),
            'confirmUrl' => $subscription->confirmUrl(),
            'days' => Subscription::CONFIRM_LINK_DAYS,
        ]);
        if (!$sent) {
            return $this->reply(false, "We couldn't send the confirmation email just now. Please try again in a few minutes.");
        }
        return $this->reply(true, "Almost done. {$inbox}");
    }

    /** Pass ids someone can follow: this season's and any later season's passes. */
    public static function newsPassChoices(): array
    {
        $ids = [];
        foreach (Passes::seasons() as $season) {
            if ($season['ends'] >= Passes::today()) {
                $ids = array_merge($ids, array_keys($season['passes']));
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * What the confirm link just turned on, for the manage page notice:
     * a resort slug, or "area-{id}" for an area alert.
     */
    protected function confirmedLabel(Subscriber $subscriber, string $confirmed): ?string
    {
        $query = $subscriber->subscriptions()->with('resort');
        $subscription = preg_match('/^(area|news|trip)-(\d+)$/', $confirmed, $m)
            ? $query->whereNull('resort_id')->whereKey((int) $m[2])->first()
            : $query->whereHas('resort', fn ($q) => $q->where('slug', $confirmed))->first();
        return $subscription?->placeLabel();
    }

    /**
     * Save the manage form: per-resort alert types and thresholds, trips' days, units.
     */
    public function onSave()
    {
        $subscriber = $this->subscriberFromPost();
        $subscriber->units = post('units') === 'c' ? 'c' : 'f';
        $subscriber->save();
        $problems = $this->saveTrips($subscriber);

        // Only what the form shows: an alert still waiting to be confirmed keeps its choices.
        foreach ($subscriber->subscriptions()->whereNotNull('confirmed_at')->get() as $subscription) {
            $fields = (array) post("subs.{$subscription->id}", []);
            if (!$fields || $subscription->isTrip()) {
                continue; // (trips: saveTrips) confirmed in another tab since this form was drawn (the rows it shows post their choices; pass sales with none ticked are kept as they are)
            }
            if ($subscription->isPassNews()) {
                // Pass sale alerts: which passes (unticking them all keeps the row; Remove drops it).
                $ids = array_values(array_intersect(array_keys(array_filter((array) ($fields['passes'] ?? []))), self::newsPassChoices()));
                if ($ids) {
                    $subscription->pass_news = implode(',', $ids);
                    $subscription->save();
                }
                continue;
            }
            $subscription->snowmaking = !empty($fields['snowmaking']) && !SnowmakingFacts::natural($subscription->resort->slug ?? null);
            $subscription->powder = !empty($fields['powder']);
            $subscription->weekend = $subscription->isArea() && !empty($fields['weekend']);
            $subscription->lifts = !empty($fields['lifts']) && !$subscription->isArea() && isset(LiftStatus::sources()[$subscription->resort->slug ?? '']);
            $subscription->good_days = !empty($fields['good']) ? Subscription::parseGoodDays((array) ($fields['good_days'] ?? [])) : null;
            if (in_array($fields['snowmaking_min_tier'] ?? null, Subscription::SNOWMAKING_TIERS, true)) {
                $subscription->snowmaking_min_tier = $fields['snowmaking_min_tier'];
            }
            if (in_array((int) ($fields['powder_threshold_in'] ?? 0), Subscription::POWDER_THRESHOLDS, true)) {
                $subscription->powder_threshold_in = (int) $fields['powder_threshold_in'];
            }
            if ($subscription->isArea() && in_array((int) ($fields['radius'] ?? 0), Subscription::RADII, true)) {
                $subscription->area_radius_mi = (int) $fields['radius'];
            }
            // Unticking "only resorts on your passes", or a resort's "not on days your pass is blacked out", drops that (it's set again from the sign-up form).
            if ($subscription->passes && empty($fields['on_passes'])) {
                $subscription->passes = null;
            }
            $subscription->save();
        }

        return $this->refreshManage($subscriber, $problems ? implode(' ', $problems) . ' Everything else is saved.' : 'Saved.');
    }

    public function onRemove()
    {
        $subscriber = $this->subscriberFromPost();
        $subscriber->subscriptions()->where('id', (int) post('id'))->delete();
        return $this->refreshManage($subscriber, 'Removed.');
    }

    public function onUnsubscribeAll()
    {
        $subscriber = $this->subscriberFromPost();
        $subscriber->unsubscribed_at = Carbon::now();
        $subscriber->save();
        return $this->refreshManage($subscriber, "You're unsubscribed. You won't get any more alerts.");
    }

    public function onResubscribe()
    {
        $subscriber = $this->subscriberFromPost();
        $subscriber->unsubscribed_at = null;
        $subscriber->save();
        return $this->refreshManage($subscriber, 'Welcome back. Your alerts are on again.');
    }

    protected function subscriberFromPost(): Subscriber
    {
        $subscriber = Subscriber::findByToken(self::text('token'));
        if (!$subscriber) {
            throw new \ApplicationException('That link is no longer valid.');
        }
        return $subscriber;
    }

    protected function prepareManage(?Subscriber $subscriber): void
    {
        $this->page['subscriber'] = $subscriber;
        $confirmed = $subscriber ? $subscriber->subscriptions()->whereNotNull('confirmed_at')->with('resort')->get() : collect();
        $this->page['subscriptions'] = $confirmed->filter(fn ($s) => $s->resort_id !== null)->sortBy('resort.name')->values();
        $this->page['areaSubscriptions'] = $confirmed->filter(fn ($s) => $s->isArea())->sortBy('area_label')->values();
        $this->page['passNewsSubscriptions'] = $confirmed->filter(fn ($s) => $s->isPassNews())->values();
        $this->prepareTrips($confirmed);
        // Resorts with a lift status feed, which can have lift alerts.
        $this->page['statusSlugs'] = array_keys(LiftStatus::sources());
    }

    protected function refreshManage(Subscriber $subscriber, string $message): array
    {
        $this->prepareManage($subscriber->fresh());
        $this->page['alertsAction'] = 'manage';
        $this->page['alertsMessage'] = $message;
        return ['#alertsManage' => $this->controller->renderPartial('alerts-manage')];
    }

    /**
     * Send a transactional email unless the same one went out recently
     * (double clicks, repeated submits). Returns false if sending failed,
     * so the visitor can be told and retry.
     */
    protected function sendOnce(string $key, string $view, Subscriber $subscriber, array $vars): bool
    {
        $cacheKey = "ctms:mail:{$key}";
        if (!Cache::add($cacheKey, 1, self::RESEND_SECONDS)) {
            return true;
        }
        // One inbox can't be flooded with confirmations from many sign-ups; past the limit, quietly skip.
        if (!RateLimiter::attempt('ctms:mailto:' . sha1(strtolower($subscriber->email)), self::MAILS_PER_ADDRESS_HOUR, fn () => true, 3600)) {
            return true;
        }
        try {
            Mail::send($view, $vars + ['manageUrl' => $subscriber->manageUrl()], function ($message) use ($subscriber) {
                $message->to($subscriber->email);
            });
        } catch (\Throwable $e) {
            Cache::forget($cacheKey);
            Log::error('Alert signup email failed', ['view' => $view, 'subscriber' => $subscriber->id, 'error' => $e->getMessage()]);
            return false;
        }
        return true;
    }

    /** A posted value as a string ('' when missing or not a string, e.g. an array). */
    protected static function text(string $key): string
    {
        $value = post($key);
        return is_string($value) || is_numeric($value) ? (string) $value : '';
    }

        protected function reply(bool $ok, string $message): array
    {
        return ['ok' => $ok, 'message' => $message];
    }
}
