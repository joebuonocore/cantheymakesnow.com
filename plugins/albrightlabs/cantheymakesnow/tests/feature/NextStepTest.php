<?php

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftHours;
use AlbrightLabs\CanTheyMakeSnow\Classes\Passes;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscriber;
use AlbrightLabs\CanTheyMakeSnow\Models\Subscription;

require_once __DIR__ . '/SiteTestCase.php';

/** After "Should I go?": hills nearby on the same days, the one-field good-day email, and passes in the alerts and the weekend card. */
class NextStepTest extends SiteTestCase
{
    const EMAIL = 'skier@example.test';
    const EVERY_DAY = 'mon,tue,wed,thu,fri,sat,sun';

    /** What the tests' mailer was given: [subject, text]. */
    protected array $mail = [];

    public function setUp(): void
    {
        parent::setUp();
        Resort::query()->update(['is_enabled' => false]);
        Event::listen(MessageSending::class, function ($e) {
            $this->mail[] = [$e->message->getSubject(), (string) $e->message->getTextBody() . (string) $e->message->getHtmlBody()];
        });
    }

    public function tearDown(): void
    {
        Passes::useSeasons(null);
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    /** All the mail since the last time, as one text. */
    private function mail(): string
    {
        [$text, $this->mail] = [implode("\n---\n", array_map(fn ($m) => "{$m[0]}\n{$m[1]}", $this->mail)), []];
        return $text;
    }

    /** A resort with the same rating stored for each of the next days. */
    private function hill(string $slug, string $rating, float $lat = 44.53, float $lon = -72.78, string $tz = 'America/New_York'): Resort
    {
        $r = (new Resort())->fill(['name' => ucwords(str_replace('-', ' ', $slug)), 'slug' => $slug, 'state' => 'VT', 'lat' => $lat, 'lon' => $lon, 'is_enabled' => true]);
        $r->save();
        $dates = array_map(fn ($i) => now($tz)->addDays($i)->toDateString(), range(0, 7));
        $score = ['powder' => 3, 'good' => 2, 'fair' => 1, 'poor' => 0, 'closed' => -1][$rating];
        $r->newQuery()->whereKey($r->id)->update(['time_zone' => $tz, 'last_checked_at' => now(),
            'last_daily' => json_encode(array_map(fn ($d) => ['date' => $d, 'smHours' => 5, 'snowIn' => 1.0], $dates)),
            'last_verdict' => json_encode(['days' => array_map(fn ($d) => ['date' => $d, 'rating' => $rating, 'score' => $score, 'early' => false, 'kinds' => ['snow'], 'reason' => ['kind' => 'snow', 'f' => '3″ of new snow', 'c' => '8 cm of new snow']], $dates)])]);
        return $r->fresh();
    }

    /** A season with the Ikon Base Pass (blacked out at $slugs on $out), the Ikon Pass (never) and a pass only good elsewhere. */
    private function passes(array $slugs, array $out): void
    {
        $at = fn (string $slug, array $access) => ['slug' => $slug, 'name' => $slug, 'state' => 'VT', 'source' => 'https://example.com', 'access' => $access];
        Passes::useSeasons([[
            'season' => '2026-27', 'starts' => now()->subMonths(2)->toDateString(), 'ends' => now()->addMonths(5)->toDateString(), 'passes' => [
                ['id' => 'ikon', 'name' => 'Ikon Pass', 'operator' => 'Alterra', 'url' => 'https://example.com/ikon', 'checkedOn' => '2026-12-18',
                    'products' => [['id' => 'ikon', 'name' => 'Ikon Pass', 'url' => 'https://example.com'], ['id' => 'ikon-base', 'name' => 'Ikon Base Pass', 'url' => 'https://example.com']],
                    'resorts' => array_map(fn ($s) => $at($s, ['ikon' => ['days' => 7, 'blackouts' => []], 'ikon-base' => ['days' => 5, 'blackouts' => $out]]), $slugs)],
                ['id' => 'other', 'name' => 'Other Pass', 'operator' => 'Other', 'url' => 'https://example.com/other', 'checkedOn' => '2026-12-18',
                    'products' => [['id' => 'other', 'name' => 'Other Pass', 'url' => 'https://example.com']], 'resorts' => [$at('elsewhere', ['other' => ['days' => 5, 'blackouts' => []]])]],
            ],
        ]]);
    }

    /** A sign-up from a resort's page, past the limits on how many. */
    private function signUp(array $data, string $handler = 'onSubscribe'): array
    {
        foreach (['', ':hour', ':day'] as $part) {
            RateLimiter::clear("ctms:subscribe{$part}:127.0.0.1");
        }
        RateLimiter::clear('ctms:mailto:' . sha1($data['email'] ?? self::EMAIL));
        return $this->post('/alerts', $data + ['email' => self::EMAIL, 'units' => 'f'], ['X-AJAX-HANDLER' => "Alerts::{$handler}", 'X-Requested-With' => 'XMLHttpRequest'])->assertStatus(200)->json();
    }

    /** What the one-field form sends. */
    private function goodOnly(array $data = []): array
    {
        return $this->signUp($data + ['resort' => 'test-peak', 'good_days' => 'sat,sun', 'only_good' => 1, 'snowmaking' => 0, 'powder' => 0, 'lifts' => 0, 'powder_threshold_in' => 6]);
    }

    private function sub(): ?Subscription
    {
        return Subscription::orderBy('id')->get()->last()?->fresh();
    }

    /** [snowmaking, powder, good days, passes, confirmed] */
    private function has(?Subscription $s): array
    {
        return [(bool) $s->snowmaking, (bool) $s->powder, $s->good_days, $s->passes, (bool) $s->confirmed_at];
    }

    /** The path of a link in the last email. */
    private function link(string $mail): string
    {
        $this->assertSame(1, preg_match('#https?://[^\s")\]]+/alerts/confirm/[^\s")\]<>]+#', $mail, $m), $mail);
        return str_replace(url('/'), '', html_entity_decode($m[0]));
    }

    public function testBetterHillsNearbyOnTheResortsPage()
    {
        $this->resort('test-peak');
        $this->hill('snowy-hill', 'powder', 44.9);
        $this->hill('dull-hill', 'poor', 44.6);
        $this->hill('shut-hill', 'closed', 44.55);
        $page = $this->get('/resorts/test-peak')->assertStatus(200)->getContent();
        $near = substr($page, $from = strpos($page, '<section class="next-near"'), strpos($page, '</section>', $from) - $from);
        $text = preg_replace('/\s+/', ' ', strip_tags($near));
        $this->assertStringContainsString('Better nearby within 200 miles (320 km)', $text);
        // The better hill: linked, its state, when it's better, how far, and a rating for each of the three days on the tiles above.
        $this->assertMatchesRegularExpression('/Snowy Hill VT Better all three days 26 mi \(4[12] km\) from here( ?\w{3} Powder){3}/', $text);
        $this->assertStringContainsString('<a href="' . url('/resorts/snowy-hill') . '">Snowy Hill</a>', $near);
        $this->assertStringNotContainsString('Dull Hill', $near);
        $this->assertStringNotContainsString('Shut Hill', $near);
        $this->assertStringContainsString('/compare?r=test-peak,snowy-hill"', $near);
        preg_match_all('#<li class="verdict-day"[^>]*data-date="([^"]+)"#', $page, $tiles);
        preg_match_all('/(\w{3}) Powder/', $text, $heads);
        $this->assertSame(array_map(fn ($d) => \Carbon\Carbon::parse($d)->format('D'), $tiles[1]), $heads[1]);
        // Better on some of them: only those are named, and only those stand out.
        $verdict = json_decode(Resort::where('slug', 'snowy-hill')->toBase()->value('last_verdict'), true);
        $dull = json_decode(Resort::where('slug', 'dull-hill')->toBase()->value('last_verdict'), true);
        $some = $verdict;
        $some['days'][0] = $dull['days'][0];
        Resort::where('slug', 'snowy-hill')->update(['last_verdict' => json_encode($some)]);
        \Cache::flush();
        $page = $this->get('/resorts/test-peak')->getContent();
        $this->assertStringContainsString('Better ' . $heads[1][1] . ' and ' . $heads[1][2] . '</p>', $page);
        $this->assertSame(2, substr_count($page, '<li class="is-up">'));

        // Nobody better: said once, with how many we looked at.
        Resort::where('slug', 'snowy-hill')->update(['last_verdict' => Resort::where('slug', 'dull-hill')->toBase()->value('last_verdict')]);
        $text = preg_replace('/\s+/', ' ', strip_tags($this->get('/resorts/test-peak')->getContent()));
        $this->assertStringContainsString('None of the 2 other hills we rate within 200 miles (320 km) is rated higher on these days.', $text);
        Resort::where('slug', 'snowy-hill')->update(['is_enabled' => false]);
        $this->get('/resorts/test-peak')->assertSee("The one other hill we rate within", false)->assertDontSee('/compare?r=test-peak,dull-hill"', false);
        Resort::whereIn('slug', ['dull-hill', 'shut-hill'])->update(['is_enabled' => false]);
        $this->get('/resorts/test-peak')->assertSee("We don't rate another hill within", false);
    }

    public function testWhatGoingTakesIsBesideTheRating()
    {
        $hours = ['weekday' => ['open' => '08:30', 'close' => '16:00'], 'weekend' => null, 'season' => null, 'source' => 'https://example.com'];
        $days = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
        try {
            LiftHours::use(['resorts' => ['test-peak' => $hours]]);
            $this->resort('test-peak');
            $page = $this->get('/resorts/test-peak')->assertStatus(200)->getContent();
            preg_match('#<li class="verdict-day" data-rating="(\w+)" data-date="([^"]+)"#', $page, $first);
            $this->assertNotSame('closed', $first[1]);
            $this->assertMatchesRegularExpression('#<dt>Lifts (today|tomorrow)</dt><dd>8:30\x{a0}AM to 4\x{a0}PM</dd>#u', $page);
            // How far, and their pass on that day, for the script to fill in: nothing to see until it does.
            $this->assertMatchesRegularExpression('#<div data-go-far data-slug="test-peak" data-lat="44\.[^"]*" data-lon="-72\.[^"]*" hidden><dt>From you</dt><dd></dd></div>#', $page);
            $this->assertMatchesRegularExpression('#<div data-go-pass data-date="' . $first[2] . '" data-day="(today|tomorrow)" hidden><dt></dt><dd></dd></div>#', $page);
            // Shut that day of the week, or no times published: no hours.
            $on = \Carbon\Carbon::parse($first[2]);
            $shut = array_values(array_diff($days, [$days[$on->dayOfWeekIso - 1]]));
            foreach ([['days' => $shut] + $hours, ['weekday' => null] + $hours] as $entry) {
                LiftHours::use(['resorts' => ['test-peak' => $entry]]);
                $this->assertNull(LiftHours::dayText('test-peak', $first[2], 'VT'));
            }
            LiftHours::use(['resorts' => ['test-peak' => ['weekend' => ['open' => '08:00', 'close' => '21:00']] + $hours]]);
            $this->assertSame(['8 AM to 9 PM', '8:30 AM to 4 PM', null], [LiftHours::dayText('test-peak', '2027-01-09', 'VT'), LiftHours::dayText('test-peak', '2027-01-11', 'VT'), LiftHours::dayText('elsewhere', '2027-01-09')]);
        } finally {
            LiftHours::use(null);
        }
    }

    public function testThePageHoldsUpWithoutARating()
    {
        $this->resort('test-peak');
        $this->noaaUp = false;
        $this->get('/resorts/test-peak')->assertDontSee('id="alerts-good"', false)->assertDontSee('next-near');
        // And a look-up that isn't a resort has neither.
        $this->noaaUp = true;
        $this->get('/?lat=44.5&lon=-72.7')->assertStatus(200)->assertDontSee('id="alerts-good"', false);
    }

    public function testTheFormsOnAResortsPage()
    {
        $this->resort('test-peak');
        $this->passes(['test-peak'], [[now()->addDays(3)->toDateString(), now()->addDays(4)->toDateString()]]);
        $page = $this->get('/resorts/test-peak')->assertStatus(200)->getContent();
        $this->assertSame(1, substr_count($page, 'id="alerts-good"'));
        $this->assertMatchesRegularExpression('#<form [^>]*id="alerts-good" data-resort="test-peak" data-placement="verdict"#', $page);
        $this->assertMatchesRegularExpression('#value="sat,sun"[^>]* checked> Weekends#', $page);
        // The full form: good days first and ticked, then powder, then snowmaking.
        $form = substr($page, $from = strpos($page, 'id="alertsForm"'), strpos($page, '</form>', $from) - $from);
        preg_match_all('#<input type="checkbox" name="(\w+)" value="1" class="form-check-input" (checked)#', $form, $m);
        $this->assertSame(['good', 'powder', 'snowmaking'], $m[1]);
        // What the browser needs to offer "not on days my pass is blacked out": which passes cover it, and whether they have any to come.
        preg_match('#data-alert-access>(.*?)</script>#', $form, $m);
        $this->assertSame(['ikon' => ['name' => 'Ikon Pass', 'out' => false], 'ikon-base' => ['name' => 'Ikon Base Pass', 'out' => true]], json_decode($m[1], true));
    }

    public function testGoodDaysFromTheOneFieldForm()
    {
        $this->resort('test-peak');
        $this->assertSame([true, 'Almost done. Check ' . self::EMAIL . ' for a link to confirm.'], [($r = $this->goodOnly())['ok'], $r['message']]);
        $this->assertSame([false, false, 'sat,sun', null, false], $this->has($this->sub()));
        $mail = $this->mail();
        $this->assertStringContainsString('the evening before a Good or Powder day (Sat, Sun)', $mail);
        $this->assertStringNotContainsString('powder (', $mail);
        // Nothing is on until the button on the emailed page is pressed.
        $link = $this->link($mail);
        $this->get($link)->assertStatus(200)->assertSee('the evening before a Good or Powder day (Sat, Sun)');
        $this->assertSame(0, Subscription::active()->count());
        $this->post($link)->assertRedirect();
        $this->assertSame([false, false, 'sat,sun', null, true], $this->has($this->sub()));
        // Nothing to ask for, or a bot: nothing kept.
        $this->assertFalse($this->goodOnly(['good_days' => ''])['ok']);
        $this->goodOnly(['email' => 'bot@example.test', 'website' => 'x']);
        $this->assertNull(Subscriber::where('email', 'bot@example.test')->first());
    }

    public function testTheTwoFormsOfAPageAddUp()
    {
        $this->resort('test-peak');
        $this->passes(['test-peak'], [['2027-02-13', '2027-02-14']]);
        $this->signUp($full = ['resort' => 'test-peak', 'snowmaking' => 1, 'powder' => 1, 'powder_threshold_in' => 12, 'good_days' => 'sat', 'passes' => 'ikon-base']);
        $this->assertSame([true, true, 'sat', 'ikon-base', false], $this->has($this->sub()));
        $this->mail();
        // The one-field form adds to what was asked for within the hour, and a new email says so.
        $this->goodOnly(['good_days' => self::EVERY_DAY]);
        $this->assertSame([true, true, self::EVERY_DAY, 'ikon-base', false], $this->has($this->sub()));
        $mail = $this->mail();
        $this->assertStringContainsString('snowmaking windows, powder (12″+ in 48 hours) and the evening before a Good or Powder day (Mon, Tue, Wed, Thu, Fri, Sat, Sun), except when your Ikon Base Pass is blacked out there', html_entity_decode($mail));
        // The full form is the whole choice.
        $this->signUp(['powder' => 0, 'good_days' => '', 'passes' => ''] + $full);
        $this->assertSame([true, false, null, null, false], $this->has($this->sub()));
        // Days later, the one-field form asks for its own email only.
        $this->travel(3)->days();
        $this->goodOnly();
        $this->assertSame([false, false, 'sat,sun', null, false], $this->has($this->sub()));
        $this->travelBack();
        $this->assertSame(1, Subscription::count());
    }

    public function testSomeoneAlreadySubscribedGetsALinkThatAddsGoodDays()
    {
        $this->resort('test-peak');
        $this->subscribe($this->subscriber(['confirmed_at' => now(), 'email' => 'other@example.test']), Resort::where('slug', 'test-peak')->first(), now());
        $new = $this->goodOnly()['message'];
        $mine = $this->subscribe(Subscriber::where('email', self::EMAIL)->first(), $this->resort('mine-peak', -72.5), now());
        $mine->forceFill(['powder' => true, 'powder_threshold_in' => 3])->save();
        $this->mail();

        // The same words as for anyone else, and nothing changed by the page.
        $this->assertSame($new, $this->goodOnly(['resort' => 'mine-peak'])['message']);
        $before = [true, true, null, null, true];
        $this->assertSame($before, $this->has($mine->fresh()));
        $mail = $this->mail();
        $this->assertStringContainsString('an email the evening before a Good or Powder day (Sat, Sun)', $mail);
        $this->assertStringNotContainsString('snowmaking windows', $mail);
        $link = $this->link($mail);
        $this->get($link)->assertSee('also get an email the evening before a Good or Powder day (Sat, Sun)')->assertSee('stay on')->assertSee('Mine-peak, VT');
        $this->assertSame($before, $this->has($mine->fresh()), 'Looking at the page changes nothing');

        // Only as we signed it: not other days, not another alert.
        foreach ([str_replace('good-sat-sun', 'good-mon', $link), $link . '&passes=ikon-base', preg_replace('/([?&])add=[^&]+&?/', '$1', $link)] as $forged) {
            $this->post($forged)->assertRedirect('alerts?expired=1');
        }
        $this->assertSame($before, $this->has($mine->fresh()));
        $this->post($link)->assertRedirect();
        $this->assertSame([true, true, 'sat,sun', null, true], $this->has($mine->fresh()));
        $this->assertSame(3, (int) $mine->fresh()->powder_threshold_in);

        // Days they get already: their manage link, as before. More days: a link that adds those.
        $this->goodOnly(['resort' => 'mine-peak', 'good_days' => 'sun']);
        $this->assertStringContainsString('/alerts/manage/', $mail = $this->mail());
        $this->assertStringNotContainsString('/alerts/confirm/', $mail);
        $this->goodOnly(['resort' => 'mine-peak', 'good_days' => 'fri']);
        $this->post($this->link($this->mail()))->assertRedirect();
        $this->assertSame('fri,sat,sun', $mine->fresh()->good_days);
        // From the full form, with good days and something else: the manage link.
        $this->signUp(['resort' => 'mine-peak', 'good_days' => 'mon', 'powder' => 1]);
        $this->assertStringNotContainsString('/alerts/confirm/', $this->mail());
    }

    public function testGoodDaysAfterStoppingEverything()
    {
        $peak = $this->resort('test-peak');
        $subscriber = $this->subscriber(['confirmed_at' => now()]);
        $sub = $this->subscribe($subscriber, $peak, now());
        $sub->forceFill(['powder' => false])->save();
        $other = $this->subscribe($subscriber, $this->resort('other-peak', -72.5), now());
        $this->goodOnly();
        $link = $this->link($this->mail());

        // The link from before they stopped: that one email, and it says no more than that.
        $subscriber->fresh()->forceFill(['unsubscribed_at' => now()])->save();
        $this->get($link)->assertSee('get an email the evening before a Good or Powder day (Sat, Sun)')->assertDontSee('also get')->assertSee('will stay off');
        $this->assertSame([true, false, null, null, true], $this->has($sub->fresh()));
        $this->post($link)->assertRedirect();
        $this->assertSame([false, false, 'sat,sun', null, true], $this->has($sub->fresh()));
        $this->assertNull($other->fresh()->confirmed_at);
        $this->assertNull($subscriber->fresh()->unsubscribed_at);

        // Asked for again after stopping: a new request, for that alone, and not on until confirmed.
        $sub->fresh()->forceFill(['snowmaking' => true])->save();
        $subscriber->fresh()->forceFill(['unsubscribed_at' => now()])->save();
        $this->goodOnly(['good_days' => self::EVERY_DAY]);
        $this->assertSame([false, false, self::EVERY_DAY, null, false], $this->has($sub->fresh()));
        $this->assertNotNull($subscriber->fresh()->unsubscribed_at);
        $this->assertSame(0, Subscription::active()->count());
        // An older link then: what was asked for since, and its days.
        $this->get($link)->assertSee('We\'ll email', false)->assertSee('(Mon, Tue, Wed, Thu, Fri, Sat, Sun)');
        $this->post($link)->assertRedirect();
        $this->assertSame([false, false, self::EVERY_DAY, null, true], $this->has($sub->fresh()));
    }

    public function testGoodDaysSkipTheDaysThePassIsBlackedOut()
    {
        $this->hill('test-peak', 'good');
        $this->hill('elsewhere', 'good', 44.9);
        $tomorrow = now('America/New_York')->addDay()->toDateString();
        $this->passes(['test-peak'], [[$tomorrow, $tomorrow]]);
        $sign = fn (string $passes, string $resort = 'test-peak') => $this->signUp(['resort' => $resort, 'powder' => 1, 'powder_threshold_in' => 6, 'good_days' => self::EVERY_DAY, 'passes' => $passes]);

        // Only passes that cover the resort are kept, and the email names them.
        $sign('ikon-base,other,nope');
        $this->assertSame('ikon-base', $this->sub()->passes);
        $this->assertStringContainsString('except when your Ikon Base Pass is blacked out there', $this->mail());
        $this->assertSame('ikon-base', $this->sub()->passes);
        $sign('ikon-base', 'elsewhere');
        $this->assertNull($this->sub()->passes, 'not on it: nothing to skip');
        $this->assertStringNotContainsString('blacked out', $this->mail());
        // And only for good days.
        $this->signUp(['email' => 'two@example.test', 'resort' => 'test-peak', 'powder' => 1, 'powder_threshold_in' => 6, 'good_days' => '', 'passes' => 'ikon-base']);
        $this->assertNull($this->sub()->passes);

        Subscription::query()->delete();
        $sign('ikon-base');
        $sub = $this->sub();
        $sub->confirm();
        $send = function () {
            $this->mail = [];
            Subscription::query()->update(['good_sent_on' => null]);
            Artisan::call('ctms:send-good-days', ['--force' => true]);
            return $this->mail();
        };
        $this->assertSame('', $send(), 'blacked out tomorrow');
        $this->assertNull($sub->fresh()->good_sent_on);
        // With a second pass that works that day, it goes out; so it does without the limit, and on a day it isn't blacked out.
        $sub->fresh()->forceFill(['passes' => 'ikon-base,ikon'])->save();
        $this->assertStringContainsString('except when your Ikon Base Pass and Ikon Pass are both blacked out there', $mail = $send());
        $this->assertStringContainsString('looks good at Test Peak', $mail);
        $this->assertStringContainsString('3″ of new snow', $mail);
        $sub->fresh()->forceFill(['passes' => 'ikon-base'])->save();
        $this->passes(['test-peak'], [['2026-12-01', '2026-12-02']]);
        $sub->subscriber->forceFill(['units' => 'c'])->save();
        $this->assertStringContainsString('8 cm of new snow', $send());
        // A pass that's gone, or that no longer covers it, holds nothing back.
        $this->passes(['elsewhere'], [[$tomorrow, $tomorrow]]);
        $this->assertStringContainsString('looks good at Test Peak', $send());
        // Areas still do as they did: only resorts on the passes, not the blacked-out ones.
        Subscription::query()->delete();
        $area = new Subscription();
        $area->forceFill(['subscriber_id' => $sub->subscriber_id, 'area_label' => 'Stowe, VT', 'area_lat' => 44.5, 'area_lon' => -72.7, 'area_radius_mi' => 100, 'powder' => false, 'good_days' => self::EVERY_DAY, 'passes' => 'ikon-base', 'confirmed_at' => now()])->save();
        $this->assertSame('', $send());
        $this->passes(['elsewhere'], []);
        $this->assertStringContainsString('Elsewhere', $mail = $send());
        $this->assertStringNotContainsString('Test Peak', $mail);
        $this->assertStringNotContainsString('blacked out', $mail);
    }

    public function testAMidweekPassSkipsTheWeekend()
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2027-01-08 23:30', 'UTC')); // a Friday evening in Vermont
        $this->hill('test-peak', 'powder');
        Passes::useSeasons([['season' => '2026-27', 'starts' => '2026-11-01', 'ends' => '2027-05-30', 'passes' => [['id' => 'mid', 'name' => 'Midweek Pass', 'operator' => 'M', 'url' => 'https://example.com', 'checkedOn' => '2026-12-18',
            'products' => [['id' => 'mid', 'name' => 'Midweek Pass', 'url' => 'https://example.com']],
            'resorts' => [['slug' => 'test-peak', 'name' => 'Test Peak', 'state' => 'VT', 'access' => ['mid' => ['days' => 5, 'blackouts' => [], 'offDays' => ['sat', 'sun']]]]]]]]]);
        $sub = $this->subscribe($this->subscriber(['confirmed_at' => now()]), Resort::where('slug', 'test-peak')->first(), now());
        $sub->forceFill(['good_days' => self::EVERY_DAY, 'passes' => 'mid'])->save();
        Artisan::call('ctms:send-good-days');
        $this->assertSame('', $this->mail(), 'not valid on Saturday');
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2027-01-10 23:30', 'UTC')); // Sunday evening
        Resort::where('slug', 'test-peak')->update(['last_checked_at' => now()]);
        Artisan::call('ctms:send-good-days');
        $this->assertStringContainsString('Monday looks like a powder day at Test Peak', $this->mail());
        Artisan::call('ctms:send-good-days');
        $this->assertSame('', $this->mail(), 'once');
    }

    public function testTheManagePageShowsAndDropsThePassRule()
    {
        $peak = $this->resort('test-peak');
        $this->passes(['test-peak'], [[now()->addDay()->toDateString(), now()->addDay()->toDateString()]]);
        $subscriber = $this->subscriber(['confirmed_at' => now()]);
        $sub = $this->subscribe($subscriber, $peak, now());
        $sub->forceFill(['good_days' => 'sat,sun', 'passes' => 'ikon-base'])->save();
        $plain = $this->subscribe($subscriber, $this->resort('other-peak', -72.5), now());
        $page = $this->get($subscriber->manageUrl())->assertStatus(200)->assertSee('No good-day email when your Ikon Base Pass is blacked out')->getContent();
        $this->assertSame(1, substr_count($page, 'No good-day email when'));
        $save = fn (array $fields) => $this->post('/alerts/manage/' . $subscriber->token, ['token' => $subscriber->token, 'units' => 'f',
            'subs' => [$sub->id => $fields + ['snowmaking' => 1, 'good' => 1, 'good_days' => ['sat']], $plain->id => ['snowmaking' => 1]]], ['X-AJAX-HANDLER' => 'Alerts::onSave', 'X-Requested-With' => 'XMLHttpRequest'])->assertStatus(200);
        $save(['on_passes' => 1]);
        $this->assertSame([true, false, 'sat', 'ikon-base', true], $this->has($sub->fresh()));
        $this->assertStringNotContainsString('No good-day email when', $save([])->getContent());
        $this->assertSame([true, false, 'sat', null, true], $this->has($sub->fresh()));
        $this->assertSame([true, false, null, null, true], $this->has($plain->fresh()));
    }

    /** Storms and cold nights at a resort are sent whatever the pass: the rule is for good days. */
    public function testOtherAlertsIgnoreThePassRule()
    {
        $peak = $this->resort('test-peak');
        $this->passes(['test-peak'], [[now()->subDay()->toDateString(), now()->addDays(5)->toDateString()]]);
        $sub = $this->subscribe($this->subscriber(['confirmed_at' => now()]), $peak, now());
        $sub->forceFill(['powder' => false, 'good_days' => 'sat', 'passes' => 'ikon-base'])->save();
        $this->assertFalse($sub->fresh()->isArea());
        $this->assertSame('snowmaking windows and the evening before a Good or Powder day (Sat), except when your Ikon Base Pass is blacked out there', $sub->fresh()->describe());
        $this->assertSame(0, Artisan::call('ctms:send-alerts', ['--force' => true]));
        $mail = $this->mail();
        $this->assertStringContainsString('Test-peak, VT', $mail);
        $this->assertStringNotContainsString('on your Ikon', $mail);
    }

    public function testTheWeekendCardKeepsToTheirPasses()
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2027-01-12 15:00', 'America/New_York')); // a Tuesday
        $this->hill('big-peak', 'powder', 43.1, -71.5);
        $this->hill('pass-peak', 'good', 43.0, -71.5);
        $this->hill('elsewhere', 'good', 39.5, -106.0, 'America/Denver');
        $this->passes(['pass-peak'], [['2027-01-16', '2027-01-16']]); // that Saturday
        $pick = fn (array $data) => $this->postJson('/weekend/picks.json', $data + ['lat' => 43.21, 'lon' => -71.49])->assertStatus(200)->json();
        $this->assertSame(['Big Peak', 'Pass Peak'], array_column($pick([])['pick']['rows'], 'name'));
        // The same place with passes is another answer, whatever was kept for it; the order they come in isn't.
        $on = $pick(['passes' => 'ikon-base']);
        $this->assertSame([['name' => 'Pass Peak', 'state' => 'VT', 'sat' => null, 'sun' => 'good', 'satOff' => 'Blackout', 'url' => url('/resorts/pass-peak')]], $on['pick']['rows']);
        $this->assertSame(['good', 'good'], [$pick(['passes' => 'ikon-base,ikon'])['pick']['rows'][0]['sat'], $pick(['passes' => 'ikon,ikon-base'])['pick']['rows'][0]['sat']]);
        $this->assertSame(['Big Peak', 'Pass Peak'], array_column($pick(['passes' => 'nope'])['pick']['rows'], 'name'));
        // Nothing on them in reach: said, with how far we looked.
        $this->assertSame(['pick' => null, 'none' => 300], $pick(['passes' => 'other']));
        $this->assertSame(['pick' => null], $pick(['lat' => 25.76, 'lon' => -80.19]));

        // The sign-up does the same, and wouldn't confirm an email that could never come.
        $ask = fn (string $passes) => $this->signUp(['place' => '', 'lat' => '43.21', 'lon' => '-71.49', 'radius' => 'auto', 'powder_threshold_in' => 6, 'powder' => 0, 'weekend' => 1, 'good_days' => '', 'passes' => $passes], 'onSubscribeArea');
        $none = $ask('other');
        $this->assertSame([false, true, true], [$none['ok'], str_contains($none['message'], 'No resort on your Other Pass is within 300 miles of'), str_contains($none['message'], 'Untick the pass box')]);
        $this->assertSame(0, Subscription::count());
        $this->assertTrue($ask('ikon-base')['ok']);
        $this->assertStringContainsString('a Thursday email on where to ski this weekend at resorts on your Ikon Base Pass', $this->mail());
        $this->assertSame([true, 'ikon-base', 200], [(bool) $this->sub()->weekend, $this->sub()->passes, (int) $this->sub()->area_radius_mi]);
        // Unticked and sent again: every resort. After the full form asked for powder there, its own choice of passes stands.
        $ask('');
        $this->assertNull($this->sub()->passes);
        $this->signUp(['place' => '', 'lat' => '43.21', 'lon' => '-71.49', 'radius' => 200, 'powder_threshold_in' => 6, 'powder' => 1, 'weekend' => 0, 'passes' => ''], 'onSubscribeArea');
        $ask('ikon-base');
        $this->assertSame([true, true, null], [(bool) $this->sub()->weekend, (bool) $this->sub()->powder, $this->sub()->passes]);

        // The card on a page: its pass line, ticked, and the big towns' points for the same on a visitor's passes.
        \Cache::forget('weekend-previews');
        $this->get('/season')->assertSee('name="on_passes" class="form-check-input" checked', false)->assertSee('data-town="Boston" data-lat="42.36"', false)->assertSee('data-pass-names', false);
    }

    public function testPassesNeverGoInALinkWeSend()
    {
        $sub = $this->subscribe($this->subscriber(['email' => 'one@example.test']), $this->resort('test-peak'), now());
        $link = $sub->confirmUrl(Subscription::addGood('sat,sun'), ['ikon-base', 'indy-base']);
        $this->assertStringNotContainsString('ikon', urldecode($link));
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $this->assertSame('ikon-base,indy-base', Subscription::keptPasses($query['with']));
        // Someone else's guess, or one that has run out: no passes, and the page says what it adds without them.
        foreach (['', 'ikon-base', str_repeat('0', 16), ['x'], null] as $other) {
            $this->assertNull(Subscription::keptPasses($other));
        }
    }

    public function testTheWeekendEmailAddedToOtherAlertsSaysItCoversEveryResort()
    {
        $this->hill('test-peak', 'good');
        $this->passes(['test-peak'], []);
        $sub = new Subscription();
        $sub->forceFill(['subscriber_id' => $this->subscriber(['email' => 'one@example.test', 'confirmed_at' => now()])->id, 'area_label' => 'Stowe, VT', 'area_lat' => 44.53, 'area_lon' => -72.78, 'area_radius_mi' => 200,
            'snowmaking' => false, 'powder' => true, 'powder_threshold_in' => 6, 'confirmed_at' => now()])->save();
        $card = ['email' => 'one@example.test', 'place' => '', 'lat' => '44.53', 'lon' => '-72.78', 'radius' => 'auto', 'powder_threshold_in' => 6, 'powder' => 0, 'weekend' => 1, 'good_days' => ''];
        $this->signUp($card + ['passes' => 'ikon-base'], 'onSubscribeArea');
        $this->assertStringContainsString('at any resort there like your other alerts, not only on your passes', preg_replace('/\s+/', ' ', $this->mail()));
        $this->assertNull($sub->fresh()->passes, 'and nothing changes without the link');
    }

    public function testAPointWithoutATownIsNeverOfferedAsAStartingPoint()
    {
        $partial = file_get_contents(dirname(__DIR__, 5) . '/themes/site/partials/offer-near.htm');
        $twig = fn (string $label) => \Twig::parse(substr($partial, strpos($partial, "==\n") + 3), ['label' => $label, 'lat' => 48.21, 'lon' => 16.37]);
        $this->assertStringContainsString('data-offer-near', $twig('Vienna, Austria'));
        foreach (['your area', 'your location', ''] as $nowhere) {
            $this->assertStringNotContainsString('data-offer-near', $twig($nowhere), $nowhere);
        }
    }
}
