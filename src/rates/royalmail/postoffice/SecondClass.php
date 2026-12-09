<?php
namespace verbb\shippy\rates\royalmail\postoffice;

use verbb\shippy\carriers\RoyalMailRates;

class SecondClass extends RoyalMailRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(string $countryCode): array
    {
        $zone = self::getZone($countryCode);

        if ($zone !== 'UK') {
            return [];
        }

        $bands = [
            '2024' => [
                self::LETTER => [
                    100 => 85,
                ],
                self::LARGE_LETTER => [
                    100 => 155,
                    250 => 210,
                    500 => 250,
                    750 => 270,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 375,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 375,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 375,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 615,
                    10000 => 765,
                    20000 => 1155,
                ],
            ],
            '2025' => [
                self::LETTER => [
                    100 => 87,
                ],
                self::LARGE_LETTER => [
                    100 => 155,
                    250 => 200,
                    500 => 240,
                    750 => 270,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 390,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 390,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 390,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 629,
                    10000 => 789,
                    20000 => 1189,
                ],
            ],
            '2025-10' => [
                self::LETTER => [
                    100 => 87,
                ],
                self::LARGE_LETTER => [
                    100 => 155,
                    250 => 190,
                    500 => 240,
                    750 => 270,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 399,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 399,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 399,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 649,
                    10000 => 819,
                    20000 => 1225,
                ],
            ],
            '2026' => [
                self::LETTER => [
                    100 => 91,
                ],
                self::LARGE_LETTER => [
                    100 => 155,
                    250 => 190,
                    500 => 240,
                    750 => 270,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 425,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 425,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 425,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 695,
                    10000 => 875,
                    20000 => 1315,
                ],
            ],
            '2026-10' => [
                self::LETTER => [
                    100 => 91,
                ],
                self::LARGE_LETTER => [
                    100 => 155,
                    250 => 190,
                    500 => 240,
                    750 => 270,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 460,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 460,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 460,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 750,
                    10000 => 950,
                    20000 => 1420,
                ],
            ],
        ];

        $boxes = [
            self::LETTER => [
                'length' => 240,
                'width' => 165,
                'height' => 5,
                'weight' => 100,
            ],
            self::LARGE_LETTER => [
                'length' => 353,
                'width' => 250,
                'height' => 25,
                'weight' => 750,
            ],
            self::SMALL_PARCEL_WIDE => [
                'length' => 450,
                'width' => 350,
                'height' => 160,
                'weight' => 2000,
            ],
            self::SMALL_PARCEL_DEEP => [
                'length' => 350,
                'width' => 250,
                'height' => 160,
                'weight' => 2000,
            ],
            self::SMALL_PARCEL_BIGGER => [
                'length' => 450,
                'width' => 350,
                'height' => 160,
                'weight' => 2000,
            ],
            self::MEDIUM_PARCEL => [
                'length' => 610,
                'width' => 460,
                'height' => 460,
                'weight' => 20000,
            ],
            self::TUBE => [
                'length' => 900,
                'width' => 70,
                'height' => 70,
                'weight' => 2000,
            ],
        ];

        return self::getBoxPricing($boxes, $bands, 20);
    }
}
