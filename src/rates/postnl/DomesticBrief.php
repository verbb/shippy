<?php
namespace verbb\shippy\rates\postnl;

use verbb\shippy\carriers\PostNLRates;

class DomesticBrief extends PostNLRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // PostNL consumer prices from 1 January 2027 (Tarieven en diensten 1 januari 2027, https://www.postnl.nl/tarieven/), in cents, with online franking.
        // Letters fit through a letterbox, to 38 x 26.5 x 3.2 cm.
        return [
            'brief-20g' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 20,
                'price' => [
                    self::ZONE_NL => 152,
                ],
            ],
            'brief-50g' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 50,
                'price' => [
                    self::ZONE_NL => 304,
                ],
            ],
            'brief-350g' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 350,
                'price' => [
                    self::ZONE_NL => 450,
                ],
            ],
            'brief-2kg' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 2000,
                'price' => [
                    self::ZONE_NL => 450,
                ],
            ],
        ];
    }
}
