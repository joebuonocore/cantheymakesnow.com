<?php namespace AlbrightLabs\CanTheyMakeSnow\Components;

use Carbon\Carbon;
use Cms\Classes\ComponentBase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use AlbrightLabs\CanTheyMakeSnow\Classes\AreaResolver;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowmakingFacts;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\Throttle;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscriber;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks;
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

    /** Where the sample weekend email on /alerts is for. */
    const SAMPLE = ['label' => 'Boston, MA', 'lat' => 42.36, 'lon' => -71.06, 'radius' => 200];

    /**
     * What Thursday's "where to ski this weekend" email would say today for a sample town, for people deciding
     * whether to sign up: SendWeekend::compose() (subject, rows, weekend), or null when there's nothing to
     * pick from. Worked out once an hour, from the resorts around it only.
     */
    public function weekendSample(): ?array
    {
        return \Cache::remember('weekend-sample', 3600, function () {
            [$lat, $lon] = [self::SAMPLE['lat'], self::SAMPLE['lon']];
            $resorts = SendWeekend::resorts(\AlbrightLabs\CanTheyMakeSnow\Models\Resort::isEnabled()->whereBetween('lat', [$lat - 3.2, $lat + 3.2])->whereBetween('lon', [$lon - 4.2, $lon + 4.2])->get());
            $dates = WeekendPicks::dates(\Carbon\Carbon::now('UTC'));
            $picks = WeekendPicks::pick($resorts, ['lat' => $lat, 'lon' => $lon, 'radius' => self::SAMPLE['radius']], $dates);
            if (!$picks) {
                return ['email' => null];
            }
            $sub = new Subscription();
            $sub->setRelation('subscriber', new Subscriber());
            [$sub->area_label, $sub->area_lat, $sub->area_lon, $sub->area_radius_mi] = [self::SAMPLE['label'], $lat, $lon, self::SAMPLE['radius']];
            $email = (new SendWeekend())->compose($sub, $picks, $dates);
            // Early in the week NOAA has no amounts for the weekend yet; by Thursday it does.
            foreach ($email['rows'] as &$row) {
                $row['snowLine'] = substr_count($row['snowLine'], 'no amount yet') === 3 ? 'each day\'s amount, in the forecast by Thursday' : $row['snowLine'];
            }
            unset($row);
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

        // Already confirmed: don't let anyone change someone else's settings;
        // send the owner their manage link instead.
        if ($subscription->exists && $subscription->confirmed_at && !$subscriber->unsubscribed_at) {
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
                $subscription->fill(array_intersect_key($data, array_flip(['snowmaking', 'snowmaking_min_tier', 'powder', 'powder_threshold_in', 'lifts', 'good_days'])));
        $subscription->confirmed_at = null;
        $subscription->updated_at = now();
        $subscription->save();

        $sent = $this->sendOnce("confirm:{$subscription->id}", 'albrightlabs.cantheymakesnow::mail.confirm', $subscriber, [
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
            'area_radius_mi' => (int) post('radius', 200),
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

        $area = AreaResolver::resolve($data['place'], $hasCoords ? (float) post('lat') : null, $hasCoords ? (float) post('lon') : null);
        if (isset($area['error'])) {
            return $this->reply(false, $area['error']);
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

        // Already confirmed, or at the limit: send the owner their manage link instead.
        $active = $subscription && $subscription->confirmed_at && !$subscriber->unsubscribed_at;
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
        $passes = Passes::parseProducts(self::text('passes'));
        $subscription->passes = $passes ? implode(',', $passes) : null;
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
        $subscription = preg_match('/^(area|news)-(\d+)$/', $confirmed, $m)
            ? $query->whereNull('resort_id')->whereKey((int) $m[2])->first()
            : $query->whereHas('resort', fn ($q) => $q->where('slug', $confirmed))->first();
        return $subscription?->placeLabel();
    }

    /**
     * Save the manage form: per-resort alert types and thresholds, units.
     */
    public function onSave()
    {
        $subscriber = $this->subscriberFromPost();
        $subscriber->units = post('units') === 'c' ? 'c' : 'f';
        $subscriber->save();

        // Only what the form shows: an alert still waiting to be confirmed keeps its choices.
        foreach ($subscriber->subscriptions()->whereNotNull('confirmed_at')->get() as $subscription) {
            $fields = (array) post("subs.{$subscription->id}", []);
            if (!$fields) {
                continue; // confirmed in another tab since this form was drawn (the rows it shows post their choices; pass sales with none ticked are kept as they are)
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
            // Unticking "only resorts on your passes" drops the limit (it's set again from the sign-up form).
            if ($subscription->isArea() && $subscription->passes && empty($fields['on_passes'])) {
                $subscription->passes = null;
            }
            $subscription->save();
        }

        return $this->refreshManage($subscriber, 'Saved.');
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
