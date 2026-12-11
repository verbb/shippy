<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\DHLParcelGermany;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * DHL Parcel Germany requests and DHL's own examples, checked against the Parcel DE Shipping API spec
 * (`dhl-parcel-de/shipping-v2.json`, version 2.2.0), the Parcel DE account authorisation spec
 * (`dhl-parcel-de/auth-ropc.json`, version 2.0.6) and the Location Finder - Unified spec
 * (`dhl-parcel-de/location-finder.json`, version 1.14.0), all from developer.dhl.com.
 */
class DHLParcelGermanySpecTest extends TestCase
{
    use SpecAssertions;

    private static int $carriers = 0;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testLabelRequestsMatchTheSpec(): void
    {
        $spec = $this->shipping();

        $cases = [
            'domestic' => [$this->domestic(), 'V01PAK', []],
            'kleinpaket as ZPL' => [$this->domestic(), 'V62KP', ['format' => 'zpl', 'printFormat' => '910-300-400', 'mustEncode' => true]],
            'international' => [$this->international(), 'V53WPAK', ['services' => ['endorsement' => 'RETURN']]],
            'europaket' => [$this->international(), 'V54EPAK', []],
            'packstation' => [$this->domestic(), 'V01PAK', ['pickupPoint' => ['id' => 'packstation-145', 'address' => ['city' => 'Bonn', 'postalCode' => '53111', 'countryCode' => 'DE']], 'postNumber' => '12345678']],
            'postfiliale' => [$this->domestic(), 'V01PAK', ['pickupPoint' => ['id' => 'postfiliale-502', 'address' => ['city' => 'Bonn', 'postalCode' => '53113', 'countryCode' => 'DE']]]],
        ];

        foreach ($cases as $name => [$shipment, $product, $options]) {
            $carrier = $this->carrier();
            $this->queueToken();
            $this->transport->queueJson(['status' => ['title' => 'OK', 'status' => 200], 'items' => []]);

            $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => $product]), $options);

            $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest(), [], ['Authorization']);
            $this->assertSame($product, $this->requestPayload($this->transport->lastRequest())['shipments'][0]['product'], $name);
        }
    }

    public function testCreatedOrderFixtureMatchesTheSpec(): void
    {
        $spec = $this->shipping();

        foreach (['orders-created.json', 'orders-zpl.json', 'orders-partly-failed.json'] as $fixture) {
            $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/dhl-parcel-germany/' . $fixture));

            $this->assertResponseMatchesSpec($spec, 'post', '/orders', 200, $data);
        }
    }

    public function testValidationErrorExampleIsReported(): void
    {
        $spec = $this->shipping();
        $carrier = $this->carrier();
        $this->queueToken();
        $this->queueProblemExample($spec, 'ShipmentBadRequest', 400);

        $response = $carrier->getLabels($this->international(), new Rate(['carrier' => $carrier, 'serviceCode' => 'V53WPAK']));

        $this->assertSame([], $response->getLabels());
        $this->assertContains('customs.items[0].hsCode: The customs tariff number is invalid.', $response->getErrors());
        $this->assertSame(400, $response->getFailures()[0]->getStatusCode());
    }

    public function testUnauthorizedExampleIsAnAuthenticationFailure(): void
    {
        $spec = $this->shipping();
        $carrier = $this->carrier();
        $this->queueToken();
        $this->queueProblemExample($spec, 'Unauthorized', 401);

        $response = $carrier->getLabels($this->domestic(), new Rate(['carrier' => $carrier, 'serviceCode' => 'V01PAK']));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
    }

    public function testTokenRequestMatchesTheSpec(): void
    {
        $spec = Spec::load('dhl-parcel-de/auth-ropc.json', 'https://developer.dhl.com/api-reference/authentication-api-post-parcel-germany');
        $carrier = $this->carrier();
        $this->queueToken();
        $this->transport->queueJson(['items' => []]);

        $carrier->getLabels($this->domestic(), new Rate(['carrier' => $carrier, 'serviceCode' => 'V01PAK']));

        $request = $this->transport->requests()[0];
        $this->assertRequestMatchesSpec($spec, $request);

        // The harness only checks JSON bodies, so the form is checked against the schema here
        parse_str((string)$request->getBody(), $form);
        $schema = $spec->getDocument()['paths']['/token']['post']['requestBody']['content']['application/x-www-form-urlencoded']['schema'];
        $this->assertSame([], array_diff($schema['required'], array_keys($form)));
        $this->assertSame([], array_diff(array_keys($form), array_keys($schema['properties'])));
        $this->assertSame('password', $form['grant_type']);

        $this->assertSame('Bearer UtN71yyK8y8tuargZzmttyx8Y7Lp', $this->transport->lastRequest()->getHeaderLine('Authorization'));
    }

    public function testPickupPointRequestMatchesTheSpec(): void
    {
        $spec = $this->locationFinder();
        $carrier = $this->carrier();
        $this->transport->queueJson(['locations' => []]);

        $carrier->getPickupPoints(new Address(['street1' => 'Charles-de-Gaulle-Str. 20', 'city' => 'Bonn', 'postalCode' => '53113', 'countryCode' => 'DE']), ['limit' => 10, 'radius' => 2500]);

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
    }

    public function testPickupPointExampleIsParsed(): void
    {
        $spec = $this->locationFinder();
        $carrier = $this->carrier();

        $example = $spec->getDocument()['components']['schemas']['locations']['properties']['locations']['examples'][0];
        $this->transport->queueJson(['locations' => $example]);

        $response = $carrier->getPickupPoints(new Address(['postalCode' => '53113', 'countryCode' => 'DE']));
        $points = $response->getPickupPoints();

        $this->assertCount(2, $points);
        $this->assertSame('postfiliale-502', $points[0]->getId());
        $this->assertSame(PickupPoint::TYPE_POST_OFFICE, $points[0]->getType());
        $this->assertSame('packstation-227', $points[1]->getId());
        $this->assertSame(PickupPoint::TYPE_LOCKER, $points[1]->getType());
        $this->assertCount(6, $points[0]->getOpeningHours());
        $this->assertSame([], $response->getErrors());

        // DHL's own example gives some opening times as seconds, where the schema says strings
        $known = array_map(fn($index) => "$.locations[0].openingHours[{$index}].opens: expected string, got 28800.", range(0, 4));
        $known = array_merge($known, array_map(fn($index) => "$.locations[1].openingHours[{$index}].opens: expected string, got 28800.", range(0, 6)));
        $this->assertResponseMatchesSpec($spec, 'get', '/location-finder/v1/find-by-address', 200, json_decode(json_encode(['locations' => $example])), $known);
    }


    // Private Methods
    // =========================================================================

    private function shipping(): Spec
    {
        return Spec::load('dhl-parcel-de/shipping-v2.json', 'https://developer.dhl.com/api-reference/parcel-de-shipping-post-parcel-germany-v2');
    }

    private function locationFinder(): Spec
    {
        return Spec::load('dhl-parcel-de/location-finder.json', 'https://developer.dhl.com/api-reference/location-finder-unified');
    }

    /**
     * DHL gives its error examples as `application/problem+json`, which the harness doesn't queue, so they're queued here.
     */
    private function queueProblemExample(Spec $spec, string $response, int $status): void
    {
        $examples = $spec->getDocument()['components']['responses'][$response]['content']['application/problem+json']['examples'];
        $example = reset($examples)['value'];

        $this->transport->queue($status, (string)json_encode($example, JSON_UNESCAPED_SLASHES), ['Content-Type' => 'application/problem+json']);
    }

    private function queueToken(): void
    {
        $this->transport->queueFixture('dhl-parcel-germany/token.json', 200, ['Content-Type' => 'application/json']);
    }

    /**
     * Each carrier has its own API key, so tokens cached by an earlier test aren't reused.
     */
    private function carrier(): DHLParcelGermany
    {
        self::$carriers++;

        return new DHLParcelGermany([
            'apiKey' => 'spec-key-' . self::$carriers,
            'apiSecret' => 'spec-secret',
            'username' => 'user-valid',
            'password' => 'spec-password',
            'accountNumber' => '3333333333',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function domestic(): Shipment
    {
        return new Shipment([
            'from' => new Address(['companyName' => 'My Online Shop GmbH', 'firstName' => 'Max', 'lastName' => 'Mustermann', 'email' => 'max@example.com', 'street1' => 'Sträßchensweg 10', 'city' => 'Bonn', 'postalCode' => '53113', 'countryCode' => 'DE']),
            'to' => new Address(['firstName' => 'Maria', 'lastName' => 'Musterfrau', 'email' => 'maria@example.com', 'phone' => '+49 987654321', 'street1' => 'Kurt-Schumacher-Str. 20', 'street2' => 'Hinterhaus', 'city' => 'Bonn', 'postalCode' => '53113', 'countryCode' => 'DE']),
            'packages' => [
                new Package(['weight' => '0.5', 'width' => '15', 'length' => '20', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm', 'reference' => 'Order No. 1234']),
            ],
        ]);
    }

    private function international(): Shipment
    {
        return new Shipment([
            'from' => new Address(['companyName' => 'My Online Shop GmbH', 'street1' => 'Sträßchensweg 10', 'city' => 'Bonn', 'postalCode' => '53113', 'countryCode' => 'DE']),
            'to' => new Address(['firstName' => 'Jean', 'lastName' => 'Dupont', 'email' => 'jean@example.com', 'street1' => '5 Rue de Lobau', 'city' => 'Paris', 'stateProvince' => 'IDF', 'postalCode' => '75004', 'countryCode' => 'FR']),
            'packages' => [
                new Package(['weight' => '2', 'width' => '20', 'length' => '30', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
                new Package(['weight' => '0.8', 'weightUnit' => 'kg']),
            ],
        ]);
    }
}
