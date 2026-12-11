<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\InPost;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * InPost requests and the InPost fixtures, checked against InPost's published Global API specs: the Shipping API
 * (`inpost/shipping-v32.json`, "Shipment manifestation API v2"), the Tracking API (`inpost/tracking-v1.json`) and
 * the Location API (`inpost/points-v1.json`, "Points API" 1.0).
 *
 * The Shipping spec only has property examples, so its fixtures are built from them. The Tracking spec's examples are
 * used where they're whole. The Points spec has no examples, so its fixture is built from the schema.
 */
class InPostSpecTest extends TestCase
{
    use SpecAssertions;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testFixturesMatchTheSpecs(): void
    {
        $shipping = $this->shipping();
        $tracking = $this->tracking();
        $points = $this->points();

        $fixtures = [
            [$shipping, 'post', '/shipping/v2/organizations/{organizationId}/shipments', 201, 'shipment-created.json'],
            [$shipping, 'post', '/shipping/v2/organizations/{organizationId}/shipments', 400, 'shipment-validation-error.json'],
            [$shipping, 'post', '/shipping/v2/organizations/{organizationId}/shipments', 403, 'shipment-forbidden.json'],
            [$shipping, 'get', '/shipping/v2/organizations/{organizationId}/shipments/{trackingNumber}/label', 200, 'label-pdf.json'],
            [$points, 'get', '/location/v1/points/search-by-location', 200, 'points-search.json'],
        ];

        foreach ($fixtures as [$spec, $method, $path, $status, $fixture]) {
            $this->assertResponseMatchesSpec($spec, $method, $path, $status, $this->fixture($fixture));
        }

        // The 200 schema is a list of `TrackResponse`, but its example is one `TrackResponse` object, which is what
        // other clients read. The fixture follows the example, so it's checked against `TrackResponse` itself.
        $validator = $tracking->validator();
        $this->assertSame([], $validator->validate($this->fixture('tracking.json'), $tracking->schema('TrackResponse')));

        // Tracking errors are `application/problem+json`, which the harness doesn't read, so they're checked directly
        foreach (['tracking-limit-exceeded.json', 'tracking-invalid-token.json'] as $fixture) {
            $this->assertSame([], $validator->validate($this->fixture($fixture), $tracking->schema('ProblemDetail')), $fixture);
        }
    }

    public function testTrackingExampleIsParsed(): void
    {
        $spec = $this->tracking();
        $carrier = $this->carrier();
        $this->queueToken();
        $example = $spec->queueExample($this->transport, 'get', '/tracking/v1/parcels');

        $response = $carrier->getTrackingStatus(['MD01234567890123']);
        $tracking = $response->getTracking();

        $this->assertSame('MD01234567890123', $example->parcels[0]->trackingNumber);
        $this->assertSame([], $response->getErrors());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking[0]->getStatus());
        $this->assertSame('Arrived at destination', $tracking[0]->getStatusDetail());
        $this->assertSame('BP Connect Mill End, Rickmansworth, GB', $tracking[0]->getDetails()[0]->getLocation());

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
    }

    public function testTrackingErrorExamplesAreReported(): void
    {
        $spec = $this->tracking();
        $carrier = $this->carrier();
        $this->queueToken();
        $example = $spec->getDocument()['paths']['/tracking/v1/parcels']['get']['responses']['404']['content']['application/problem+json']['example'];
        $this->transport->queue(404, json_encode($example), ['Content-Type' => 'application/problem+json']);

        $response = $carrier->getTrackingStatus(['MD01234567890123']);

        $this->assertContains('Resource Not Found: Resource not found', $response->getErrors());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $response->getTracking()[0]->getStatus());
    }

    public function testShipmentRequestsMatchTheSpec(): void
    {
        $spec = $this->shipping();
        $cases = [
            ['pickup-point', InPost::SENDING_METHOD_ANY_POINT, []],
            ['pickup-point', InPost::SENDING_METHOD_LOCKER, ['countryCode' => 'FR', 'postalCode' => '75001', 'city' => 'Paris', 'street1' => '1 Rue de Rivoli']],
            ['courier', InPost::SENDING_METHOD_ADDRESS, []],
            ['courier-express', InPost::SENDING_METHOD_PARTNER_POINT, []],
            ['courier-saturday', InPost::SENDING_METHOD_HUB, []],
        ];

        foreach ($cases as [$serviceCode, $sendingMethod, $to]) {
            $carrier = $this->carrier(['sendingMethod' => $sendingMethod]);
            $this->queueToken();
            $this->transport->queueFixture('inpost/shipment-created.json', 201, ['Content-Type' => 'application/json']);
            $this->transport->queueFixture('inpost/label-pdf.json', 200, ['Content-Type' => 'application/json']);

            $response = $carrier->getLabels($this->shipment($to), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), [
                'pickupPoint' => ($to['countryCode'] ?? 'PL') . '_KRA02APP',
            ]);

            $this->assertSame([], $response->getErrors());

            [, $create, $label] = array_slice($this->transport->requests(), -3);

            // Origin, destination and value-added services are polymorphic. The spec's discriminators name a property
            // its examples never send, and the base schemas don't constrain the fields, so each object is also
            // checked against the schema it maps to.
            $this->assertRequestMatchesSpec($spec, $create);
            $this->assertRequestMatchesSpec($spec, $label);

            $body = $this->requestBody($create);
            $validator = $spec->validator();

            $originSchema = $sendingMethod === InPost::SENDING_METHOD_ADDRESS ? 'OriginAddress' : 'AnyPoint';
            $destinationSchema = $serviceCode === 'pickup-point' ? 'Point' : 'DestinationAddress';

            $this->assertSame([], $validator->validate($body->origin, $spec->schema($originSchema)), $originSchema);
            $this->assertSame([], $validator->validate($body->destination, $spec->schema($destinationSchema)), $destinationSchema);

            foreach ($body->valueAddedServices ?? [] as $service) {
                $schema = $service->id === 'priority' ? 'StandardValueAddedService' : 'FlagValueAddedService';
                $this->assertSame([], $validator->validate($service, $spec->schema($schema)), $schema);
            }

            foreach ($body->parcels as $parcel) {
                $this->assertSame([], $validator->validate($parcel, $spec->schema('StandardParcel')));
            }
        }
    }

    public function testLabelFormatsAreInTheSpec(): void
    {
        $spec = $this->shipping();
        $accepted = $spec->getDocument()['paths']['/shipping/v2/organizations/{organizationId}/shipments/{trackingNumber}/label']['get']['parameters'][0]['schema']['enum'];
        $carrier = $this->carrier();
        $first = true;

        foreach ([['format' => 'pdf'], ['format' => 'pdf', 'size' => 'A4'], ['format' => 'zpl'], ['format' => 'zpl', 'resolution' => 300], ['format' => 'epl2']] as $options) {
            if ($first) {
                $this->queueToken();
                $first = false;
            }

            $this->transport->queueFixture('inpost/shipment-created.json', 201, ['Content-Type' => 'application/json']);
            $this->transport->queueFixture('inpost/label-pdf.json', 200, ['Content-Type' => 'application/json']);

            $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'courier']), $options);

            $this->assertContains($this->transport->lastRequest()->getHeaderLine('Accept'), $accepted);
        }
    }

    public function testPickupPointRequestsMatchTheSpec(): void
    {
        $spec = $this->points();
        $carrier = $this->carrier();
        $this->queueToken();
        $this->transport->queueFixture('inpost/points-search.json', 200, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('inpost/points-search.json', 200, ['Content-Type' => 'application/json']);

        $carrier->getPickupPoints(new Address(['postalCode' => '30-727', 'countryCode' => 'PL']), ['limit' => 5, 'type' => 'PUDO', 'maxDistance' => 5000]);
        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());

        $carrier->getPickupPoints(new Address(['countryCode' => 'PL']), ['latitude' => 50.061, 'longitude' => 19.938]);
        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
    }

    public function testRequestsUseTheSpecsServersAndTokenUrl(): void
    {
        $shipping = $this->shipping()->getDocument();
        $stageTokenUrl = $shipping['components']['securitySchemes']['stageOAuth2']['flows']['clientCredentials']['tokenUrl'];
        $productionTokenUrl = $shipping['components']['securitySchemes']['oauth2']['flows']['clientCredentials']['tokenUrl'];

        foreach ([false => $stageTokenUrl, true => $productionTokenUrl] as $isProduction => $tokenUrl) {
            $transport = new FakeTransport();
            $carrier = $this->carrier(['isProduction' => (bool)$isProduction, 'httpHandler' => $transport->handler()]);
            $transport->queueJson(['access_token' => 'token', 'token_type' => 'Bearer', 'expires_in' => 599]);
            $transport->queueFixture('inpost/shipment-created.json', 201, ['Content-Type' => 'application/json']);
            $transport->queueFixture('inpost/label-pdf.json', 200, ['Content-Type' => 'application/json']);

            $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'courier']));
            $requests = $transport->requests();

            $this->assertSame($tokenUrl, (string)$requests[0]->getUri());
            $this->assertStringStartsWith(dirname($tokenUrl, 2), (string)$requests[1]->getUri());
        }
    }

    private function shipping(): Spec
    {
        return Spec::load('inpost/shipping-v32.json', 'https://developers.inpost-group.com/openapi/shipping-v32.json');
    }

    private function tracking(): Spec
    {
        return Spec::load('inpost/tracking-v1.json', 'https://developers.inpost-group.com/openapi/tracking-v1.json');
    }

    private function points(): Spec
    {
        return Spec::load('inpost/points-v1.json', 'https://developers.inpost-group.com/openapi/points-v1.json');
    }

    private function fixture(string $file): mixed
    {
        return json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/inpost/' . $file));
    }

    private function queueToken(): void
    {
        $this->transport->queueJson(['access_token' => 'token', 'token_type' => 'Bearer', 'expires_in' => 599]);
    }

    private function carrier(array $config = []): InPost
    {
        return new InPost(array_merge([
            'clientId' => uniqid('inpost-spec-', true),
            'clientSecret' => 'test-secret',
            'organizationId' => '5f2504e0-4f89-11e9-8646-d663bd873d93',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(array $to = []): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'firstName' => 'Kris', 'lastName' => 'Kelvin', 'companyName' => 'Test Store', 'street1' => 'Pana Tadeusza 4/10',
                'city' => 'Warsaw', 'postalCode' => '30-727', 'countryCode' => 'PL', 'phone' => '+48747450466',
                'email' => 'store@example.com',
            ]),
            'to' => new Address(array_merge([
                'firstName' => 'Jan', 'lastName' => 'Kowalski', 'street1' => 'Floriańska 12', 'city' => 'Kraków',
                'postalCode' => '31-019', 'countryCode' => 'PL', 'phone' => '+48512345678', 'email' => 'jan@example.com',
            ], $to)),
            'packages' => [
                new Package([
                    'length' => '300', 'width' => '200', 'height' => '100', 'weight' => '1500', 'price' => '100',
                    'dimensionUnit' => 'mm', 'weightUnit' => 'g',
                ]),
            ],
        ]);
    }
}
