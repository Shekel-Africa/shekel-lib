<?php

namespace Shekel\ShekelLib\Utils;

/**
 * The approved spelling of each vehicle brand.
 */
class VehicleBrand
{
    private const APPROVED = [
        'Acura', 'AM General', 'Audi', 'BMW', 'Cadillac', 'Chevrolet', 'Dodge', 'Ford', 'Honda',
        'Hyundai', 'Infiniti', 'Kia', 'Land Rover', 'Lexus', 'MAN', 'Mazda', 'Mercedes-Benz',
        'Mini', 'Nissan', 'Porsche', 'Toyota', 'Volkswagen',
    ];

    /** Other names for a brand, keyed as key() returns them. */
    private const ALIASES = [
        'mercedes' => 'Mercedes-Benz',
        'benz' => 'Mercedes-Benz',
        'vw' => 'Volkswagen',
        'chevy' => 'Chevrolet',
    ];

    /**
     * The approved spelling for a known spelling or alias, ignoring capitals, spaces and
     * hyphens. An unknown brand comes back as given, trimmed. Blank input gives null.
     */
    public static function canonical(?string $brand): ?string
    {
        $brand = trim((string) $brand);
        if ($brand === '') {
            return null;
        }

        $key = self::key($brand);
        foreach (self::APPROVED as $approved) {
            if (self::key($approved) === $key) {
                return $approved;
            }
        }

        return self::ALIASES[$key] ?? $brand;
    }

    private static function key(string $name): string
    {
        return str_replace([' ', '-'], '', mb_strtolower($name));
    }
}
