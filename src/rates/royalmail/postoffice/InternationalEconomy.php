<?php
namespace verbb\shippy\rates\royalmail\postoffice;

use verbb\shippy\carriers\RoyalMailRates;

class InternationalEconomy extends RoyalMailRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(string $countryCode): array
    {
        $zone = self::getZone($countryCode);

        if ($zone === 'UK') {
            return [];
        }

        $bands = [
            '2024' => [
                self::LETTER => [
                    100 => 260,
                ],
                self::LARGE_LETTER => [
                    100 => 350,
                    250 => 585,
                    500 => 660,
                    750 => 775,
                ],
                self::PACKET => [
                    250 => 745,
                    500 => 1035,
                    750 => 1165,
                    1000 => 1300,
                    1500 => 1430,
                    2000 => 1620,
                ],
            ],
            '2025' => [
                self::LETTER => [
                    100 => 310,
                ],
                self::LARGE_LETTER => [
                    100 => 410,
                    250 => 730,
                    500 => 845,
                    750 => 1025,
                ],
                self::PACKET => [
                    250 => 930,
                    500 => 1400,
                    750 => 1445,
                    1000 => 1560,
                    1500 => 1715,
                    2000 => 2025,
                ],
            ],
            '2025-10' => [
                self::LETTER => [
                    100 => 330,
                ],
                self::LARGE_LETTER => [
                    100 => 410,
                    250 => 730,
                    500 => 845,
                    750 => 1025,
                ],
                self::PACKET => [
                    250 => 1050,
                    500 => 1620,
                    750 => 1680,
                    1000 => 1820,
                    1500 => 1980,
                    2000 => 2350,
                ],
            ],
            '2026' => [
                self::LETTER => [
                    100 => 350,
                ],
                self::LARGE_LETTER => [
                    100 => 430,
                    250 => 785,
                    500 => 1115,
                    750 => 1925,
                ],
                self::PACKET => [
                    100 => 1475,
                    250 => 1555,
                    500 => 2170,
                    750 => 2555,
                    1000 => 2895,
                    1250 => 3240,
                    1500 => 3515,
                    2000 => 3635,
                ],
            ],
        ];

        return self::getBoxPricing(self::$internationalDefaultBox, $bands, 20);
    }
}
