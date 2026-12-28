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
        $this->assertSame(['$1,529', '¥77,800', 'A$1,169', 'NZ$1,579', 'C$489', 'GBP 90'], [Units::money(1529), Units::money(77800, 'JPY'), Units::money(1169, 'AUD'), Units::money(1579, 'NZD'), Units::money(489, 'CAD'), Units::money(90, 'GBP')]);
        // Small hills keep a tenth of a hectare, and whole numbers stay whole.
        $this->assertSame(['5 acres', '2 ha', '20 acres', '8.1 ha', '1 acre'], [Units::area(5, 'f'), Units::area(5, 'c'), Units::area(20, 'f'), Units::area(20, 'c'), Units::area(1, 'f')]);
    }

    public function testATraceOfSnowIsZeroNotZeroPointZero()
    {
        $units = '\AlbrightLabs\CanTheyMakeSnow\Classes\Units';
        $this->assertSame(['1″', '1″', '4–8″'], [$units::snow(0.97, 'f'), $units::snowRange(0.6, 1.2, 'f'), $units::snowRange(4, 8, 'f')]);
        $this->assertSame(['0″', '0.1″', '0 cm', '0.1 cm'], [$units::snow(0.04, 'f'), $units::snow(0.06, 'f'), $units::snow(0.01, 'c'), $units::snow(0.04, 'c')]);
    }

    public function testRunLengthsUnderTenKeepADecimal()
    {
        $this->assertSame(['0.3 mi', '0.5 km', 'under 0.1 mi', '3 mi', '30 mi', '49 km'], [Units::length(0.31, 'f'), Units::length(0.31, 'c'), Units::length(0.03, 'f'), Units::length(3.0, 'f'), Units::length(30.4, 'f'), Units::length(30.4, 'c')]);
    }
}
