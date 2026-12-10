<?php
namespace verbb\shippy\rates\colissimo;

use verbb\shippy\carriers\ColissimoRates;

class FrFrance extends ColissimoRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // Colissimo public prices from 1 January 2027 (https://www.laposte.fr/tarif-colissimo), in cents.
        // France, Monaco and Andorra, home delivery.
        // Parcels can be up to 100 cm long and 150 cm in length + width + height. A 100 x 75 x 50 cm box with that limit accepts exactly those.
        return [
            'pack-250' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 250,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_FR => 579,
                ],
            ],
            'pack-500' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 500,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_FR => 799,
                ],
            ],
            'pack-750' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 750,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_FR => 979,
                ],
            ],
            'pack-1000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 1000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_FR => 1009,
                ],
            ],
            'pack-2000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 2000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_FR => 1179,
                ],
            ],
            'pack-5000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 5000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_FR => 1829,
                ],
            ],
            'pack-10000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 10000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_FR => 2669,
                ],
            ],
            'pack-15000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 15000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_FR => 3379,
                ],
            ],
            'pack-30000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 30000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_FR => 4179,
                ],
            ],
        ];
    }
}
