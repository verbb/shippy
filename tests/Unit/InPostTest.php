<?php
namespace verbb\shippy\tests\Unit;

use GuzzleHttp\Psr7\Query;
use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\InPost;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class InPostTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRatesNeedAPriceTable(): void
    {
        $carrier = $this->carrier();

        $this->assertFalse($carrier->canFetchRates());

        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame([], $this->transport->requests());
    }

    public function testRatesComeFromThePriceTableInTheSendersCurrency(): void
    {
        $carrier = $this->carrier([
            'priceTable' => [
                'rows' => [
                    ['service' => 'pickup-point', 'countries' => ['domestic'], 'maxWeight' => 25, 'price' => 14.55],
                    ['service' => 'courier', 'countries' => ['domestic'], 'maxWeight' => 25, 'price' => 18.2],
                    ['service' => 'unknown-service', 'countries' => ['domestic'], 'maxWeight' => 25, 'price' => 1],
                ],
            ],
        ]);

        $this->assertTrue($carrier->canFetchRates());

        $rates = $carrier->getRates($this->shipment())->getRates();

        $this->assertSame(['pickup-point', 'courier'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertSame('PLN', $rates[0]->getCurrency());
        $this->assertSame([], $this->transport->requests());
    }

    public function testPickupPointServiceIsMarked(): void
    {
        $carrier = $this->carrier();

        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertTrue($carrier->isPickupPointService('pickup-point'));
        $this->assertFalse($carrier->isPickupPointService('courier'));
    }

    public function testPickupPointLabelNeedsAPoint(): void
    {
        $carrier = $this->carrier();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame([], $this->transport->requests());
    }

    public function testPickupPointLabelIsSentToThePoint(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'), [
            'pickupPoint' => new PickupPoint(['id' => 'PL_KRA02APP']),
        ]);

        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);

        // The token is asked for with the shipments scope, on the stage host
        $token = Query::parse((string)$requests[0]->getBody());
        $this->assertSame('https://stage-api.inpost-group.com/oauth2/token', (string)$requests[0]->getUri());
        $this->assertSame('client_credentials', $token['grant_type']);
        $this->assertSame('api:shipments:write', $token['scope']);

        $this->assertSame('POST', $requests[1]->getMethod());
        $this->assertSame('https://stage-api.inpost-group.com/shipping/v2/organizations/org-1/shipments', (string)$requests[1]->getUri());
        $this->assertSame('Bearer token', $requests[1]->getHeaderLine('Authorization'));

        $body = json_decode((string)$requests[1]->getBody(), true);
        $this->assertSame(['countryCode' => 'PL', 'pointId' => 'KRA02APP'], $body['destination']);
        $this->assertSame(['countryCode' => 'PL', 'shippingMethod' => 'ANY_POINT'], $body['origin']);
        $this->assertSame(['firstName' => 'Jan', 'lastName' => 'Kowalski', 'email' => 'jan@example.com', 'phone' => '+48512345678'], $body['recipient']);
        $this->assertSame(['companyName' => 'Test Store', 'firstName' => 'Anna', 'lastName' => 'Nowak', 'email' => 'store@example.com', 'phone' => '+48747450466'], $body['sender']);
        $this->assertSame([
            'type' => 'STANDARD',
            'dimensions' => ['length' => 30, 'width' => 20, 'height' => 10, 'unit' => 'CM'],
            'weight' => ['amount' => 1.5, 'unit' => 'KG'],
        ], $body['parcels'][0]);
        $this->assertArrayNotHasKey('valueAddedServices', $body);
        $this->assertArrayNotHasKey('pickupPoint', $body);

        $this->assertSame('GET', $requests[2]->getMethod());
        $this->assertSame('https://stage-api.inpost-group.com/shipping/v2/organizations/org-1/shipments/600000658493991742009752/label', (string)$requests[2]->getUri());
        $this->assertSame('application/pdf+json;format=A6', $requests[2]->getHeaderLine('Accept'));

        $labels = $response->getLabels();
        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $labels);
        $this->assertSame('600000658493991742009752', $labels[0]->getTrackingNumber());
        $this->assertSame('600000658493991742009752', $labels[0]->getLabelId());
        $this->assertSame('JVBERi0xLjQKJeLjz9MKNCAwIG9iago=', $labels[0]->getLabelData());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
    }

    public function testPointIdWithoutACountryPrefixIsSentAsGiven(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'), ['pickupPoint' => 'KRA108']);

        $body = json_decode((string)$this->transport->requests()[1]->getBody(), true);
        $this->assertSame('KRA108', $body['destination']['pointId']);
    }

    public function testCourierLabelsSendTheAddressAndServices(): void
    {
        $carrier = $this->carrier(['sendingMethod' => InPost::SENDING_METHOD_ADDRESS]);
        $this->queueLabel();
        $this->queueLabel(false);

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'courier-express'), [
            'pickupPoint' => 'PL_KRA02APP',
        ]);

        $body = json_decode((string)$this->transport->requests()[1]->getBody(), true);

        // A pickup point is ignored for a courier service
        $this->assertSame([
            'countryCode' => 'PL',
            'street' => 'Floriańska',
            'houseNumber' => '12',
            'flatNumber' => '3',
            'city' => 'Kraków',
            'postalCode' => '31-019',
        ], $body['destination']);
        $this->assertSame([
            'countryCode' => 'PL',
            'street' => 'Pana Tadeusza',
            'houseNumber' => '4',
            'city' => 'Warszawa',
            'postalCode' => '00-001',
        ], $body['origin']);
        $this->assertSame([['id' => 'priority', 'value' => 'EXPRESS']], $body['valueAddedServices']);

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'courier-saturday'));
        $body = json_decode((string)$this->transport->requests()[3]->getBody(), true);

        $this->assertSame([['id' => 'saturdayDelivery', 'value' => true]], $body['valueAddedServices']);
    }

    public function testStreetNumbersAreSplit(): void
    {
        $carrier = $this->carrier(['sendingMethod' => InPost::SENDING_METHOD_ADDRESS]);
        $cases = [
            '10 Downing Street' => ['street' => 'Downing Street', 'houseNumber' => '10'],
            'Via Roma 12A' => ['street' => 'Via Roma', 'houseNumber' => '12A'],
            'Rynek Główny' => ['street' => 'Rynek Główny'],
        ];

        $first = true;

        foreach ($cases as $street1 => $expected) {
            $this->queueLabel($first);
            $first = false;

            $carrier->getLabels($this->shipment(['street1' => $street1, 'street2' => '']), $this->rate($carrier, 'courier'));
            $requests = $this->transport->requests();
            $body = json_decode((string)$requests[count($requests) - 2]->getBody(), true);

            $this->assertSame($expected, array_intersect_key($body['destination'], ['street' => true, 'houseNumber' => true, 'flatNumber' => true]), $street1);
        }
    }

    public function testCompanyOnlyContactIsSplitIntoNames(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $shipment = $this->shipment();
        $shipment->setFrom(new Address([
            'companyName' => 'Sklep Testowy', 'street1' => 'Pana Tadeusza 4', 'city' => 'Warszawa', 'postalCode' => '00-001',
            'countryCode' => 'PL', 'phone' => '+48747450466', 'email' => 'store@example.com',
        ]));

        $carrier->getLabels($shipment, $this->rate($carrier, 'courier'));

        $body = json_decode((string)$this->transport->requests()[1]->getBody(), true);
        $this->assertSame('Sklep', $body['sender']['firstName']);
        $this->assertSame('Testowy', $body['sender']['lastName']);
    }

    public function testEachPackageIsItsOwnShipment(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();
        $this->queueLabel(false);

        $shipment = $this->shipment([], [$this->package(), $this->package(400, 300, 200, 5000)]);
        $response = $carrier->getLabels($shipment, $this->rate($carrier, 'courier'));

        $this->assertCount(5, $this->transport->requests());
        $this->assertCount(2, $response->getLabels());
        $this->assertCount(2, $response->getResponse()['shipments']);

        $body = json_decode((string)$this->transport->requests()[3]->getBody(), true);
        $this->assertSame(['amount' => 5, 'unit' => 'KG'], $body['parcels'][0]['weight']);
        $this->assertSame(40, $body['parcels'][0]['dimensions']['length']);
    }

    public function testLabelFormatsChooseTheAcceptHeader(): void
    {
        $carrier = $this->carrier();
        $cases = [
            'application/pdf+json;format=A4' => ['format' => 'pdf', 'size' => 'a4'],
            'text/zpl+json;dpi=300' => ['format' => 'zpl', 'resolution' => 300],
            'text/zpl+json;dpi=203' => ['format' => 'zpl'],
            'text/epl2+json;dpi=203' => ['format' => 'epl2'],
            'application/pdf;format=A4' => ['format' => 'zpl', 'labelFormat' => 'application/pdf;format=A4'],
        ];

        $first = true;

        foreach ($cases as $accept => $options) {
            $this->queueLabel($first);
            $first = false;

            $carrier->getLabels($this->shipment(), $this->rate($carrier, 'courier'), $options);

            $this->assertSame($accept, $this->transport->lastRequest()->getHeaderLine('Accept'));
            $this->assertArrayNotHasKey('labelFormat', json_decode((string)$this->transport->requests()[count($this->transport->requests()) - 2]->getBody(), true));
        }
    }

    public function testRawLabelFormatsAreEncoded(): void
    {
        $carrier = $this->carrier();
        $this->queueToken();
        $this->transport->queueFixture('inpost/shipment-created.json', 201, ['Content-Type' => 'application/json']);
        $this->transport->queue(200, '%PDF-1.4', ['Content-Type' => 'application/pdf']);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'courier'), ['labelFormat' => 'application/pdf;format=A4']);

        $this->assertSame([], $response->getErrors());
        $this->assertSame(base64_encode('%PDF-1.4'), $response->getLabels()[0]->getLabelData());
        $this->assertSame('application/pdf', $response->getLabels()[0]->getLabelMime());
    }

    public function testZplLabelsHaveATextMimeType(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'courier'), ['format' => 'zpl']);

        $this->assertSame('text/zpl', $response->getLabels()[0]->getLabelMime());
    }

    public function testOptionsAreMergedIntoTheShipment(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'courier'), [
            'references' => ['custom' => ['orderId' => 'ORD-12345']],
            'valueAddedServices' => [['id' => 'additionalCover', 'value' => 100, 'currency' => 'PLN']],
        ]);

        $body = json_decode((string)$this->transport->requests()[1]->getBody(), true);
        $this->assertSame(['custom' => ['orderId' => 'ORD-12345']], $body['references']);
        $this->assertSame([['id' => 'additionalCover', 'value' => 100, 'currency' => 'PLN']], $body['valueAddedServices']);
    }

    public function testValueAddedServiceOptionsKeepExpressAndSaturdayDelivery(): void
    {
        foreach (['courier-express' => ['id' => 'priority', 'value' => 'EXPRESS'], 'courier-saturday' => ['id' => 'saturdayDelivery', 'value' => true]] as $serviceCode => $service) {
            $carrier = $this->carrier();
            $this->queueLabel();

            $carrier->getLabels($this->shipment(), $this->rate($carrier, $serviceCode), [
                'valueAddedServices' => [['id' => 'additionalCover', 'value' => 100, 'currency' => 'PLN'], ['id' => 'smsNotification', 'value' => true]],
            ]);

            $requests = $this->transport->requests();
            $body = json_decode((string)$requests[count($requests) - 2]->getBody(), true);

            $this->assertSame([
                $service,
                ['id' => 'additionalCover', 'value' => 100, 'currency' => 'PLN'],
                ['id' => 'smsNotification', 'value' => true],
            ], $body['valueAddedServices'], $serviceCode);
        }
    }

    public function testValidationErrorsNameTheFields(): void
    {
        $carrier = $this->carrier();
        $this->queueToken();
        $this->transport->queueFixture('inpost/shipment-validation-error.json', 400, ['Content-Type' => 'application/json']);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'courier'));
        $errors = $response->getErrors();

        $this->assertSame([], $response->getLabels());
        $this->assertContains('There are some validation errors.: shipment.recipient.firstName: required', $errors);
        $this->assertContains('There are some validation errors.: shipment.destination.pointId: invalid', $errors);
        $this->assertSame(400, $response->getFailures()[0]->getStatusCode());
        $this->assertCount(2, $this->transport->requests());
    }

    public function testForbiddenShipmentIsAnAuthenticationFailure(): void
    {
        $carrier = $this->carrier();
        $this->queueToken();
        $this->transport->queueFixture('inpost/shipment-forbidden.json', 403, ['Content-Type' => 'application/json']);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'courier'));

        $this->assertContains('Access forbidden for this token.', $response->getErrors());
        $this->assertContains(Failure::CATEGORY_AUTHENTICATION, array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures()));
    }

    public function testFailedLabelDownloadKeepsTheTrackingNumber(): void
    {
        $carrier = $this->carrier();
        $this->queueToken();
        $this->transport->queueFixture('inpost/shipment-created.json', 201, ['Content-Type' => 'application/json']);
        $this->transport->queueJson(['status' => 500, 'type' => 'InternalServerError', 'title' => 'Unexpected error occurred.'], 500);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'courier'));

        $this->assertSame([], $response->getLabels());
        $this->assertContains('Unexpected error occurred.', $response->getErrors());
        $this->assertSame('600000658493991742009752', $response->getFailures()[0]->getReference());
        $this->assertSame('600000658493991742009752', $response->getResponse()['shipments'][0]['trackingNumber']);
    }

    public function testRefusedTokenIsReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson(['error' => 'invalid_client', 'error_description' => 'Invalid client credentials'], 401);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'courier'));

        $this->assertSame(['InPost refused the access token request: Invalid client credentials'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
        $this->assertSame(401, $response->getFailures()[0]->getStatusCode());
        $this->assertCount(1, $this->transport->requests());
    }

    public function testProductionUsesTheProductionHost(): void
    {
        $carrier = $this->carrier(['isProduction' => true]);
        $this->queueLabel();

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'courier'));

        foreach ($this->transport->requests() as $request) {
            $this->assertSame('api.inpost-group.com', $request->getUri()->getHost());
        }
    }

    public function testTrackingIsParsed(): void
    {
        $carrier = $this->carrier();
        $this->queueToken();
        $this->transport->queueFixture('inpost/tracking.json', 200, ['Content-Type' => 'application/json']);

        $response = $carrier->getTrackingStatus(['600000658493991742009752', 'MD01234567890123', 'UNKNOWN123']);
        $request = $this->transport->lastRequest();

        $this->assertSame('api:tracking:read', Query::parse((string)$this->transport->requests()[0]->getBody())['scope']);
        $this->assertSame('/tracking/v1/parcels', $request->getUri()->getPath());
        $this->assertSame('trackingNumbers=600000658493991742009752&trackingNumbers=MD01234567890123&trackingNumbers=UNKNOWN123', $request->getUri()->getQuery());
        $this->assertSame('V1', $request->getHeaderLine('x-inpost-event-version'));

        $tracking = $response->getTracking();
        $this->assertSame([], $response->getErrors());
        $this->assertCount(3, $tracking);

        // The delay notice is newest, but doesn't change where the parcel is
        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $tracking[0]->getStatus());
        $this->assertSame('Ready to collect at the locker', $tracking[0]->getStatusDetail());

        $details = $tracking[0]->getDetails();
        $this->assertSame(['INF.9001', 'LMD.1005', 'MMD.1001', 'CRE.1001'], array_map(fn($detail) => $detail->getStatusDetail(), $details));
        $this->assertSame('Delay in delivery', $details[0]->getDescription());
        $this->assertSame('Przy sklepie, Kraków, PL', $details[1]->getLocation());
        $this->assertSame('2026-12-03T08:05:10+01:00', $details[1]->getDate()->format('c'));

        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[1]->getStatus());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[2]->getStatus());
    }

    public function testTrackingIsRequestedTenNumbersAtATime(): void
    {
        $carrier = $this->carrier();
        $this->queueToken();
        $this->transport->queueJson(['parcels' => []]);
        $this->transport->queueJson(['parcels' => []]);

        $numbers = array_map(fn($index) => 'NUM' . $index, range(1, 11));
        $response = $carrier->getTrackingStatus($numbers);
        $requests = $this->transport->requests();

        $this->assertCount(3, $requests);
        $this->assertCount(10, Query::parse($requests[1]->getUri()->getQuery())['trackingNumbers']);
        $this->assertSame('trackingNumbers=NUM11', $requests[2]->getUri()->getQuery());
        $this->assertCount(11, $response->getTracking());
    }

    public function testTrackingAcceptsTheDocumentedListShape(): void
    {
        $carrier = $this->carrier();
        $this->queueToken();
        $data = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/inpost/tracking.json'), true);
        $this->transport->queueJson([$data]);

        $tracking = $carrier->getTrackingStatus(['MD01234567890123'])->getTracking();

        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
    }

    public function testTrackingErrorsAreReported(): void
    {
        $carrier = $this->carrier();
        $this->queueToken();
        $this->transport->queueFixture('inpost/tracking-invalid-token.json', 401, ['Content-Type' => 'application/problem+json']);

        $response = $carrier->getTrackingStatus(['600000658493991742009752']);

        $this->assertContains('Invalid Token: Jwt expired at 2026-08-19T09:11:38Z', $response->getErrors());
        $this->assertSame('600000658493991742009752', $response->getFailures()[0]->getReference());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $response->getTracking()[0]->getStatus());
    }

    public function testPickupPointsAreLookedUp(): void
    {
        $carrier = $this->carrier();
        $this->queueToken();
        $this->transport->queueFixture('inpost/points-search.json', 200, ['Content-Type' => 'application/json']);

        $response = $carrier->getPickupPoints(new Address(['postalCode' => '30-727', 'countryCode' => 'PL']), [
            'limit' => 5,
            'type' => 'apm',
            'maxDistance' => 3000,
            'language' => 'en-GB',
        ]);
        $request = $this->transport->lastRequest();

        $this->assertSame('api:points:read', Query::parse((string)$this->transport->requests()[0]->getBody())['scope']);
        $this->assertSame('/location/v1/points/search-by-location', $request->getUri()->getPath());
        $this->assertSame([
            'address.country' => 'PL',
            'capabilities' => 'PARCEL_COLLECT',
            'perPage' => '5',
            'relativePostCode' => '30-727',
            'type' => 'APM',
            'maxDistance' => '3000',
        ], Query::parse($request->getUri()->getQuery()));
        $this->assertSame('en-GB', $request->getHeaderLine('Accept-Language'));

        $points = $response->getPickupPoints();
        $this->assertSame([], $response->getErrors());
        $this->assertCount(2, $points);

        $this->assertSame('PL_KRA02APP', $points[0]->getId());
        $this->assertSame('Paczkomat KRA02APP', $points[0]->getName());
        $this->assertSame(PickupPoint::TYPE_LOCKER, $points[0]->getType());
        $this->assertSame('Pana Tadeusza 4', $points[0]->getAddress()->getStreet1());
        $this->assertSame('30-727', $points[0]->getAddress()->getPostalCode());
        $this->assertSame(50.0614, $points[0]->getLatitude());
        $this->assertSame(412, $points[0]->getDistance());
        $this->assertCount(7, $points[0]->getOpeningHours());
        $this->assertSame(['day' => 7, 'open' => '00:00', 'close' => '24:00'], $points[0]->getOpeningHours()[6]);

        $this->assertSame(PickupPoint::TYPE_SHOP, $points[1]->getType());
        $this->assertSame([
            ['day' => 1, 'open' => '08:00', 'close' => '13:00'],
            ['day' => 1, 'open' => '14:00', 'close' => '20:00'],
            ['day' => 6, 'open' => '09:00', 'close' => '14:00'],
        ], $points[1]->getOpeningHours());
    }

    public function testPickupPointsCanBeSearchedByCoordinates(): void
    {
        $carrier = $this->carrier();
        $this->queueToken();
        $this->transport->queueJson(['items' => []]);

        $carrier->getPickupPoints(new Address(['postalCode' => '30-727', 'countryCode' => 'PL']), ['latitude' => 50.061, 'longitude' => 19.938]);
        $query = Query::parse($this->transport->lastRequest()->getUri()->getQuery());

        $this->assertSame('50.061,19.938', $query['relativePoint']);
        $this->assertArrayNotHasKey('relativePostCode', $query);
        $this->assertSame('10', $query['perPage']);
    }

    public function testTrackingUrl(): void
    {
        $this->assertSame('https://inpost.pl/en/find-parcel?number=600000658493991742009752', InPost::getTrackingUrl('600000658493991742009752'));
    }

    private function carrier(array $settings = []): InPost
    {
        // Access tokens are cached per client ID and scope, so each test uses its own client ID
        return new InPost(array_merge([
            'clientId' => uniqid('inpost-test-', true),
            'clientSecret' => 'secret',
            'organizationId' => 'org-1',
            'httpHandler' => $this->transport->handler(),
        ], $settings));
    }

    private function queueToken(): void
    {
        $this->transport->queueJson(['access_token' => 'token', 'token_type' => 'Bearer', 'expires_in' => 599]);
    }

    private function queueLabel(bool $withToken = true): void
    {
        if ($withToken) {
            $this->queueToken();
        }

        $this->transport->queueFixture('inpost/shipment-created.json', 201, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('inpost/label-pdf.json', 200, ['Content-Type' => 'application/json']);
    }

    private function rate(InPost $carrier, string $serviceCode): Rate
    {
        return new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]);
    }

    private function package(int $length = 300, int $width = 200, int $height = 100, int $weight = 1500): Package
    {
        return new Package([
            'length' => (string)$length, 'width' => (string)$width, 'height' => (string)$height, 'weight' => (string)$weight,
            'price' => '100', 'dimensionUnit' => 'mm', 'weightUnit' => 'g',
        ]);
    }

    private function shipment(array $to = [], ?array $packages = null): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'firstName' => 'Anna', 'lastName' => 'Nowak', 'companyName' => 'Test Store', 'street1' => 'Pana Tadeusza 4',
                'city' => 'Warszawa', 'postalCode' => '00-001', 'countryCode' => 'PL', 'phone' => '+48747450466',
                'email' => 'store@example.com',
            ]),
            'to' => new Address(array_merge([
                'firstName' => 'Jan', 'lastName' => 'Kowalski', 'street1' => 'Floriańska 12', 'street2' => '3',
                'city' => 'Kraków', 'postalCode' => '31-019', 'countryCode' => 'PL', 'phone' => '+48512345678',
                'email' => 'jan@example.com',
            ], $to)),
            'packages' => $packages ?? [$this->package()],
        ]);
    }
}
