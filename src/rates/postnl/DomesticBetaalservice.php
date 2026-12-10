<?php
namespace verbb\shippy\rates\postnl;

use verbb\shippy\carriers\PostNLRates;

class DomesticBetaalservice extends PostNLRates
{
    // Static Methods
    // =========================================================================

    public static function getRates(): array
    {
        // PostNL no longer offers Betaalservice (cash on delivery) at consumer prices, so it has no rates.
        // The service code stays so stores that list it keep working.
        return [];
    }
}
