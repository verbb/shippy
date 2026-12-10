<?php
namespace verbb\shippy\rates\colissimo;

use verbb\shippy\carriers\ColissimoRates;

class TomOutremer extends ColissimoRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // Colissimo public prices from 1 January 2027 (https://www.laposte.fr/tarif-colissimo), in cents.
        // Outre-mer zone OM2.
        // Parcels can be up to 100 cm long and 150 cm in length + width + height. A 100 x 75 x 50 cm box with that limit accepts exactly those.
        return [
            'pack-500' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 500,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_TOM => 1160,
                ],
            ],
            'pack-1000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 1000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_TOM => 1800,
                ],
            ],
            'pack-2000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 2000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_TOM => 3181,
                ],
            ],
            'pack-5000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 5000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_TOM => 5316,
                ],
            ],
            'pack-10000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 10000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_TOM => 10410,
                ],
            ],
            'pack-15000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 15000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_TOM => 23749,
                ],
            ],
            'pack-30000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 30000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_TOM => 27287,
                ],
            ],
        ];
    }
}
