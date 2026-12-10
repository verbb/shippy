<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\FedExFreight;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;

class FedExFreightTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRatesWithoutShipperOrBillingAddressesAreAConfigurationFailure(): void
    {
        $carrier = $this->carrier([], ['shipper']);

        $response = $this->shipment('US', 500, 'lb')->addCarrier($carrier)->getRates();

        $this->assertSame([], $response->getRates());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame([], $this->transport->requests());
    }

    public function testShipmentsUnder150PoundsAreNotQuoted(): void
    {
        $carrier = $this->carrier();

        // 68 kg is just under 150 lb
        $this->assertNull($carrier->getRates($this->shipment('US', 68, 'kg')));
        $this->assertSame([], $this->transport->requests());
    }

    public function testThe150PoundMinimumIsInPoundsForShipmentsInKilograms(): void
    {
        // From Canada, packages are sent to FedEx in kilograms. 70 kg is 154 lb, which used to be read as 70 lb
        $carrier = $this->carrier();
        $this->transport->queueFixture('fedex/freight-rates.json');

        $response = $this->shipment('CA', 70, 'kg')->addCarrier($carrier)->getRates();

        $this->assertSame(['FEDEX_FREIGHT_ECONOMY', 'FEDEX_FREIGHT_PRIORITY'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $response->getRates()));
        $this->assertSame('2886.65', (string)$response->getRates()[0]->getRate());
        $this->assertSame('KG', $this->payload()['freightRequestedShipment']['freightShipmentDetail']['lineItem'][0]['weight']['units']);
    }

    public function testRateRequestsSendFreightClassAndHandlingUnits(): void
    {
        $carrier = $this->carrier(['freightClass' => 'CLASS_085']);
        $this->transport->queueFixture('fedex/freight-rates.json');

        $shipment = $this->shipment('US', 200, 'lb', 2);
        $shipment->getPackagesForCarrier($carrier);
        $carrier->getRates($shipment);

        $detail = $this->payload()['freightRequestedShipment']['freightShipmentDetail'];

        $this->assertSame(2, $detail['totalHandlingUnits']);
        $this->assertCount(2, $detail['lineItem']);
        $this->assertSame('CLASS_085', $detail['lineItem'][0]['freightClass']);
        $this->assertSame('BAG', $detail['lineItem'][0]['subPackagingType']);
        $this->assertSame(1, $detail['lineItem'][1]['pieces']);
        $this->assertSame(1, $detail['lineItem'][1]['handlingUnits']);

        // Weights and dimensions are numbers
        $package = $this->payload()['freightRequestedShipment']['requestedPackageLineItems'][0];
        $this->assertSame(200, $detail['lineItem'][0]['weight']['value']);
        $this->assertSame(200, $package['weight']['value']);
        $this->assertSame(['length' => 48, 'width' => 40, 'height' => 48, 'units' => 'IN'], $package['dimensions']);
    }

    public function testFreightClassDefaultsToClass50(): void
    {
        $this->assertSame('CLASS_050', $this->carrier()->getFreightClass());
    }

    public function testLabelsAreCreatedWithTheFreightLtlApi(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('fedex/freight-ship.json');

        $shipment = $this->shipment('US', 551.16, 'lb');
        $shipment->getPackagesForCarrier($carrier);

        $response = $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'FEDEX_FREIGHT_ECONOMY']));

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $response->getLabels());
        $this->assertSame('300017306386', $response->getLabels()[0]->getTrackingNumber());
        $this->assertSame('application/pdf', $response->getLabels()[0]->getLabelMime());

        $request = $this->transport->lastRequest();
        $this->assertStringEndsWith('ship/v1/freight/shipments', $request->getUri()->getPath());

        $payload = $this->payload();
        $shipment = $payload['freightRequestedShipment'];
        $detail = $shipment['freightShipmentDetail'];

        $this->assertSame('123456789', $payload['accountNumber']['value']);
        $this->assertSame('FEDEX_FREIGHT_ECONOMY', $shipment['serviceType']);
        $this->assertSame('Harrison', $shipment['shipper']['address']['city']);
        $this->assertSame('8705550100', $shipment['shipper']['contact']['phoneNumber']);
        $this->assertSame('987654321', $shipment['shippingChargesPayment']['payor']['responsibleParty']['accountNumber']['value']);
        $this->assertSame('987654321', $detail['fedExFreightAccountNumber']['value']);
        $this->assertSame('2000 Freight LTL Testing', $detail['fedExFreightBillingContactAndAddress']['address']['streetLines'][0]);
        $this->assertSame(1, $detail['totalHandlingUnits']);
        $this->assertSame(552, $shipment['totalWeight']);

        // Bags aren't a freight label packaging type, and dimensions are whole numbers
        $lineItem = $detail['lineItem'][0];
        $this->assertSame('PALLET', $lineItem['subPackagingType']);
        $this->assertSame('Freight', $lineItem['description']);
        $this->assertSame(['length' => 48, 'width' => 40, 'height' => 48, 'units' => 'IN'], $lineItem['dimensions']);
        $this->assertSame('id_0', $shipment['requestedPackageLineItems'][0]['associatedFreightLineItems'][0]['id']);
    }

    public function testLabelShipperContactFallsBackToTheShipmentSender(): void
    {
        // Postie's shipper and billing addresses have no name or phone number
        $carrier = $this->carrier([
            'shipper' => new Address(['street1' => '1202 Chalet Ln', 'city' => 'Harrison', 'stateProvince' => 'AR', 'postalCode' => '72601', 'countryCode' => 'US']),
            'billing' => new Address(['street1' => '2000 Freight LTL Testing', 'city' => 'Harrison', 'stateProvince' => 'AR', 'postalCode' => '72601', 'countryCode' => 'US']),
        ]);
        $this->transport->queueFixture('fedex/freight-ship.json');

        $shipment = $this->shipment('US', 551.16, 'lb');
        $shipment->getFrom()->setCompanyName('My Store')->setPhone('5015550100');
        $shipment->getPackagesForCarrier($carrier);

        $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'FEDEX_FREIGHT_ECONOMY']));

        $payload = $this->payload()['freightRequestedShipment'];

        $this->assertSame('My Store', $payload['shipper']['contact']['companyName']);
        $this->assertSame('5015550100', $payload['shipper']['contact']['phoneNumber']);
        $this->assertSame('1202 Chalet Ln', $payload['shipper']['address']['streetLines'][0]);
        $this->assertArrayNotHasKey('contact', $payload['freightShipmentDetail']['fedExFreightBillingContactAndAddress']);
    }

    private function carrier(array $settings = [], array $without = []): FedExFreight
    {
        // Access tokens are cached per client ID, so each test needs its own to use its queued token
        $this->transport->queueJson(['access_token' => 'token', 'token_type' => 'bearer', 'expires_in' => 3599]);

        return new FedExFreight(array_diff_key(array_merge([
            'clientId' => uniqid('fedex-freight-test-', true),
            'clientSecret' => 'secret',
            'accountNumber' => '123456789',
            'freightAccountNumber' => '987654321',
            'httpHandler' => $this->transport->handler(),
            // FedEx's published Freight LTL test addresses
            'shipper' => new Address(['companyName' => 'Shippy Test', 'street1' => '1202 Chalet Ln', 'city' => 'Harrison', 'stateProvince' => 'AR', 'postalCode' => '72601', 'countryCode' => 'US', 'phone' => '8705550100']),
            'billing' => new Address(['companyName' => 'Shippy Test', 'street1' => '2000 Freight LTL Testing', 'city' => 'Harrison', 'stateProvince' => 'AR', 'postalCode' => '72601', 'countryCode' => 'US', 'phone' => '8705550100']),
        ], $settings), array_flip($without)));
    }

    private function shipment(string $fromCountry, float $weight, string $weightUnit, int $packages = 1): Shipment
    {
        return new Shipment([
            'currency' => 'USD',
            'from' => new Address(['street1' => '1202 Chalet Ln', 'city' => 'Harrison', 'stateProvince' => 'AR', 'postalCode' => '72601', 'countryCode' => $fromCountry]),
            'to' => new Address(['firstName' => 'Shippy', 'lastName' => 'Test', 'street1' => '350 5th Avenue', 'city' => 'New York', 'stateProvince' => 'NY', 'postalCode' => '10118', 'countryCode' => 'US', 'phone' => '2125550100']),
            'packages' => array_map(fn() => new Package([
                'weight' => (string)$weight,
                'weightUnit' => $weightUnit,
                'length' => '48',
                'width' => '40',
                'height' => '48',
                'dimensionUnit' => 'in',
            ]), range(1, $packages)),
        ]);
    }

    private function payload(): array
    {
        return json_decode((string)$this->transport->lastRequest()->getBody(), true);
    }
}
