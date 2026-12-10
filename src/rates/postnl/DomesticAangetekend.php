<?php
namespace verbb\shippy\rates\postnl;

use verbb\shippy\carriers\PostNLRates;

class DomesticAangetekend extends PostNLRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // PostNL consumer prices from 1 January 2027 (Tarieven en diensten 1 januari 2027, https://www.postnl.nl/tarieven/), in cents, with online franking.
        // Registered letters and parcels delivered to the home address. Parcels to 10 kg are at most 100 x 50 x 50 cm, and heavier parcels, to 23 kg, 176 x 78 x 58 cm.
        return [
            'brief-2kg' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 2000,
                'price' => [
                    self::ZONE_NL => 1125,
                ],
            ],
            'pakket-10kg' => [
                'length' => 1000,
                'width' => 500,
                'height' => 500,
                'weight' => 10000,
                'price' => [
                    self::ZONE_NL => 1145,
                ],
            ],
            'pakket-23kg' => [
                'length' => 1760,
                'width' => 780,
                'height' => 580,
                'weight' => 23000,
                'price' => [
                    self::ZONE_NL => 2195,
                ],
            ],
        ];
    }
}
