<?php
namespace verbb\shippy\carriers;

use verbb\shippy\helpers\StringHelper;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\StaticRates;

class PostNLRates extends StaticRates
{
    // Constants
    // =========================================================================

    public const ZONE_NL = 1;
    public const ZONE_EU1 = 2;
    public const ZONE_EU2 = 3;
    public const ZONE_EU3 = 4;
    public const ZONE_WORLD = 5;


    // Properties
    // =========================================================================

    // PostNL's EUR1 zone: Belgium, Denmark, Germany, France (with Monaco), Italy, Luxembourg, Austria, Spain and Sweden
    private static array $eur1 = ['AT', 'BE', 'DE', 'DK', 'ES', 'FR', 'IT', 'LU', 'MC', 'SE'];

    // PostNL's EUR2 zone: the rest of Europe, except Russia. PostNL no longer has a separate EUR3 zone, so `ZONE_EU3` is unused.
    private static array $eur2 = [
        'AD', 'AL', 'AX', 'BA', 'BG', 'BY', 'CH', 'CY', 'CZ', 'EE', 'FI', 'FO', 'GB', 'GG', 'GI', 'GL', 'GR', 'HR', 'HU', 'IE', 'IM', 'IS', 'JE', 'LI', 'LT', 'LV', 'MD', 'ME', 'MK', 'MT', 'NO', 'PL', 'PT', 'RO', 'RS', 'SI', 'SK', 'SM', 'TR', 'UA', 'VA', 'XK',
    ];

    // Countries PostNL prices together with another country
    private static array $priceCountries = ['MC' => 'FR'];

    // Rest of the world.
    private static array $world = [
        'AE', 'AM', 'ANT', 'AQ', 'AR', 'AS', 'AW', 'AZ', 'BB', 'BD', 'BF', 'BI', 'BM', 'BN', 'CG', 'CI', 'CM', 'CN', 'DJ', 'DZ', 'EG', 'FK', 'GE', 'GF', 'GH', 'GM', 'GN', 'GP', 'HK', 'IN', 'IQ', 'JM', 'JP', 'KE', 'KG', 'KP', 'KR', 'KW', 'KZ', 'LK', 'MA', 'MG', 'ML', 'MM', 'MN', 'MO', 'MQ', 'MR', 'MS', 'MU', 'MY', 'NC', 'NE', 'NG', 'NZ', 'PF', 'RE', 'RU', 'RUA', 'SC', 'SG', 'SN', 'SY', 'TD', 'TF', 'TG', 'TH', 'TJ', 'TM', 'TN', 'TW', 'TZ', 'UG', 'UZ', 'VC', 'WS', 'XS', 'XZ', 'YE', 'ZW', 'AF', 'AG', 'AI', 'AO', 'AU', 'BH', 'BJ', 'BO', 'BQ', 'BR', 'BS', 'BT', 'BV', 'BW', 'BZ', 'CA', 'CC', 'CD', 'CF', 'CK', 'CL', 'CO', 'CR', 'CU', 'CV', 'CW', 'CX', 'DM', 'DO', 'EC', 'EH', 'ER', 'ET', 'FJ', 'FM', 'GA', 'GD', 'GQ', 'GS', 'GT', 'GU', 'GW', 'GY', 'HM', 'HN', 'HT', 'ID', 'IL', 'IR', 'JO', 'KH', 'KI', 'KM', 'KN', 'KY', 'LA', 'LB', 'LC', 'LR', 'LS', 'LY', 'MH', 'MP', 'MV', 'MW', 'MX', 'MZ', 'NA', 'NF', 'NI', 'NP', 'NR', 'NU', 'OM', 'PA', 'PC', 'PE', 'PG', 'PH', 'PK', 'PM', 'PN', 'PR', 'PS', 'PW', 'PY', 'QA', 'RW', 'SA', 'SB', 'SD', 'SH', 'SHST', 'SJ', 'SL', 'SO', 'SR', 'SS', 'ST', 'SV', 'SX', 'SZ', 'TC', 'TK', 'TL', 'TO', 'TT', 'TV', 'UM', 'US', 'UY', 'VE', 'VI', 'VN', 'VU', 'WF', 'X1', 'XL', 'YT', 'ZA', 'ZM', 'BL', 'MF', 'VG', 'IO',
    ];


    // Public Methods
    // =========================================================================

    public static function getRate(string $serviceCode, PostNL $carrier, Shipment $shipment): ?Rate
    {
        $boxRates = [];

        $countryCode = $shipment->getTo()->getCountryCode();

        // Get the zone for the country, which defines which pricing we should use.
        $zone = self::getZone($countryCode);

        // PostNL prices international parcels per country, and France's price includes Monaco
        $priceCountry = self::$priceCountries[$countryCode] ?? $countryCode;

        // Get a prefix for the country. Rates can vary
        $prefix = self::getPrefix($shipment->getTo()->getCountryCode());

        // Resolve the class dynamically
        $className = 'verbb\\shippy\\rates\\postnl\\' . StringHelper::toPascalCase($prefix) . StringHelper::toPascalCase($serviceCode);

        if (class_exists($className)) {
            $rateClass = new $className();

            // Call the generic `getRates` method on the resolved class
            foreach ($rateClass::getRates() as $key => &$rateBox) {
                // Use the country's own price where the table has one, even `false` for a weight PostNL doesn't offer there.
                // Countries PostNL doesn't list fall back to their zone's price.
                $prices = $rateBox['price'];
                $price = array_key_exists($priceCountry, $prices) ? $prices[$priceCountry] : ($prices[$zone] ?? null);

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
        if ($country === 'NL') {
            return self::ZONE_NL;
        } else if (in_array($country, self::$eur1)) {
            return self::ZONE_EU1;
        } else if (in_array($country, self::$eur2)) {
            return self::ZONE_EU2;
        } else if (in_array($country, self::$world)) {
            return self::ZONE_WORLD;
        }

        return 0;
    }

    protected static function getPrefix($country): string
    {
        if ($country === 'NL') {
            return 'domestic';
        }

        return 'international';
    }

}