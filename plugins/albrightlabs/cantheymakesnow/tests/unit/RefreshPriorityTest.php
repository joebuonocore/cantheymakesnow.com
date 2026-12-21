<?php

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

// The model only needs October's base Model class here, not the app.
if (!class_exists('Model')) {
    class_alias(\October\Rain\Database\Model::class, 'Model');
}
require_once __DIR__ . '/../../classes/WeatherService.php';
require_once __DIR__ . '/../../models/Resort.php';

/**
 * Which resorts the 15-minute refresh pass watches (Resort::isPriority).
 */
class RefreshPriorityTest extends TestCase
{
    private function now(): Carbon
    {
        return Carbon::parse('2026-12-16 15:00:00', 'UTC');
    }

    public function testRightAtTheSnowmakingLine()
    {
        $this->assertTrue(Resort::isPriority(['wetBulb' => -2.0], $this->now()));
        $this->assertTrue(Resort::isPriority(['wetBulb' => -4.0], $this->now()));
        $this->assertTrue(Resort::isPriority(['wetBulb' => 0.0], $this->now()));
        $this->assertFalse(Resort::isPriority(['wetBulb' => -4.1], $this->now()), 'Comfortably cold');
        $this->assertFalse(Resort::isPriority(['wetBulb' => 0.1], $this->now()), 'Comfortably warm');
        $this->assertFalse(Resort::isPriority(['wetBulb' => null], $this->now()));
    }

    public function testSnowmakingAboutToStart()
    {
        $now = $this->now();
        $this->assertTrue(Resort::isPriority(['wetBulb' => 5.0, 'smNextStart' => $now->copy()->addHours(2)], $now));
        $this->assertTrue(Resort::isPriority(['wetBulb' => 5.0, 'smNextStart' => $now->copy()->addHours(3)], $now));
        $this->assertFalse(Resort::isPriority(['wetBulb' => 5.0, 'smNextStart' => $now->copy()->addHours(4)], $now));
        $this->assertFalse(Resort::isPriority(['wetBulb' => -10.0, 'smNextStart' => $now->copy()], $now), 'Already making snow, and well below the line');
    }

    public function testStormComingOrUnderWay()
    {
        $now = $this->now();
        $this->assertTrue(Resort::isPriority(['stormStart' => $now->copy()->addHours(12)], $now));
        $this->assertFalse(Resort::isPriority(['stormStart' => $now->copy()->addHours(13)], $now));
        $this->assertTrue(Resort::isPriority(['stormStart' => $now->copy()->subHours(2), 'stormEnd' => $now->copy()->addHours(4)], $now));
        $this->assertFalse(Resort::isPriority(['stormStart' => $now->copy()->subHours(8), 'stormEnd' => $now->copy()->subHours(1)], $now), 'Storm over');
    }

    public function testPopularOrSubscribedAlways()
    {
        $this->assertTrue(Resort::isPriority(['wetBulb' => -15.0], $this->now(), true));
        $this->assertFalse(Resort::isPriority([], $this->now()));
    }
}
