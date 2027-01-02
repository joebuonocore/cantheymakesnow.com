<?php namespace AlbrightLabs\CanTheyMakeSnow\Models;

use Db;
use Model;
use Illuminate\Support\Facades\URL;

/**
 * Subscription Model: which alerts one subscriber wants for one resort, or
 * powder alerts for an area (any resort within area_radius_mi of a place;
 * resort_id is null), or a trip to watch (trip_from; TripWatch). Each new subscription is confirmed by its own emailed
 * link, and the last_* columns remember what was already sent so alerts
 * aren't repeated.
 */
class Subscription extends Model
{
    use \October\Rain\Database\Traits\Validation;

    const POWDER_THRESHOLDS = [3, 6, 12];
    const SNOWMAKING_TIERS = ['marginal', 'great'];
    /** Cache key, with the id: which form asked for an area or a resort in the last hour ('card' or 'form'), until it's confirmed (Alerts::onSubscribeArea, onSubscribe). */
    const ASKED = 'area-asked:';
    /** The weekend email, as confirmations name it. */
    const WEEKEND_WORDS = 'a Thursday email on where to ski this weekend';
    const CONFIRM_LINK_DAYS = 7;

    /** Days an unsubscribed address is kept, so "undo" on the manage page works; then it is deleted. */
    const UNSUBSCRIBED_DAYS = 30;
    const RADII = [100, 200, 300];
    const MAX_AREAS = 3;
    /** Good-day alerts: the days of the week a subscriber can pick, Monday first. */
    const GOOD_DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public $table = 'albrightlabs_cantheymakesnow_subscriptions';

    public $rules = [
        'snowmaking_min_tier' => 'in:marginal,great',
        'powder_threshold_in' => 'in:3,6,12',
        'area_radius_mi' => 'nullable|in:100,200,300',
    ];

    public $fillable = ['snowmaking', 'snowmaking_min_tier', 'powder', 'powder_threshold_in', 'lifts', 'good_days'];

    public $dates = [
        'confirmed_at',
        'last_snowmaking_start', 'last_snowmaking_end', 'last_snowmaking_sent_at',
        'last_powder_start', 'last_powder_end', 'last_powder_sent_at',
    ];

    public $belongsTo = [
        'subscriber' => Subscriber::class,
        'resort' => Resort::class,
    ];

    /**
     * Confirmed, wanting at least one alert type, with an active subscriber
     * and either an enabled resort or an area.
     */
    public function scopeActive($query)
    {
        return $query->whereNotNull('confirmed_at')
            ->where(fn ($q) => $q->where('snowmaking', true)->orWhere('powder', true)->orWhere('lifts', true)->orWhere('weekend', true)->orWhereNotNull('pass_news')->orWhereNotNull('good_days')->orWhereNotNull('trip_from'))
            ->whereHas('subscriber', fn ($q) => $q->active())
            ->where(fn ($q) => $q->whereNull('resort_id')->orWhereHas('resort', fn ($r) => $r->isEnabled()));
    }

    public function scopeAreas($query)
    {
        return $query->whereNull('resort_id')->whereNull('pass_news')->whereNull('trip_from');
    }

    public function isArea(): bool
    {
        return $this->resort_id === null && $this->pass_news === null && $this->trip_from === null;
    }

    /** Trips to watch (SendTrips): no resort of their own, and never an area alert. */
    public function scopeTrips($query)
    {
        return $query->whereNotNull('trip_from');
    }

    public function isTrip(): bool
    {
        return $this->trip_from !== null;
    }

    /** A trip's first and last day, as Y-m-d. */
    public function tripDates(): array
    {
        return [substr((string) $this->trip_from, 0, 10), substr((string) $this->trip_to, 0, 10)];
    }

    /** The resorts someone picked for a trip (none near a place). */
    public function tripSlugs(): array
    {
        return array_values(array_filter(explode(',', (string) $this->trip_slugs)));
    }

    /** What a trip was last told (TripWatch::next). */
    public function tripState(): array
    {
        return json_decode((string) $this->trip_state, true) ?: [];
    }

    /** "your trip to Stowe, VT and Jay Peak, VT, Feb 14–17" or "your trip near Denver, CO, Feb 14–17"; resorts no longer listed are left out. */
    public function tripLabel(): string
    {
        $days = \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::rangeLabel($this->tripDates());
        if ($this->area_label) {
            return "your trip near {$this->area_label}, {$days}";
        }
        $names = Resort::isEnabled()->whereIn('slug', $this->tripSlugs())->get(['slug', 'name', 'state'])->keyBy('slug');
        $names = array_values(array_filter(array_map(fn ($slug) => $names->get($slug)?->label, $this->tripSlugs())));
        return 'your trip' . ($names ? ' to ' . \AlbrightLabs\CanTheyMakeSnow\Classes\ResortHub::listWords($names) : '') . ", {$days}";
    }

    /** Whether confirming this trip would be one too many (TripWatch::MAX_TRIPS). Someone who had stopped everything starts again with this one. */
    public function isTripTooMany(): bool
    {
        return $this->isTrip() && !$this->confirmed_at && !$this->subscriber->unsubscribed_at
            && $this->subscriber->subscriptions()->trips()->whereNotNull('confirmed_at')->count() >= \AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch::MAX_TRIPS;
    }

    /**
     * Trips that are over are deleted, confirmed or not, the day after their last one (SendTrips, hourly).
     * An address with nothing left goes by the usual rules (prunePending). Returns how many.
     */
    public static function endTrips(\Carbon\Carbon $now): int
    {
        $over = static::trips()->where('trip_to', '<=', $now->copy()->utc()->toDateString())->get()
            ->filter(fn ($s) => $now->copy()->setTimezone($s->trip_zone ?: 'America/New_York')->toDateString() > $s->tripDates()[1]);
        return $over->isEmpty() ? 0 : static::whereIn('id', $over->pluck('id'))->delete();
    }

    /** Pass sale alerts (no resort or area): news about the passes in pass_news. */
    public function scopePassNews($query)
    {
        return $query->whereNotNull('pass_news');
    }

    public function isPassNews(): bool
    {
        return $this->pass_news !== null;
    }

    /** The pass ids this pass-news subscription follows (epic, ikon, …), valid this season or later. */
    public function newsPassIds(): array
    {
        $known = [];
        foreach (\AlbrightLabs\CanTheyMakeSnow\Classes\Passes::seasons() as $season) {
            $known += array_fill_keys(array_keys($season['passes']), true);
        }
        return array_values(array_filter(explode(',', (string) $this->pass_news), fn ($id) => isset($known[$id])));
    }

    /** "Epic and Ikon" for a pass-news subscription. */
    public function newsPassNames(): string
    {
        return \AlbrightLabs\CanTheyMakeSnow\Classes\ResortHub::listWords($this->newsPassList(), 'and');
    }

    protected function newsPassList(): array
    {
        $names = [];
        foreach (\AlbrightLabs\CanTheyMakeSnow\Classes\Passes::seasons() as $season) {
            foreach ($season['passes'] as $id => $pass) {
                $names[$id] = $pass['short'] ?? preg_replace('/ Pass$/', '', $pass['name']);
            }
        }
        return array_map(fn ($id) => $names[$id], $this->newsPassIds());
    }

    /** Event keys already sent (see SendPassNews). */
    public function passNewsSent(): array
    {
        return json_decode((string) $this->pass_news_sent, true) ?: [];
    }

    /** The subscriber's units: 'f' (°F, inches, miles) or 'c' (°C, cm, km). */
    public function units(): string
    {
        return $this->subscriber?->units === 'c' ? 'c' : 'f';
    }

    /** "200 miles" or "320 km", as the sign-up form says it. */
    public static function radius(int $miles, string $units): string
    {
        return $units === 'c' ? (int) (round($miles * 1.609344 / 10) * 10) . ' km' : "{$miles} miles";
    }

    /**
     * "Killington Resort, VT" or "resorts within 200 miles of Albany, NY".
     */
    public function placeLabel(): string
    {
        if ($this->isPassNews()) {
            return $this->newsPassNames() . (array_filter($this->newsPassList(), [\AlbrightLabs\CanTheyMakeSnow\Classes\Passes::class, 'namesItself']) ? ' sales' : ' pass sales');
        }
        if ($this->isTrip()) {
            return $this->tripLabel();
        }
        return $this->isArea()
            ? 'resorts within ' . self::radius((int) $this->area_radius_mi, $this->units()) . " of {$this->area_label}"
            : (string) $this->resort?->label;
    }

    /**
     * Signed on the relative path (checked with hasValidSignature(false)),
     * so http/https or host differences behind a proxy can't break it.
     */
    public function confirmUrl(?string $add = null, array $passIds = []): string
    {
        // ($add: 'weekend' or addGood(), for a link that adds only that to alerts already on, and $passIds whose blackout days it skips: add().
        // The passes themselves stay here, under a key that says nothing: an address ends up in logs.)
        $path = URL::temporarySignedRoute('ctms.alerts.confirm', $this->confirmUntil(),
            ['subscription' => $this->id] + ($add ? ['add' => $add] : []) + ($add && $passIds ? ['with' => $this->keepPasses($passIds)] : []), false);
        return url($path);
    }

    /** When its link to confirm stops working: in a week, or once it's too late to write about a trip. */
    public function confirmUntil(): \Carbon\Carbon
    {
        $week = now()->addDays(self::CONFIRM_LINK_DAYS);
        return $this->isTrip() ? $week->min(\AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch::until($this->trip_zone, $this->tripDates()[0])) : $week;
    }

    /** Passes for a link's "with", kept as long as the link works. */
    protected function keepPasses(array $passIds): string
    {
        $key = substr(hash_hmac('sha256', $this->id . ':' . implode(',', $passIds), (string) config('app.key')), 0, 16);
        self::linkStore()->put('alert-passes:' . $key, implode(',', $passIds), now()->addDays(self::CONFIRM_LINK_DAYS + 1));
        return $key;
    }

    /** What keepPasses() kept, as "ikon-base,ikon", or null (the page and the button then both go without). */
    public static function keptPasses($key): ?string
    {
        return is_string($key) && preg_match('/^[0-9a-f]{16}$/', $key) ? self::linkStore()->get('alert-passes:' . $key) : null;
    }

    /** (The store a release doesn't empty.) */
    protected static function linkStore()
    {
        return \Cache::store('kept');
    }

    /** Good days as a link's "add": 'good-sat-sun' for "sat,sun". */
    public static function addGood(string $days): string
    {
        return 'good-' . str_replace(',', '-', $days);
    }

    /**
     * What a confirm link's "add" turns on, on top of the alerts already on: the weekend email, or good days (with
     * the days there are). Nothing is saved here. After stopping everything, it brings back that and nothing else,
     * unless the place has been asked for again since.
     */
    public function add($add, $passes = null): void
    {
        $days = is_string($add) && str_starts_with($add, 'good-') ? self::parseGoodDays(str_replace('-', ',', substr($add, 5))) : null;
        if ($add !== 'weekend' && !$days) {
            return;
        }
        if ($this->subscriber->unsubscribed_at && $this->confirmed_at) {
            $this->forceFill(['powder' => false, 'snowmaking' => false, 'lifts' => false, 'weekend' => false, 'good_days' => null] + ($this->isArea() ? [] : ['passes' => null]));
        }
        if (!$days) {
            $this->weekend = true;
            return;
        }
        // Days they already get keep their own rule about passes.
        if (!$this->goodDays()) {
            $this->passes = implode(',', \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::parseProducts($passes)) ?: null;
        }
        $this->good_days = self::parseGoodDays(array_merge($this->goodDays(), explode(',', $days)));
    }

    /** What such a link adds, in words ("an email the evening before a Good or Powder day (Sat, Sun)"), or null when it adds nothing. */
    public function describeAdd($add, $passes = null): ?string
    {
        if ($add === 'weekend') {
            return $this->describeWeekend();
        }
        $only = new self();
        $only->resort_id = $this->resort_id;
        $only->setRelation('subscriber', new Subscriber());
        $only->add($add, $passes);
        if ($this->goodDays() && !$this->subscriber->unsubscribed_at) {
            $only->passes = $this->passes;
        }
        return $only->goodDays() ? 'an email ' . $only->describeGood() : null;
    }

    /** "8 PM tonight, Eastern": when a link that works for under a day stops (a trip that starts tomorrow), or null. */
    public function confirmStops(): ?string
    {
        $until = $this->confirmUntil();
        return $until->lt(now()->addDay()) ? \AlbrightLabs\CanTheyMakeSnow\Classes\TripWatch::clockWords($until, now(), $this->trip_zone ?: 'America/New_York') : null;
    }

    /**
     * Turn this alert on. For someone who had unsubscribed from everything,
     * only this alert starts: the ones they stopped stay off.
     */
    public function confirm(): void
    {
        Db::transaction(function () {
            $subscriber = $this->subscriber;
            if ($subscriber->unsubscribed_at) {
                $subscriber->subscriptions()->where('id', '!=', $this->id)->update(['confirmed_at' => null]);
            }
            $this->confirmed_at = $this->confirmed_at ?: now();
            $this->save();
            $subscriber->confirmed_at = $subscriber->confirmed_at ?: now();
            $subscriber->unsubscribed_at = null;
            $subscriber->save();
        });
        \Cache::forget(self::ASKED . $this->id);
    }

    public function describeWeekend(): string
    {
        return $this->onPasses(self::WEEKEND_WORDS);
    }

    private function onPasses(string $text): string
    {
        return $this->isArea() && $this->passNames() ? $text . ' at resorts on your ' . $this->passNames() : $text;
    }

    public function describe(): string
    {
        if ($this->isPassNews()) {
            return 'when passes go on sale and, where a pass gives its dates, a few days before prices rise and before sales end';
        }
        if ($this->isTrip()) {
            return 'a first look when the forecast reaches your days, one when every day has a forecast, one when a day\'s rating changes, and a last word the evening before you go';
        }
        $parts = [];
        if ($this->snowmaking) {
            $parts[] = $this->snowmaking_min_tier === 'great' ? 'great snowmaking windows' : 'snowmaking windows';
        }
        if ($this->powder) {
            $parts[] = 'powder (' . ($this->units() === 'c' ? (int) round($this->powder_threshold_in * 2.54) . ' cm' : "{$this->powder_threshold_in}\u{2033}") . '+ in 48 hours)';
        }
        if ($this->lifts) {
            $parts[] = 'lifts or new terrain opening';
        }
        if ($this->weekend) {
            $parts[] = self::WEEKEND_WORDS;
        }
        if ($this->goodDays()) {
            $parts[] = $this->describeGood();
        }
        $text = count($parts) > 1 ? implode(', ', array_slice($parts, 0, -1)) . ' and ' . end($parts) : ($parts[0] ?? 'nothing');
        return $this->onPasses($text);
    }

    /** "the evening before a Good or Powder day (Sat, Sun), except when your Ikon Base Pass is blacked out there" */
    private function describeGood(): string
    {
        $skips = $this->blackoutWords();
        return 'the evening before a Good or Powder day (' . implode(', ', array_map('ucfirst', $this->goodDays())) . ')' . ($skips ? ", except when your {$skips} there" : '');
    }

    /**
     * A resort's good days can skip the ones the visitor's passes are blacked out: "Ikon Base Pass is blacked out", or
     * "Ikon Base Pass and Epic Local Pass are both blacked out" (one that still works is enough to go). Null without.
     */
    public function blackoutWords(): ?string
    {
        $names = $this->isArea() ? [] : self::passList($this->passIds());
        return $names ? \AlbrightLabs\CanTheyMakeSnow\Classes\ResortHub::listWords($names, 'and') . [1 => ' is', 2 => ' are both', 3 => ' are all'][min(3, count($names))] . ' blacked out' : null;
    }

    /**
     * Sign-ups never confirmed, once their link has expired (plus a day), and subscribers left with
     * no alerts and never unsubscribed: we don't keep addresses nobody confirmed. And everyone who
     * unsubscribed over UNSUBSCRIBED_DAYS ago, with their alerts, unless they've just signed up again
     * and still have a link to confirm. Returns the counts.
     */
    public static function prunePending(?\Carbon\Carbon $now = null): array
    {
        $cutoff = ($now ?? \Carbon\Carbon::now())->copy()->subDays(self::CONFIRM_LINK_DAYS + 1);
        // By when it was last asked for: signing up again reuses the row (Alerts touches it).
        $subscriptions = static::whereNull('confirmed_at')->where('updated_at', '<', $cutoff)->delete();
        $subscribers = Subscriber::whereNull('unsubscribed_at')->where('created_at', '<', $cutoff)
            ->whereDoesntHave('subscriptions')->delete();
        $unsubscribed = Subscriber::where('unsubscribed_at', '<', ($now ?? \Carbon\Carbon::now())->copy()->subDays(self::UNSUBSCRIBED_DAYS))
            ->whereDoesntHave('subscriptions', fn ($q) => $q->where('updated_at', '>=', $cutoff))->delete();
        return [$subscriptions, $subscribers, $unsubscribed];
    }

    /** Good-day alerts: the picked days of the week, as GOOD_DAYS codes (none when off). */
    public function goodDays(): array
    {
        return array_values(array_intersect(self::GOOD_DAYS, explode(',', (string) $this->good_days)));
    }

    /** Days of the week from a form ("sat,sun" or ['sat', 'sun']) as stored: "sat,sun", or null for none. */
    public static function parseGoodDays($value): ?string
    {
        $days = is_array($value) ? $value : explode(',', (string) $value);
        $days = array_values(array_intersect(self::GOOD_DAYS, array_map(fn ($d) => strtolower(trim((string) $d)), $days)));
        return $days ? implode(',', $days) : null;
    }

    /** The passes kept with an alert: an area's emails keep to their resorts, a resort's good days skip their blackout dates. */
    public function passIds(): array
    {
        return \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::parseProducts($this->passes);
    }

    private static function passList(array $ids): array
    {
        return array_map(fn ($id) => \AlbrightLabs\CanTheyMakeSnow\Classes\Passes::product($id)['product']['name'], $ids);
    }

    /** "Ikon Pass or Epic Local Pass", or null without a limit. */
    public function passNames(): ?string
    {
        return self::passWords($this->passIds()) ?: null;
    }

    /** "Ikon Pass or Epic Local Pass" for some pass ids ('' for none). */
    public static function passWords(array $ids): string
    {
        return \AlbrightLabs\CanTheyMakeSnow\Classes\ResortHub::listWords(self::passList($ids), 'or');
    }
}
