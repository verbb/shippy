<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\PostNL;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * PostNL requests and the PostNL fixtures, checked against PostNL's published specs: the Shipment API v4
 * (`postnl/labelconfirm-v4.json`), the Locations API v4 (`postnl/locations-v4.json`) and the ShippingStatus API v2
 * (`postnl/shippingstatus-v2.json`), which has no v4 replacement.
 */
class PostNLSpecTest extends TestCase
{
    use SpecAssertions;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testFixturesMatchTheSpecs(): void
    {
        $shipment = $this->shipmentSpec();
        $locations = $this->locations();
        $status = $this->status();

        $fixtures = [
            [$shipment, 'post', '/shipment/delivery/v4/labelconfirm', 200, 'shipment-created.json'],
            [$shipment, 'post', '/shipment/delivery/v4/labelconfirm', 200, 'shipment-created-with-return.json'],
            [$shipment, 'post', '/shipment/delivery/v4/labelconfirm', 400, 'shipment-bad-request.json'],
            [$shipment, 'post', '/shipment/delivery/v4/labelconfirm', 401, 'unauthorized.json'],
            [$locations, 'post', '/shipment/delivery/v4/locations/near-address', 200, 'locations-near-address.json'],
            [$status, 'get', '/shipment/v2/status/barcode/{barcode}', 400, 'status-fault.json'],
        ];

        foreach ($fixtures as [$spec, $method, $path, $status, $fixture]) {
            $this->assertResponseMatchesSpec($spec, $method, $path, $status, $this->fixture($fixture));
        }

        // Locations errors are `application/problem+json`, which the harness doesn't read, so they're checked directly.
        // `ValidationProblemDetails` gives `errors` an `additionalProperties` that every other field fails, and
        // `ProblemDetails` doesn't list the `errors` its own example has, so both are checked as loose problem details.
        foreach (['locations-validation-error.json', 'locations-not-found.json'] as $fixture) {
            $this->assertSame([], $locations->validator(false)->validate($this->fixture($fixture), $locations->schema('ProblemDetails')), $fixture);
        }

        // ShippingStatus is converted from XML, so empty values are `{}` and a list of one is the item itself, which
        // the schema doesn't allow. The spec's own examples do the same, so the fixtures are checked field by field.
        $validator = $this->status()->validator(false);
        $schema = $this->status()->getDocument()['components']['schemas']['completeStatusShipment'];

        foreach (['status-complete.json', 'status-delivered-multicollo.json'] as $fixture) {
            $shipments = $this->fixture($fixture)->CompleteStatus->Shipment;

            foreach (is_array($shipments) ? $shipments : [$shipments] as $shipmentData) {
                foreach (['MainBarcode', 'Barcode', 'ShipmentAmount', 'ShipmentCounter', 'ProductCode', 'Status'] as $field) {
                    $this->assertSame([], $validator->validate($shipmentData->{$field}, $schema['properties'][$field]), "{$fixture} {$field}");
                }
            }
        }
    }

    public function testShipmentRequestsMatchTheSpec(): void
    {
        $spec = $this->shipmentSpec();
        $cases = [
            ['pakket', 'NL', []],
            ['pakket-pickup-point', 'NL', ['pickupPoint' => '204732']],
            ['brievenbuspakje', 'NL', ['format' => 'zpl', 'resolution' => 300]],
            ['aangetekend', 'NL', []],
            ['verzekerservice', 'NL', []],
            ['pakket', 'BE', ['format' => 'png']],
            ['pakket', 'DE', []],
            ['pakket-pickup-point', 'FR', ['pickupPoint' => '9010']],
            ['pakket-no-track-and-trace', 'US', []],
            ['verzekerservice', 'GB', ['handoverDate' => '2026-12-14']],
        ];

        foreach ($cases as [$serviceCode, $countryCode, $options]) {
            $carrier = $this->carrier();
            $this->transport->queueFixture('postnl/shipment-created.json');

            $response = $carrier->getLabels($this->shipment($countryCode), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options);

            $this->assertSame([], $response->getErrors(), "{$serviceCode} to {$countryCode}");
            $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
        }
    }

    public function testLabelFormatsAreInTheSpec(): void
    {
        $schemas = $this->shipmentSpec()->getDocument()['components']['schemas'];

        foreach (PostNL::getSupportedLabelFormats() as $format) {
            $this->assertContains($format, $schemas['OutputType']['x-extensible-enum']);
        }
    }

    public function testPickupPointRequestsMatchTheSpec(): void
    {
        $spec = $this->locations();
        $carrier = $this->carrier();
        $this->transport->queueFixture('postnl/locations-near-address.json');
        $this->transport->queueFixture('postnl/locations-near-address.json');

        $carrier->getPickupPoints(new Address(['street1' => 'Langerei 1', 'postalCode' => '8000', 'city' => 'Brugge', 'countryCode' => 'BE']), ['limit' => 2, 'type' => 'retail']);
        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());

        $carrier->getPickupPoints(new Address(['countryCode' => 'NL']), ['latitude' => 52.370216, 'longitude' => 4.895168]);
        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
    }

    public function testLocationsExampleIsParsed(): void
    {
        $spec = $this->locations();
        $carrier = $this->carrier();
        $spec->queueExample($this->transport, 'post', '/shipment/delivery/v4/locations/near-address');

        $points = $carrier->getPickupPoints(new Address(['postalCode' => '2521CA', 'countryCode' => 'NL']))->getPickupPoints();

        $this->assertSame('123456789', $points[0]->getId());
        $this->assertSame('Main Street 123 A', $points[0]->getAddress()->getStreet1());
        $this->assertSame([['day' => 1, 'open' => '08:00', 'close' => '20:00']], $points[0]->getOpeningHours());
    }

    public function testTrackingExamplesAreParsed(): void
    {
        $spec = $this->status();
        $carrier = $this->carrier();
        $spec->queueExample($this->transport, 'get', '/shipment/v2/status/barcode/{barcode}', 200, 'Complete status single shipment');
        $spec->queueExample($this->transport, 'get', '/shipment/v2/status/barcode/{barcode}', 200, 'Multicollo shipment');
        $spec->queueExample($this->transport, 'get', '/shipment/v2/status/barcode/{barcode}', 200, 'No shipment found');

        $response = $carrier->getTrackingStatus(['3SDEVC288882229', '3SDEVC7755088', '3SDEVC0000000']);
        $tracking = $response->getTracking();

        $this->assertSame([], $response->getErrors());
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking[0]->getStatus());
        $this->assertCount(4, $tracking[0]->getDetails());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $tracking[1]->getStatus());
        $this->assertSame('3SDEVC7755088', $tracking[1]->getResponse()['Barcode']);
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[2]->getStatus());

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
    }

    public function testRequestsUseTheSpecsServers(): void
    {
        $servers = array_column($this->shipmentSpec()->getDocument()['servers'], 'url');

        foreach ([false => 0, true => 1] as $isProduction => $index) {
            $transport = new FakeTransport();
            $carrier = $this->carrier(['isProduction' => (bool)$isProduction, 'httpHandler' => $transport->handler()]);
            $transport->queueFixture('postnl/shipment-created.json');

            $carrier->getLabels($this->shipment('NL'), new Rate(['carrier' => $carrier, 'serviceCode' => 'pakket']));

            $this->assertStringStartsWith($servers[$index] . '/', (string)$transport->lastRequest()->getUri());
        }
    }

    private function shipmentSpec(): Spec
    {
        return Spec::load('postnl/labelconfirm-v4.json', 'https://api-sandbox.postnl.nl/shipment/delivery/v4/labelconfirm?swagger');
    }

    private function locations(): Spec
    {
        return Spec::load('postnl/locations-v4.json', 'https://api-sandbox.postnl.nl/shipment/delivery/v4/locations?swagger');
    }

    private function status(): Spec
    {
        return Spec::load('postnl/shippingstatus-v2.json', 'https://api-sandbox.postnl.nl/shipment/v2/status/barcode?swagger');
    }

    private function fixture(string $file): mixed
    {
        return json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/postnl/' . $file));
    }

    private function carrier(array $config = []): PostNL
    {
        return new PostNL(array_merge([
            'apiKey' => 'test-key',
            'customerNumber' => '11223344',
            'customerCode' => 'DEVC',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(string $countryCode): Shipment
    {
        $to = [
            'NL' => ['street1' => 'Waldorpstraat 3 bis', 'city' => 'Den Haag', 'postalCode' => '2521 CA'],
            'BE' => ['street1' => 'Langerei 12', 'city' => 'Brugge', 'postalCode' => '8000'],
            'DE' => ['street1' => 'Friedrichstraße 43', 'city' => 'Berlin', 'postalCode' => '10117'],
            'FR' => ['street1' => '1 Rue de Rivoli', 'city' => 'Paris', 'postalCode' => '75001'],
            'GB' => ['street1' => '10 Downing Street', 'city' => 'London', 'postalCode' => 'SW1A 2AA'],
            'US' => ['street1' => '350 Fifth Avenue', 'city' => 'New York', 'postalCode' => '10118', 'stateProvince' => 'NY'],
        ][$countryCode];

        return new Shipment([
            'from' => new Address([
                'firstName' => 'Anna', 'lastName' => 'Jansen', 'companyName' => 'Test Store', 'street1' => 'Damstraat 1',
                'city' => 'Amsterdam', 'postalCode' => '1012 AB', 'countryCode' => 'NL', 'email' => 'store@example.com',
                'phone' => '+31 20 123 4567',
            ]),
            'to' => new Address(array_merge([
                'firstName' => 'Jan', 'lastName' => 'de Vries', 'countryCode' => $countryCode, 'phone' => '06 1234 5678',
                'email' => 'jan@example.com',
            ], $to)),
            'packages' => [
                new Package([
                    'length' => '300', 'width' => '200', 'height' => '100', 'weight' => '1500', 'price' => '120',
                    'dimensionUnit' => 'mm', 'weightUnit' => 'g', 'reference' => 'ORDER-1001',
                ]),
            ],
        ]);
    }
}
