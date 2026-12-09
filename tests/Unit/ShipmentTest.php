<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\TestCarrier;

class ShipmentTest extends TestCase
{
    public function testCarriersAreKeyedByClassNameByDefault(): void
    {
        $transport = (new FakeTransport())->queueJson(['errors' => ['Invalid postcode.']], 400);
        $shipment = $this->shipment([new TestCarrier(['httpHandler' => $transport->handler()])]);

        $response = $shipment->getRates();

        $this->assertSame(['TestCarrier'], array_keys($response->getErrors()));
    }

    public function testInstancesOfTheSameCarrierDoNotOverwriteEachOther(): void
    {
        $retail = (new FakeTransport())->queueJson(['rates' => [['code' => 'express', 'name' => 'Express', 'amount' => '15.00']]]);
        $contract = (new FakeTransport())->queueJson(['errors' => ['Account suspended.']], 400);

        $shipment = $this->shipment([
            new TestCarrier(['handle' => 'retail', 'httpHandler' => $retail->handler()]),
            new TestCarrier(['handle' => 'contract', 'httpHandler' => $contract->handler()]),
        ]);

        $response = $shipment->getRates();

        $this->assertCount(1, $response->getRates());
        $this->assertSame(['retail'], array_keys($response->getResponse()));
        $this->assertSame(['contract'], array_keys($response->getErrors()));

        $failures = $response->getFailures();
        $this->assertCount(2, $failures);
        $this->assertSame(['contract', 'contract'], array_map(fn(Failure $failure) => $failure->getCarrier(), $failures));
    }

    public function testAllowedServiceCodesAreComparedAsStrings(): void
    {
        $transport = (new FakeTransport())->queueJson(['rates' => [
            ['code' => '01', 'name' => 'Leading zero', 'amount' => '10.00'],
            ['code' => '1', 'name' => 'One', 'amount' => '11.00'],
            ['code' => '1e0', 'name' => 'Numeric string', 'amount' => '12.00'],
        ]]);

        $carrier = new TestCarrier(['httpHandler' => $transport->handler()]);
        $carrier->setAllowedServiceCodes([1]);

        $rates = $this->shipment([$carrier])->getRates()->getRates();

        $this->assertSame(['1'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
    }

    public function testZeroRatesAreRemovedAndRatesAreSortedByCost(): void
    {
        $transport = (new FakeTransport())->queueJson(['rates' => [
            ['code' => 'express', 'name' => 'Express', 'amount' => '20.00'],
            ['code' => 'free', 'name' => 'Free', 'amount' => '0'],
            ['code' => 'standard', 'name' => 'Standard', 'amount' => '8.00'],
        ]]);

        $rates = $this->shipment([new TestCarrier(['httpHandler' => $transport->handler()])])->getRates()->getRates();

        $this->assertSame(['standard', 'express'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
    }

    public function testNoCarriersReturnNoRates(): void
    {
        $response = $this->shipment([])->getRates();

        $this->assertSame([], $response->getRates());
        $this->assertSame([], $response->getFailures());
    }

    public function testInvalidCarrierConfigurationIsAConfigurationFailure(): void
    {
        $carrier = new class extends TestCarrier {
            public ?string $apiKey = null;

            public function getRates(Shipment $shipment): ?\verbb\shippy\models\RateResponse
            {
                $this->validate('apiKey');

                return parent::getRates($shipment);
            }
        };

        $response = $this->shipment([$carrier->setHandle('keyless')])->getRates();

        $this->assertSame(['keyless' => ['The apiKey parameter is required']], $response->getErrors());

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $failure->getCategory());
        $this->assertSame('keyless', $failure->getCarrier());
        $this->assertSame(Failure::OPERATION_RATES, $failure->getOperation());
    }

    public function testLabelFailuresNameTheirCarrier(): void
    {
        $transport = (new FakeTransport())
            ->queueJson(['rates' => [['code' => 'express', 'name' => 'Express', 'amount' => '15.00']]])
            ->queueJson(['message' => 'Service unavailable'], 503);

        $shipment = $this->shipment([new TestCarrier(['handle' => 'retail', 'httpHandler' => $transport->handler()])]);
        $rate = $shipment->getRates()->getRates()[0];

        $response = $shipment->getLabels($rate);

        $this->assertSame([], $response->getLabels());

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_HTTP, $failure->getCategory());
        $this->assertSame(503, $failure->getStatusCode());
        $this->assertSame('retail', $failure->getCarrier());
        $this->assertSame(Failure::OPERATION_LABELS, $failure->getOperation());
    }

    private function shipment(array $carriers): Shipment
    {
        $shipment = new Shipment([
            'from' => new Address(['postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['postalCode' => '2000', 'countryCode' => 'AU']),
            'carriers' => $carriers,
        ]);

        $shipment->addPackage(new Package([
            'weight' => 1000,
            'weightUnit' => 'g',
        ]));

        return $shipment;
    }
}
