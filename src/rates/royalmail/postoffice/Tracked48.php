<?php
namespace verbb\shippy\rates\royalmail\postoffice;

use verbb\shippy\carriers\RoyalMailRates;

class Tracked48 extends RoyalMailRates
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
                self::LARGE_LETTER => [
                    750 => 280,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 395,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 395,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 395,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 645,
                    10000 => 795,
                    20000 => 1185,
                ],
                self::TUBE => [
                    2000 => 645,
                    10000 => 795,
                    20000 => 1185,
                ],
            ],
            '2025' => [
                self::LARGE_LETTER => [
                    750 => 280,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 405,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 405,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 405,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 655,
                    10000 => 819,
                    20000 => 1219,
                ],
                self::TUBE => [
                    2000 => 655,
                    10000 => 819,
                    20000 => 1219,
                ],
            ],
            '2025-10' => [
                self::LARGE_LETTER => [
                    1000 => 330,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 450,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 450,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 450,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 735,
                    10000 => 915,
                    20000 => 1375,
                ],
                self::TUBE => [
                    2000 => 735,
                    10000 => 915,
                    20000 => 1375,
                ],
            ],
            '2026' => [
                self::LARGE_LETTER => [
                    1000 => 330,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 445,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 445,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 445,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 725,
                    10000 => 905,
                    20000 => 1365,
                ],
                self::TUBE => [
                    2000 => 725,
                    10000 => 905,
                    20000 => 1365,
                ],
            ],
            '2026-10' => [
                self::LARGE_LETTER => [
                    1000 => 345,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 470,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 470,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 470,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 760,
                    10000 => 960,
                    20000 => 1430,
                ],
                self::TUBE => [
                    2000 => 760,
                    10000 => 960,
                    20000 => 1430,
                ],
            ],
        ];

        $boxes = [
            self::LARGE_LETTER => [
                'length' => 353,
                'width' => 250,
                'height' => 25,
                'weight' => 1000,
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

        $boxPricing = self::getBoxPricing($boxes, $bands, 75);

        foreach ($boxPricing as $key => $box) {
            // 20% VAT
            if (!self::$includeVat) {
                $boxPricing[$key]['price'] = $box['price'] / 1.2;
            }
        }

        return $boxPricing;
    }
}
