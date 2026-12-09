<?php
namespace verbb\shippy\rates\royalmail\postoffice;

use verbb\shippy\carriers\RoyalMailRates;

class Tracked24 extends RoyalMailRates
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
                    750 => 360,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 499,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 499,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 499,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 729,
                    10000 => 899,
                    20000 => 1349,
                ],
                self::TUBE => [
                    2000 => 729,
                    10000 => 899,
                    20000 => 1349,
                ],
            ],
            '2025' => [
                self::LARGE_LETTER => [
                    750 => 370,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 515,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 515,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 515,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 745,
                    10000 => 929,
                    20000 => 1399,
                ],
                self::TUBE => [
                    2000 => 745,
                    10000 => 929,
                    20000 => 1399,
                ],
            ],
            '2025-10' => [
                self::LARGE_LETTER => [
                    1000 => 395,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 575,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 575,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 575,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 835,
                    10000 => 1035,
                    20000 => 1575,
                ],
                self::TUBE => [
                    2000 => 835,
                    10000 => 1035,
                    20000 => 1575,
                ],
            ],
            '2026' => [
                self::LARGE_LETTER => [
                    1000 => 395,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 570,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 570,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 570,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 825,
                    10000 => 1025,
                    20000 => 1565,
                ],
                self::TUBE => [
                    2000 => 825,
                    10000 => 1025,
                    20000 => 1565,
                ],
            ],
            '2026-10' => [
                self::LARGE_LETTER => [
                    1000 => 415,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 605,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 605,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 605,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 885,
                    10000 => 1105,
                    20000 => 1705,
                ],
                self::TUBE => [
                    2000 => 885,
                    10000 => 1105,
                    20000 => 1705,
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
