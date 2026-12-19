<?php namespace AlbrightLabs\CanTheyMakeSnow\Tests\Unit;

use Carbon\Carbon;
use PluginTestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\PassCheck;

class PassCheckTest extends PluginTestCase
{
    public function testSourcesBoilDownToThePartsWeUse()
    {
        $ikon = ['data' => [
            ['om_name' => '26/27 Ikon Base Pass', 'access' => [
                ['days' => 5, 'access_type' => 'Per resort', 'blackout_dates' => [['id' => 9, 'from' => '2026-12-26', 'to' => '2026-12-30', 'updated_at' => 'x']],
                    'resorts' => [['name' => 'Killington, VT', 'reservations_enabled' => false, 'logo_url' => 'a.svg']]],
            ]],
            ['om_name' => '25/26 Ikon Base Pass', 'access' => [['days' => 5, 'access_type' => 'Per resort', 'blackout_dates' => [], 'resorts' => [['name' => 'Old, VT']]]]],
        ]];
        $this->assertSame(['Ikon Base Pass / Killington, VT' => 'Per resort, 5 days, blackouts 2026-12-26..2026-12-30'], PassCheck::ikon($ikon, '2026-27'));
        // Ids, timestamps and logos don't count.
        $ikon['data'][0]['access'][0]['blackout_dates'][0]['updated_at'] = 'y';
        $ikon['data'][0]['access'][0]['resorts'][0]['logo_url'] = 'b.svg';
        $this->assertSame(PassCheck::fingerprint(PassCheck::ikon($ikon, '2026-27')), PassCheck::fingerprint(['Ikon Base Pass / Killington, VT' => 'Per resort, 5 days, blackouts 2026-12-26..2026-12-30']));

        $csv = "Resort,\"Christmas\n Dec 19 - Jan 3\",Extra\n\"Big Hill, VT\",X,\n\"Small Hill, NH\",,Feb 1\n";
        $this->assertSame(['(columns)' => 'Christmas Dec 19 - Jan 3 | Extra', 'Big Hill, VT' => 'X | ', 'Small Hill, NH' => ' | Feb 1'], PassCheck::indy($csv));
        $this->assertSame([], PassCheck::indy('<html>moved</html>'));

        $this->assertSame(['alta' => 'Alta Ski Area', 'whiteface' => 'Whiteface & More'],
            PassCheck::mountainCollective([['slug' => 'whiteface', 'title' => ['rendered' => 'Whiteface &#038; More']], ['slug' => 'alta', 'title' => ['rendered' => 'Alta Ski Area']]]));
    }

    public function testWhatChangedReadsAsLines()
    {
        $this->assertSame(
            ['Changed: A: 1 → 2', 'Added: C: 3', 'Removed: B'],
            PassCheck::diff(['A' => '1', 'B' => '2'], ['A' => '2', 'C' => '3'])
        );
        $this->assertCount(3, PassCheck::diff([], ['a' => '1', 'b' => '2', 'c' => '3', 'd' => '4'], 2));
    }

    public function testTheCheckedDateMovesOnlyWhileTheDataMatches()
    {
        $old = ['A' => '1'];
        $new = ['A' => '2'];
        $monday = Carbon::parse('2026-12-21 14:15', 'UTC');

        // The first check takes what it finds as matching.
        [$event, $row] = PassCheck::next(null, $old, '2026-12-18', $monday);
        $this->assertSame('first', $event);
        $this->assertSame(PassCheck::fingerprint($old), $row['verified_fingerprint']);
        $row['id'] = 1;

        // Unchanged: the date moves on.
        [$event, $same] = PassCheck::next($row, $old, '2026-12-18', $monday->copy()->addWeek());
        $this->assertSame('same', $event);
        $this->assertEquals($monday->copy()->addWeek(), $same['verified_at']);

        // Changed: once (email), then still changed with no new email, the date held.
        [$event, $changed] = PassCheck::next($row, $new, '2026-12-18', $monday->copy()->addWeeks(2));
        $this->assertSame('changed', $event);
        $this->assertArrayNotHasKey('verified_at', $changed);
        $row = array_merge($row, $changed);
        [$event, $still] = PassCheck::next($row, $new, '2026-12-18', $monday->copy()->addWeeks(3));
        $this->assertSame('still', $event);
        $this->assertArrayNotHasKey('changed_at', $still);

        // The data file updated on or after the change: the new version now matches.
        [$event, $accepted] = PassCheck::next($row, $new, '2027-01-05', $monday->copy()->addWeeks(3));
        $this->assertSame('accepted', $event);
        $this->assertSame(PassCheck::fingerprint($new), $accepted['verified_fingerprint']);
        $this->assertNull($accepted['changed_at']);

        // Changed back before anyone updated the file: matching again.
        [$event] = PassCheck::next($row, $old, '2026-12-18', $monday->copy()->addWeeks(3));
        $this->assertSame('same', $event);

        // A second, different change while the first is open: emailed again.
        [$event] = PassCheck::next($row, ['A' => '3'], '2026-12-18', $monday->copy()->addWeeks(3));
        $this->assertSame('changed', $event);
    }
}
