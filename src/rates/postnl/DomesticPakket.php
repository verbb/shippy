<?php
namespace verbb\shippy\rates\postnl;

use verbb\shippy\carriers\PostNLRates;

class DomesticPakket extends PostNLRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // PostNL consumer prices from 1 January 2027 (Tarieven en diensten 1 januari 2027, https://www.postnl.nl/tarieven/), in cents, with online franking.
        // Delivered to the home address. Klein pakket goes to 3 kg and 34 x 28 x 15 cm. Parcels to 10 kg are at most 100 x 50 x 50 cm, and heavier parcels, to 23 kg, 176 x 78 x 58 cm.
        return [
            'klein-pakket-3kg' => [
                'length' => 340,
                'width' => 280,
                'height' => 150,
                'weight' => 3000,
                'price' => [
                    self::ZONE_NL => 645,
                ],
            ],
            'pakket-10kg' => [
                'length' => 1000,
                'width' => 500,
                'height' => 500,
                'weight' => 10000,
                'price' => [
                    self::ZONE_NL => 765,
                ],
            ],
            'pakket-23kg' => [
                'length' => 1760,
                'width' => 780,
                'height' => 580,
                'weight' => 23000,
                'price' => [
                    self::ZONE_NL => 1815,
                ],
            ],
        ];
    }
}
