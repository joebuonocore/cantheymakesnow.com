<?php

use PHPUnit\Framework\TestCase;
use AlbrightLabs\CanTheyMakeSnow\Classes\Units;

require_once __DIR__ . '/../../classes/Units.php';

class UnitsTest extends TestCase
{
    public function testHeightsDistancesAndAreasInBothSystems()
    {
        $this->assertSame(['3,882 ft', '1,183 m'], [Units::height(3882, 'f'), Units::height(3882, 'c')]);
        $this->assertSame(['124 mi', '200 km'], [Units::distance(124, 'f'), Units::distance(124, 'c')]);
        $this->assertSame(['600 acres', '243 ha'], [Units::area(600, 'f'), Units::area(600, 'c')]);
        $this->assertSame(['600 of 1,509 acres', '243 of 611 ha'], [Units::area(600, 'f', 1509), Units::area(600, 'c', 1509)]);
        // Small hills keep a tenth of a hectare, and whole numbers stay whole.
        $this->assertSame(['5 acres', '2 ha', '20 acres', '8.1 ha', '1 acre'], [Units::area(5, 'f'), Units::area(5, 'c'), Units::area(20, 'f'), Units::area(20, 'c'), Units::area(1, 'f')]);
    }
}
