<?php
namespace verbb\shippy\rates\postnl;

use verbb\shippy\carriers\PostNLRates;

class InternationalBrief extends PostNLRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // PostNL consumer prices from 1 January 2027 (Tarieven en diensten 1 januari 2027, https://www.postnl.nl/tarieven/), in cents, with online franking.
        // PostNL charges one price for letters to every country, to 38 x 26.5 x 3.2 cm.
        return [
            'brief-20g' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 20,
                'price' => [
                    self::ZONE_NL => false,
                    self::ZONE_EU1 => 230,
                    self::ZONE_EU2 => 230,
                    self::ZONE_EU3 => 230,
                    self::ZONE_WORLD => 230,
                ],
            ],
            'brief-50g' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 50,
                'price' => [
                    self::ZONE_NL => false,
                    self::ZONE_EU1 => 460,
                    self::ZONE_EU2 => 460,
                    self::ZONE_EU3 => 460,
                    self::ZONE_WORLD => 460,
                ],
            ],
            'brief-100g' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 100,
                'price' => [
                    self::ZONE_NL => false,
                    self::ZONE_EU1 => 690,
                    self::ZONE_EU2 => 690,
                    self::ZONE_EU3 => 690,
                    self::ZONE_WORLD => 690,
                ],
            ],
            'brief-350g' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 350,
                'price' => [
                    self::ZONE_NL => false,
                    self::ZONE_EU1 => 920,
                    self::ZONE_EU2 => 920,
                    self::ZONE_EU3 => 920,
                    self::ZONE_WORLD => 920,
                ],
            ],
            'brief-2000g' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 2000,
                'price' => [
                    self::ZONE_NL => false,
                    self::ZONE_EU1 => 1150,
                    self::ZONE_EU2 => 1150,
                    self::ZONE_EU3 => 1150,
                    self::ZONE_WORLD => 1150,
                ],
            ],
        ];
    }
}
