<?php
namespace verbb\shippy\rates\postnl;

use verbb\shippy\carriers\PostNLRates;

class DomesticBrievenbuspakje extends PostNLRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // PostNL consumer prices from 1 January 2027 (Tarieven en diensten 1 januari 2027, https://www.postnl.nl/tarieven/), in cents, with online franking.
        // Brievenbuspakje+, which fits through a letterbox, to 38 x 26.5 x 3.2 cm.
        return [
            'brievenbuspakje-2kg' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 2000,
                'price' => [
                    self::ZONE_NL => 460,
                ],
            ],
        ];
    }
}
