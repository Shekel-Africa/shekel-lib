<?php

namespace Shekel\ShekelLib\Tests\Utils;

use PHPUnit\Framework\TestCase;
use Shekel\ShekelLib\Utils\VehicleBrand;

class VehicleBrandTest extends TestCase
{
    /**
     * @dataProvider spellings
     */
    public function test_a_known_spelling_or_alias_gives_the_approved_name(string $given, string $approved): void
    {
        $this->assertSame($approved, VehicleBrand::canonical($given));
    }

    public function spellings(): array
    {
        // The spelling groups measured in production on 2026-12-23, then the aliases.
        return [
            ['TOYOTA', 'Toyota'], ['MERCEDES-BENZ', 'Mercedes-Benz'], ['Mercedes Benz', 'Mercedes-Benz'],
            ['LEXUS', 'Lexus'], ['HONDA', 'Honda'], ['HYUNDAI', 'Hyundai'], ['ACURA', 'Acura'],
            ['FORD', 'Ford'], ['LAND ROVER', 'Land Rover'], ['Bmw', 'BMW'], ['KIA', 'Kia'],
            ['NISSAN', 'Nissan'], ['Man', 'MAN'], ['MAZDA', 'Mazda'], ['DODGE', 'Dodge'],
            ['INFINITI', 'Infiniti'], ['CADILLAC', 'Cadillac'], ['MINI', 'Mini'],
            ['AM General', 'AM General'], ['PORSCHE', 'Porsche'],
            ['Mercedes', 'Mercedes-Benz'], ['benz', 'Mercedes-Benz'], ['VW', 'Volkswagen'], ['Chevy', 'Chevrolet'],
        ];
    }

    public function test_an_unknown_brand_is_returned_as_given_trimmed(): void
    {
        $this->assertSame('Great Wall', VehicleBrand::canonical('  Great Wall '));
    }

    public function test_blank_input_gives_null(): void
    {
        $this->assertNull(VehicleBrand::canonical(null));
        $this->assertNull(VehicleBrand::canonical('   '));
    }
}
