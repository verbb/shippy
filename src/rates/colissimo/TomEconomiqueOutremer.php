<?php
namespace verbb\shippy\rates\colissimo;

use verbb\shippy\carriers\ColissimoRates;

class TomEconomiqueOutremer extends ColissimoRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // La Poste only offers Colissimo ECO Outre-mer to zone OM1, so zone OM2 has no rates.
        // The service code stays, because it still has rates for zone OM1.
        return [];
    }
}
