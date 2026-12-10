<?php
namespace verbb\shippy\carriers;

use verbb\shippy\helpers\StringHelper;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\StaticRates;

class ColissimoRates extends StaticRates
{
    // Constants
    // =========================================================================

    public const ZONE_FR = 1;
    public const ZONE_DOM = 2;
    public const ZONE_TOM = 3;
    public const ZONE_INTERNATIONAL_A = 4;
    public const ZONE_INTERNATIONAL_B = 5;
    public const ZONE_INTERNATIONAL_C = 6;
    public const ZONE_UK = 7;


    // Properties
    // =========================================================================

    // France, Andorra, Monaco
    private static array $france = ['FR', 'AD', 'MC'];

    // Outre-mer zone OM1: Guadeloupe, Martinique, French Guiana, Réunion, Mayotte, Saint-Pierre-et-Miquelon, Saint-Martin, Saint-Barthélemy
    private static array $DOM = ['GP', 'MQ', 'GF', 'RE', 'YT', 'PM', 'MF', 'BL'];

    // Outre-mer zone OM2: New Caledonia, French Polynesia, Wallis and Futuna, French Southern Territories
    private static array $TOM = ['NC', 'PF', 'WF', 'TF'];

    // International Zone A: the European Union, Switzerland, Liechtenstein, San Marino and the Vatican
    private static array $internationalZoneA = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'CH', 'LI', 'SM', 'VA'];

    // The United Kingdom has its own prices, above zone A
    private static array $unitedKingdom = ['GB'];

    // International Zone B: Eastern Europe (except the European Union, Switzerland and Russia), Norway, Maghreb
    private static array $internationalZoneB = ['AL', 'AM', 'AZ', 'BY', 'BA', 'GE', 'IS', 'MK', 'MD', 'ME', 'RS', 'TR', 'UA', 'NO', 'DZ', 'LY', 'MA', 'MR', 'TN'];


    // Public Methods
    // =========================================================================

    public static function getRate(string $serviceCode, Colissimo $carrier, Shipment $shipment): ?Rate
    {
        $boxRates = [];

        // Get the zone for the country, which defines which pricing we should use.
        $zone = self::getZone($shipment->getTo()->getCountryCode());

        // Get a prefix for the country. Rates can vary
        $prefix = self::getPrefix($shipment->getTo()->getCountryCode());

        // Resolve the class dynamically
        $className = 'verbb\\shippy\\rates\\colissimo\\' . StringHelper::toPascalCase($prefix) . StringHelper::toPascalCase($serviceCode);

        if (class_exists($className)) {
            $rateClass = new $className();

            // Call the generic `getRates` method on the resolved class
            foreach ($rateClass::getRates() as $key => &$rateBox) {
                $price = $rateBox['price'][$zone] ?? null;

                if ($price) {
                    // All pricing in cents
                    $rateBox['price'] = $price / 100;
                    $rateBox['currency'] = 'EUR';

                    $boxRates[$key] = $rateBox;
                }
            }
        }

        // Given the box rates, ensure that we only return rates that the supplied shipment can fit in
        return self::getRateFromBoxRates($shipment, $carrier, $boxRates, $serviceCode);
    }


    // Protected Methods
    // =========================================================================

    protected static function getZone($country): int
    {
        if (in_array($country, self::$france)) {
            return self::ZONE_FR;
        } else if (in_array($country, self::$DOM)) {
            return self::ZONE_DOM;
        } else if (in_array($country, self::$TOM)) {
            return self::ZONE_TOM;
        } else if (in_array($country, self::$internationalZoneA)) {
            return self::ZONE_INTERNATIONAL_A;
        } else if (in_array($country, self::$unitedKingdom)) {
            return self::ZONE_UK;
        } else if (in_array($country, self::$internationalZoneB)) {
            return self::ZONE_INTERNATIONAL_B;
        }

        return self::ZONE_INTERNATIONAL_C;
    }

    protected static function getPrefix($country): string
    {
        if (in_array($country, self::$france)) {
            return 'fr';
        } else if (in_array($country, self::$DOM)) {
            return 'dom';
        } else if (in_array($country, self::$TOM)) {
            return 'tom';
        }

        return '';
    }

}
