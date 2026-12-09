<?php
namespace verbb\shippy\carriers;

use verbb\shippy\helpers\StringHelper;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\StaticRates;

class RoyalMailRates extends StaticRates
{
    // Constants
    // =========================================================================

    public const LETTER = 'letter';
    public const LARGE_LETTER = 'large-letter';
    public const SMALL_PARCEL_WIDE = 'small-parcel-wide';
    public const SMALL_PARCEL_DEEP = 'small-parcel-deep';
    public const SMALL_PARCEL_BIGGER = 'small-parcel-bigger';
    public const TUBE = 'tube';
    public const MEDIUM_PARCEL = 'medium-parcel';
    public const LONG_PARCEL = 'long-parcel';
    public const SQUARE_PARCEL = 'square-parcel';
    public const PACKET = 'packet';
    public const PARCEL = 'parcel';
    public const PRINTED_PAPERS = 'printed-papers';


    // Properties
    // =========================================================================

    public static CarrierInterface $carrier;
    public static Shipment $shipment;
    public static bool $checkCompensation = false;
    public static bool $includeVat = false;
    public static string $ratesType = 'online';

    protected static array $euro = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

    protected static array $europeZone1 = ['IE', 'DE', 'DK', 'FR', 'MC'];
    protected static array $europeZone2 = ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'EE', 'FI', 'GR', 'HU', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE'];
    protected static array $europeZone3 = ['AL', 'AD', 'AM', 'AZ', 'BY', 'BA', 'FO', 'GE', 'GI', 'GL', 'IS', 'KZ', 'KG', 'LI', 'MD', 'ME', 'MK', 'NO', 'RU', 'SM', 'RS', 'CH', 'TJ', 'TR', 'TM', 'UA', 'UZ', 'VA'];

    protected static array $worldZone2 = ['AU', 'PW', 'IO', 'CX', 'CC', 'CK', 'FJ', 'PF', 'TF', 'KI', 'MO', 'NR', 'NC', 'NZ', 'PG', 'NU', 'NF', 'LA', 'PN', 'TO', 'TV', 'WS', 'AS', 'SG', 'SB', 'TK'];

    protected static array $worldZone3 = ['US'];

    protected static array $farEast = ['CN', 'HK', 'MO', 'JP', 'MN', 'KP', 'KR', 'TW', 'BN', 'KH', 'TL', 'ID', 'LA', 'MY', 'MM', 'SG', 'TH', 'VN', 'RU'];

    protected static array $australasia = ['AU', 'PF', 'NU', 'TO', 'CX', 'KI', 'PG', 'TV', 'CC', 'NR', 'PN', 'VU', 'CK', 'NC', 'SB', 'WF', 'NZ', 'TK', 'WS', 'AS'];

    protected static array $europeNonEu = ['AL', 'AD', 'AM', 'AZ', 'BY', 'BA', 'GE', 'IS', 'LI', 'MD', 'MC', 'ME', 'MK', 'NO', 'RU', 'SM', 'RS', 'CH', 'TR', 'UA', 'GB', 'VA',];

    protected static array $rateYears = [
        '2019' => '2019-03-25',
        '2020' => '2020-03-23',
        '2021' => '2021-01-01',
        '2022' => '2022-04-04',
        '2023' => '2023-04-03',
        '2024' => '2024-07-01',
        '2024-10' => '2024-10-07',
        '2025' => '2025-04-07',
        '2025-10' => '2025-10-06',
        '2026' => '2026-04-07',
        '2026-10' => '2026-10-05',
    ];

    protected static array $internationalDefaultBox = [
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
        self::LONG_PARCEL => [
            'length' => 600,
            'width' => 150,
            'height' => 150,
            'weight' => 2000,
        ],
        self::SQUARE_PARCEL => [
            'length' => 300,
            'width' => 300,
            'height' => 300,
            'weight' => 2000,
        ],
        self::PARCEL => [
            'length' => 450,
            'width' => 225,
            'height' => 225,
            'weight' => 2000,
        ],
        self::MEDIUM_PARCEL => [
            'length' => 610,
            'width' => 460,
            'height' => 460,
            'weight' => 20000,
        ],
    ];


    // Public Methods
    // =========================================================================

    public static function getRate(string $serviceCode, RoyalMail $carrier, Shipment $shipment): ?Rate
    {
        $boxRates = [];

        // Set some variables
        self::$carrier = $carrier;
        self::$shipment = $shipment;
        self::$checkCompensation = $carrier->isCheckCompensation();
        self::$includeVat = $carrier->isIncludeVat();
        self::$ratesType = $carrier->getRatesType();

        // Resolve the class dynamically
        $className = 'verbb\\shippy\\rates\\royalmail\\' . strtolower(self::$ratesType) . '\\' . StringHelper::toPascalCase($serviceCode);

        if (class_exists($className)) {
            $rateClass = new $className();

            // Call the generic `getRates` method on the resolved class
            if ($rateBoxes = $rateClass::getRates($shipment->getTo()->getCountryCode())) {
                foreach ($rateBoxes as $key => &$rateBox) {
                    $rateBox['currency'] = 'GBP';

                    $price = $rateBox['price'] ?? null;

                    if ($price) {
                        // Without compensation checks, ignore any limit on the value each box covers
                        if (!self::$checkCompensation) {
                            unset($rateBox['itemValue']);
                        }

                        // All pricing in pence
                        $rateBox['price'] /= 100;
                        $boxRates[$key] = $rateBox;
                    }
                }
            }
        }

        // Given the box rates, ensure that we only return rates that the supplied shipment can fit in
        return self::getRateFromBoxRates($shipment, $carrier, $boxRates, $serviceCode);
    }


    // Protected Methods
    // =========================================================================

    protected static function getAllEuropeanCountries(): array
    {
        return array_merge(self::$europeZone1, self::$europeZone2, self::$europeZone3);
    }

    protected static function getZone(string $countryCode): string
    {
        if ($countryCode === 'GB') {
            return 'UK';
        } elseif (in_array($countryCode, self::$europeZone1)) {
            return 'EUR_1';
        } elseif (in_array($countryCode, self::$europeZone2)) {
            return 'EUR_2';
        } elseif (in_array($countryCode, self::$europeZone3)) {
            return 'EUR_3';
        } elseif (in_array($countryCode, self::$euro)) {
            return 'EU';
        } elseif (in_array($countryCode, self::$worldZone2)) {
            return '2';
        } elseif (in_array($countryCode, self::$worldZone3)) {
            return '3';
        }

        return '1';
    }

    protected static function getParcelforceZone(string $countryCode): string
    {
        if (in_array($countryCode, ['JE', 'GG', 'IM'])) {
            return '4';
        } elseif ('IE' === $countryCode) {
            return '5';
        } elseif (in_array($countryCode, ['BE', 'NL', 'LU'])) {
            return '6';
        } elseif (in_array($countryCode, ['FR', 'DE', 'DK'])) {
            return '7';
        } elseif (in_array($countryCode, ['IT', 'ES', 'PT', 'GR'])) {
            return '8';
        } elseif (in_array($countryCode, self::$euro)) {
            return '9';
        } elseif (in_array($countryCode, self::$europeNonEu)) {
            return '9_NON_EU';
        } elseif (in_array($countryCode, ['US', 'CA'])) {
            return '10';
        } elseif (in_array($countryCode, self::$farEast)) {
            return '11';
        } elseif (in_array($countryCode, self::$australasia)) {
            return '11';
        }

        return '12';
    }

    protected static function getRateYear(): int|string|null
    {
        // Get the last item as default
        $currentYear = key(array_slice(self::$rateYears, -1, 1, true));

        foreach (self::$rateYears as $year => $start) {
            if (date('Y-m-d') >= $start) {
                $currentYear = $year;
            }
        }

        return $currentYear;
    }

    protected static function isRateYearFrom(string $year): bool
    {
        $start = self::$rateYears[$year] ?? null;

        return $start !== null && date('Y-m-d') >= $start;
    }

    protected static function getValueForYear($array)
    {
        // Get the pricing as applicable
        $year = self::getRateYear();

        // Is there a rate for this year?
        $value = $array[$year] ?? null;

        // Try and find any previous years
        if (!$value) {
            $value = end($array);
        }

        return $value;
    }

    protected static function getBoxPricing(array $boxes, array $bands, int $maxCompensation = 0): array
    {
        // Exclude the service when the shipment value exceeds what it will compensate
        if (self::$checkCompensation && $maxCompensation && self::$shipment) {
            $totalValue = 0;

            foreach (self::$shipment->getPackages() as $package) {
                $totalValue += (float)$package->getPrice();
            }

            if ($totalValue > $maxCompensation) {
                return [];
            }
        }

        // Get the pricing as applicable
        $pricingBand = self::getValueForYear($bands);

        $boxesWithPricing = [];

        // Get pricing for this year and for each box
        foreach ($boxes as $key => $box) {
            $prices = $pricingBand[$key] ?? $pricingBand[self::PACKET] ?? [];

            // For ease-of-use, create multiple boxes for each weight
            foreach ($prices as $weight => $price) {
                $newKey = $key . '-' . $weight;
                $newBox = $box;
                $newBox['weight'] = $weight;
                $newBox['price'] = $price;

                $boxesWithPricing[$newKey] = $newBox;
            }
        }

        return $boxesWithPricing;
    }

    protected static function getInternationalBoxPricing(array $bands, string $countryCode, int $maxCompensation = 0): array
    {
        $boxes = self::$internationalDefaultBox;

        // Prices will be in international format, so grab the right one.
        // Europe, Zone 1, Zone 2, Zone 3 (previously Zone 1)
        $boxPricing = self::getBoxPricing($boxes, $bands, $maxCompensation);
        $zone = self::getZone($countryCode);

        foreach ($boxPricing as $key => &$box) {
            if ($zone === 'EUR_1') {
                $box['price'] = $box['price'][0];
            } elseif ($zone === 'EUR_2') {
                $box['price'] = $box['price'][1];
            } elseif ($zone === 'EUR_3' || $zone === 'EU') {
                $box['price'] = $box['price'][2];
            } elseif ($zone === '1') {
                $box['price'] = $box['price'][3];
            } elseif ($zone === '2') {
                $box['price'] = $box['price'][4];
            } elseif ($zone === '3') {
                // Fallback to zone 1 for older prices.
                $box['price'] = $box['price'][5] ?? $box['price'][3];
            } else {
                // No price for this country
                unset($boxPricing[$key]);
            }
        }

        return $boxPricing;
    }

    protected static function addInternationalTrackedCover(array $boxPricing): array
    {
        if (!self::$checkCompensation || !self::$shipment || !self::isRateYearFrom('2026')) {
            return $boxPricing;
        }

        $totalValue = 0;

        foreach (self::$shipment->getPackages() as $package) {
            $totalValue += (float)$package->getPrice();
        }

        // £50 cover is included
        if ($totalValue <= 50) {
            return $boxPricing;
        }

        // Cover is only available up to £250
        if ($totalValue > 250) {
            return [];
        }

        // Cover up to £250 costs £3.10 more. Prices are in pence.
        foreach ($boxPricing as &$box) {
            $box['price'] += 310;
        }

        unset($box);

        return $boxPricing;
    }

    protected static function addParcelforceUkCover(array $boxPricing): array
    {
        if (!self::$shipment || !self::isRateYearFrom('2026')) {
            return $boxPricing;
        }

        $totalValue = 0;

        foreach (self::$shipment->getPackages() as $package) {
            $totalValue += (float)$package->getPrice();
        }

        // Cover is only available up to £2,500, like Parcelforce's international services
        if ($totalValue > 2500) {
            return [];
        }

        // £150 cover is included, and more is bought in bands
        $cost = self::getAdditionalCompensationCost($totalValue, 150);

        foreach ($boxPricing as &$box) {
            $box['price'] += $cost;
        }

        unset($box);

        return $boxPricing;
    }

    protected static function getInternationalTrackedBoxPricing(array $bands, string $countryCode, int $maxCompensation = 0): array
    {
        $boxes = self::$internationalDefaultBox;

        $boxPricing = self::getBoxPricing($boxes, $bands, $maxCompensation);
        $zone = self::getZone($countryCode);

        foreach ($boxPricing as $key => &$box) {
            // A single price applies to every destination
            if (!is_array($box['price'])) {
                continue;
            }

            // Prices keyed by zone, with any separately priced countries overriding their zone
            if (!array_key_exists(0, $box['price'])) {
                $price = $box['price'][$countryCode] ?? $box['price'][$zone === 'EU' ? 'EUR_3' : $zone] ?? null;

                if ($price === null) {
                    unset($boxPricing[$key]);
                } else {
                    $box['price'] = $price;
                }

                continue;
            }

            // Older prices are positional arrays
            if ($zone === 'IE') {
                $box['price'] = $box['price'][0];
            } elseif ($zone === 'FR') {
                $box['price'] = $box['price'][1];
            } elseif ($zone === 'DE') {
                $box['price'] = $box['price'][2];
            } elseif ($zone === 'ES') {
                $box['price'] = $box['price'][3];
            } elseif ($zone === 'IT') {
                $box['price'] = $box['price'][4];
            } elseif ($zone === 'CA') {
                $box['price'] = $box['price'][5];
            } elseif ($zone === 'CN') {
                $box['price'] = $box['price'][6];
            } elseif ($zone === 'JP') {
                $box['price'] = $box['price'][7];
            } elseif ($zone === 'AU') {
                $box['price'] = $box['price'][8];
            } elseif ($zone === 'NZ') {
                $box['price'] = $box['price'][9];
            } elseif ($zone === 'HK') {
                $box['price'] = $box['price'][10];
            } elseif ($zone === 'EUR_1') {
                $box['price'] = $box['price'][11];
            } elseif ($zone === 'EUR_2') {
                $box['price'] = $box['price'][12];
            } elseif ($zone === 'EUR_3' || $zone === 'EU') {
                $box['price'] = $box['price'][13];
            } elseif ($zone === '1') {
                $box['price'] = $box['price'][14];
            } elseif ($zone === '2') {
                $box['price'] = $box['price'][15];
            } elseif ($zone === '3') {
                // Fallback to zone 1 for older prices.
                $box['price'] = $box['price'][16] ?? $box['price'][14];
            } else {
                // No price for this country
                unset($boxPricing[$key]);
            }
        }

        return $boxPricing;
    }

    protected static function getParcelforceBoxPricing(array $bands, string $countryCode, array $options = []): array
    {
        $boxesWithPricing = [];
        $maximumTotalCover = $options['maximumTotalCover'] ?? 0;
        $maximumInclusiveCompensation = $options['maximumInclusiveCompensation'] ?? 0;

        $zone = self::getParcelforceZone($countryCode);

        // Get the pricing as applicable
        $pricingBand = self::getValueForYear($bands);

        // Get the pricing band for the country if it's priced separately, or its zone
        $pricing = $pricingBand[$countryCode] ?? $pricingBand[$zone] ?? [];

        if (!$pricing) {
            return [];
        }

        $totalValuedItems = 0;
        $totalActualWeight = 0;
        $totalVolumetricWeight = 0;

        foreach (self::$shipment->getPackages() as $package) {
            $totalValuedItems += $package->getPrice();
            $totalActualWeight += $package->getWeight();
            $totalVolumetricWeight += self::getVolumetricWeight($package->getLength(), $package->getWidth(), $package->getHeight());
        }

        $chargeableWeight = ($totalActualWeight > $totalVolumetricWeight) ? $totalActualWeight : $totalVolumetricWeight;

        foreach ($pricing as $maxWeight => $price) {
            if ($chargeableWeight <= $maxWeight) {
                // Don't return the quote if valued items is greater than maximum total
                // cover of the service.
                if ($maximumTotalCover > 0 && $totalValuedItems > $maximumTotalCover) {
                    return [];
                }

                // Additional compensation cost.
                $price += self::getAdditionalCompensationCost($totalValuedItems, $maximumInclusiveCompensation);

                // International prices are zero-rated for VAT, so there's no VAT to remove
                // There are no boxes, so make some large-ish ones. It's weight-based
                $key = 'Weighted-Box-' . $maxWeight;

                $boxesWithPricing[$key] = [
                    'length' => 1000,
                    'width' => 1000,
                    'height' => 1000,
                    'weight' => $maxWeight,
                    'price' => $price,
                ];
            }
        }

        return $boxesWithPricing;
    }

    protected static function getVolumetricWeight($l, $w, $h): float|int
    {
        return ($l * $w * $h) / 5000;
    }

    protected static function getAdditionalCompensationCost($valuedItem, $maximumInclusiveCompensation): float|int
    {
        // No compensation included for globaleconomy service and if it's under
        // max. inc. compensation there's no extra cost.
        if (!$maximumInclusiveCompensation || $valuedItem <= $maximumInclusiveCompensation) {
            return 0;
        }

        // From April 2026, extra cover is sold in fixed bands. Prices are in pence including VAT.
        if (self::isRateYearFrom('2026')) {
            if ($valuedItem <= 750) {
                return 700;
            }

            if ($valuedItem <= 1000) {
                return 3000;
            }

            return 6500;
        }

        // £1.80 including VAT for the first extra £100 cover. The additional
        // cost is in pence since it will be added before converting back to £.
        $cost = 180;
        $extra = ($valuedItem - $maximumInclusiveCompensation) - 100;

        if (0 >= $extra) {
            return $cost;
        }

        // £4.50 including VAT for every subsequent £100. The additional cost
        // is in pence since it will be added before converting back to £.
        $cost += ceil($extra / 100) * 450;

        return $cost;
    }

}
