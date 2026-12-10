<?php
namespace verbb\shippy\rates\colissimo;

use verbb\shippy\carriers\ColissimoRates;

class International extends ColissimoRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // Colissimo public prices from 1 January 2027 (https://www.laposte.fr/tarif-colissimo), in cents.
        // Zones B and C, which stop at 20 kg.
        // Parcels can be up to 100 cm long and 150 cm in length + width + height. A 100 x 75 x 50 cm box with that limit accepts exactly those.
        return [
            'pack-500' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 500,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_B => 2499,
                    self::ZONE_INTERNATIONAL_C => 3709,
                ],
            ],
            'pack-1000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 1000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_B => 2979,
                    self::ZONE_INTERNATIONAL_C => 4129,
                ],
            ],
            'pack-2000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 2000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_B => 3269,
                    self::ZONE_INTERNATIONAL_C => 5689,
                ],
            ],
            'pack-5000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 5000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_B => 4189,
                    self::ZONE_INTERNATIONAL_C => 8299,
                ],
            ],
            'pack-10000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 10000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_B => 6949,
                    self::ZONE_INTERNATIONAL_C => 15699,
                ],
            ],
            'pack-15000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 15000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_B => 9399,
                    self::ZONE_INTERNATIONAL_C => 22199,
                ],
            ],
            'pack-20000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 20000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_INTERNATIONAL_B => 11499,
                    self::ZONE_INTERNATIONAL_C => 27049,
                ],
            ],
        ];
    }
}
