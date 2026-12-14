<?php
namespace verbb\shippy\tests\Unit;

use GuzzleHttp\Psr7\Query;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use verbb\shippy\carriers\DHLParcelBenelux;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Label;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class DHLParcelBeneluxTest extends TestCase
{
    private const PDF = "%PDF-1.4\n% test label\n%%EOF";

    private FakeTransport $transport;
    private string $userId;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();

        // Tokens are cached for the user, so each test has its own
        $this->userId = 'user-' . bin2hex(random_bytes(6));
    }

    public function testRatesNeedAPriceTable(): void
    {
        $carrier = $this->carrier();

        $this->assertFalse($carrier->canFetchRates());

        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testRatesComeFromThePriceTableInEuros(): void
    {
        $carrier = $this->carrier([
            'priceTable' => [
                'rows' => [
                    ['service' => 'door', 'countries' => 'domestic', 'maxWeight' => 10, 'price' => 6.95],
                    ['service' => 'mailbox', 'countries' => 'domestic', 'maxWeight' => 1, 'price' => 4.25],
                    ['service' => 'servicepoint', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 5.45],
                    ['service' => 'door', 'countries' => 'BE LU', 'maxWeight' => 10, 'price' => 9.95],
                    ['service' => 'UNKNOWN', 'countries' => 'domestic', 'maxWeight' => 5, 'price' => 1.00],
                ],
            ],
        ]);

        $this->assertTrue($carrier->canFetchRates());

        $rates = $carrier->getRates($this->shipment())->getRates();
        $services = array_map(fn($rate) => $rate->getServiceCode(), $rates);

        // The 1.5 kg package is too heavy for the mailbox, and rows for services DHL doesn't offer are ignored
        $this->assertSame(['door', 'servicepoint'], $services);
        $this->assertSame('EUR', $rates[0]->getCurrency());
        $this->assertEquals(6.95, $rates[0]->getRate());
    }

    public function testCapabilitiesFollowTheCredentials(): void
    {
        $carrier = new DHLParcelBenelux();

        // Tracking and the ServicePoint finder are public
        $this->assertFalse($carrier->canCreateLabels());
        $this->assertTrue($carrier->canFetchTrackingStatus());
        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertSame([], $carrier->getAvailableLabelFormats());

        $carrier = $this->carrier();

        $this->assertTrue($carrier->canCreateLabels());
        $this->assertSame([Label::FORMAT_PDF, Label::FORMAT_ZPL], $carrier->getAvailableLabelFormats());
        $this->assertSame(['servicepoint'], DHLParcelBenelux::getPickupPointServiceCodes());
        $this->assertSame(array_keys(DHLParcelBenelux::SERVICE_OPTIONS), array_keys(DHLParcelBenelux::getServiceCodes()));
        $this->assertSame('https://www.dhlparcel.nl/nl/volg-uw-zending-0?tt=JVGL06213497000116381240', DHLParcelBenelux::getTrackingUrl('JVGL06213497000116381240'));
    }

    public function testLabelsFetchATokenThenBookAndDownloadEachShipment(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'door'), ['orderReference' => 'Order 1001']);
        [$auth, $create, $download] = $this->transport->requests();

        $this->assertSame([], $response->getErrors());
        $this->assertSame('POST', $auth->getMethod());
        $this->assertSame('https://api-gw-accept.dhlparcel.nl/authenticate/api-key', (string)$auth->getUri());
        $this->assertSame(['userId' => $this->userId, 'key' => 'test-key'], $this->body($auth));

        $this->assertSame('https://api-gw-accept.dhlparcel.nl/shipments', (string)$create->getUri());
        $this->assertSame('Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ0ZXN0In0.c2lnbmF0dXJl', $create->getHeaderLine('Authorization'));

        $payload = $this->body($create);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $payload['shipmentId']);
        $this->assertSame('Order 1001', $payload['orderReference']);
        $this->assertSame('01234567', $payload['accountId']);
        $this->assertSame([['key' => 'DOOR']], $payload['options']);
        $this->assertFalse($payload['returnLabel']);
        $this->assertSame([['parcelType' => 'SMALL', 'quantity' => 1, 'weight' => 1.5, 'dimensions' => ['length' => 30, 'width' => 20, 'height' => 10]]], $payload['pieces']);
        $this->assertSame([
            'name' => ['firstName' => 'Jan', 'lastName' => 'de Vries'],
            'address' => ['countryCode' => 'NL', 'postalCode' => '2521CA', 'city' => 'Den Haag', 'street' => 'Waldorpstraat', 'number' => '3', 'addition' => 'bis', 'isBusiness' => false],
            'email' => 'jan@example.com',
            'phoneNumber' => '06 1234 5678',
        ], $payload['receiver']);
        $this->assertSame(['countryCode' => 'NL', 'postalCode' => '3542AD', 'city' => 'Utrecht', 'street' => 'Reactorweg', 'number' => '25', 'addition' => 'A', 'isBusiness' => true], $payload['shipper']['address']);
        $this->assertSame('Test Store', $payload['shipper']['name']['companyName']);

        $this->assertSame('GET', $download->getMethod());
        $this->assertSame('https://api-gw-accept.dhlparcel.nl/labels/061091e9-f6cf-453e-951d-5a276303d060', (string)$download->getUri());
        $this->assertSame('application/pdf', $download->getHeaderLine('Accept'));

        $label = $response->getLabels()[0];

        $this->assertSame('JVGL06213497000116381240', $label->getTrackingNumber());
        $this->assertSame('061091e9-f6cf-453e-951d-5a276303d060', $label->getLabelId());
        $this->assertSame(base64_encode(self::PDF), $label->getLabelData());
        $this->assertSame('application/pdf', $label->getLabelMime());
    }

    public function testTheTokenIsReusedUntilItExpires(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();
        $this->transport->queueFixture('dhl-parcel-benelux/shipment-created.json', 201);
        $this->transport->queue(200, self::PDF, ['Content-Type' => 'application/pdf']);

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'door'));
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'door'));

        $paths = array_map(fn(RequestInterface $request) => $request->getUri()->getPath(), $this->transport->requests());

        $this->assertSame(['/authenticate/api-key', '/shipments', '/labels/061091e9-f6cf-453e-951d-5a276303d060', '/shipments', '/labels/061091e9-f6cf-453e-951d-5a276303d060'], $paths);
    }

    public function testEachPackageIsItsOwnShipment(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();
        $this->transport->queueFixture('dhl-parcel-benelux/shipment-created.json', 201);
        $this->transport->queue(200, self::PDF, ['Content-Type' => 'application/pdf']);

        $response = $carrier->getLabels($this->shipment([
            new Package(['weight' => '12', 'weightUnit' => 'kg']),
            new Package(['weight' => '25000', 'weightUnit' => 'g']),
        ]), $this->rate($carrier, 'door'));

        $requests = $this->transport->requests();

        $this->assertCount(2, $response->getLabels());
        $this->assertSame([['parcelType' => 'SMALL_MEDIUM', 'quantity' => 1, 'weight' => 12]], $this->body($requests[1])['pieces']);
        $this->assertSame([['parcelType' => 'MEDIUM', 'quantity' => 1, 'weight' => 25]], $this->body($requests[3])['pieces']);
        $this->assertNotSame($this->body($requests[1])['shipmentId'], $this->body($requests[3])['shipmentId']);
    }

    public function testTheParcelTypeHoldsThePackagesSize(): void
    {
        $packages = [
            // Light but long, which SMALL's 80 x 60 x 50 cm can't hold
            [new Package(['weight' => '5', 'length' => '40', 'width' => '120', 'height' => '30', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']), 'MEDIUM', ['length' => 120, 'width' => 40, 'height' => 30]],
            [new Package(['weight' => '5', 'length' => '30', 'width' => '70', 'height' => '20', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']), 'SMALL', ['length' => 70, 'width' => 30, 'height' => 20]],
            [new Package(['weight' => '15', 'length' => '50', 'width' => '40', 'height' => '30', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']), 'SMALL_MEDIUM', ['length' => 50, 'width' => 40, 'height' => 30]],
        ];

        foreach ($packages as [$package, $parcelType, $dimensions]) {
            // Tokens are cached per user, so each label logs in with its own
            $carrier = $this->carrier(['userId' => uniqid('dhl-test-', true)]);
            $this->queueLabel();

            $carrier->getLabels($this->shipment([$package]), $this->rate($carrier, 'door'));

            $piece = $this->body($this->transport->requests()[count($this->transport->requests()) - 2])['pieces'][0];

            $this->assertSame($parcelType, $piece['parcelType']);
            $this->assertEquals($dimensions, $piece['dimensions']);
        }
    }

    public function testServicePointLabelsNeedThePoint(): void
    {
        $carrier = $this->carrier();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'servicepoint'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testServicePointLabelsSendThePoint(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $response = $carrier->getLabels($this->shipment([], ['companyName' => 'De Vries BV']), $this->rate($carrier, 'servicepoint'), [
            'pickupPoint' => new PickupPoint(['id' => '8004-NL-272403']),
        ]);

        $payload = $this->body($this->transport->requests()[1]);

        $this->assertCount(1, $response->getLabels());
        $this->assertSame([['key' => 'PS', 'input' => '8004-NL-272403']], $payload['options']);
        $this->assertArrayNotHasKey('pickupPoint', $payload);

        // A ServicePoint delivery is to a consumer, even with a company name
        $this->assertFalse($payload['receiver']['address']['isBusiness']);
        $this->assertSame('Waldorpstraat', $payload['receiver']['address']['street']);
    }

    public function testMailboxParcelsAndOtherOptions(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel(self::PDF, 'application/zpl');

        $response = $carrier->getLabels($this->shipment([new Package(['weight' => '0.4', 'weightUnit' => 'kg'])]), $this->rate($carrier, 'mailbox'), [
            'format' => 'zpl',
            'shipmentOptions' => ['ref', ['key' => 'REFERENCE', 'input' => 'Order 1001'], ['key' => 'bp']],
        ]);

        [, $create, $download] = $this->transport->requests();
        $payload = $this->body($create);

        $this->assertSame([['key' => 'BP'], ['key' => 'REF'], ['key' => 'REFERENCE', 'input' => 'Order 1001']], $payload['options']);
        $this->assertSame('XSMALL', $payload['pieces'][0]['parcelType']);
        $this->assertSame('application/zpl', $download->getHeaderLine('Accept'));
        $this->assertSame('application/zpl', $response->getLabels()[0]->getLabelMime());
    }

    public function testServicesBookTheirOptions(): void
    {
        foreach (['evening' => 'EVE', 'saturday' => 'S', 'express' => 'EXP'] as $serviceCode => $option) {
            $transport = new FakeTransport();
            $carrier = $this->carrier(['userId' => "{$this->userId}-{$serviceCode}", 'httpHandler' => $transport->handler()]);
            $transport->queueFixture('dhl-parcel-benelux/token.json');
            $transport->queueFixture('dhl-parcel-benelux/shipment-created.json', 201);
            $transport->queue(200, self::PDF, ['Content-Type' => 'application/pdf']);

            $carrier->getLabels($this->shipment(), $this->rate($carrier, $serviceCode), ['parcelType' => 'MEDIUM']);

            $payload = $this->body($transport->requests()[1]);

            $this->assertSame([['key' => 'DOOR'], ['key' => $option]], $payload['options'], $serviceCode);
            $this->assertSame('MEDIUM', $payload['pieces'][0]['parcelType'], $serviceCode);
        }
    }

    public function testUnknownServicesAreAConfigurationFailure(): void
    {
        $carrier = $this->carrier();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pallet'));

        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testARefusedApiKeyIsAnAuthenticationFailure(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson(['message' => 'Invalid key'], 401);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'door'));
        $failure = $response->getFailures()[0];

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $failure->getCategory());
        $this->assertSame(401, $failure->getStatusCode());
        $this->assertSame(['DHL Parcel Benelux refused the API key: Invalid key'], $response->getErrors());
        $this->assertCount(1, $this->transport->requests());
    }

    public function testShipmentErrorsAreReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('dhl-parcel-benelux/token.json');
        $this->transport->queueFixture('dhl-parcel-benelux/shipment-bad-request.json', 400);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'door'));

        $this->assertSame([], $response->getLabels());
        $this->assertContains('receiver.address.postalCode: Invalid postal code for country NL', $response->getErrors());
        $this->assertSame(400, $response->getFailures()[0]->getStatusCode());
        $this->assertCount(2, $this->transport->requests());
    }

    public function testAFailedDownloadKeepsTheTrackingNumber(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('dhl-parcel-benelux/token.json');
        $this->transport->queueFixture('dhl-parcel-benelux/shipment-created.json', 201);
        $this->transport->queue(404, '');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'door'));
        $failure = $response->getFailures()[0];

        $this->assertSame([], $response->getLabels());
        $this->assertSame(404, $failure->getStatusCode());
        $this->assertSame('JVGL06213497000116381240', $failure->getReference());
        $this->assertSame('JVGL06213497000116381240', $response->getResponse()['shipments'][0]['shipmentTrackerCode']);
    }

    public function testProductionUsesTheProductionHost(): void
    {
        $carrier = $this->carrier(['isProduction' => true]);
        $this->queueLabel();

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'door'));

        foreach ($this->transport->requests() as $request) {
            $this->assertSame('api-gw.dhlparcel.nl', $request->getUri()->getHost());
        }
    }

    public function testTrackingNeedsNoCredentials(): void
    {
        $carrier = new DHLParcelBenelux(['httpHandler' => $this->transport->handler()]);
        $this->transport->queueFixture('dhl-parcel-benelux/track-trace.json');

        $response = $carrier->getTrackingStatus(['JVGL06213497000116381240', '3SDFC0123456789+3542AD', 'JVGL0000000000'], ['postalCode' => '3542 ad']);
        $request = $this->transport->lastRequest();
        $tracking = $response->getTracking();

        $this->assertSame('https://api-gw-accept.dhlparcel.nl/track-trace', (string)$request->getUri()->withQuery(''));
        $this->assertSame(['key' => 'JVGL06213497000116381240+3542AD,3SDFC0123456789+3542AD,JVGL0000000000+3542AD'], Query::parse($request->getUri()->getQuery()));
        $this->assertFalse($request->hasHeader('Authorization'));
        $this->assertSame([], $response->getErrors());

        $this->assertSame('JVGL06213497000116381240', $tracking[0]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking[0]->getStatus());
        $this->assertSame('DELIVERY_PLANNED_IN_ROUTE', $tracking[0]->getStatusDetail());
        $this->assertSame('2026-12-10T14:00:00+01:00', $tracking[0]->getEstimatedDelivery()->format('c'));
        $this->assertSame('1.5', $tracking[0]->getWeight());
        $this->assertSame('kg', $tracking[0]->getWeightUnit());

        // Leg events are left out, and the newest event is first
        $details = $tracking[0]->getDetails();

        $this->assertCount(3, $details);
        $this->assertSame('Delivery planned in route', $details[0]->getDescription());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $details[2]->getStatus());
        $this->assertSame('2026-12-09T08:12:05+00:00', $details[2]->getDate()->format('c'));

        $this->assertSame('3SDFC0123456789', $tracking[1]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[1]->getStatus());
        $this->assertSame('J. de Vries', $tracking[1]->getSignedBy());
        $this->assertSame('Utrecht', $tracking[1]->getDetails()[0]->getLocation());

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[2]->getStatus());
    }

    public function testTrackingErrorsAreReportedForEachNumber(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson(['message' => 'Something went wrong'], 500);

        $response = $carrier->getTrackingStatus(['JVGL06213497000116381240', '3SDFC0123456789']);

        $this->assertContains('Something went wrong', $response->getErrors());

        foreach ($response->getTracking() as $tracking) {
            $this->assertSame(Tracking::STATUS_ERROR, $tracking->getStatus());
        }
    }

    public function testAnUnknownTrackingNumberIsNotFound(): void
    {
        $carrier = $this->carrier();
        $this->transport->queue(404, 'No parcel found for the given key(s)', ['Content-Type' => 'text/plain']);

        $response = $carrier->getTrackingStatus(['JVGL0000000000']);

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $response->getTracking()[0]->getStatus());
        $this->assertSame([], $response->getTracking()[0]->getErrors());
        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $this->transport->requests());
    }

    public function testAnUnknownTrackingNumberDoesNotHideTheOthers(): void
    {
        $carrier = $this->carrier();
        $this->transport->queue(404, 'No parcel found for the given key(s)');
        $this->transport->queueFixture('dhl-parcel-benelux/track-trace.json');
        $this->transport->queue(404, 'No parcel found for the given key(s)');
        $this->transport->queueJson(['message' => 'Something went wrong'], 500);

        $response = $carrier->getTrackingStatus(['JVGL06213497000116381240', 'JVGL0000000000', '3SABC0000000'], ['postalCode' => '3542AD']);
        $requests = $this->transport->requests();

        $this->assertCount(4, $requests);
        $this->assertSame(['key' => 'JVGL06213497000116381240+3542AD'], Query::parse($requests[1]->getUri()->getQuery()));
        $this->assertSame(['key' => 'JVGL0000000000+3542AD'], Query::parse($requests[2]->getUri()->getQuery()));
        $this->assertSame([
            Tracking::STATUS_OUT_FOR_DELIVERY,
            Tracking::STATUS_NOT_FOUND,
            Tracking::STATUS_ERROR,
        ], array_map(fn(Tracking $tracking) => $tracking->getStatus(), $response->getTracking()));
        $this->assertContains('Something went wrong', $response->getErrors());
        $this->assertNotContains('No parcel found for the given key(s)', $response->getErrors());
    }

    public function testPickupPointsNeedNoCredentials(): void
    {
        $carrier = new DHLParcelBenelux(['httpHandler' => $this->transport->handler()]);
        $this->transport->queueFixture('dhl-parcel-benelux/parcel-shop-locations.json');

        $response = $carrier->getPickupPoints(new Address(['street1' => 'Reactorweg 25', 'city' => 'Utrecht', 'postalCode' => '3542 ad', 'countryCode' => 'nl']));
        $request = $this->transport->lastRequest();
        $points = $response->getPickupPoints();

        $this->assertSame('https://api-gw-accept.dhlparcel.nl/parcel-shop-locations/NL', (string)$request->getUri()->withQuery(''));
        $this->assertSame([
            'postalCode' => '3542AD',
            'city' => 'Utrecht',
            'street' => 'Reactorweg',
            'houseNumber' => '25',
            'limit' => '10',
            'serviceType' => 'parcel-last-mile',
        ], Query::parse($request->getUri()->getQuery()));
        $this->assertFalse($request->hasHeader('Authorization'));
        $this->assertSame([], $response->getErrors());
        $this->assertCount(2, $points);

        $this->assertSame('8004-NL-272403', $points[0]->getId());
        $this->assertSame('Primera Utrecht', $points[0]->getName());
        $this->assertSame(PickupPoint::TYPE_SHOP, $points[0]->getType());
        $this->assertSame('Reactorweg 47 B', $points[0]->getAddress()->getStreet1());
        $this->assertSame('3542AD', $points[0]->getAddress()->getPostalCode());
        $this->assertSame(284, $points[0]->getDistance());
        $this->assertEquals(52.104301, $points[0]->getLatitude());
        $this->assertSame([
            ['day' => 1, 'open' => '09:00', 'close' => '12:30'],
            ['day' => 1, 'open' => '13:30', 'close' => '18:00'],
            ['day' => 6, 'open' => '09:00', 'close' => '17:00'],
        ], $points[0]->getOpeningHours());

        $this->assertSame(PickupPoint::TYPE_LOCKER, $points[1]->getType());
    }

    public function testPickupPointsAroundCoordinates(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('dhl-parcel-benelux/parcel-shop-locations.json');

        $carrier->getPickupPoints(new Address(['countryCode' => 'BE']), ['latitude' => 50.8466, 'longitude' => 4.3528, 'radius' => 2000, 'limit' => 80, 'lockers' => false, 'serviceType' => null]);

        $this->assertSame([
            'latitude' => '50.8466',
            'longitude' => '4.3528',
            'radius' => '2000',
            'limit' => '50',
            'isLocker' => 'false',
        ], Query::parse($this->transport->lastRequest()->getUri()->getQuery()));
        $this->assertStringEndsWith('/parcel-shop-locations/BE', $this->transport->lastRequest()->getUri()->getPath());
    }

    public function testPlainTextErrorsAreReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queue(400, 'Unsupported country code: XX', ['Content-Type' => 'text/plain']);

        $response = $carrier->getPickupPoints(new Address(['postalCode' => '1000', 'countryCode' => 'XX']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertContains('Unsupported country code: XX', $response->getErrors());
        $this->assertSame(400, $response->getFailures()[0]->getStatusCode());
    }

    private function queueLabel(string $content = self::PDF, string $contentType = 'application/pdf'): void
    {
        $this->transport->queueFixture('dhl-parcel-benelux/token.json', 200, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('dhl-parcel-benelux/shipment-created.json', 201, ['Content-Type' => 'application/json']);
        $this->transport->queue(200, $content, ['Content-Type' => $contentType]);
    }

    private function body(RequestInterface $request): array
    {
        return json_decode((string)$request->getBody(), true);
    }

    private function carrier(array $config = []): DHLParcelBenelux
    {
        return new DHLParcelBenelux(array_merge([
            'userId' => $this->userId,
            'apiKey' => 'test-key',
            'accountId' => '01234567',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function rate(DHLParcelBenelux $carrier, string $serviceCode): Rate
    {
        return new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]);
    }

    private function shipment(array $packages = [], array $to = []): Shipment
    {
        return new Shipment([
            'from' => new Address(['companyName' => 'Test Store', 'firstName' => 'Anna', 'lastName' => 'Jansen', 'email' => 'store@example.com', 'phone' => '+31 30 123 4567', 'street1' => 'Reactorweg 25 A', 'city' => 'Utrecht', 'postalCode' => '3542 AD', 'countryCode' => 'NL']),
            'to' => new Address(array_merge(['firstName' => 'Jan', 'lastName' => 'de Vries', 'email' => 'jan@example.com', 'phone' => '06 1234 5678', 'street1' => 'Waldorpstraat 3 bis', 'city' => 'Den Haag', 'postalCode' => '2521 CA', 'countryCode' => 'NL'], $to)),
            'packages' => $packages ?: [
                new Package(['weight' => '1.5', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
