<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\GLSCanada;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * GLS Canada requests and fixtures, checked against the Smart4Integration v1 document GLS Canada publishes for its
 * API documentation (`gls-canada/smart4i-v1.json`). It's a Swagger 2.0 document, converted to OpenAPI 3.0.
 *
 * The spec has no whole response examples apart from its 400 body, so the fixtures in `tests/fixtures/gls-canada/`
 * are built from each schema's property examples and checked against the schemas here.
 */
class GLSCanadaSpecTest extends TestCase
{
    use SpecAssertions;

    /**
     * The shipment schema lists `division` as required without defining it, and GLS Canada's docs never mention it,
     * so Shippy doesn't send it.
     */
    private const UNDEFINED_DIVISION = '$.division: is required.';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testFixturesMatchTheSpec(): void
    {
        $spec = $this->spec();

        $this->assertResponseMatchesSpec($spec, 'post', '/rate', 200, $this->fixture('rate-ground.json'));
        $this->assertResponseMatchesSpec($spec, 'post', '/rate', 200, $this->fixture('rate-air.json'));
        $this->assertResponseMatchesSpec($spec, 'post', '/rate', 400, $this->fixture('invalid-data.json'));
        $this->assertResponseMatchesSpec($spec, 'post', '/shipment', 201, $this->fixture('shipment-created.json'));
        $this->assertResponseMatchesSpec($spec, 'get', '/tracking/{trackingNumber}', 200, $this->fixture('tracking-delivered.json'), [self::UNDEFINED_DIVISION]);

        // The 400 fixture is the example on the spec's error schema
        $this->assertEquals($this->invalidDataExample($spec), json_decode(json_encode($this->fixture('invalid-data.json')), true));
    }

    public function testRateRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();

        $carriers = [
            $this->carrier(),
            $this->carrier(['billingAccount' => '300081']),
        ];

        $shipments = [
            $this->shipment(),
            $this->shipment(['isResidential' => true]),
            $this->shipment(['street1' => '350 5th Avenue', 'city' => 'New York', 'stateProvince' => 'NY', 'postalCode' => '10118-0110', 'countryCode' => 'US']),
            $this->shipment([], [$this->package('0.2', '22', '11', '1'), $this->package('29.5', '120', '60', '60')]),
        ];

        foreach ($carriers as $carrier) {
            foreach ($shipments as $shipment) {
                $this->transport->queue(204);
                $this->transport->queue(204);

                $carrier->getRates($shipment);

                foreach (array_slice($this->transport->requests(), -2) as $request) {
                    $this->assertRequestMatchesSpec($spec, $request);
                }
            }
        }
    }

    public function testShipmentRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier(['billingAccount' => '400040']);

        $labels = [
            [$this->shipment(), 'GRD', []],
            [$this->shipment(['isResidential' => true, 'companyName' => 'Tremblay Inc.', 'street2' => 'Bureau 200', 'email' => 'jean@example.com']), 'AIR', []],
            [$this->shipment([], [$this->package('1', '30', '20', '15'), $this->package('4', '40', '30', '30')]), 'GRD', [
                'surcharges' => ['SNR', ['type' => 'DCV', 'value' => 150]],
                'note' => 'Leave at reception',
                'references' => [['type' => 'INV', 'code' => '1001', 'showOnLabel' => true]],
                'labelType' => 'FourByFive',
            ]],
        ];

        foreach ($labels as [$shipment, $serviceCode, $options]) {
            $this->transport->queueFixture('gls-canada/shipment-created.json', 201, ['Content-Type' => 'application/json']);
            $this->transport->queue(200, '%PDF-1.4 label', ['Content-Type' => 'application/pdf']);

            $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options);

            [$create, $download] = array_slice($this->transport->requests(), -2);

            $this->assertRequestMatchesSpec($spec, $create, [self::UNDEFINED_DIVISION]);
            $this->assertRequestMatchesSpec($spec, $download);
        }
    }

    public function testTrackingRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();

        $this->transport->queueFixture('gls-canada/tracking-delivered.json');
        $this->transport->queueFixture('gls-canada/tracking-delivered.json');

        $this->carrier()->getTrackingStatus(['W1234567']);
        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());

        $this->carrier(['billingAccount' => '400040'])->getTrackingStatus(['W1234567']);
        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
    }

    public function testInvalidDataExampleIsReported(): void
    {
        $spec = $this->spec();
        $this->transport->queueJson($this->invalidDataExample($spec), 400);

        $response = $this->carrier(['allowedServiceCodes' => ['GRD']])->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame('object.property: The property is invalid', $response->getErrors()[0]);
        $this->assertSame('object.property2: Invalid value was sent', $response->getErrors()[2]);
    }

    private function spec(): Spec
    {
        return Spec::load('gls-canada/smart4i-v1.json', 'https://smart4i-documentation.gls-canada.com/doc/id/Production/Dicom_Smart4Integration (Swagger 2.0, convert it to OpenAPI 3.0)');
    }

    /**
     * The spec gives its error example on the schema rather than the response.
     */
    private function invalidDataExample(Spec $spec): array
    {
        return $spec->responseSchema('post', '/rate', 400)['example'];
    }

    private function fixture(string $name): mixed
    {
        return json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/gls-canada/' . $name));
    }

    private function carrier(array $config = []): GLSCanada
    {
        return new GLSCanada(array_merge([
            'username' => 'api-user',
            'password' => 'secret',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(array $to = [], ?array $packages = null): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'firstName' => 'Shippy',
                'lastName' => 'Test',
                'companyName' => 'Shippy Live Test',
                'email' => 'live-test@example.com',
                'phone' => '4165550100',
                'street1' => '100 Queen Street West',
                'city' => 'Toronto',
                'stateProvince' => 'ON',
                'postalCode' => 'M5H 2N2',
                'countryCode' => 'CA',
            ]),
            'to' => new Address(array_merge([
                'firstName' => 'Jean',
                'lastName' => 'Tremblay',
                'phone' => '514-555-0199',
                'street1' => '10500 Côte-de-Liesse',
                'city' => 'Dorval',
                'stateProvince' => 'QC',
                'postalCode' => 'H9P 2T7',
                'countryCode' => 'CA',
            ], $to)),
            'packages' => $packages ?? [$this->package('1.25', '30', '20', '15')],
        ]);
    }

    private function package(string $weight, string $length, string $width, string $height): Package
    {
        return new Package(['weight' => $weight, 'length' => $length, 'width' => $width, 'height' => $height, 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']);
    }
}
