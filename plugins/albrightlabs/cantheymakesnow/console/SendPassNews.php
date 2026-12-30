<?php namespace AlbrightLabs\CanTheyMakeSnow\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Classes\Units;
use AlbrightLabs\CanTheyMakeSnow\Classes\WeekendPicks;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;

/**
 * Pass sale alerts, daily: from the pass data (data/passes/*.json), for each pass someone
 * follows, an email when its passes go on sale, a few days before a price rise and a few
 * days before sales end. Each event goes to each subscription once (pass_news_sent).
 * Someone who signs up while a pass is already on sale isn't told it's on sale; they still
 * hear about its price rises and the end of sales.
 */
class SendPassNews extends Command
{
    protected $signature = 'ctms:send-pass-news
        {--dry-run : List what would be sent, without sending or recording it}
        {--email= : Only this subscriber}';

    protected $description = 'Email pass sale alerts: passes on sale, prices about to rise, sales about to end';

    /** How many days ahead a price rise or the end of sales is announced. */
    const LEAD_DAYS = 5;

    /** Where each event was first seen ([key => Y-m-d]), kept across deploys. */
    public static function seenFile(): string
    {
        return storage_path('app/pass-news-seen.json');
    }

    public function handle()
    {
        $now = Carbon::now('UTC');
        $today = Passes::today($now);
        $dryRun = (bool) $this->option('dry-run');

        $events = self::events($now);
        $seen = is_file(self::seenFile()) ? (json_decode((string) file_get_contents(self::seenFile()), true) ?: []) : [];
        foreach ($events as $event) {
            $seen[$event['key']] ??= $today;
        }
        if (!$dryRun) {
            @mkdir(dirname(self::seenFile()), 0775, true);
            file_put_contents(self::seenFile(), json_encode($seen));
        }
        if (!$events) {
            $this->info('No pass news today.');
            return 0;
        }

        $query = Subscription::active()->passNews()->with('subscriber');
        if ($email = $this->option('email')) {
            $query->whereHas('subscriber', fn ($q) => $q->where('email', strtolower($email)));
        }
        $sent = 0;
        foreach ($query->get() as $sub) {
            $already = $sub->passNewsSent();
            $confirmedOn = $sub->confirmed_at ? $sub->confirmed_at->copy()->setTimezone(Passes::TIME_ZONE)->toDateString() : $today;
            $mine = array_values(array_filter($events, fn ($e) => in_array($e['pass'], $sub->newsPassIds(), true)
                && !in_array($e['key'], $already, true)
                // Already on sale when they signed up: they know.
                && !($e['type'] === 'onsale' && ($seen[$e['key']] ?? $today) < $confirmedOn)));
            if (!$mine) {
                continue;
            }
            $email = self::compose($mine);
            $this->line("{$sub->subscriber->email}: {$email['subject']}");
            if ($dryRun) {
                continue;
            }
            try {
                $this->send($sub, $email);
                $sub->pass_news_sent = json_encode(array_values(array_unique(array_merge($already, array_column($mine, 'key')))));
                $sub->save();
                $sent++;
            } catch (\Throwable $e) {
                $this->error("pass news {$sub->id}: {$e->getMessage()}");
                Log::error("Pass news {$sub->id} failed", ['exception' => $e]);
            }
        }
        $this->info(($dryRun ? 'Would send ' : 'Sent ') . ($dryRun ? count($events) . ' events' : $sent . ' emails') . '.');
        return 0;
    }

    /**
     * Today's events from the pass data, for seasons not yet over: [key, type (onsale|rise|ends),
     * pass, passName, season (label), date, products: [name, price text, url]].
     */
    public static function events(Carbon $now): array
    {
        $today = Passes::today($now);
        $soon = Carbon::parse($today)->addDays(self::LEAD_DAYS)->toDateString();
        $events = [];
        foreach (Passes::seasons() as $season) {
            if ($season['ends'] < $today) {
                continue;
            }
            foreach ($season['passes'] as $passId => $pass) {
                $label = Passes::seasonText($season, null, $pass);
                $onSale = array_filter($pass['products'], fn ($p) => Passes::isOnSale($p, $now));
                if (!$onSale) {
                    continue;
                }
                $base = ['pass' => $passId, 'passName' => $pass['short'] ?? preg_replace('/ Pass$/', '', $pass['name']), 'season' => $label, 'url' => $pass['url'] ?? null];
                $line = fn ($p) => ['name' => $p['name'], 'price' => self::priceText($p, $now), 'url' => $p['url'] ?? null];
                $events[] = $base + ['key' => "{$season['season']}:{$passId}:onsale", 'type' => 'onsale', 'date' => null, 'products' => array_values(array_map($line, $onSale))];
                foreach (['rise' => 'priceRisesOn', 'ends' => 'onSaleUntil'] as $type => $field) {
                    $byDate = [];
                    foreach ($onSale as $p) {
                        $date = $p[$field] ?? null;
                        if ($date && $date >= $today && $date <= $soon) {
                            $byDate[$date][] = $line($p);
                        }
                    }
                    foreach ($byDate as $date => $products) {
                        $events[] = $base + ['key' => "{$season['season']}:{$passId}:{$type}:{$date}", 'type' => $type, 'date' => $date, 'products' => $products];
                    }
                }
            }
        }
        return $events;
    }

    protected static function priceText(array $product, Carbon $now): string
    {
        $price = Passes::displayPrice($product, null, $now);
        if (!$price) {
            return 'price on the pass website';
        }
        $amount = Units::money($price['amount'], $price['currency']);
        return ($price['from'] ? 'from ' : '') . $amount . ' (adult)';
    }

    /** "2027–28 Epic and Ikon passes are on sale", or "On sale for 2027–28: Südtirol Skipass and ticinopass" where a name says pass or card itself. */
    protected static function onSale(string $season, array $names): string
    {
        $list = \AlbrightLabs\CanTheyMakeSnow\Classes\ResortHub::listWords($names, 'and');
        return array_filter($names, [Passes::class, 'namesItself']) ? "On sale for {$season}: {$list}" : "{$season} {$list} passes are on sale";
    }

    /** The subject and the sections of one email. */
    public static function compose(array $events): array
    {
        $day = fn ($date) => Carbon::parse($date)->format('D, M j');
        // The subject names only the passes its date (or season) is true of: the soonest event's.
        $names = fn ($first) => array_values(array_unique(array_column(array_filter($events, fn ($e) => $e['type'] === $first['type']
            && $e['date'] === $first['date'] && ($first['type'] !== 'onsale' || $e['season'] === $first['season'])), 'passName')));
        $list = fn (array $words) => count($words) > 1 ? implode(', ', array_slice($words, 0, -1)) . ' and ' . end($words) : ($words[0] ?? '');
        $first = fn ($type) => collect($events)->where('type', $type)->sortBy('date')->first();
        if ($e = $first('onsale')) {
            $subject = self::onSale($e['season'], $names($e));
        } elseif ($e = $first('rise')) {
            $subject = "{$list($names($e))} prices go up {$day($e['date'])}";
        } else {
            $e = $first('ends');
            $subject = "Last days to buy: {$list($names($e))} sales end {$day($e['date'])}";
        }
        $sections = array_map(fn ($e) => [
            'title' => match ($e['type']) {
                'onsale' => self::onSale($e['season'], [$e['passName']]),
                'rise' => "{$e['passName']} prices go up {$day($e['date'])}",
                default => "{$e['passName']} sales end {$day($e['date'])}",
            },
            'products' => array_map(fn ($p) => "{$p['name']}: {$p['price']}", $e['products']),
            'link' => $e['url'] ? WeekendPicks::tag($e['url'], 'pass_news') : null,
            'linkText' => "{$e['passName']} website",
        ], $events);
        return ['subject' => $subject, 'sections' => $sections, 'plannerUrl' => WeekendPicks::tag(url('passes/planner'), 'pass_news')];
    }

    protected function send(Subscription $sub, array $email): void
    {
        $subscriber = $sub->subscriber;
        $oneClick = url('alerts/unsubscribe-now/' . $subscriber->token);
        Mail::send('albrightlabs.cantheymakesnow::mail.pass-news', $email + [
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
