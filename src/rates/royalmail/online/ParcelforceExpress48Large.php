<?php
namespace verbb\shippy\rates\royalmail\online;

use verbb\shippy\carriers\RoyalMailRates;

class ParcelforceExpress48Large extends RoyalMailRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(string $countryCode): array
    {
        $zone = self::getZone($countryCode);

        if ($zone !== 'UK') {
            return [];
        }

        // Online, express48large is only available for collection
        $bands = [
            '2026-10' => [
                'packet-150' => [
                    5000 => 5165,
                    10000 => 5975,
                    20000 => 7480,
                    30000 => 10145,
                ],
            ],
        ];

        $boxes = [
            'packet-150' => [
                'length' => 2500,
                'width' => 1250,
                'height' => 1250,
                'weight' => 30000,
            ],
        ];

        $boxPricing = self::addParcelforceUkCover(self::getBoxPricing($boxes, $bands));

        foreach ($boxPricing as $key => $box) {
            // 20% VAT
            if (!self::$includeVat) {
                $boxPricing[$key]['price'] = $box['price'] / 1.2;
            }
        }

        return $boxPricing;
    }
}
