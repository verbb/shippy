<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\DHLParcelBenelux;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * DHL Parcel Benelux requests and fixtures, checked against the OpenAPI spec of DHL's API gateway
 * (`dhl-parcel-benelux/api-gateway.json`).
 */
class DHLParcelBeneluxSpecTest extends TestCase
{
    use SpecAssertions;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testFixturesMatchTheSpec(): void
    {
        $spec = $this->spec();

        $fixtures = [
            ['post', '/authenticate/api-key', 200, 'token.json'],
            ['post', '/shipments', 201, 'shipment-created.json'],
            ['get', '/track-trace', 200, 'track-trace.json'],
            ['get', '/parcel-shop-locations/{countryCode}', 200, 'parcel-shop-locations.json'],
        ];

        foreach ($fixtures as [$method, $path, $status, $fixture]) {
            $this->assertResponseMatchesSpec($spec, $method, $path, $status, $this->fixture($fixture));
        }
    }

    public function testLabelRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();
        $cases = [
            ['door', 'NL', []],
            ['door', 'BE', ['format' => 'zpl']],
            ['door', 'LU', ['orderReference' => 'Order 1001']],
            ['evening', 'NL', []],
            ['saturday', 'NL', []],
            ['express', 'NL', ['parcelType' => 'MEDIUM']],
            ['mailbox', 'NL', ['shipmentOptions' => [['key' => 'REFERENCE', 'input' => 'Order 1001']]]],
            ['servicepoint', 'NL', ['pickupPoint' => '8004-NL-272403']],
            ['servicepoint', 'BE', ['pickupPoint' => '8004-BE-120115']],
        ];

        foreach ($cases as $index => [$serviceCode, $countryCode, $options]) {
            $carrier = $this->carrier(['userId' => "11111111-2222-4333-8444-55555555555{$index}"]);
            $this->transport->queueFixture('dhl-parcel-benelux/token.json');
            $this->transport->queueFixture('dhl-parcel-benelux/shipment-created.json', 201);
            $this->transport->queue(200, '%PDF-1.4', ['Content-Type' => 'application/pdf']);

            $response = $carrier->getLabels($this->shipment($countryCode), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options);

            $this->assertSame([], $response->getErrors(), "{$serviceCode} to {$countryCode}");

            foreach (array_slice($this->transport->requests(), -3) as $request) {
                $this->assertRequestMatchesSpec($spec, $request);
            }
        }
    }

    public function testLabelFormatsAreInTheSpec(): void
    {
        $content = $this->spec()->getDocument()['paths']['/labels/{id}']['get']['responses']['200']['content'];

        foreach (DHLParcelBenelux::getSupportedLabelFormats() as $format) {
            $this->assertArrayHasKey("application/{$format}", $content);
        }
    }

    public function testTrackingAndPickupPointRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier();
        $this->transport->queueFixture('dhl-parcel-benelux/track-trace.json');
        $this->transport->queueFixture('dhl-parcel-benelux/parcel-shop-locations.json');
        $this->transport->queueFixture('dhl-parcel-benelux/parcel-shop-locations.json');

        $carrier->getTrackingStatus(['JVGL06213497000116381240', '3SDFC0123456789'], ['postalCode' => '3542AD']);
        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());

        $carrier->getPickupPoints(new Address(['street1' => 'Rue Neuve 12', 'postalCode' => '1000', 'city' => 'Bruxelles', 'countryCode' => 'BE']), ['lockers' => false]);
        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());

        $carrier->getPickupPoints(new Address(['countryCode' => 'NL']), ['latitude' => 52.0907, 'longitude' => 5.1214, 'radius' => 1500]);
        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
    }

    public function testServicesUseTheSpecsShipmentOptions(): void
    {
        // The shipment option keys DHL documents in its guide, which the spec leaves as free text
        $documented = ['ADD_RETURN_LABEL', 'BOUW', 'BP', 'DOOR', 'EA', 'EVE', 'EXP', 'EXW', 'H', 'HANDT', 'HANDTPS', 'INS', 'LQ', 'NBB', 'NO_TRACK_TRACE', 'PERS_NOTE', 'PRINTLESS', 'PS', 'RECAP', 'REFERENCE', 'REFERENCE2', 'S', 'SDD', 'SSN'];
        $schema = $this->spec()->getDocument()['paths']['/shipments']['post']['requestBody']['content']['application/json']['schema'];

        $this->assertSame(['key', 'input'], array_keys($schema['properties']['options']['items']['properties']));

        foreach (DHLParcelBenelux::SERVICE_OPTIONS as $options) {
            $this->assertSame([], array_diff($options, $documented));
        }
    }

    private function spec(): Spec
    {
        return Spec::load('dhl-parcel-benelux/api-gateway.json', 'https://api-gw.dhlparcel.nl/docs/combined.json');
    }

    private function fixture(string $file): mixed
    {
        return json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/dhl-parcel-benelux/' . $file));
    }

    private function carrier(array $config = []): DHLParcelBenelux
    {
        return new DHLParcelBenelux(array_merge([
            'userId' => '11111111-2222-4333-8444-555555555555',
            'apiKey' => 'test-key',
            'accountId' => '01234567',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(string $countryCode): Shipment
    {
        $to = [
            'NL' => ['street1' => 'Waldorpstraat 3 bis', 'city' => 'Den Haag', 'postalCode' => '2521 CA'],
            'BE' => ['street1' => 'Langerei 12', 'city' => 'Brugge', 'postalCode' => '8000'],
            'LU' => ['street1' => '2 Rue du Fort Thüngen', 'city' => 'Luxembourg', 'postalCode' => 'L-1499'],
        ][$countryCode];

        return new Shipment([
            'from' => new Address([
                'firstName' => 'Anna', 'lastName' => 'Jansen', 'companyName' => 'Test Store', 'street1' => 'Reactorweg 25 A',
                'city' => 'Utrecht', 'postalCode' => '3542 AD', 'countryCode' => 'NL', 'email' => 'store@example.com',
                'phone' => '+31 30 123 4567',
            ]),
            'to' => new Address(array_merge([
                'firstName' => 'Jan', 'lastName' => 'de Vries', 'countryCode' => $countryCode, 'phone' => '06 1234 5678',
                'email' => 'jan@example.com',
            ], $to)),
            'packages' => [
                new Package(['weight' => '1.2', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
