<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use verbb\shippy\carriers\Chilexpress;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * Chilexpress requests and fixtures, checked against the OpenAPI files Chilexpress's developer portal exports for its
 * Coberturas (`chilexpress/georeference.json`), Cotizador (`chilexpress/rating.json`) and Envíos
 * (`chilexpress/transport-orders.json`) APIs, each version 1.0.
 *
 * Chilexpress's response schemas describe one item of a list, or point at nothing, so fixtures are checked against the
 * item schemas, and against the keys of the spec's own examples where there's no schema. The fixtures are built from
 * those examples, because there are no recordings from Chilexpress's test host yet.
 */
class ChilexpressSpecTest extends TestCase
{
    use SpecAssertions;

    private const SOURCE = 'https://developers.wschilexpress.com/developer/apis/{api}?export=true&format=openapi%2Bjson&api-version=2022-04-01-preview';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testCoverageFixturesMatchTheSpec(): void
    {
        $spec = $this->spec('georeference');

        foreach (['coverage-areas-rm.json', 'coverage-areas-r15.json', 'coverage-areas-r12.json'] as $fixture) {
            foreach ($this->fixture($fixture)->coverageAreas as $index => $area) {
                $this->assertSame([], $spec->validator()->validate($area, $spec->schema('DefinitionResponseCoverageArea'), "{$fixture}[{$index}]"));
            }
        }

        $this->assertSame([], $spec->validator()->validate($this->fixture('georeference.json')->data, $spec->schema('DefinitionResponseGeoreference'), 'georeference.json'));

        $officeSchema = $spec->getDocument()['components']['schemas']['DefinitionResponseNearbyOffice']['properties']['office'];

        foreach ($this->fixture('nearby-offices.json')->nearbyOffice as $index => $nearby) {
            $this->assertSame([], $spec->validator()->validate($nearby, $spec->schema('DefinitionResponseNearbyOffice'), "nearby-offices.json[{$index}]"));
        }

        foreach (['offices.json', 'offices-punta-arenas.json'] as $fixture) {
            foreach ($this->fixture($fixture)->offices as $index => $office) {
                $this->assertSame([], $spec->validator()->validate($office, $officeSchema, "{$fixture}[{$index}]"));
            }
        }

        // The fixtures have the same fields as the spec's examples
        $this->assertSameKeys($spec->responseExamples('get', '/api/v{version}/coverage-areas', 200)['default'], $this->fixture('coverage-areas-rm.json'));
        $this->assertSameKeys($spec->responseExamples('get', '/api/v{version}/nearby-offices/{addressId}', 200)['default'], $this->fixture('nearby-offices.json'));
        $this->assertSameKeys($spec->responseExamples('get', '/api/v{version}/offices', 200)['default'], $this->fixture('offices.json'));
        $this->assertSameKeys($spec->responseExamples('post', '/api/v{version}/addresses/georeference', 200)['default'], $this->fixture('georeference.json'));
        $this->assertSameKeys($spec->responseExamples('get', '/api/v{version}/coverage-areas', 400)['default'], $this->fixture('coverage-areas-empty.json'));
    }

    public function testRateFixturesMatchTheSpec(): void
    {
        $spec = $this->spec('rating');

        foreach (['rates-courier.json', 'rates-courier-second.json', 'rates-business.json'] as $fixture) {
            foreach ($this->fixture($fixture)->data->courierServiceOptions as $index => $option) {
                // The business price isn't in the schema, only in the business example
                unset($option->serviceValueDiscount);

                $this->assertSame([], $spec->validator()->validate($option, $spec->schema('DefinitionResponseCourierServiceOptions'), "{$fixture}[{$index}]"));
            }
        }

        $this->assertSameKeys($spec->responseExamples('post', '/api/v{version}/rates/courier', 200)['default'], $this->fixture('rates-courier.json'));
        $this->assertSameKeys($spec->responseExamples('post', '/api/v{version}/rates/business', 200)['default'], $this->fixture('rates-business.json'));
        $this->assertSameKeys($spec->responseExamples('post', '/api/v{version}/rates/courier', 400)['default'], $this->fixture('error-invalid-json.json'));
    }

    public function testShipmentFixturesMatchTheSpec(): void
    {
        $spec = $this->spec('transport-orders');

        foreach (['tracking.json', 'tracking-in-transit.json'] as $fixture) {
            $this->assertSame([], $spec->validator()->validate($this->fixture($fixture), $spec->schema('ResponseTracking'), $fixture));
            $this->assertSameKeys($spec->responseExamples('post', '/api/v{version}/tracking', 200)['default'], $this->fixture($fixture));
        }

        $this->assertSameKeys($spec->responseExamples('post', '/api/v{version}/tracking', 400)['default'], $this->fixture('tracking-not-found.json'));

        foreach (['transport-order.json', 'transport-order-epl.json', 'transport-order-office.json'] as $fixture) {
            $this->assertSameKeys($spec->responseExamples('post', '/api/v{version}/transport-orders', 200)['default'], $this->fixture($fixture));
        }

        $this->assertSameKeys($spec->responseExamples('post', '/api/getTrackingMB', 401)['default'], $this->fixture('error-subscription-key.json'));
    }

    public function testRateRequestsMatchTheSpec(): void
    {
        $georeference = $this->spec('georeference');
        $rating = $this->spec('rating');

        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/rates-courier.json');
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/rates-business.json');

        $this->carrier()->getRates($this->shipment());
        $this->carrier(['businessRates' => true])->getRates($this->shipment());

        $requests = $this->transport->requests();
        $this->assertCount(4, $requests);
        $this->assertRequestMatchesSpec($georeference, $this->withoutPrefix($requests[0], 'georeference'));
        $this->assertRequestMatchesSpec($rating, $this->withoutPrefix($requests[1], 'rating'));
        $this->assertRequestMatchesSpec($rating, $this->withoutPrefix($requests[3], 'rating'));
        $this->assertSame('18578680', $this->requestPayload($requests[3])['customerCardNumber']);
    }

    public function testLabelAndTrackingRequestsMatchTheSpec(): void
    {
        $spec = $this->spec('transport-orders');

        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/transport-order.json');
        $this->transport->queueFixture('chilexpress/transport-order-office.json');
        $this->transport->queueFixture('chilexpress/tracking.json');

        $carrier = $this->carrier();
        $rate = new Rate(['carrier' => $carrier, 'serviceCode' => '3']);
        $carrier->getLabels($this->shipment(2), $rate, ['reference' => 'ORDER-1001', 'receivableAmountInDelivery' => 15000]);
        $carrier->getLabels($this->shipment(), $rate, ['pickupPoint' => '706', 'observation' => 'Llamar antes']);
        $carrier->getTrackingStatus(['712100833404'], ['reference' => 'ORDER-1001']);

        $requests = $this->transport->requests();
        $this->assertCount(4, $requests);
        $this->assertRequestMatchesSpec($spec, $this->withoutPrefix($requests[1], 'transport-orders'));
        $this->assertRequestMatchesSpec($spec, $this->withoutPrefix($requests[2], 'transport-orders'));
        $this->assertRequestMatchesSpec($spec, $this->withoutPrefix($requests[3], 'transport-orders'));
    }

    public function testPickupPointRequestsMatchTheSpec(): void
    {
        $spec = $this->spec('georeference');

        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/georeference.json');
        $this->transport->queueFixture('chilexpress/nearby-offices.json');
        $this->transport->queueFixture('chilexpress/offices.json');
        $this->transport->queueFixture('chilexpress/offices.json');
        $this->transport->queueFixture('chilexpress/coverage-areas-r15.json');
        $this->transport->queueFixture('chilexpress/offices.json');

        $carrier = $this->carrier();
        $carrier->getPickupPoints($this->customer(), ['radius' => 5, 'type' => 'shop']);
        $carrier->getPickupPoints(new Address(['city' => 'Providencia', 'stateProvince' => 'RM', 'countryCode' => 'CL']));
        $carrier->getPickupPoints(new Address(['city' => 'Providencia', 'stateProvince' => 'RM', 'countryCode' => 'CL']), ['type' => 'office']);
        $carrier->getPickupPoints(new Address(['city' => 'Arica', 'stateProvince' => 'CL-AP', 'countryCode' => 'CL']), ['limit' => 0]);

        $requests = $this->transport->requests();
        $this->assertCount(7, $requests);

        foreach (array_slice($requests, 0, 4) as $request) {
            $this->assertRequestMatchesSpec($spec, $this->withoutPrefix($request, 'georeference'));
        }

        // The spec's enums for these parameters hold only the portal's default values, for trying the API
        $this->assertRequestMatchesSpec($spec, $this->withoutPrefix($requests[4], 'georeference'), ['query Type: 1 is not one of [0].']);
        $this->assertRequestMatchesSpec($spec, $this->withoutPrefix($requests[5], 'georeference'), ['query RegionCode: "R15" is not one of ["RM"].']);
        $this->assertRequestMatchesSpec($spec, $this->withoutPrefix($requests[6], 'georeference'));
    }

    /**
     * The spec's own examples give the results Shippy expects from them.
     */
    public function testTheSpecExamplesAreRead(): void
    {
        $rating = $this->spec('rating');
        $shipments = $this->spec('transport-orders');

        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $rating->queueExample($this->transport, 'post', '/api/v{version}/rates/courier');
        $shipments->queueExample($this->transport, 'post', '/api/v{version}/tracking');
        $shipments->queueExample($this->transport, 'post', '/api/v{version}/tracking', 400);
        $shipments->queueExample($this->transport, 'post', '/api/v{version}/transport-orders');

        $carrier = $this->carrier();
        $rates = $carrier->getRates($this->shipment())->getRates();
        $this->assertSame(['2', '3'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertSame(['9306', '6204'], array_map(fn(Rate $rate) => $rate->getRate(), $rates));

        $tracking = $carrier->getTrackingStatus(['99726299584', '712000000000'], ['reference' => '27699451457'])->getTracking();
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
        $this->assertSame('JONATHAN TARI-O', $tracking[0]->getSignedBy());
        $details = $tracking[0]->getDetails();
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, end($details)->getStatus());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[1]->getStatus());

        // The example's label is empty, so the order is reported without one
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => '3']));
        $this->assertSame([], $response->getLabels());
        $this->assertSame(['Chilexpress created transport order 712100833404 without a label.'], $response->getErrors());
    }


    // Private Methods
    // =========================================================================

    private function spec(string $name): Spec
    {
        $api = match ($name) {
            'georeference' => 'georeference-rest-api',
            'rating' => 'rest-rating-api',
            default => 'rest-transport-orders-api',
        };

        return Spec::load("chilexpress/{$name}.json", str_replace('{api}', $api, self::SOURCE));
    }

    private function fixture(string $name): mixed
    {
        return json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/chilexpress/' . $name));
    }

    /**
     * The spec's paths start after the API's own path, such as `/georeference`, which its server URL holds.
     */
    private function withoutPrefix(RequestInterface $request, string $api): RequestInterface
    {
        $uri = $request->getUri();

        $this->assertStringStartsWith("/{$api}/api/", $uri->getPath());

        return $request->withUri($uri->withPath(substr($uri->getPath(), strlen($api) + 1)));
    }

    /**
     * Every key the fixture uses appears in the spec's example at the same place.
     */
    private function assertSameKeys(mixed $example, mixed $fixture, string $path = '$'): void
    {
        $example = json_decode(json_encode($example));

        if (is_object($fixture)) {
            $this->assertIsObject($example, "{$path} is an object in the fixture only.");

            foreach (get_object_vars($fixture) as $key => $value) {
                $this->assertTrue(property_exists($example, $key), "{$path}.{$key} isn't in the spec's example.");

                if ($example->$key !== null) {
                    $this->assertSameKeys($example->$key, $value, "{$path}.{$key}");
                }
            }
        } elseif (is_array($fixture) && is_array($example) && $example) {
            foreach ($fixture as $index => $item) {
                $this->assertSameKeys($example[0], $item, "{$path}[{$index}]");
            }
        }
    }

    private function carrier(array $config = []): Chilexpress
    {
        return new Chilexpress(array_merge([
            'coverageApiKey' => 'coverage-key',
            'ratesApiKey' => 'rates-key',
            'shipmentsApiKey' => 'shipments-key',
            'customerCardNumber' => '18578680',
            'rut' => '96756430',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function customer(): Address
    {
        return new Address([
            'firstName' => 'Camila', 'lastName' => 'Rojas', 'street1' => 'Avenida Providencia 1245, Depto 301', 'city' => 'Providencia',
            'stateProvince' => 'RM', 'countryCode' => 'CL', 'phone' => '+56912345678', 'email' => 'camila@example.cl',
        ]);
    }

    private function shipment(int $packages = 1): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'companyName' => 'Tienda Ejemplo', 'street1' => 'Huérfanos 1160', 'city' => 'Santiago', 'stateProvince' => 'RM',
                'countryCode' => 'CL', 'phone' => '+56222223333', 'email' => 'tienda@example.cl',
            ]),
            'to' => $this->customer(),
            'packages' => array_map(fn() => new Package([
                'length' => '30', 'width' => '20', 'height' => '10', 'weight' => '2', 'price' => '25000', 'dimensionUnit' => 'cm', 'weightUnit' => 'kg',
            ]), range(1, $packages)),
        ]);
    }
}
