<?php

namespace Shekel\ShekelLib\Tests\Utils;

use PHPUnit\Framework\TestCase;
use Shekel\ShekelLib\Utils\VehicleBodyType;

class VehicleBodyTypeTest extends TestCase
{
    public function test_a_body_type_gives_its_other_names(): void
    {
        $this->assertSame(['sedan', 'Sedan', 'Saloon', '4-Door Sedan'], VehicleBodyType::variations('SEDAN'));
    }

    public function test_an_alias_gives_its_type_and_the_sibling_names(): void
    {
        $this->assertSame(['sedan', 'Sedan', 'Saloon', '4-Door Sedan'], VehicleBodyType::variations('saloon'));
        $this->assertContains('SUV', VehicleBodyType::variations('Jeep'));
    }

    public function test_an_unknown_type_is_searched_as_given_in_lower_case(): void
    {
        $this->assertSame(['shipping'], VehicleBodyType::variations('Shipping'));
    }
}
