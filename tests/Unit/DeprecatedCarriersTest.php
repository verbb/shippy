<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\AbstractCarrier;
use verbb\shippy\carriers\Fastway;
use verbb\shippy\carriers\Sendle;
use verbb\shippy\carriers\UPSFreight;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\ResourceResponse;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;

class DeprecatedCarriersTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public static function unavailableOperationProvider(): array
    {
        return [
            'Sendle rates' => [Sendle::class, Failure::OPERATION_RATES, 'Sendle closed its API'],
            'Sendle tracking' => [Sendle::class, Failure::OPERATION_TRACKING, 'Sendle closed its API'],
            'Sendle labels' => [Sendle::class, Failure::OPERATION_LABELS, 'Sendle closed its API'],
            'UPS Freight rates' => [UPSFreight::class, Failure::OPERATION_RATES, 'TForce Freight'],
            'UPS Freight tracking' => [UPSFreight::class, Failure::OPERATION_TRACKING, 'TForce Freight'],
            'UPS Freight labels' => [UPSFreight::class, Failure::OPERATION_LABELS, 'TForce Freight'],
            'Fastway rates' => [Fastway::class, Failure::OPERATION_RATES, 'Use the Aramex Australia carrier instead.'],
        ];
    }

    /**
     * @dataProvider unavailableOperationProvider
     */
    public function testUnavailableOperationsReturnAConfigurationFailureWithoutARequest(string $carrierClass, string $operation, string $message): void
    {
        $carrier = new $carrierClass(['httpHandler' => $this->transport->handler()]);

        $response = $this->perform($carrier, $operation);

        $this->assertSame([], $this->transport->requests());
        $this->assertCount(1, $response->getErrors());
        $this->assertStringContainsString($message, $response->getErrors()[0]);

        $failure = $response->getFailures()[0];
        $this->assertCount(1, $response->getFailures());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $failure->getCategory());
        $this->assertSame($operation, $failure->getOperation());
    }

    public function testShipmentsReportDeprecatedCarriersAsConfigurationFailures(): void
    {
        $shipment = $this->shipment();
        $shipment->addCarrier(new Sendle(['httpHandler' => $this->transport->handler()]));

        $response = $shipment->getRates();

        $this->assertSame([], $response->getRates());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
    }

    private function perform(AbstractCarrier $carrier, string $operation): ResourceResponse
    {
        return match ($operation) {
            Failure::OPERATION_RATES => $carrier->getRates($this->shipment()),
            Failure::OPERATION_TRACKING => $carrier->getTrackingStatus(['ABC123']),
            default => $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'STANDARD'])),
        };
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address(['street1' => '1 Main St', 'city' => 'Melbourne', 'stateProvince' => 'VIC', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['street1' => '1 High St', 'city' => 'Sydney', 'stateProvince' => 'NSW', 'postalCode' => '2000', 'countryCode' => 'AU']),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
