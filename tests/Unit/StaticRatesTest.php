<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\RoyalMail;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\StaticRates;
use verbb\shippy\tests\Support\TestCarrier;

class StaticRatesTest extends TestCase
{
    private const BOX_RATES = [
        'small' => ['length' => 300, 'width' => 200, 'height' => 100, 'weight' => 2000, 'price' => 5.5],
        'large' => ['length' => 600, 'width' => 500, 'height' => 400, 'weight' => 20000, 'price' => 12],
    ];

    public function testEachPackageIsPricedAtTheCheapestBoxItFits(): void
    {
        $shipment = $this->shipment([
            ['length' => 250, 'width' => 150, 'height' => 50, 'weight' => 1000],
            ['length' => 550, 'width' => 450, 'height' => 300, 'weight' => 8000],
        ]);

        $rate = StaticRates::getRateFromBoxRates($shipment, new TestCarrier(), self::BOX_RATES, 'standard');

        $this->assertNotNull($rate);
        $this->assertEquals(17.5, $rate->getRate());
    }

    public function testShipmentsWithAPackageThatFitsNoBoxHaveNoRate(): void
    {
        $shipment = $this->shipment([
            ['length' => 900, 'width' => 500, 'height' => 400, 'weight' => 1000],
        ]);

        $this->assertNull(StaticRates::getRateFromBoxRates($shipment, new TestCarrier(), self::BOX_RATES, 'standard'));
    }

    public function testBoxesCanLimitTheSumOfAPackagesDimensions(): void
    {
        $boxRates = [
            'limited' => ['length' => 600, 'width' => 450, 'height' => 300, 'weight' => 2000, 'price' => 5, 'maxDimensionsSum' => 900],
            'large' => ['length' => 600, 'width' => 500, 'height' => 400, 'weight' => 20000, 'price' => 12],
        ];

        $fits = $this->shipment([['length' => 500, 'width' => 250, 'height' => 150, 'weight' => 1000]]);
        $tooBig = $this->shipment([['length' => 500, 'width' => 300, 'height' => 150, 'weight' => 1000]]);

        $this->assertEquals(5, StaticRates::getRateFromBoxRates($fits, new TestCarrier(), $boxRates, 'standard')->getRate());
        $this->assertEquals(12, StaticRates::getRateFromBoxRates($tooBig, new TestCarrier(), $boxRates, 'standard')->getRate());
    }

    public function testRoyalMailReturnsStaticRates(): void
    {
        $shipment = new Shipment([
            'from' => new Address(['countryCode' => 'GB', 'postalCode' => 'SW1A 1AA', 'city' => 'London']),
            'to' => new Address(['countryCode' => 'GB', 'postalCode' => 'G1 1AA', 'city' => 'Glasgow']),
        ]);

        $shipment->addPackage(new Package([
            'length' => '200', 'width' => '150', 'height' => '50', 'weight' => '500', 'price' => '10',
            'dimensionUnit' => 'mm', 'weightUnit' => 'g',
        ]));

        $shipment->addCarrier(new RoyalMail());

        $response = $shipment->getRates();

        $this->assertSame([], $response->getErrors());
        $this->assertNotEmpty($response->getRates());
    }

    private function shipment(array $packages): Shipment
    {
        $shipment = new Shipment([
            'from' => new Address(['countryCode' => 'AU']),
            'to' => new Address(['countryCode' => 'AU']),
        ]);

        foreach ($packages as $package) {
            $shipment->addPackage(new Package(array_merge(array_map('strval', $package), [
                'price' => '10',
                'dimensionUnit' => 'mm',
                'weightUnit' => 'g',
            ])));
        }

        return $shipment;
    }
}
