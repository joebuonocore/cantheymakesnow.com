<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Models\Resort;

// The model only needs October's base Model class here, not the app.
if (!class_exists('Model')) {
    class_alias(\October\Rain\Database\Model::class, 'Model');
}
require_once __DIR__ . '/../../classes/WeatherService.php';
require_once __DIR__ . '/../../models/Resort.php';

/**
 * The combined states view (/resorts?states=NY,VT): reading ?states= and
 * naming the states.
 */
class StatesInputTest extends TestCase
{
    public function testReadsACommaListInAnyCaseSortedByStateName()
    {
        $this->assertSame(['NY', 'VT'], Resort::statesFromInput('vt,ny'));
        $this->assertSame(['NY', 'VT'], Resort::statesFromInput(' NY , Vt '));
        // By name, not code: Maine before Massachusetts before New Hampshire.
        $this->assertSame(['ME', 'MA', 'NH'], Resort::statesFromInput('NH,MA,ME'));
    }

    public function testReadsAnArrayFromStatesBrackets()
    {
        $this->assertSame(['NY', 'VT'], Resort::statesFromInput(['VT', 'ny']));
    }

    public function testDropsRepeatsUnknownCodesAndJunk()
    {
        $this->assertSame(['NY', 'VT'], Resort::statesFromInput('NY,ny,VT,XX,,new-york,1'));
        $this->assertSame([], Resort::statesFromInput(''));
        $this->assertSame([], Resort::statesFromInput(null));
        $this->assertSame([], Resort::statesFromInput(['NY' => ['nested']]));
    }

    public function testCapsTheNumberOfStates()
    {
        $all = implode(',', array_keys(Resort::STATE_NAMES));
        $this->assertCount(Resort::MAX_COMBINED_STATES, Resort::statesFromInput($all));
    }

    public function testNamesStatesAsOnePhrase()
    {
        $this->assertSame('Vermont', Resort::statesName(['VT']));
        $this->assertSame('New York and Vermont', Resort::statesName(['NY', 'VT']));
        $this->assertSame('Maine, New Hampshire and Vermont', Resort::statesName(['ME', 'NH', 'VT']));
    }
}
