<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use verbb\shippy\carriers\PostNL;
use verbb\shippy\carriers\PostNLRates;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Shipment;

class PostNLTest extends TestCase
{
    public function testDomesticLettersArePricedFromThe2027Tariff(): void
    {
        $this->assertSame(1.52, $this->rates('NL', 20, [200, 100, 5])['brief']);
        $this->assertSame(3.04, $this->rates('NL', 50, [200, 100, 5])['brief']);
        $this->assertSame(4.5, $this->rates('NL', 300, [300, 200, 20])['brief']);
        $this->assertSame(4.5, $this->rates('NL', 1500, [300, 200, 20])['brief']);
    }

    public function testDomesticBrievenbuspakjeIsPricedFromThe2027Tariff(): void
    {
        $this->assertSame(4.6, $this->rates('NL', 1000, [300, 200, 30])['brievenbuspakje']);
    }

    public function testDomesticParcelsArePricedFromThe2027Tariff(): void
    {
        $rates = $this->rates('NL', 5000);

        $this->assertSame(7.65, $rates['pakket']);
        $this->assertSame(11.45, $rates['aangetekend']);
        $this->assertSame(17.85, $rates['verzekerservice']);

        $rates = $this->rates('NL', 15000);

        $this->assertSame(18.15, $rates['pakket']);
        $this->assertSame(21.95, $rates['aangetekend']);
        $this->assertSame(28.35, $rates['verzekerservice']);
    }

    public function testSmallDomesticParcelsUseTheKleinPakketPrice(): void
    {
        $this->assertSame(6.45, $this->rates('NL', 2000, [300, 200, 100])['pakket']);

        // Too big for a Klein pakket
        $this->assertSame(7.65, $this->rates('NL', 2000, [400, 300, 200])['pakket']);
    }

    public function testBetaalserviceHasNoRates(): void
    {
        $this->assertArrayNotHasKey('betaalservice', $this->rates('NL', 2000));
    }

    public function testDomesticParcelsStopAt23Kg(): void
    {
        $this->assertArrayHasKey('pakket', $this->rates('NL', 23000));
        $this->assertArrayNotHasKey('pakket', $this->rates('NL', 25000));
    }

    public function testDomesticRegisteredLettersUseTheLetterPrice(): void
    {
        $rates = $this->rates('NL', 500, [300, 200, 30]);

        $this->assertSame(11.25, $rates['aangetekend']);
        $this->assertSame(16.85, $rates['verzekerservice']);
    }

    public function testInternationalLettersCostTheSameEverywhere(): void
    {
        foreach (['DE', 'GB', 'US'] as $country) {
            $this->assertSame(2.3, $this->rates($country, 20, [200, 100, 5])['brief'], $country);
            $this->assertSame(9.2, $this->rates($country, 300, [300, 200, 20])['brief'], $country);
            $this->assertSame(11.5, $this->rates($country, 1500, [300, 200, 20])['brief'], $country);
        }
    }

    public function testFormerEu3CountriesAreQuoted(): void
    {
        foreach (['NO', 'CH', 'GR', 'CY', 'MT'] as $country) {
            $this->assertSame(2.3, $this->rates($country, 20, [200, 100, 5])['brief'] ?? null, $country);
        }
    }

    public function testBookletCountriesUse2027Prices(): void
    {
        $this->assertSame(12.5, $this->rates('BE', 1000)['pakket']);
        $this->assertSame(27.0, $this->rates('DE', 6000)['pakket']);
        $this->assertSame(37.5, $this->rates('FR', 15000)['pakket']);
        $this->assertSame(50.0, $this->rates('ES', 22000)['pakket']);
        $this->assertSame(13.0, $this->rates('IT', 1000)['pakket']);
        $this->assertSame(46.0, $this->rates('GB', 15000)['pakket']);
        $this->assertSame(90.0, $this->rates('US', 8000)['pakket']);
    }

    public function testBookletCountriesRegisteredAndInsuredFollowTheStandardPrice(): void
    {
        $germany = $this->rates('DE', 3000);

        $this->assertSame(21.0, $germany['pakket']);
        $this->assertSame(23.5, $germany['aangetekend']);
        $this->assertSame(36.0, $germany['verzekerservice']);

        $unitedStates = $this->rates('US', 15000);

        $this->assertSame(168.0, $unitedStates['pakket']);
        $this->assertSame(170.5, $unitedStates['aangetekend']);
        $this->assertSame(183.0, $unitedStates['verzekerservice']);
    }

    public function testOtherCountriesUse2026Prices(): void
    {
        $austria = $this->rates('AT', 3000);

        $this->assertSame(21.5, $austria['pakket']);
        $this->assertSame(24.0, $austria['aangetekend']);
        $this->assertSame(36.5, $austria['verzekerservice']);

        $this->assertSame(78.25, $this->rates('BG', 22000)['pakket']);
    }

    public function testMonacoUsesTheFrancePrice(): void
    {
        $this->assertSame(21.0, $this->rates('MC', 3000)['pakket']);
    }

    public function testUnlistedCountriesUseTheirZonePrice(): void
    {
        // Gibraltar is another European country, and Russia is priced with the rest of the world
        $this->assertSame(22.0, $this->rates('GI', 1000)['pakket']);
        $this->assertSame(34.0, $this->rates('RU', 1000)['pakket']);
    }

    public function testCountriesThatStopAt20KgHaveNoHeavierRates(): void
    {
        $this->assertArrayNotHasKey('pakket', $this->rates('US', 22000));
        $this->assertArrayNotHasKey('pakket', $this->rates('GB', 22000));

        // Unlisted European countries stop at 20 kg too, rather than falling back to another price
        $this->assertArrayNotHasKey('pakket', $this->rates('GI', 22000));
    }

    public function testInsuredParcelsAreNotOfferedToSwitzerland(): void
    {
        $rates = $this->rates('CH', 3000);

        $this->assertSame(33.25, $rates['pakket']);
        $this->assertArrayNotHasKey('verzekerservice', $rates);
    }

    public function testInternationalSmallParcelsAndBuspakjes(): void
    {
        $this->assertSame(10.0, $this->rates('DE', 1500, [300, 200, 100])['pakket-no-track-and-trace']);
        $this->assertSame(10.75, $this->rates('GB', 400, [300, 200, 20])['brievenbuspakje']);

        // 100 cm in length + width + height is over the small parcel limit
        $this->assertArrayNotHasKey('pakket-no-track-and-trace', $this->rates('DE', 1500, [500, 400, 100]));
    }

    public function testRatesAreInEuros(): void
    {
        $response = $this->response('NL', 1000);

        $this->assertNotEmpty($response->getRates());

        foreach ($response->getRates() as $rate) {
            $this->assertSame('EUR', $rate->getCurrency());
        }
    }

    public function testZones(): void
    {
        $zones = [
            'NL' => PostNLRates::ZONE_NL,
            'DE' => PostNLRates::ZONE_EU1,
            'MC' => PostNLRates::ZONE_EU1,
            'GB' => PostNLRates::ZONE_EU2,
            'NO' => PostNLRates::ZONE_EU2,
            'CH' => PostNLRates::ZONE_EU2,
            'GR' => PostNLRates::ZONE_EU2,
            'XK' => PostNLRates::ZONE_EU2,
            'RU' => PostNLRates::ZONE_WORLD,
            'US' => PostNLRates::ZONE_WORLD,
            'BL' => PostNLRates::ZONE_WORLD,
        ];

        $getZone = new ReflectionMethod(PostNLRates::class, 'getZone');
        $getZone->setAccessible(true);

        foreach ($zones as $country => $zone) {
            $this->assertSame($zone, $getZone->invoke(null, $country), $country);
        }
    }

    private function rates(string $countryCode, int $weight, array $dimensions = [400, 300, 200]): array
    {
        $rates = [];

        foreach ($this->response($countryCode, $weight, $dimensions)->getRates() as $rate) {
            $rates[$rate->getServiceCode()] = round((float)$rate->getRate(), 2);
        }

        return $rates;
    }

    private function response(string $countryCode, int $weight, array $dimensions = [400, 300, 200])
    {
        $shipment = new Shipment([
            'from' => new Address(['countryCode' => 'NL', 'postalCode' => '1012 AB', 'city' => 'Amsterdam']),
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

        $shipment->addCarrier(new PostNL());

        return $shipment->getRates();
    }
}
