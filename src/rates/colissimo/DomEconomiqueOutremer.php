<?php
namespace verbb\shippy\rates\colissimo;

use verbb\shippy\carriers\ColissimoRates;

class DomEconomiqueOutremer extends ColissimoRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // Colissimo public prices from 1 January 2027 (https://www.laposte.fr/tarif-colissimo), in cents.
        // Colissimo ECO Outre-mer, which La Poste only offers to zone OM1.
        // Parcels can be up to 100 cm long and 150 cm in length + width + height. A 100 x 75 x 50 cm box with that limit accepts exactly those.
        return [
            'pack-500' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 500,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_DOM => 799,
                ],
            ],
            'pack-1000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 1000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_DOM => 1115,
                ],
            ],
            'pack-2000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 2000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_DOM => 1403,
                ],
            ],
            'pack-5000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 5000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_DOM => 2356,
                ],
            ],
            'pack-10000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 10000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_DOM => 3727,
                ],
            ],
            'pack-15000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 15000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_DOM => 7545,
                ],
            ],
            'pack-30000' => [
                'length' => 1000,
                'width' => 750,
                'height' => 500,
                'weight' => 30000,
                'maxDimensionsSum' => 1500,
                'price' => [
                    self::ZONE_DOM => 8696,
                ],
            ],
        ];
    }
}
