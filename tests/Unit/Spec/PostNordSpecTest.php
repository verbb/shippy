<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\PostNord;
use verbb\shippy\models\Address;
use verbb\shippy\models\Label;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * PostNord requests and the PostNord fixtures, checked against an OpenAPI document written from PostNord's public API
 * guide (`postnord/postnord.json`). Its schemas are the union of every example the guide documents for Service
 * Points v5, Track & Trace v5 and the Booking v3 EDI label endpoints, so a field Shippy sends that no example uses
 * fails the check.
 */
class PostNordSpecTest extends TestCase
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
            ['get', '/rest/businesslocation/v5/servicepoints/nearest/byaddress', 200, 'servicepoints-nearest.json'],
            ['get', '/rest/businesslocation/v5/servicepoints/nearest/byaddress', 400, 'servicepoints-bad-request.json'],
            ['get', '/rest/shipment/v5/trackandtrace/findByIdentifier.json', 200, 'tracking-delivered.json'],
            ['get', '/rest/shipment/v5/trackandtrace/findByIdentifier.json', 200, 'tracking-fault.json'],
            ['post', '/rest/shipment/v3/edi/labels/pdf', 200, 'labels-pdf.json'],
            ['post', '/rest/shipment/v3/edi/labels/zpl', 200, 'labels-zpl.json'],
        ];

        foreach ($fixtures as [$method, $path, $status, $fixture]) {
            $this->assertResponseMatchesSpec($spec, $method, $path, $status, $this->fixture($fixture));
        }
    }

    public function testPickupPointRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier();

        $lookups = [
            [new Address(['street1' => 'Holmengatan 14', 'city' => 'Gislaved', 'postalCode' => '332 34', 'countryCode' => 'SE']), []],
            [new Address(['postalCode' => '9800', 'countryCode' => 'DK']), ['limit' => 5, 'agreementCountry' => 'DK', 'typeId' => [2, 4]]],
        ];

        foreach ($lookups as [$address, $options]) {
            $this->transport->queueFixture('postnord/servicepoints-nearest.json');
            $carrier->getPickupPoints($address, $options);

            $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
        }
    }

    public function testTrackingRequestsMatchTheSpec(): void
    {
        $this->transport->queueFixture('postnord/tracking-delivered.json');
        $this->carrier()->getTrackingStatus(['96932007555SE'], ['locale' => 'sv']);

        $this->assertRequestMatchesSpec($this->spec(), $this->transport->lastRequest());
    }

    public function testLabelRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier();

        $this->transport->queueFixture('postnord/servicepoints-nearest.json');
        $point = $carrier->getPickupPoints(new Address(['postalCode' => '33234', 'countryCode' => 'SE']))->getPickupPoints()[0];

        $cases = [
            ['18', []],
            ['17', ['format' => Label::FORMAT_ZPL, 'reference' => 'ORDER-1001']],
            ['19', ['pickupPoint' => $point, 'additionalServiceCodes' => ['A3']]],
            ['19', ['pickupPoint' => new PickupPoint(['id' => '376062'])]],
            ['86', ['paperSize' => 'A5']],
        ];

        foreach ($cases as [$serviceCode, $options]) {
            $fixture = ($options['format'] ?? null) === Label::FORMAT_ZPL ? 'labels-zpl.json' : 'labels-pdf.json';
            $isLookedUp = isset($options['pickupPoint']) && !$options['pickupPoint']->getName();

            if ($isLookedUp) {
                $this->transport->queueFixture('postnord/servicepoints-nearest.json');
            }

            $this->transport->queueFixture('postnord/' . $fixture);

            $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options);

            $this->assertSame([], $response->getErrors());
            $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());

            if ($isLookedUp) {
                $requests = $this->transport->requests();
                $this->assertRequestMatchesSpec($spec, $requests[count($requests) - 2]);
            }
        }
    }

    public function testDocumentedServiceCodesAreBooked(): void
    {
        // Each of Shippy's services is a basic service code the guide books
        $this->spec();
        $codes = [];

        foreach (glob(dirname(Spec::locateFile('postnord/postnord.json')) . '/raw/*.json') ?: [] as $raw) {
            preg_match_all('/\\\\"basicServiceCode\\\\":\s*\\\\"([0-9A-Z]+)\\\\"/', (string)file_get_contents($raw), $matches);
            $codes = array_merge($codes, $matches[1]);
        }

        if (!$codes) {
            $this->markTestSkipped('The raw PostNord guide isn’t beside the spec.');
        }

        foreach (array_keys(PostNord::getServiceCodes()) as $serviceCode) {
            $this->assertContains((string)$serviceCode, $codes);
        }
    }

    private function spec(): Spec
    {
        return Spec::load('postnord/postnord.json', 'PostNord’s API guide at https://guide.developer.postnord.com/ (converted with next/specs/postnord/build_spec.py)');
    }

    private function fixture(string $name): mixed
    {
        return json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/postnord/' . $name));
    }

    private function carrier(): PostNord
    {
        return new PostNord([
            'apiKey' => 'test-key',
            'customerNumber' => '1111111111',
            'applicationId' => '1438',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address(['companyName' => 'Shippy Test AB', 'street1' => 'Terminalvägen 14', 'city' => 'Solna', 'postalCode' => '17173', 'countryCode' => 'SE', 'email' => 'sender@example.com', 'phone' => '+46812345678']),
            'to' => new Address(['firstName' => 'Test', 'lastName' => 'Testsson', 'street1' => 'Teststreet 2', 'city' => 'Stockholm', 'postalCode' => '11759', 'countryCode' => 'SE', 'email' => 'test@example.com', 'phone' => '+46701234567']),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10.5', 'length' => '20.2', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm', 'description' => 'Books']),
                new Package(['weight' => '1.25', 'width' => '30', 'length' => '40', 'height' => '20', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
