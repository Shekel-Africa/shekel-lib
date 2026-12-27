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

    /** @dataProvider shippingClasses */
    public function test_a_stored_type_has_one_shipping_class(?string $type, string $class): void
    {
        $this->assertSame($class, VehicleBodyType::shippingClass($type));
    }

    public static function shippingClasses(): array
    {
        return [
            ['Sedan', 'sedan'],
            [' saloon ', 'sedan'],
            ['Saloon Car', 'sedan'],
            ['Sedan/Saloon', 'sedan'],
            ['4-Door Sedan', 'sedan'],
            ['SUV', 'suv'],
            ['Jeep', 'suv'],
            ['4x4', 'suv'],
            ['Compact SUV', 'suv'],
            ['CUV', 'suv'],
            ['Crossover', 'suv'],
            ['Crossover Utility Vehicle (CUV)', 'suv'],
            ['Sport Utility Vehicle [SUV]/Multipurpose Vehicle [MPV]', 'suv'],
            ['Sport Utility Vehicle (SUV)/Multi-Purpose Vehicle (MPV)', 'suv'],
            ['Minivan', 'other'],
            ['truck', 'other'],
            ['Saloon Van', 'other'],
            ['', 'other'],
            [null, 'other'],
        ];
    }
}
