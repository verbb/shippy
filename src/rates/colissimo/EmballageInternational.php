<?php
namespace verbb\shippy\rates\colissimo;

use verbb\shippy\carriers\ColissimoRates;

class EmballageInternational extends ColissimoRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // Colissimo public prices from 1 January 2027 (https://www.laposte.fr/tarif-colissimo), in cents.
        // Colissimo Prêt-à-Envoyer Monde packs, using La Poste's published pack sizes. The world price is the same for zones B and C.
        return [
            'box-L' => [
                'length' => 290,
                'width' => 210,
                'height' => 150,
                'weight' => 5000,
                'price' => [
                    self::ZONE_INTERNATIONAL_B => 6089,
                    self::ZONE_INTERNATIONAL_C => 6089,
                ],
            ],
            'box-XL' => [
                'length' => 400,
                'width' => 275,
                'height' => 195,
                'weight' => 7000,
                'price' => [
                    self::ZONE_INTERNATIONAL_B => 8609,
                    self::ZONE_INTERNATIONAL_C => 8609,
                ],
            ],
        ];
    }
}
