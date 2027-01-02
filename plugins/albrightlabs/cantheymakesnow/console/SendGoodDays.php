<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use AlbrightLabs\CanTheyMakeSnow\Classes\DayVerdict;
use AlbrightLabs\CanTheyMakeSnow\Classes\GoodDays;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\SnowBoard;
use AlbrightLabs\CanTheyMakeSnow\Classes\Units;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;

/**
 * Good-day alerts (GoodDays): between 5 and 9 PM local, for subscriptions that picked
 * tomorrow's weekday, an email when tomorrow is rated Good or Powder: at their resort (not when
 * their passes are blacked out there, if they chose that), or at resorts in their area (on their
 * passes, if they chose that). Once per day each.
 * Runs hourly; resort subscriptions use the resort's time zone, areas the nearest resort's.
 */
class SendGoodDays extends Command
{
    protected $signature = 'ctms:send-good-days
        {--dry-run : List what would be sent, without sending or recording it}
        {--email= : Only this subscriber}
        {--force : Any hour, and even if it already went out for tomorrow}';

    protected $description = 'Email good-day alerts: the evening before a Good or Powder day on the days subscribers picked';

    public function handle()
    {
        $now = Carbon::now('UTC');
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $query = Subscription::active()->whereNotNull('good_days')->with(['subscriber', 'resort']);
        if ($email = $this->option('email')) {
            $query->whereHas('subscriber', fn ($q) => $q->where('email', strtolower($email)));
        }
        $subs = $query->get();
        if ($subs->isEmpty()) {
            $this->info('No good-day subscribers.');
            return 0;
        }

        $cutoff = $now->copy()->subHours(SnowBoard::FRESH_HOURS);
        $resorts = Resort::isEnabled()->get()->map(fn (Resort $r) => [
            'slug' => $r->slug, 'name' => $r->name, 'state' => $r->state, 'url' => $r->url, 'lat' => (float) $r->lat, 'lon' => (float) $r->lon,
            'timeZone' => $r->time_zone ?: 'America/New_York',
            'fresh' => $r->last_checked_at && $r->last_checked_at->gte($cutoff),
            'verdict' => is_array($r->last_verdict) ? $r->last_verdict : null,
        ])->keyBy('slug')->all();

        $sent = 0;
        foreach ($subs as $sub) {
            try {
                $picks = $sub->isArea() ? $this->areaPicks($sub, $resorts, $now, $force) : $this->resortPick($sub, $resorts, $now, $force);
                if (!$picks) {
                    continue;
                }
                [$date, $rows] = $picks;
                $email = $this->compose($sub, $date, $rows);
                $this->line("{$sub->subscriber->email}: {$email['subject']}");
                if ($dryRun) {
                    continue;
                }
                $this->send($sub, $email);
                $sub->good_sent_on = $date;
                $sub->save();
                $sent++;
            } catch (\Throwable $e) {
                $this->error("good-day alert {$sub->id}: {$e->getMessage()}");
                Log::error("Good-day alert {$sub->id} failed", ['exception' => $e]);
            }
        }
        $this->info(($dryRun ? 'Checked' : 'Sent') . ' ' . ($dryRun ? $subs->count() . ' subscriptions.' : "{$sent} good-day alerts."));
        return 0;
    }

    /** [tomorrow, [resort]] when tomorrow is picked, due and rated Good or better at the resort. */
    protected function resortPick(Subscription $sub, array $resorts, Carbon $now, bool $force): ?array
    {
        $r = $resorts[$sub->resort->slug ?? ''] ?? null;
        if (!$r || empty($r['fresh'])) {
            return null;
        }
        $date = $this->due($sub, $r['timeZone'], $now, $force);
        $day = $date ? GoodDays::goodDay($r['verdict'], $date) : null;
        // They asked us to skip days every one of their passes is blacked out (or not valid) there.
        $access = $day && $sub->passIds() ? Passes::combinedAccess($sub->passIds(), $now)[$r['slug']] ?? null : null;
        if ($access && self::blackedOut($access, $date)) {
            return null;
        }
        return $day ? [$date, [$r + ['day' => $day, 'distanceMi' => null]]] : null;
    }

    /** [tomorrow, resorts] when tomorrow is picked, due and some resort in the area is Good or better. */
    protected function areaPicks(Subscription $sub, array $resorts, Carbon $now, bool $force): ?array
    {
        $area = ['lat' => (float) $sub->area_lat, 'lon' => (float) $sub->area_lon, 'radius' => (int) $sub->area_radius_mi];
        // The area's time zone: its nearest resort's.
        $nearest = collect($resorts)->sortBy(fn ($r) => ($r['lat'] - $area['lat']) ** 2 + ($r['lon'] - $area['lon']) ** 2)->first();
        $date = $this->due($sub, $nearest['timeZone'] ?? 'America/New_York', $now, $force);
        if (!$date) {
            return null;
        }
        // Resorts on their passes that aren't blacked out that day.
        $onPasses = $sub->passIds() ? array_keys(array_filter(Passes::combinedAccess($sub->passIds(), $now),
            fn ($a) => !self::blackedOut($a, $date))) : null;
        $rows = GoodDays::inArea(array_values($resorts), $area, $date, $onPasses);
        return $rows ? [$date, $rows] : null;
    }

    /** Is a resort out on all of someone's passes that date? $access: its entry in Passes::combinedAccess(). */
    protected static function blackedOut(array $access, string $date): bool
    {
        return (bool) array_filter($access['blackouts'], fn ($r) => $r[0] <= $date && $date <= $r[1]);
    }

    /** Tomorrow's date when it's evening there, tomorrow is a picked day and it hasn't gone out. */
    protected function due(Subscription $sub, string $timeZone, Carbon $now, bool $force): ?string
    {
        $date = $force ? $now->copy()->setTimezone($timeZone)->addDay()->toDateString() : GoodDays::tomorrowIfEvening($now, $timeZone);
        if (!$date || !GoodDays::wanted($date, $sub->goodDays())) {
            return null;
        }
        return !$force && (string) $sub->good_sent_on === $date ? null : $date;
    }

    public function compose(Subscription $sub, string $date, array $rows): array
    {
        $u = $sub->subscriber->units === 'c' ? 'c' : 'f';
        $day = Carbon::parse($date)->format('l');
        $top = $rows[0];
        $label = fn ($r) => DayVerdict::RATINGS[$r['day']['rating']] ?? $r['day']['rating'];
        $where = $sub->isArea() ? 'near ' . $sub->area_label : 'at ' . $top['name'];
        return [
            'subject' => count($rows) > 1 || $sub->isArea()
                ? "{$day} looks good {$where}: {$top['name']}, " . strtolower($label($top))
                : "{$day} looks " . ($top['day']['rating'] === 'powder' ? 'like a powder day' : strtolower($label($top))) . " at {$top['name']}",
            'day' => $day,
            'area' => $sub->isArea() ? $sub->area_label : null,
            'radius' => $sub->isArea() ? Subscription::radius((int) $sub->area_radius_mi, $u) : null,
            'passNames' => $sub->isArea() ? $sub->passNames() : null,
            'skips' => $sub->blackoutWords(),
            'rows' => array_map(fn ($r) => [
                'name' => $r['name'],
                'state' => $r['state'],
                'distance' => $r['distanceMi'] === null ? null : Units::distance($r['distanceMi'], $u),
                'rating' => $label($r),
                'reason' => $r['day']['reason'][$u] ?? null,
                'link' => WeekendPicks::tag($r['url'] . '#should-i-go', 'good-day'),
            ], $rows),
        ];
    }

    protected function send(Subscription $sub, array $email): void
    {
        $subscriber = $sub->subscriber;
        $oneClick = url('alerts/unsubscribe-now/' . $subscriber->token);
        Mail::send('albrightlabs.cantheymakesnow::mail.good-day', $email + [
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
