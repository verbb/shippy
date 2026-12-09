<?php
namespace verbb\shippy\rates\royalmail\postoffice;

use verbb\shippy\carriers\RoyalMailRates;

class SecondClassSigned extends RoyalMailRates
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
                    100 => 291,
                ],
                self::LARGE_LETTER => [
                    100 => 355,
                    250 => 390,
                    500 => 440,
                    750 => 470,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 590,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 590,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 590,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 855,
                    10000 => 1035,
                    20000 => 1495,
                ],
            ],
            '2026' => [
                self::LETTER => [
                    100 => 291,
                ],
                self::LARGE_LETTER => [
                    100 => 355,
                    250 => 390,
                    500 => 440,
                    750 => 470,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 585,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 585,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 585,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 855,
                    10000 => 1035,
                    20000 => 1475,
                ],
            ],
            '2026-10' => [
                self::LETTER => [
                    100 => 291,
                ],
                self::LARGE_LETTER => [
                    100 => 355,
                    250 => 390,
                    500 => 440,
                    750 => 470,
                ],
                self::SMALL_PARCEL_WIDE => [
                    2000 => 620,
                ],
                self::SMALL_PARCEL_DEEP => [
                    2000 => 620,
                ],
                self::SMALL_PARCEL_BIGGER => [
                    2000 => 620,
                ],
                self::MEDIUM_PARCEL => [
                    2000 => 910,
                    10000 => 1110,
                    20000 => 1580,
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

        $boxPricing = self::getBoxPricing($boxes, $bands, 50);

        // Tables before October 2025 hold the standard price, so add the Signed For fee. Later tables hold the full Signed For price.
        $signedForCost = self::getValueForYear([
            '2024' => 170,
            '2024-10' => 170,
            '2025' => 170,
            '2025-10' => 0,
        ]);

        $signedForPackageCost = self::getValueForYear([
            '2024' => 140,
            '2024-10' => 140,
            '2025' => 140,
            '2025-10' => 0,
        ]);

        foreach ($boxPricing as $key => &$box) {
            if (str_contains($key, 'letter-')) {
                $additionalCost = $signedForCost;
            } else {
                $additionalCost = $signedForPackageCost;
            }

            if ($additionalCost) {
                $box['price'] += $additionalCost;
            }
        }

        return $boxPricing;
    }
}
