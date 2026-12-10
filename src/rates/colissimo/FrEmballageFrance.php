<?php
namespace verbb\shippy\rates\colissimo;

use verbb\shippy\carriers\ColissimoRates;

class FrEmballageFrance extends ColissimoRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // Colissimo public prices from 1 January 2027 (https://www.laposte.fr/tarif-colissimo), in cents.
        // Colissimo Prêt-à-Envoyer packs to France, Monaco and Andorra, using La Poste's published pack sizes.
        // The soft pouch is 33 x 28 cm, and allows 2 cm of depth for its contents.
        return [
            'pouch-1kg' => [
                'length' => 330,
                'width' => 280,
                'height' => 20,
                'weight' => 1000,
                'price' => [
                    self::ZONE_FR => 1159,
                ],
            ],
            'box-M' => [
                'length' => 230,
                'width' => 130,
                'height' => 120,
                'weight' => 3000,
                'price' => [
                    self::ZONE_FR => 1109,
                ],
            ],
            'box-L' => [
                'length' => 290,
                'width' => 210,
                'height' => 150,
                'weight' => 5000,
                'price' => [
                    self::ZONE_FR => 1579,
                ],
            ],
        ];
    }
}
