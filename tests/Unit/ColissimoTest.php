<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use verbb\shippy\carriers\Colissimo;
use verbb\shippy\carriers\ColissimoRates;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Shipment;

class ColissimoTest extends TestCase
{
    public function testFranceIsPricedFromThe2027Grid(): void
    {
        $this->assertSame(5.79, $this->rates('FR', 250)['france']);
        $this->assertSame(10.09, $this->rates('FR', 1000)['france']);
        $this->assertSame(18.29, $this->rates('FR', 5000)['france']);
        $this->assertSame(41.79, $this->rates('FR', 30000)['france']);
    }

    public function testFranceHasA15KgBand(): void
    {
        $this->assertSame(33.79, $this->rates('FR', 12000)['france']);
    }

    public function testMonacoAndAndorraArePricedAsFrance(): void
    {
        $this->assertSame(10.09, $this->rates('MC', 1000)['france']);
        $this->assertSame(10.09, $this->rates('AD', 1000)['france']);
    }

    public function testGermanyIsPricedAsEurope(): void
    {
        $rates = $this->rates('DE', 1000);

        $this->assertSame(20.39, $rates['europe']);
        $this->assertArrayNotHasKey('international', $rates);
    }

    public function testTheUnitedKingdomHasItsOwnEuropePrice(): void
    {
        $this->assertSame(24.39, $this->rates('GB', 1000)['europe']);
        $this->assertSame(96.79, $this->rates('GB', 25000)['europe']);
    }

    public function testLiechtensteinSanMarinoAndTheVaticanArePricedAsEurope(): void
    {
        foreach (['LI', 'SM', 'VA', 'CH'] as $country) {
            $this->assertSame(20.39, $this->rates($country, 1000)['europe'], $country);
        }
    }

    public function testEuropeCharges20KgPricesTo30Kg(): void
    {
        $this->assertSame(71.69, $this->rates('BE', 12000)['europe']);
        $this->assertSame(92.79, $this->rates('BE', 25000)['europe']);
    }

    public function testMoroccoIsZoneBAndMacauIsZoneC(): void
    {
        $this->assertSame(29.79, $this->rates('MA', 1000)['international']);
        $this->assertSame(41.29, $this->rates('MO', 1000)['international']);
    }

    public function testZoneBAndCAreQuotedBetween10And20Kg(): void
    {
        $this->assertSame(93.99, $this->rates('NO', 15000)['international']);
        $this->assertSame(221.99, $this->rates('US', 15000)['international']);
        $this->assertSame(270.49, $this->rates('US', 20000)['international']);
        $this->assertArrayNotHasKey('international', $this->rates('US', 25000));
    }

    public function testFrenchGuianaIsOutreMerAndGuyanaIsInternational(): void
    {
        $guiana = $this->rates('GF', 1000);

        $this->assertSame(18.05, $guiana['outremer']);
        $this->assertSame(11.15, $guiana['economique-outremer']);
        $this->assertArrayNotHasKey('international', $guiana);

        $guyana = $this->rates('GY', 1000);

        $this->assertSame(41.29, $guyana['international']);
        $this->assertArrayNotHasKey('outremer', $guyana);
    }

    public function testSaintPierreSaintMartinAndSaintBarthelemyAreZoneOm1(): void
    {
        foreach (['PM', 'MF', 'BL'] as $country) {
            $rates = $this->rates($country, 1000);

            $this->assertSame(18.05, $rates['outremer'], $country);
            $this->assertSame(11.15, $rates['economique-outremer'], $country);
        }
    }

    public function testZoneOm2IsPricedFromThe2027Grid(): void
    {
        $this->assertSame(18.0, $this->rates('NC', 1000)['outremer']);
        $this->assertArrayNotHasKey('economique-outremer', $this->rates('NC', 1000));
        $this->assertSame(272.87, $this->rates('PF', 30000)['outremer']);
    }

    public function testHeavyEconomiqueOutreMerParcelsArePricedAt30Kg(): void
    {
        $rates = $this->rates('GP', 25000);

        $this->assertSame(86.96, $rates['economique-outremer']);
        $this->assertSame(135.87, $rates['outremer']);
    }

    public function testPretAEnvoyerPacksArePricedFromThe2027Grid(): void
    {
        $this->assertSame(11.09, $this->rates('FR', 2000, [200, 120, 100])['emballage-france']);
        $this->assertSame(60.89, $this->rates('US', 4000, [280, 200, 140])['emballage-international']);
        $this->assertSame(86.09, $this->rates('MA', 6000, [380, 260, 180])['emballage-international']);
    }

    public function testParcelsOverTheSizeLimitHaveNoRates(): void
    {
        // 160 cm in length + width + height
        $this->assertSame([], $this->rates('FR', 1000, [900, 400, 300]));

        // Over 100 cm long
        $this->assertSame([], $this->rates('FR', 1000, [1010, 200, 100]));

        // 140 cm in length + width + height
        $this->assertSame(10.09, $this->rates('FR', 1000, [600, 400, 400])['france']);
    }

    public function testRatesAreInEuros(): void
    {
        $response = $this->response('FR', 1000);

        $this->assertNotEmpty($response->getRates());

        foreach ($response->getRates() as $rate) {
            $this->assertSame('EUR', $rate->getCurrency());
        }
    }

    public function testZones(): void
    {
        $zones = [
            'FR' => ColissimoRates::ZONE_FR,
            'GP' => ColissimoRates::ZONE_DOM,
            'GF' => ColissimoRates::ZONE_DOM,
            'BL' => ColissimoRates::ZONE_DOM,
            'NC' => ColissimoRates::ZONE_TOM,
            'DE' => ColissimoRates::ZONE_INTERNATIONAL_A,
            'LI' => ColissimoRates::ZONE_INTERNATIONAL_A,
            'GB' => ColissimoRates::ZONE_UK,
            'MA' => ColissimoRates::ZONE_INTERNATIONAL_B,
            'MO' => ColissimoRates::ZONE_INTERNATIONAL_C,
            'GY' => ColissimoRates::ZONE_INTERNATIONAL_C,
        ];

        $getZone = new ReflectionMethod(ColissimoRates::class, 'getZone');
        $getZone->setAccessible(true);

        foreach ($zones as $country => $zone) {
            $this->assertSame($zone, $getZone->invoke(null, $country), $country);
        }
    }

    private function rates(string $countryCode, int $weight, array $dimensions = [300, 200, 100]): array
    {
        $rates = [];

        foreach ($this->response($countryCode, $weight, $dimensions)->getRates() as $rate) {
            $rates[$rate->getServiceCode()] = round((float)$rate->getRate(), 2);
        }

        return $rates;
    }

    private function response(string $countryCode, int $weight, array $dimensions = [300, 200, 100])
    {
        $shipment = new Shipment([
            'from' => new Address(['countryCode' => 'FR', 'postalCode' => '75001', 'city' => 'Paris']),
            'to' => new Address(['countryCode' => $countryCode]),
        ]);

        $shipment->addPackage(new Package([
            'length' => (string)$dimensions[0],
            'width' => (string)$dimensions[1],
            'height' => (string)$dimensions[2],
            'weight' => (string)$weight,
            'price' => '10',
            'dimensionUnit' => 'mm',
            'weightUnit' => 'g',
        ]));

        $shipment->addCarrier(new Colissimo());

        return $shipment->getRates();
    }
}
