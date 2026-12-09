<?php
namespace verbb\shippy\rates\royalmail\online;

use verbb\shippy\carriers\RoyalMailRates;

class ParcelforceIrelandexpress extends RoyalMailRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(string $countryCode): array
    {
        $zone = self::getZone($countryCode);

        if ($zone === 'UK') {
            return [];
        }

        // irelandexpress only runs from Northern Ireland to the Republic of Ireland
        $fromPostcode = strtoupper(trim((string)self::$shipment?->getFrom()?->getPostalCode()));

        if (!str_starts_with($fromPostcode, 'BT')) {
            return [];
        }

        $bands = [
            '2026-10' => [
                '5' => [
                    1000 => 1668,
                    2000 => 1668,
                    3000 => 1770,
                    4000 => 1770,
                    5000 => 1770,
                    6000 => 2112,
                    7000 => 2112,
                    8000 => 2112,
                    9000 => 2112,
                    10000 => 2112,
                    11000 => 2796,
                    12000 => 2796,
                    13000 => 2796,
                    14000 => 2796,
                    15000 => 2796,
                    16000 => 3336,
                    17000 => 3336,
                    18000 => 3336,
                    19000 => 3336,
                    20000 => 3336,
                    21000 => 4458,
                    22000 => 4458,
                    23000 => 4458,
                    24000 => 4458,
                    25000 => 4458,
                    26000 => 4878,
                    27000 => 4878,
                    28000 => 4878,
                    29000 => 4878,
                    30000 => 4878,
                ],
            ],
        ];

        return self::getParcelforceBoxPricing($bands, $countryCode, [
            'maximumInclusiveCompensation' => 200,
            'maximumTotalCover' => 2500,
        ]);
    }
}
