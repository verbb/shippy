<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\NovaPost;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * Nova Post requests and the Nova Post fixtures, checked against the OpenAPI file for Nova Post's European API
 * (`nova-post/openapi.json`, "API Nova Post" 1.0.0, converted from YAML). The fixtures are the spec's own examples,
 * with a few built from its schemas, because there's no stage recording yet.
 */
class NovaPostSpecTest extends TestCase
{
    use SpecAssertions;

    private static ?Spec $normalised = null;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testFixturesMatchTheSpec(): void
    {
        $spec = $this->spec();

        $fixtures = [
            ['get', '/clients/authorization', 200, 'authorization.json'],
            ['get', '/clients/authorization', 401, 'authorization-error.json'],
            ['post', '/shipments/calculations', 200, 'calculations-division.json'],
            ['post', '/shipments/calculations', 200, 'calculations-address.json'],
            ['post', '/shipments/calculations', 422, 'calculations-error.json'],
            ['get', '/divisions', 200, 'divisions.json'],
            ['get', '/divisions', 200, 'divisions-empty.json'],
            ['post', '/shipments', 201, 'shipment-created.json'],
            ['post', '/shipments', 422, 'shipment-error.json'],
            ['get', '/shipments/tracking', 200, 'tracking.json'],
            ['get', '/shipments/tracking', 200, 'tracking-schema-shape.json'],
        ];

        foreach ($fixtures as [$method, $path, $status, $fixture]) {
            $this->assertResponseMatchesSpec($spec, $method, $path, $status, $this->fixture($fixture), self::KNOWN_RESPONSE_MISMATCHES[$fixture] ?? []);
        }
    }

    public function testRateRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier(['companyTin' => '5260250274']);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/divisions.json');
        $this->transport->queueFixture('nova-post/calculations-division.json');
        $this->transport->queueFixture('nova-post/calculations-address.json');

        $carrier->getRates($this->shipment());

        $requests = $this->transport->requests();
        $this->assertCount(4, $requests);
        $this->assertRequestMatchesSpec($spec, $requests[0]);
        $this->assertRequestMatchesSpec($spec, $requests[1], self::KNOWN_DIVISION_SEARCH_MISMATCHES);
        $this->assertRequestMatchesSpec($spec, $requests[2]);
        $this->assertRequestMatchesSpec($spec, $requests[3]);
    }

    public function testRatesFromASenderDivisionMatchTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier(['senderDivision' => '948360', 'allowedServiceCodes' => ['address'], 'payerType' => NovaPost::PAYER_THIRD_PERSON, 'payerContractNumber' => 'CNPP-00001797']);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/calculations-address.json');

        $carrier->getRates($this->shipment());

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
    }

    public function testLabelRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier(['companyTin' => '5260250274']);

        foreach (['division' => ['pickupPoint' => new PickupPoint(['id' => '2'])], 'address' => []] as $serviceCode => $options) {
            $this->transport->queueFixture('nova-post/authorization.json');
            $this->transport->queueFixture('nova-post/shipment-created.json', 201, ['Content-Type' => 'application/json']);
            $this->transport->queueFixture('nova-post/label.pdf', 200, ['Content-Type' => 'application/pdf']);

            $carrier = $this->carrier(['companyTin' => '5260250274']);
            $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options + [
                'services' => [
                    ['serviceCode' => 'COD', 'amount' => 25, 'payerType' => 'Recipient'],
                ],
            ]);

            $requests = $this->transport->requests();
            $count = count($requests);

            $this->assertRequestMatchesSpec($spec, $requests[$count - 2], self::KNOWN_SHIPMENT_MISMATCHES);
            $this->assertRequestMatchesSpec($spec, $requests[$count - 1], []);
        }
    }

    public function testAnUnpricedParcelAndASecondAddressLineMatchTheSpec(): void
    {
        $spec = $this->spec();
        $package = new Package(['length' => '20', 'width' => '15', 'height' => '5', 'weight' => '0', 'price' => '0', 'dimensionUnit' => 'cm', 'weightUnit' => 'kg']);
        $carrier = $this->carrier(['allowedServiceCodes' => ['address']]);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/calculations-address.json');

        $carrier->getRates($this->shipment($package, 'Apartment 12'));

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());

        $this->transport->queueFixture('nova-post/shipment-created.json', 201, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('nova-post/label.pdf', 200, ['Content-Type' => 'application/pdf']);

        $carrier->getLabels($this->shipment($package, 'Klatka B, piętro 3, mieszkanie 12'), new Rate(['carrier' => $carrier, 'serviceCode' => 'address']));

        $requests = $this->transport->requests();
        $this->assertRequestMatchesSpec($spec, $requests[count($requests) - 2]);
    }

    public function testTrackingAndPickupPointRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/tracking.json');
        $this->transport->queueFixture('nova-post/divisions.json');

        $carrier->getTrackingStatus(['SHPL2326420334', 'SHPL1234567890']);
        $carrier->getPickupPoints(new Address(['countryCode' => 'PL']), [
            'latitude' => 51.11,
            'longitude' => 17.03,
            'categories' => [NovaPost::DIVISION_LOCKER, NovaPost::DIVISION_PARTNER_POINT],
            'language' => 'pl',
            'limit' => 20,
        ]);

        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);
        $this->assertRequestMatchesSpec($spec, $requests[1], self::KNOWN_NUMBERS_MISMATCHES);
        $this->assertRequestMatchesSpec($spec, $requests[2], array_values(array_filter(self::KNOWN_DIVISION_SEARCH_MISMATCHES, fn($error) => !str_contains($error, 'textSearch'))));
    }

    /**
     * The spec's examples for the responses Shippy reads, replayed through the carrier.
     */
    public function testTheSpecsExamplesAreRead(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier(['allowedServiceCodes' => ['division']]);
        $this->transport->queueFixture('nova-post/authorization.json');
        $spec->queueExample($this->transport, 'get', '/divisions');
        $spec->queueExample($this->transport, 'post', '/shipments/calculations');
        $spec->queueExample($this->transport, 'get', '/shipments/tracking');

        $rates = $carrier->getRates($this->shipment());
        $tracking = $carrier->getTrackingStatus(['SHPL2326420334']);

        $this->assertSame([], $rates->getErrors());
        $this->assertSame('134.38', $rates->getRates()[0]->getRate());
        $this->assertSame('delivered', $tracking->getTracking()[0]->getStatus());
    }


    // Private Methods
    // =========================================================================

    /**
     * Where Nova Post's own examples differ from its schemas, as the fixtures are copied from them: unset values are
     * `null`, and a parcel's row number and a status code are integers. Each is expected, and nothing else is. The
     * tracking example wraps each shipment in `items`, which the schema doesn't list, so only the schema's own shape
     * is checked field by field.
     */
    private const KNOWN_RESPONSE_MISMATCHES = [
        'calculations-division.json' => [
            '$.services[0].createdAt: expected string, got null.',
            '$.services[0].updatedAt: expected string, got null.',
            '$.services[1].shipmentParcelRowNumber: expected string, got 1.',
            '$.services[1].createdAt: expected string, got null.',
            '$.services[1].updatedAt: expected string, got null.',
        ],
        'calculations-address.json' => [
            '$.services[0].shipmentParcelRowNumber: expected string, got 1.',
            '$.services[0].createdAt: expected string, got null.',
            '$.services[0].updatedAt: expected string, got null.',
        ],
        'tracking-schema-shape.json' => [
            '$.currentStatus[0].statusCode: expected string, got 9.',
            '$.detailsTracking[1].divisionName: expected string, got null.',
            '$.parcels[0].parcelDescription: expected string, got null.',
        ],
    ];

    /**
     * Nova Post's own clients search divisions by text with `textSearch`, which the spec doesn't list, and send
     * `false` as `0`, as PHP's query builder does.
     */
    private const KNOWN_DIVISION_SEARCH_MISMATCHES = [
        'query prohibitedIssuance: expected boolean, got "0".',
        'query textSearch: is not defined in the spec.',
    ];

    /**
     * The schema names the recipient's division `divisionID`, while every example in the spec and Nova Post's own
     * clients send `divisionId`.
     */
    private const KNOWN_SHIPMENT_MISMATCHES = [
        '$.recipient.divisionId: is not defined in the spec.',
    ];

    /**
     * The spec types `numbers[]` as one string, and says it takes a list.
     */
    private const KNOWN_NUMBERS_MISMATCHES = [
        'query numbers[]: expected string, got an array.',
    ];

    /**
     * The spec as Nova Post publishes it marks the required fields of a new shipment with a `*` in their names, such
     * as `recipient*`, so the validator would never check them. They're read as required fields of the same name.
     */
    private function spec(): Spec
    {
        if (self::$normalised) {
            return self::$normalised;
        }

        $file = Spec::locateFile('nova-post/openapi.json');

        if ($file === null) {
            throw Spec::missing('nova-post/openapi.json', 'the spec.yaml in Nova Post’s PHP SDK');
        }

        $document = $this->normalise(json_decode((string)file_get_contents($file), true));
        $path = sys_get_temp_dir() . '/shippy-nova-post-openapi-' . md5_file($file) . '.json';
        file_put_contents($path, json_encode($document));

        return self::$normalised = new Spec($path);
    }

    private function normalise(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (isset($value['properties']) && is_array($value['properties'])) {
            $properties = [];
            $required = $value['required'] ?? [];

            foreach ($value['properties'] as $name => $property) {
                if (str_ends_with((string)$name, '*')) {
                    $name = substr((string)$name, 0, -1);
                    $required[] = $name;
                }

                $properties[$name] = $property;
            }

            $value['properties'] = $properties;

            if ($required) {
                $value['required'] = array_values(array_unique($required));
            }
        }

        foreach ($value as $key => $item) {
            if ($key !== 'example' && $key !== 'examples') {
                $value[$key] = $this->normalise($item);
            }
        }

        return $value;
    }

    private function fixture(string $name): mixed
    {
        return json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/nova-post/' . $name));
    }

    private function carrier(array $settings = []): NovaPost
    {
        return new NovaPost(array_merge([
            'apiKey' => uniqid('spec-key-', true),
            'httpHandler' => $this->transport->handler(),
        ], $settings));
    }

    private function shipment(?Package $package = null, string $street2 = '5'): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'firstName' => 'Jan', 'lastName' => 'Kowalski', 'companyName' => 'Sklep Testowy', 'phone' => '+48 22 123 45 67', 'email' => 'shop@example.com',
                'street1' => 'Plac Zamkowy 4', 'city' => 'Warszawa', 'postalCode' => '00-277', 'countryCode' => 'PL',
            ]),
            'to' => new Address([
                'firstName' => 'Anna', 'lastName' => 'Nowak', 'phone' => '+48 512 345 678', 'email' => 'anna@example.com',
                'street1' => 'Rynek 1', 'street2' => $street2, 'city' => 'Wrocław', 'postalCode' => '50-106', 'countryCode' => 'PL',
            ]),
            'packages' => [
                $package ?? new Package(['length' => '20', 'width' => '15', 'height' => '5', 'weight' => '0.5', 'price' => '25', 'dimensionUnit' => 'cm', 'weightUnit' => 'kg', 'description' => 'Books']),
            ],
        ]);
    }
}
