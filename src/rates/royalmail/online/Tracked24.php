<?php
namespace verbb\shippy\rates\royalmail\online;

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
                    750 => 350,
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
                    2000 => 599,
                    10000 => 769,
                    20000 => 1219,
                ],
                self::TUBE => [
                    2000 => 599,
                    10000 => 769,
                    20000 => 1219,
                ],
            ],
            '2025' => [
                self::LARGE_LETTER => [
                    750 => 360,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 429,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 429,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 429,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 605,
                    10000 => 790,
                    20000 => 1260,
                ],
                self::TUBE => [
                    2000 => 605,
                    10000 => 790,
                    20000 => 1260,
                ],
            ],
            '2025-10' => [
                self::LARGE_LETTER => [
                    1000 => 380,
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
                    2000 => 635,
                    10000 => 825,
                    20000 => 1330,
                ],
                self::TUBE => [
                    2000 => 635,
                    10000 => 825,
                    20000 => 1330,
                ],
            ],
            '2026' => [
                self::LARGE_LETTER => [
                    1000 => 380,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 465,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 465,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 465,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 655,
                    10000 => 855,
                    20000 => 1385,
                ],
                self::TUBE => [
                    2000 => 655,
                    10000 => 855,
                    20000 => 1385,
                ],
            ],
            '2026-10' => [
                self::LARGE_LETTER => [
                    1000 => 390,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 480,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 480,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 480,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 675,
                    10000 => 880,
                    20000 => 1430,
                ],
                self::TUBE => [
                    2000 => 675,
                    10000 => 880,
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
