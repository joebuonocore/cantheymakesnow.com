<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus;

require_once __DIR__ . '/../../classes/LiftStatus.php';

class LiftStatusCleanTest extends TestCase
{
    public function testALiftListedTwiceIsOneLiftAndKeepsItsMoreOpenStatus()
    {
        $status = LiftStatus::clean(['lifts' => [
            ['n' => 'Peak 2 Peak Gondola', 's' => 'closed'],
            ['n' => 'Harmony 6 Express', 's' => 'open'],
            ['n' => 'PEAK 2 PEAK Gondola ', 's' => 'open'],
            ['n' => '1', 's' => 'open'],
            ['n' => '2', 's' => 'closed'],
        ], 'trails' => []]);
        $this->assertSame(
            [['Peak 2 Peak Gondola', 'open'], ['Harmony 6 Express', 'open'], ['1', 'open'], ['2', 'closed']],
            array_map(fn ($l) => [$l['n'], $l['s']], $status['lifts'])
        );
    }

    public function testNamesAreDecodedThenMadeSafe()
    {
        $clean = \AlbrightLabs\CanTheyMakeSnow\Classes\LiftStatus::clean(['lifts' => [], 'trails' => [['n' => 'Sherman&#039;s Pass', 's' => 'open'], ['n' => '&lt;b&gt;Bold&lt;/b&gt; Run', 's' => 'open']]]);
        $this->assertSame(["Sherman's Pass", 'Bold Run'], array_column($clean['trails'], 'n'));
    }
}
