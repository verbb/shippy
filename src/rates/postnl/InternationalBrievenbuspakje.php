<?php
namespace verbb\shippy\rates\postnl;

use verbb\shippy\carriers\PostNLRates;

class InternationalBrievenbuspakje extends PostNLRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // PostNL consumer prices per country from January 2026 (Basisprijzen buspakjes en pakketten buitenland, https://www.postnl.nl/tarieven/), in cents, with online franking. PostNL hasn't published its 2027 prices per country yet.
        // Countries PostNL doesn't list use its price for other European countries (`ZONE_EU2`) or other countries, Russia included (`ZONE_WORLD`).
        // Buspakje with track & trace, which fits through a letterbox, to 1 kg and 38 x 26.5 x 3.2 cm.
        return [
            'buspakje-500g' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 500,
                'price' => [
                    self::ZONE_NL => false,
                    'AT' => 1025,
                    'AU' => 1400,
                    'BE' => 950,
                    'BG' => 1125,
                    'BR' => 1400,
                    'CA' => 1400,
                    'CH' => 1125,
                    'CN' => 1400,
                    'CY' => 1125,
                    'CZ' => 1125,
                    'DE' => 950,
                    'DK' => 1025,
                    'EE' => 1125,
                    'ES' => 950,
                    'FI' => 1125,
                    'FR' => 950,
                    'GB' => 1075,
                    'GR' => 1125,
                    'HK' => 1400,
                    'HR' => 1125,
                    'HU' => 1125,
                    'IE' => 1075,
                    'IT' => 950,
                    'JP' => 1400,
                    'LT' => 1125,
                    'LU' => 950,
                    'LV' => 1125,
                    'MT' => 1125,
                    'NO' => 1125,
                    'NZ' => 1400,
                    'PL' => 1125,
                    'PT' => 1075,
                    'RO' => 1125,
                    'SE' => 950,
                    'SI' => 1125,
                    'SK' => 1125,
                    'US' => 1400,
                    'ZA' => 1400,
                    self::ZONE_EU2 => 1125,
                    self::ZONE_WORLD => 1400,
                ],
            ],
            'buspakje-1kg' => [
                'length' => 380,
                'width' => 265,
                'height' => 32,
                'weight' => 1000,
                'price' => [
                    self::ZONE_NL => false,
                    'AT' => 1150,
                    'AU' => 2300,
                    'BE' => 950,
                    'BG' => 1425,
                    'BR' => 2100,
                    'CA' => 2100,
                    'CH' => 1425,
                    'CN' => 2100,
                    'CY' => 1425,
                    'CZ' => 1425,
                    'DE' => 1025,
                    'DK' => 1150,
                    'EE' => 1425,
                    'ES' => 1025,
                    'FI' => 1425,
                    'FR' => 1025,
                    'GB' => 1250,
                    'GR' => 1425,
                    'HK' => 2100,
                    'HR' => 1425,
                    'HU' => 1425,
                    'IE' => 1300,
                    'IT' => 1025,
                    'JP' => 2100,
                    'LT' => 1425,
                    'LU' => 1025,
                    'LV' => 1425,
                    'MT' => 1425,
                    'NO' => 1425,
                    'NZ' => 2300,
                    'PL' => 1400,
                    'PT' => 1250,
                    'RO' => 1425,
                    'SE' => 1050,
                    'SI' => 1425,
                    'SK' => 1425,
                    'US' => 2100,
                    'ZA' => 2100,
                    self::ZONE_EU2 => 1425,
                    self::ZONE_WORLD => 2100,
                ],
            ],
        ];
    }
}
