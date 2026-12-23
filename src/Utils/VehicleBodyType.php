<?php

namespace Shekel\ShekelLib\Utils;

/**
 * The names one vehicle body type goes by, for searching stored values.
 */
class VehicleBodyType
{
    private const ALIASES = [
        'suv' => [
            'SUV',
            'Sport Utility Vehicle',
            'Jeep',
            '4x4',
            'Off-Road SUV',
            'Crossover SUV'
        ],

        'sedan' => [
            'Sedan',
            'Saloon',
            '4-Door Sedan'
        ],

        'hatchback' => [
            'Hatchback',
            '5-Door',
            '3-Door'
        ],

        'coupe' => [
            'Coupe',
            '2-Door Coupe'
        ],

        'convertible' => [
            'Convertible',
            'Cabriolet',
            'Cabrio',
            'Soft Top',
            'Drop Top',
            'Roadster'
        ],

        'wagon' => [
            'Wagon',
            'Estate',
            'Station Wagon',
            'Touring'
        ],

        'van' => [
            'Van',
            'Minivan',
            'MPV',
            'People Carrier'
        ],

        'mpv' => [
            'Multi-Purpose Vehicle',
            'MPV',
            'Minivan'
        ],

        'truck' => [
            'Truck',
            'Pickup',
            'Pickup Truck',
            'Ute',
            'Light Truck'
        ],

        'lorry' => [
            'Lorry',
            'Heavy Goods Vehicle',
            'HGV',
            'Heavy Duty Truck',
            'Cargo Lorry',
            'Tipper Lorry',
            'Trailer Truck',
            'Articulated Lorry'
        ],

        'crossover' => [
            'Crossover',
            'CUV',
            'Compact SUV'
        ],

        'luxury' => [
            'Luxury',
            'Executive Car',
            'Premium'
        ],

        'electric' => [
            'Electric',
            'EV',
            'Battery Electric Vehicle',
            'BEV'
        ],

        'hybrid' => [
            'Hybrid',
            'HEV',
            'Self-Charging Hybrid'
        ],

        'plug_in_hybrid' => [
            'Plug-in Hybrid',
            'PHEV'
        ],

        'sports' => [
            'Sports Car',
            'Sportscar',
            'Performance Car'
        ],

        'supercar' => [
            'Supercar',
            'Exotic'
        ],

        'hypercar' => [
            'Hypercar'
        ],

        'microcar' => [
            'Microcar',
            'City Car',
            'Compact'
        ],

        'kei_car' => [
            'Kei Car',
            'Keijidōsha'
        ],

        'offroad' => [
            'Off-Road',
            '4x4',
            'Offroader'
        ],

        'limousine' => [
            'Limousine',
            'Limo',
            'Stretch Limo'
        ],

        'motorcycle' => [
            'Motorcycle',
            'Bike',
            'Motorbike'
        ],

        'minitruck' => [
            'Mini Truck',
            'Kei Truck'
        ],

        'bus' => [
            'Bus',
            'Minibus',
            'Shuttle Bus'
        ],

        'commercial' => [
            'Commercial Vehicle',
            'CV',
            'Cargo Van',
            'Delivery Van'
        ],

        'tractor' => [
            'Tractor',
            'Farm Tractor'
        ]
    ];

    /**
     * Every name to search for when someone asks for $type, which may be a body type or one of
     * its aliases. An unknown type comes back alone, in lower case. Match each name as a
     * case-insensitive substring.
     *
     * @return array<int, string>
     */
    public static function variations(string $type): array
    {
        $type = strtolower($type);

        if (isset(self::ALIASES[$type])) {
            return array_merge([$type], self::ALIASES[$type]);
        }

        foreach (self::ALIASES as $key => $aliases) {
            if (in_array($type, array_map('strtolower', $aliases), true)) {
                return array_merge([$key], $aliases);
            }
        }

        return [$type];
    }
}
