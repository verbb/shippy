<?php
namespace verbb\shippy\rates\colissimo;

use verbb\shippy\carriers\ColissimoRates;

class Europe extends ColissimoRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // Colissimo public prices from 1 January 2027 (https://www.laposte.fr/tarif-colissimo), in cents.
        // The European Union and Switzerland (zone A), and the United Kingdom. 20 to 30 kg costs the same as 20 kg.
        // Parcels can be up to 100 cm long and 150 cm in length + width + height. A 100 x 75 x 50 cm box with that limit accepts exactly those.
        return [
            'pack-500' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 500,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_A => 1579,
                    self::ZONE_UK => 1979,
                ],
            ],
            'pack-1000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 1000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_A => 2039,
                    self::ZONE_UK => 2439,
                ],
            ],
            'pack-2000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 2000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_A => 2339,
                    self::ZONE_UK => 2739,
                ],
            ],
            'pack-5000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 5000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_A => 3019,
                    self::ZONE_UK => 3419,
                ],
            ],
            'pack-10000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 10000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_A => 4959,
                    self::ZONE_UK => 5359,
                ],
            ],
            'pack-15000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 15000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_A => 7169,
                    self::ZONE_UK => 7569,
                ],
            ],
            'pack-20000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 20000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_A => 9279,
                    self::ZONE_UK => 9679,
                ],
            ],
            'pack-30000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 30000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_A => 9279,
                    self::ZONE_UK => 9679,
                ],
            ],
        ];
    }
}
