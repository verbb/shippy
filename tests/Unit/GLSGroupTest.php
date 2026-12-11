<?php
namespace verbb\shippy\tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\GLSGroup;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class GLSGroupTest extends TestCase
{
    // Tokens are cached per client, so each carrier gets its own client ID unless a test asks for one
    private static int $clientCount = 0;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testCapabilities(): void
    {
        $carrier = $this->carrier();

        $this->assertTrue(GLSGroup::supportsPickupPoints());
        $this->assertSame(['SHOP_DELIVERY'], GLSGroup::getPickupPointServiceCodes());
        $this->assertTrue($carrier->isPickupPointService('SHOP_DELIVERY'));
        $this->assertFalse($carrier->isPickupPointService('PARCEL'));
        $this->assertSame(['pdf', 'png', 'zpl'], $carrier->getAvailableLabelFormats());
        $this->assertTrue($carrier->canCreateLabels());
        $this->assertTrue($carrier->canFetchTrackingStatus());
        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertSame(array_keys(GLSGroup::SERVICES), array_keys(GLSGroup::getServiceCodes()));

        // Rates need a price table
        $this->assertFalse($carrier->canFetchRates());
        $this->assertTrue($this->carrier(['priceTable' => ['rows' => [['service' => 'PARCEL', 'countries' => 'domestic', 'maxWeight' => 40, 'price' => 5]]]])->canFetchRates());

        // Labels need the Contact ID too
        $this->assertFalse($this->carrier(['contactId' => null])->canCreateLabels());
        $this->assertTrue($this->carrier(['contactId' => null])->canFetchTrackingStatus());

        $carrier = $this->carrier(['clientSecret' => null]);
        $this->assertFalse($carrier->canCreateLabels());
        $this->assertFalse($carrier->canFetchTrackingStatus());
        $this->assertFalse($carrier->canFetchPickupPoints());

        // A web backend needs its username and password instead
        $this->assertFalse($this->carrier(['apiUrl' => 'https://shipit.example.test'])->canFetchTrackingStatus());
        $this->assertTrue($this->carrier(['clientId' => null, 'clientSecret' => null, 'apiUrl' => 'https://shipit.example.test', 'username' => 'rest-user', 'password' => 'secret'])->canCreateLabels());

        $this->assertSame('https://gls-group.com/GROUP/en/parcel-tracking?match=500170625021', GLSGroup::getTrackingUrl('500170625021'));
    }

    public function testRatesWithoutAPriceTableAreAConfigurationFailure(): void
    {
        $response = $this->carrier()->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(['GLS Group has no public prices, so it needs a price table for rates.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testRatesComeFromThePriceTableInEuros(): void
    {
        $carrier = $this->carrier(['priceTable' => ['rows' => [
            ['service' => 'PARCEL', 'countries' => 'DE', 'maxWeight' => 40, 'price' => 4.95],
            ['service' => 'SHOP_DELIVERY', 'countries' => 'DE', 'maxWeight' => 20, 'price' => 3.90],
            ['service' => 'FREIGHT', 'countries' => 'DE', 'maxWeight' => 40, 'price' => 30],
        ]]]);

        $rates = $carrier->getRates($this->shipment())->getRates();

        // Freight isn't a service Shippy books, so its row is ignored
        $this->assertSame(['PARCEL', 'SHOP_DELIVERY'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertSame('EUR', $rates[0]->getCurrency());
        $this->assertSame(9.9, (float)$rates[0]->getRate());
        $this->assertSame('GLS ShopDelivery', $rates[1]->getServiceName());
    }

    public function testLabelsFetchATokenAndCreateOneShipment(): void
    {
        $carrier = $this->carrier(['clientId' => 'labels-client']);

        $this->transport->queueFixture('gls-group/token.json', 200, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('gls-group/shipment-created.json', 200, ['Content-Type' => 'application/glsVersion1+json; charset=utf-8']);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'PARCEL'));

        [$tokenRequest, $shipmentRequest] = $this->transport->requests();

        // The token is an OAuth2 client credentials grant, with the client in a Basic header
        $this->assertSame('POST', $tokenRequest->getMethod());
        $this->assertSame('https://api-sandbox.gls-group.net/oauth2/v2/token', (string)$tokenRequest->getUri());
        $this->assertSame('Basic ' . base64_encode('labels-client:client-secret'), $tokenRequest->getHeaderLine('Authorization'));
        parse_str((string)$tokenRequest->getBody(), $form);
        $this->assertSame(['grant_type' => 'client_credentials'], $form);

        $this->assertSame('POST', $shipmentRequest->getMethod());
        $this->assertSame('https://api-sandbox.gls-group.net/shipit-farm/v1/backend/rs/shipments', (string)$shipmentRequest->getUri());
        $this->assertSame('Bearer test-access-token', $shipmentRequest->getHeaderLine('Authorization'));
        $this->assertSame('application/glsVersion1+json', $shipmentRequest->getHeaderLine('Content-Type'));
        $this->assertSame('application/glsVersion1+json, application/json', $shipmentRequest->getHeaderLine('Accept'));

        $payload = $this->payload($shipmentRequest);

        $this->assertSame([
            'Shipment' => [
                'Middleware' => 'Shippy',
                'Product' => 'PARCEL',
                'Consignee' => [
                    'Address' => [
                        'Name1' => 'Erika Mustermann',
                        'Name2' => 'Muster GmbH',
                        'Name3' => 'Hinterhaus',
                        'CountryCode' => 'DE',
                        'ZIPCode' => '10117',
                        'City' => 'Berlin',
                        'Street' => 'Pariser Platz 1',
                        'eMail' => 'erika@example.com',
                        'FixedLinePhonenumber' => '030 1234567',
                        'MobilePhoneNumber' => '030 1234567',
                    ],
                    'Category' => 'BUSINESS',
                ],
                'Shipper' => [
                    'ContactID' => '276a1b2c3d',
                ],
                'ShipmentUnit' => [
                    ['ShipmentUnitReference' => ['ORDER-1001-1'], 'Weight' => 2.5, 'Note1' => 'Books'],
                    ['Weight' => 0.1],
                ],
            ],
            'PrintingOptions' => [
                'ReturnLabels' => [
                    'TemplateSet' => 'NONE',
                    'LabelFormat' => 'PDF',
                ],
            ],
        ], $payload);

        // A label for each parcel, as ShipIT returns a document for each
        $labels = $response->getLabels();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(2, $labels);
        $this->assertSame('500170625021', $labels[0]->getTrackingNumber());
        $this->assertSame('ZX7KQ2M4', $labels[0]->getLabelId());
        $this->assertSame('%PDF-1.4 GLS label 1', base64_decode($labels[0]->getLabelData()));
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
        $this->assertSame('500170625038', $labels[1]->getTrackingNumber());
        $this->assertSame('%PDF-1.4 GLS label 2', base64_decode($labels[1]->getLabelData()));
    }

    public function testTokensAreCachedPerClient(): void
    {
        $carrier = $this->carrier(['clientId' => 'cached-client']);

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/shipment-created.json');
        $this->transport->queueFixture('gls-group/shipment-created.json');

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'PARCEL'));
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'PARCEL'));

        $requests = $this->transport->requests();

        $this->assertCount(3, $requests);
        $this->assertStringEndsWith('/shipments', (string)$requests[2]->getUri());
        $this->assertSame('Bearer test-access-token', $requests[2]->getHeaderLine('Authorization'));
    }

    public function testProductionUsesTheLiveGateway(): void
    {
        $carrier = $this->carrier(['isProduction' => true]);

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/parcel-details-delivered.json');

        $carrier->getTrackingStatus(['ZX7KQ2M4']);

        $this->assertSame('https://api.gls-group.net/oauth2/v2/token', (string)$this->transport->requests()[0]->getUri());
        $this->assertSame('https://api.gls-group.net/shipit-farm/v1/backend/rs/tracking/parceldetails', (string)$this->transport->lastRequest()->getUri());
    }

    /**
     * @dataProvider webBackendUrls
     */
    public function testAWebBackendUsesBasicAuthentication(string $apiUrl): void
    {
        $carrier = $this->carrier(['clientId' => null, 'clientSecret' => null, 'apiUrl' => $apiUrl, 'username' => 'rest-user', 'password' => 'secret']);

        $this->transport->queueFixture('gls-group/parcel-details-delivered.json');

        $carrier->getTrackingStatus(['ZX7KQ2M4']);

        // No token is needed
        $this->assertCount(1, $this->transport->requests());

        $request = $this->transport->lastRequest();

        $this->assertSame('https://shipit-wbm.example.test:8443/backend/rs/tracking/parceldetails', (string)$request->getUri());
        $this->assertSame('Basic ' . base64_encode('rest-user:secret'), $request->getHeaderLine('Authorization'));
    }

    public static function webBackendUrls(): array
    {
        return [
            'host' => ['https://shipit-wbm.example.test:8443'],
            'host with a slash' => ['https://shipit-wbm.example.test:8443/'],
            'backend' => ['https://shipit-wbm.example.test:8443/backend'],
            'REST path' => ['https://shipit-wbm.example.test:8443/backend/rs/'],
        ];
    }

    public function testExpressServicesAndExtraServicesAreBookedOnTheShipment(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/shipment-created.json');

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'EXPRESS_1000'), [
            'services' => [
                'service_flexdelivery',
                ['Deposit' => ['ServiceName' => 'service_deposit', 'PlaceOfDeposit' => 'Garage']],
            ],
        ]);

        $shipment = $this->payload($this->transport->lastRequest())['Shipment'];

        $this->assertSame('EXPRESS', $shipment['Product']);
        $this->assertSame([
            ['Service' => ['ServiceName' => 'service_1000']],
            ['Service' => ['ServiceName' => 'service_flexdelivery']],
            ['Deposit' => ['ServiceName' => 'service_deposit', 'PlaceOfDeposit' => 'Garage']],
        ], $shipment['Service']);
    }

    public function testLabelOptionsAreMergedIntoTheRequest(): void
    {
        $carrier = $this->carrier(['middleware' => 'Postie']);

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/shipment-created.json');

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'PARCEL'), [
            'Shipment' => [
                'ShipmentReference' => ['ORDER-1001'],
                'IncotermCode' => '10',
                'Consignee' => ['Category' => 'PRIVATE'],
            ],
            'CustomContent' => ['HideShipperAddress' => true],
            'PrintingOptions' => ['ReturnLabels' => ['TemplateSet' => 'ZPL_200', 'LabelFormat' => 'ZEBRA']],
        ]);

        $payload = $this->payload($this->transport->lastRequest());

        $this->assertSame('Postie', $payload['Shipment']['Middleware']);
        $this->assertSame(['ORDER-1001'], $payload['Shipment']['ShipmentReference']);
        $this->assertSame('10', $payload['Shipment']['IncotermCode']);
        $this->assertSame('PRIVATE', $payload['Shipment']['Consignee']['Category']);
        $this->assertSame('Erika Mustermann', $payload['Shipment']['Consignee']['Address']['Name1']);
        $this->assertSame(['HideShipperAddress' => true], $payload['CustomContent']);
        $this->assertSame(['ReturnLabels' => ['TemplateSet' => 'ZPL_200', 'LabelFormat' => 'ZEBRA']], $payload['PrintingOptions']);
    }

    public function testZplLabelsComeAsOneDocumentForTheShipment(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/shipment-created-zpl.json');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'PARCEL'), ['format' => 'ZPL', 'resolution' => 300]);

        $this->assertSame(['ReturnLabels' => ['TemplateSet' => 'ZPL_300', 'LabelFormat' => 'ZEBRA']], $this->payload($this->transport->lastRequest())['PrintingOptions']);

        $labels = $response->getLabels();

        $this->assertCount(1, $labels);
        $this->assertSame('500170625021', $labels[0]->getTrackingNumber());
        $this->assertSame(['500170625021', '500170625038'], $labels[0]->getResponse()['trackingNumbers']);
        $this->assertSame('^XA^FDGLS^FS^XZ', base64_decode($labels[0]->getLabelData()));
        $this->assertSame('application/octet-stream', $labels[0]->getLabelMime());
    }

    public function testPngAndDefaultZplResolution(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/shipment-created-zpl.json');
        $this->transport->queueFixture('gls-group/shipment-created-zpl.json');

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'PARCEL'), ['format' => 'png']);
        $this->assertSame(['TemplateSet' => 'NONE', 'LabelFormat' => 'PNG'], $this->payload($this->transport->lastRequest())['PrintingOptions']['ReturnLabels']);

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'PARCEL'), ['format' => 'zpl']);
        $this->assertSame(['TemplateSet' => 'ZPL_200', 'LabelFormat' => 'ZEBRA'], $this->payload($this->transport->lastRequest())['PrintingOptions']['ReturnLabels']);
    }

    public function testShopDeliverySendsTheChosenParcelShop(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');

        foreach (['GLS_DE-2760000001', ['id' => 'GLS_DE-2760000001', 'name' => 'Kiosk am Platz'], new PickupPoint(['id' => 'GLS_DE-2760000001'])] as $pickupPoint) {
            $this->transport->queueFixture('gls-group/shipment-created.json');

            $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'SHOP_DELIVERY'), ['pickupPoint' => $pickupPoint]);
            $payload = $this->payload($this->transport->lastRequest());

            $this->assertSame([], $response->getErrors());
            $this->assertSame('PARCEL', $payload['Shipment']['Product']);
            $this->assertSame([['ShopDelivery' => ['ServiceName' => 'service_shopdelivery', 'ParcelShopID' => 'GLS_DE-2760000001']]], $payload['Shipment']['Service']);
            $this->assertArrayNotHasKey('pickupPoint', $payload);
        }
    }

    public function testShopDeliveryWithoutAPickupPointIsAConfigurationFailure(): void
    {
        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'SHOP_DELIVERY'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['GLS ShopDelivery labels need the customer’s chosen ParcelShop as the `pickupPoint` label option.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testTheShipperAddressIsOnlySentWhenEnabled(): void
    {
        $carrier = $this->carrier(['sendShipperAddress' => true]);

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/shipment-created.json');

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'PARCEL'));

        $this->assertSame([
            'ContactID' => '276a1b2c3d',
            'Address' => [
                'Name1' => 'Shippy Test',
                'Name2' => 'Shippy Shop',
                'CountryCode' => 'NL',
                'ZIPCode' => '1012JS',
                'City' => 'Amsterdam',
                'Street' => 'Dam 1',
                'eMail' => 'shop@example.com',
            ],
        ], $this->payload($this->transport->lastRequest())['Shipment']['Shipper']);
    }

    public function testMoreThanOneHundredAndFiftyPackagesIsAConfigurationFailure(): void
    {
        $carrier = $this->carrier();
        $packages = array_fill(0, 151, new Package(['weight' => '1', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']));

        $response = $carrier->getLabels($this->shipment($packages), $this->rate($carrier, 'PARCEL'));

        $this->assertSame(['GLS creates labels for at most 150 packages in one shipment.'], $response->getErrors());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testErrorHeadersAreReported(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queue(400, '', [
            'message' => 'Invalid field Shipment.Service.ServiceName. Value service_1000 is not a valid value. Article does not exist or is not available for shipper',
            'error' => 'INVALID_FIELD_VALUE',
            'args' => '["Shipment.Service.ServiceName","service_1000","Article does not exist or is not available for shipper"]',
        ]);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'EXPRESS_1000'));
        $failure = $response->getFailures()[0];

        $this->assertSame([], $response->getLabels());
        $this->assertSame('INVALID_FIELD_VALUE: Invalid field Shipment.Service.ServiceName. Value service_1000 is not a valid value. Article does not exist or is not available for shipper', $response->getErrors()[0]);
        $this->assertSame(Failure::CATEGORY_CARRIER, $failure->getCategory());
        $this->assertSame('INVALID_FIELD_VALUE', $failure->getCode());
        $this->assertSame(400, $failure->getStatusCode());
    }

    public function testShipperAccessErrorsAreAuthenticationFailures(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queue(400, '', [
            'message' => 'Customer 2760000000 - Auth-User user: access to shipper denied',
            'error' => 'ACCESS_TO_SHIPPER_DENIED',
        ]);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'PARCEL'));

        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
    }

    public function testAFailedTokenRequestIsAnAuthenticationFailure(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token-invalid-client.json', 401, ['Content-Type' => 'application/json']);

        $response = $carrier->getTrackingStatus(['ZX7KQ2M4']);

        $this->assertSame([], $response->getTracking());
        $this->assertContains('Invalid client identifier', $response->getErrors());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(1, $this->transport->requests());
    }

    public function testGatewayFaultsAreReported(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueJson(['fault' => ['faultstring' => 'Invalid access token', 'detail' => ['errorcode' => 'oauth.v2.InvalidAccessToken']]], 401);

        $response = $carrier->getTrackingStatus(['ZX7KQ2M4']);

        $this->assertSame('Invalid access token', $response->getErrors()[0]);
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
    }

    public function testConnectionErrorsAreTransportFailures(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueException(new ConnectException('Could not resolve host', new PsrRequest('POST', 'https://api-sandbox.gls-group.net/')));

        $response = $carrier->getPickupPoints($this->recipient());

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame(Failure::CATEGORY_TRANSPORT, $response->getFailures()[0]->getCategory());
    }

    public function testMissingCredentialsThrow(): void
    {
        $this->expectException(InvalidRequestException::class);

        $carrier = $this->carrier(['contactId' => null]);
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'PARCEL'));
    }

    public function testTrackingIsReadFromTheParcelDetails(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/parcel-details-delivered.json');
        $this->transport->queueFixture('gls-group/parcel-details-in-delivery.json');

        $response = $carrier->getTrackingStatus(['ZX7KQ2M4', '5001 7062 5038']);

        [, $first, $second] = $this->transport->requests();

        // Track IDs and GLS parcel numbers are sent in their own fields
        $this->assertSame(['TrackID' => 'ZX7KQ2M4'], $this->payload($first));
        $this->assertSame(['ParcelNumber' => '500170625038'], $this->payload($second));

        [$delivered, $inDelivery] = $response->getTracking();

        $this->assertSame('ZX7KQ2M4', $delivered->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $delivered->getStatus());
        $this->assertSame('The parcel has been delivered.', $delivered->getStatusDetail());
        $this->assertSame('MUSTERMANN', $delivered->getSignedBy());
        $this->assertSame('2.5', $delivered->getWeight());
        $this->assertSame('kg', $delivered->getWeightUnit());

        $details = $delivered->getDetails();

        // Newest first
        $this->assertCount(5, $details);
        $this->assertSame(Tracking::STATUS_DELIVERED, $details[0]->getStatus());
        $this->assertSame('Berlin DE 500', $details[0]->getLocation());
        $this->assertSame('2026-12-16T11:42:00+01:00', $details[0]->getDate()->format('c'));
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $details[1]->getStatus());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $details[3]->getStatus());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $details[4]->getStatus());

        // History is sorted even when GLS lists it newest first
        $this->assertSame('500170625038', $inDelivery->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $inDelivery->getStatus());
        $this->assertSame('IN_DELIVERY', $inDelivery->getDetails()[0]->getStatusDetail());
    }

    public function testUnknownTrackingNumbersAreReportedAsNotFound(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queue(400, '', [
            'message' => 'No shipment unit found for parcel identifier(s) ZZZZZZZZ.',
            'error' => 'INVALID_SHIPMENT_ID',
            'args' => '[]',
        ]);

        $response = $carrier->getTrackingStatus(['ZZZZZZZZ']);
        $tracking = $response->getTracking();

        $this->assertCount(1, $tracking);
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[0]->getStatus());
        $this->assertSame('INVALID_SHIPMENT_ID: No shipment unit found for parcel identifier(s) ZZZZZZZZ.', $response->getErrors()[0]);
    }

    public function testPickupPointsAreFoundByAddress(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/parcelshop-address.json');

        $response = $carrier->getPickupPoints($this->recipient(), ['limit' => 5, 'radius' => 2500, 'type' => 'shop']);
        $request = $this->transport->lastRequest();

        $this->assertSame('https://api-sandbox.gls-group.net/shipit-farm/v1/backend/rs/parcelshop/address', (string)$request->getUri());
        $this->assertSame([
            'Street' => 'Pariser Platz 1',
            'CountryCode' => 'DE',
            'ZIPCode' => '10117',
            'City' => 'Berlin',
            'Distance' => '3',
            'MaxNumberOfShops' => '5',
            'ParcelShopType' => 'SHOP',
        ], $this->payload($request));

        [$shop, $locker] = $response->getPickupPoints();

        $this->assertSame([], $response->getErrors());
        $this->assertSame('GLS_DE-2760000001', $shop->getId());
        $this->assertSame('Kiosk am Platz', $shop->getName());
        $this->assertSame(PickupPoint::TYPE_SHOP, $shop->getType());
        $this->assertSame('Unter den Linden 10', $shop->getAddress()->getStreet1());
        $this->assertSame('10117', $shop->getAddress()->getPostalCode());
        $this->assertSame('DE', $shop->getAddress()->getCountryCode());
        $this->assertSame(52.51621, $shop->getLatitude());
        $this->assertSame(13.3811, $shop->getLongitude());
        $this->assertSame(432, $shop->getDistance());

        // Times are offset by an hour, breaks split the day, and empty breaks are ignored
        $this->assertSame([
            ['day' => 1, 'open' => '08:00', 'close' => '12:00'],
            ['day' => 1, 'open' => '13:00', 'close' => '18:00'],
            ['day' => 6, 'open' => '09:00', 'close' => '13:00'],
        ], $shop->getOpeningHours());

        $this->assertSame(PickupPoint::TYPE_LOCKER, $locker->getType());
        $this->assertSame(1250, $locker->getDistance());
        $this->assertSame([['day' => 7, 'open' => '00:00', 'close' => '24:00']], $locker->getOpeningHours());
    }

    public function testPickupPointsAreFoundByCoordinates(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/parcelshop-address.json');

        $response = $carrier->getPickupPoints($this->recipient(), ['latitude' => 52.5163, 'longitude' => 13.3777, 'partnerIds' => ['GLS_DE'], 'limit' => 1]);
        $request = $this->transport->lastRequest();

        $this->assertSame('https://api-sandbox.gls-group.net/shipit-farm/v1/backend/rs/parcelshop/distance', (string)$request->getUri());
        $this->assertSame([
            'Latitude' => '52.5163',
            'Longitude' => '13.3777',
            'Distance' => '30',
            'MaxNumberOfShops' => '1',
            'PartnerIDs' => ['GLS_DE'],
        ], $this->payload($request));

        // Results past the limit are dropped
        $this->assertCount(1, $response->getPickupPoints());
    }

    public function testOpeningHoursGivenAsTimesAreRead(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueJson(['ParcelShop' => [[
            'ParcelShopID' => 'GLS_DE-2760000003',
            'Address' => ['Name1' => 'Shop', 'Zipcode' => '10117', 'City' => 'Berlin', 'Street' => 'Friedrichstrasse'],
            'WorkingDay' => [['DayOfWeek' => 'TUE', 'OpeningHours' => ['OpeningHours' => [['From' => '1970-01-01T09:30:00', 'To' => '18:00']]]]],
        ]]]);

        $pickupPoint = $carrier->getPickupPoints($this->recipient())->getPickupPoints()[0];

        $this->assertSame([['day' => 2, 'open' => '09:30', 'close' => '18:00']], $pickupPoint->getOpeningHours());
        $this->assertSame('10117', $pickupPoint->getAddress()->getPostalCode());
        $this->assertSame('DE', $pickupPoint->getAddress()->getCountryCode());
        $this->assertNull($pickupPoint->getDistance());
    }

    public function testPickupPointErrorsAreReported(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queue(400, '', [
            'message' => 'The Mandatory parameter parcelshopSearchLocation.ZIPCode is not set',
            'error' => 'MANDATORY_PARAMETER_NOT_SET',
        ]);

        $response = $carrier->getPickupPoints(new Address(['countryCode' => 'DE']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame('MANDATORY_PARAMETER_NOT_SET: The Mandatory parameter parcelshopSearchLocation.ZIPCode is not set', $response->getErrors()[0]);
    }

    public function testPickupPointsWithoutCredentialsAreAConfigurationFailure(): void
    {
        $response = $this->carrier(['clientSecret' => null])->getPickupPoints($this->recipient());

        $this->assertSame(['GLS pickup points need the client ID and secret of a GLS developer portal app.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }


    // Private Methods
    // =========================================================================

    private function carrier(array $config = []): GLSGroup
    {
        return new GLSGroup(array_merge([
            'clientId' => 'client-' . ++self::$clientCount,
            'clientSecret' => 'client-secret',
            'contactId' => '276a1b2c3d',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function rate(GLSGroup $carrier, string $serviceCode): Rate
    {
        return new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]);
    }

    private function payload($request): array
    {
        return json_decode((string)$request->getBody(), true);
    }

    private function recipient(): Address
    {
        return new Address([
            'firstName' => 'Erika',
            'lastName' => 'Mustermann',
            'companyName' => 'Muster GmbH',
            'email' => 'erika@example.com',
            'phone' => '030 1234567',
            'street1' => 'Pariser Platz 1',
            'street2' => 'Hinterhaus',
            'city' => 'Berlin',
            'postalCode' => '10117',
            'countryCode' => 'DE',
        ]);
    }

    private function shipment(array $packages = []): Shipment
    {
        return new Shipment([
            'from' => new Address(['companyName' => 'Shippy Shop', 'firstName' => 'Shippy', 'lastName' => 'Test', 'email' => 'shop@example.com', 'phone' => '020', 'street1' => 'Dam 1', 'city' => 'Amsterdam', 'postalCode' => '1012 JS', 'countryCode' => 'NL']),
            'to' => $this->recipient(),
            'packages' => $packages ?: [
                new Package(['weight' => '2.5', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm', 'reference' => 'ORDER-1001-1', 'description' => 'Books']),
                new Package(['weight' => '0.04', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
