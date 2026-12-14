<?php
namespace verbb\shippy\tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Request as PsrRequest;
use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\DHLParcelGermany;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Label;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class DHLParcelGermanyTest extends TestCase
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
        $this->assertCount(0, $this->transport->requests());
    }

    public function testRatesComeFromThePriceTableInEuros(): void
    {
        $carrier = $this->carrier([
            'priceTable' => [
                'rows' => [
                    ['service' => 'V01PAK', 'countries' => 'domestic', 'maxWeight' => 5, 'price' => 4.99],
                    ['service' => 'V62KP', 'countries' => 'domestic', 'maxWeight' => 1, 'price' => 3.49],
                    ['service' => 'V53WPAK', 'countries' => 'AT FR', 'maxWeight' => 5, 'price' => 14.49],
                    ['service' => 'UNKNOWN', 'countries' => 'domestic', 'maxWeight' => 5, 'price' => 1.00],
                ],
            ],
        ]);

        $this->assertTrue($carrier->canFetchRates());

        $rates = $carrier->getRates($this->shipment())->getRates();

        // The 1.5 kg package is too heavy for Kleinpaket, and rows for services DHL doesn't offer are ignored
        $this->assertCount(1, $rates);
        $this->assertSame('V01PAK', $rates[0]->getServiceCode());
        $this->assertSame('EUR', $rates[0]->getCurrency());
        $this->assertEquals(4.99, $rates[0]->getRate());
    }

    public function testBillingNumbersAreBuiltFromTheEkpAndProduct(): void
    {
        $carrier = $this->carrier(['participation' => '02', 'billingNumbers' => ['V62KP' => '33333333336203']]);

        $this->assertSame('33333333330102', $carrier->getBillingNumber('V01PAK'));
        $this->assertSame('33333333335302', $carrier->getBillingNumber('V53WPAK'));
        $this->assertSame('33333333336203', $carrier->getBillingNumber('V62KP'));
        $this->assertNull($carrier->getBillingNumber('V99XX'));
    }

    public function testCapabilitiesFollowTheCredentials(): void
    {
        $carrier = new DHLParcelGermany();

        $this->assertFalse($carrier->canCreateLabels());
        $this->assertFalse($carrier->canFetchTrackingStatus());
        $this->assertFalse($carrier->canFetchPickupPoints());
        $this->assertSame([], $carrier->getAvailableLabelFormats());

        $carrier = $this->carrier();

        $this->assertTrue($carrier->canCreateLabels());
        $this->assertTrue($carrier->canFetchTrackingStatus());
        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertSame([Label::FORMAT_PDF, Label::FORMAT_ZPL], $carrier->getAvailableLabelFormats());
        $this->assertTrue(DHLParcelGermany::supportsPickupPoints());
        $this->assertSame([], DHLParcelGermany::getPickupPointServiceCodes());
    }

    public function testPhoneNumbersAreOnlySentOutsideGermany(): void
    {
        foreach (['DE' => null, 'FR' => '+33 612345678'] as $countryCode => $expected) {
            $carrier = $this->carrier();
            $this->transport->queueFixture('dhl-parcel-germany/token.json', 200, ['Content-Type' => 'application/json']);
            $this->transport->queueFixture('dhl-parcel-germany/orders-created.json', 200, ['Content-Type' => 'application/json']);

            $shipment = $this->shipment();
            $shipment->getTo()->setCountryCode($countryCode);
            $shipment->getTo()->setPhone('+33 612345678');
            $carrier->getLabels($shipment, $this->rate($carrier, $countryCode === 'DE' ? 'V01PAK' : 'V53WPAK'));

            $payload = json_decode((string)$this->transport->lastRequest()->getBody(), true);
            $this->assertSame($expected, $payload['shipments'][0]['consignee']['phone'] ?? null);
        }
    }

    public function testLabelsFetchATokenAndBookAShipmentPerPackage(): void
    {
        $carrier = $this->carrier(['apiKey' => 'labels-key']);

        $this->transport->queueFixture('dhl-parcel-germany/token.json', 200, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('dhl-parcel-germany/orders-created.json', 200, ['Content-Type' => 'application/json']);

        $shipment = $this->shipment([
            new Package(['weight' => '1.5', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm', 'reference' => 'Order 100045']),
            new Package(['weight' => '0.25', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
        ]);

        $response = $carrier->getLabels($shipment, $this->rate($carrier, 'V01PAK'));

        [$tokenRequest, $orderRequest] = $this->transport->requests();

        // The token is an OAuth2 password grant with the business customer user
        $this->assertSame('https://api-sandbox.dhl.com/parcel/de/account/auth/ropc/v1/token', (string)$tokenRequest->getUri());
        parse_str((string)$tokenRequest->getBody(), $form);
        $this->assertSame(['grant_type' => 'password', 'username' => 'user-valid', 'password' => 'test-password', 'client_id' => 'labels-key', 'client_secret' => 'test-secret'], $form);

        $this->assertSame('POST', $orderRequest->getMethod());
        $this->assertSame('https://api-sandbox.dhl.com/parcel/de/shipping/v2/orders', (string)$orderRequest->getUri());
        $this->assertSame('Bearer UtN71yyK8y8tuargZzmttyx8Y7Lp', $orderRequest->getHeaderLine('Authorization'));
        // DHL refuses an API key sent alongside a token
        $this->assertFalse($orderRequest->hasHeader('dhl-api-key'));

        $payload = json_decode((string)$orderRequest->getBody(), true);
        $this->assertSame('STANDARD_GRUPPENPROFIL', $payload['profile']);
        $this->assertCount(2, $payload['shipments']);

        $first = $payload['shipments'][0];
        $this->assertSame('V01PAK', $first['product']);
        $this->assertSame('33333333330101', $first['billingNumber']);
        $this->assertSame('Order 100045', $first['refNo']);
        $this->assertSame(['name1' => 'Acme GmbH', 'name2' => 'Sam Seller', 'addressStreet' => 'Sträßchensweg 10', 'postalCode' => '53113', 'city' => 'Bonn', 'country' => 'DEU', 'contactName' => 'Sam Seller', 'email' => 'shop@example.com'], $first['shipper']);
        $this->assertSame('Maria Musterfrau', $first['consignee']['name1']);
        $this->assertSame('Kurt-Schumacher-Str. 20', $first['consignee']['addressStreet']);
        $this->assertSame('DEU', $first['consignee']['country']);
        $this->assertArrayNotHasKey('state', $first['consignee']);
        $this->assertSame(['dim' => ['uom' => 'mm', 'height' => 100, 'length' => 300, 'width' => 200], 'weight' => ['uom' => 'g', 'value' => 1500]], $first['details']);

        // Without dimensions only the weight is sent, and a reference shorter than DHL's minimum is left out
        $this->assertSame(['weight' => ['uom' => 'g', 'value' => 250]], $payload['shipments'][1]['details']);
        $this->assertArrayNotHasKey('refNo', $payload['shipments'][1]);

        $labels = $response->getLabels();
        $this->assertCount(2, $labels);
        $this->assertSame('340434310428091700', $labels[0]->getTrackingNumber());
        $this->assertSame('JVBERi0xLjQKJSBTaGlwcHkgdGVzdCBsYWJlbAo=', $labels[0]->getLabelData());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
        $this->assertSame('340434310428091717', $labels[1]->getTrackingNumber());

        // Warnings aren't errors
        $this->assertSame([], $response->getErrors());
    }

    public function testTokensAreCachedPerApiKeyAndUser(): void
    {
        $carrier = $this->carrier(['apiKey' => 'cached-key']);

        $this->transport->queueFixture('dhl-parcel-germany/token.json');
        $this->transport->queueFixture('dhl-parcel-germany/orders-zpl.json');
        $this->transport->queueFixture('dhl-parcel-germany/orders-zpl.json');

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'V01PAK'));
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'V01PAK'));

        $this->assertCount(3, $this->transport->requests());
    }

    public function testZplLabelsAreRequestedAndEncoded(): void
    {
        $carrier = $this->carrier(['apiKey' => 'zpl-key']);

        $this->transport->queueFixture('dhl-parcel-germany/token.json');
        $this->transport->queueFixture('dhl-parcel-germany/orders-zpl.json');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'V01PAK'), [
            'format' => 'zpl',
            'printFormat' => '910-300-400',
            'mustEncode' => true,
        ]);

        $query = Query::parse($this->transport->lastRequest()->getUri()->getQuery());
        $this->assertSame(['docFormat' => 'ZPL2', 'printFormat' => '910-300-400', 'mustEncode' => 'true'], $query);

        $label = $response->getLabels()[0];
        $this->assertSame('^XA^FO50,50^FDShippy test label^FS^XZ', base64_decode($label->getLabelData()));
        $this->assertSame('application/octet-stream', $label->getLabelMime());
    }

    public function testOtherOptionsAreMergedIntoEachShipment(): void
    {
        $carrier = $this->carrier(['apiKey' => 'options-key']);

        $this->transport->queueFixture('dhl-parcel-germany/token.json');
        $this->transport->queueFixture('dhl-parcel-germany/orders-zpl.json');

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'V01PAK'), [
            'refNo' => 'Order 200001',
            'services' => [
                'preferredNeighbour' => 'Next door',
                'dhlRetoure' => ['billingNumber' => '33333333330701'],
            ],
        ]);

        $shipment = json_decode((string)$this->transport->lastRequest()->getBody(), true)['shipments'][0];

        $this->assertSame('Order 200001', $shipment['refNo']);
        $this->assertSame(['preferredNeighbour' => 'Next door', 'dhlRetoure' => ['billingNumber' => '33333333330701']], $shipment['services']);
    }

    public function testPartlyFailedOrdersKeepTheirErrorsAndLabels(): void
    {
        $carrier = $this->carrier(['apiKey' => 'partial-key']);

        $this->transport->queueFixture('dhl-parcel-germany/token.json');
        $this->transport->queueFixture('dhl-parcel-germany/orders-partly-failed.json', 207);

        $response = $carrier->getLabels($this->shipment([
            new Package(['weight' => '1', 'weightUnit' => 'kg']),
            new Package(['weight' => '40', 'weightUnit' => 'kg']),
        ]), $this->rate($carrier, 'V01PAK'));

        $this->assertCount(1, $response->getLabels());
        $this->assertSame(['details.weight.value: The weight exceeds the maximum for this product.'], $response->getErrors());

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_CARRIER, $failure->getCategory());
        $this->assertSame('2', $failure->getReference());
    }

    public function testRejectedOrdersReportDhlsValidationMessages(): void
    {
        $carrier = $this->carrier(['apiKey' => 'rejected-key']);

        $this->transport->queueFixture('dhl-parcel-germany/token.json');
        $this->transport->queueJson([
            'status' => ['title' => 'Bad Request', 'statusCode' => 400, 'status' => 400, 'detail' => 'One or more shipment fields failed validation.'],
            'items' => [
                [
                    'sstatus' => ['title' => 'Bad Request', 'statusCode' => 400, 'status' => 400],
                    'validationMessages' => [
                        ['property' => 'consignee.postalCode', 'validationMessage' => 'Please enter a valid postal code.', 'validationState' => 'Error'],
                    ],
                ],
            ],
        ], 400);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'V01PAK'));

        $this->assertSame([], $response->getLabels());
        $this->assertContains('consignee.postalCode: Please enter a valid postal code.', $response->getErrors());
        $this->assertSame(400, $response->getFailures()[0]->getStatusCode());
    }

    public function testAFailedTokenRequestIsReportedAsAnAuthenticationFailure(): void
    {
        $carrier = $this->carrier(['apiKey' => 'denied-key']);

        $this->transport->queueJson(['error' => 'invalid_grant', 'error_description' => 'Invalid user credentials'], 401);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'V01PAK'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(1, $this->transport->requests());
    }

    public function testLabelsWithoutABillingNumberAreAConfigurationError(): void
    {
        $carrier = $this->carrier(['accountNumber' => null]);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'V01PAK'));

        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testPackstationLabelsSendTheLockerAndPostNumber(): void
    {
        $carrier = $this->carrier(['apiKey' => 'locker-key']);

        $this->transport->queueFixture('dhl-parcel-germany/token.json');
        $this->transport->queueFixture('dhl-parcel-germany/orders-zpl.json');

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'V01PAK'), [
            'pickupPoint' => new PickupPoint([
                'id' => 'packstation-145',
                'type' => PickupPoint::TYPE_LOCKER,
                'address' => ['street1' => 'Charles-de-Gaulle-Str. 20', 'city' => 'Bonn', 'postalCode' => '53111', 'countryCode' => 'DE'],
            ]),
            'postNumber' => '12345678',
        ]);

        $shipment = json_decode((string)$this->transport->lastRequest()->getBody(), true)['shipments'][0];

        $this->assertSame(['name' => 'Maria Musterfrau', 'lockerID' => 145, 'postNumber' => '12345678', 'postalCode' => '53111', 'city' => 'Bonn', 'country' => 'DEU'], $shipment['consignee']);
        $this->assertArrayNotHasKey('pickupPoint', $shipment);
        $this->assertArrayNotHasKey('postNumber', $shipment);
    }

    public function testPostfilialeLabelsCanUseTheCustomersEmail(): void
    {
        $carrier = $this->carrier(['apiKey' => 'retail-key']);

        $this->transport->queueFixture('dhl-parcel-germany/token.json');
        $this->transport->queueFixture('dhl-parcel-germany/orders-zpl.json');

        // A bare ID uses the point's type, and the recipient's address when the point has none
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'V01PAK'), [
            'pickupPoint' => ['id' => '502', 'type' => PickupPoint::TYPE_POST_OFFICE],
        ]);

        $shipment = json_decode((string)$this->transport->lastRequest()->getBody(), true)['shipments'][0];

        $this->assertSame(['name' => 'Maria Musterfrau', 'retailID' => 502, 'email' => 'maria@example.com', 'postalCode' => '53113', 'city' => 'Bonn', 'country' => 'DEU'], $shipment['consignee']);
    }

    /**
     * @dataProvider invalidPickupPointProvider
     */
    public function testInvalidPickupPointsAreReportedBeforeAnyRequest(mixed $pickupPoint, array $options, string $message): void
    {
        $carrier = $this->carrier();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'V01PAK'), ['pickupPoint' => $pickupPoint] + $options);

        $this->assertStringContainsString($message, $response->getErrors()[0]);
        $this->assertCount(0, $this->transport->requests());
    }

    public static function invalidPickupPointProvider(): array
    {
        return [
            'packstation without a PostNumber' => ['packstation-145', [], 'PostNumber'],
            'packstation with an invalid PostNumber' => ['packstation-145', ['postNumber' => '12AB'], 'PostNumber'],
            'unknown point' => ['8003-4008202', [], 'isn’t a DHL Packstation'],
        ];
    }

    public function testTrackingSendsTheXmlRequestWithBasicAuth(): void
    {
        $carrier = $this->carrier(['trackingUsername' => 'zt12345', 'trackingPassword' => 'geheim']);

        $this->transport->queueFixture('dhl-parcel-germany/tracking-delivered.xml', 200, ['Content-Type' => 'application/xml']);

        $response = $carrier->getTrackingStatus(['00340434161094015902']);
        $request = $this->transport->lastRequest();

        $this->assertSame('https://api-sandbox.dhl.com/parcel/de/tracking/v0/shipments', (string)$request->getUri()->withQuery(''));
        $this->assertSame('Basic ' . base64_encode('test-key:test-secret'), $request->getHeaderLine('Authorization'));

        $xml = simplexml_load_string(Query::parse($request->getUri()->getQuery())['xml']);
        $this->assertSame('zt12345', (string)$xml['appname']);
        $this->assertSame('geheim', (string)$xml['password']);
        $this->assertSame('d-get-piece-detail', (string)$xml['request']);
        $this->assertSame('00340434161094015902', (string)$xml['piece-code']);

        $tracking = $response->getTracking()[0];
        $this->assertSame('00340434161094015902', $tracking->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking->getStatus());
        $this->assertSame('The shipment has been successfully delivered', $tracking->getStatusDetail());
        $this->assertSame('different person present', $tracking->getSignedBy());

        // Newest first
        $details = $tracking->getDetails();
        $this->assertCount(4, $details);
        $this->assertSame('Bonn, Germany', $details[0]->getLocation());
        $this->assertSame(Tracking::STATUS_DELIVERED, $details[0]->getStatus());
        $this->assertSame('2016-03-18T10:02:00+01:00', $details[0]->getDate()->format('c'));
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $details[1]->getStatus());
        $this->assertSame('', $details[1]->getLocation());
        $this->assertSame('The shipment has been posted by the sender at the PACKSTATION', $details[3]->getDescription());
        $this->assertSame([], $response->getErrors());
    }

    public function testTrackingFallsBackToTheBusinessCustomerUser(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('dhl-parcel-germany/tracking-in-delivery.xml');

        $tracking = $carrier->getTrackingStatus(['00340434161094022115'])->getTracking()[0];

        $xml = simplexml_load_string(Query::parse($this->transport->lastRequest()->getUri()->getQuery())['xml']);
        $this->assertSame('user-valid', (string)$xml['appname']);

        // A single event decodes like a single element, not a list
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking->getStatus());
        $this->assertCount(1, $tracking->getDetails());
    }

    public function testUnknownTrackingNumbersAreReportedAsNotFound(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('dhl-parcel-germany/tracking-not-found.xml');
        $this->transport->queueFixture('dhl-parcel-germany/tracking-in-delivery.xml');

        $response = $carrier->getTrackingStatus(['00340434161094099999', '00340434161094022115']);
        $tracking = $response->getTracking();

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[0]->getStatus());
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking[1]->getStatus());

        $failure = $response->getFailures()[0];
        $this->assertSame('100', $failure->getCode());
        $this->assertSame('No data found', $failure->getMessage());
        $this->assertSame('00340434161094099999', $failure->getReference());
    }

    public function testAFailedTrackingLoginIsAnError(): void
    {
        $carrier = $this->carrier();

        // DHL lists the parcel without any details
        $this->transport->queue(200, '<data name="piece-shipment-list" code="5" error="Login failed"><data name="piece-shipment" piece-code="00340434161094015902" status="" delivery-event-flag="" piece-status="5"/></data>');

        $response = $carrier->getTrackingStatus(['00340434161094015902']);

        $this->assertSame(Tracking::STATUS_ERROR, $response->getTracking()[0]->getStatus());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
        $this->assertSame('5', $response->getFailures()[0]->getCode());
    }

    public function testRepeatedValidationMessagesAreReportedOnce(): void
    {
        $carrier = $this->carrier(['apiKey' => 'repeated-messages-key']);
        $message = ['property' => 'customs.exportType', 'validationMessage' => 'Please enter the type of shipment.', 'validationState' => 'Error'];

        $this->transport->queueFixture('dhl-parcel-germany/token.json', 200, ['Content-Type' => 'application/json']);
        $this->transport->queueJson(['items' => [['sstatus' => ['status' => 400], 'validationMessages' => [$message, $message]]]], 400);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'V53WPAK'));
        $carrierFailures = array_filter($response->getFailures(), fn(Failure $failure) => $failure->getCategory() === Failure::CATEGORY_CARRIER);

        $this->assertCount(1, $carrierFailures);
    }

    public function testMalformedTrackingXmlIsAParseFailure(): void
    {
        $carrier = $this->carrier();

        $this->transport->queue(200, '<data name="piece-shipment-list"');

        $response = $carrier->getTrackingStatus(['00340434161094015902']);

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $response->getTracking()[0]->getStatus());
        $this->assertSame(Failure::CATEGORY_PARSE, $response->getFailures()[0]->getCategory());
    }

    public function testPickupPointsAreLookedUpWithTheLocationFinder(): void
    {
        $carrier = $this->carrier(['locationFinderApiKey' => 'finder-key']);

        $this->transport->queueFixture('dhl-parcel-germany/location-finder.json');

        $response = $carrier->getPickupPoints(new Address(['street1' => 'Charles-de-Gaulle-Str. 20', 'city' => 'Bonn', 'postalCode' => '53113', 'countryCode' => 'DE']), ['limit' => 5]);
        $request = $this->transport->lastRequest();

        $this->assertSame('https://api.dhl.com/location-finder/v1/find-by-address', (string)$request->getUri()->withQuery(''));
        $this->assertSame('finder-key', $request->getHeaderLine('DHL-API-Key'));

        $query = Query::parse($request->getUri()->getQuery());
        $this->assertSame('DE', $query['countryCode']);
        $this->assertSame('53113', $query['postalCode']);
        $this->assertSame('parcel', $query['providerType']);
        $this->assertSame('parcel:pick-up-all', $query['serviceType']);
        $this->assertSame(['locker', 'postoffice', 'postbank', 'servicepoint'], $query['locationType']);
        $this->assertSame('5', $query['limit']);

        $points = $response->getPickupPoints();
        $this->assertCount(2, $points);

        $this->assertSame('postfiliale-502', $points[0]->getId());
        $this->assertSame(PickupPoint::TYPE_POST_OFFICE, $points[0]->getType());
        $this->assertSame('Postfiliale 502', $points[0]->getName());
        $this->assertSame('Charles-de-Gaulle-Str. 20', $points[0]->getAddress()->getStreet1());
        $this->assertSame('53113', $points[0]->getAddress()->getPostalCode());
        $this->assertSame(50.71601, $points[0]->getLatitude());
        $this->assertSame(255, $points[0]->getDistance());

        // Opening times come as seconds after midnight or as times
        $this->assertSame(['day' => 1, 'open' => '08:00', 'close' => '17:00'], $points[0]->getOpeningHours()[0]);
        $this->assertSame(['day' => 6, 'open' => '10:00', 'close' => '12:00'], $points[0]->getOpeningHours()[5]);

        $this->assertSame('packstation-227', $points[1]->getId());
        $this->assertSame(PickupPoint::TYPE_LOCKER, $points[1]->getType());
    }

    public function testPickupPointsFallBackToTheApiKey(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueJson(['locations' => []]);

        $carrier->getPickupPoints(new Address(['postalCode' => '10115', 'countryCode' => 'DE']));

        $this->assertSame('test-key', $this->transport->lastRequest()->getHeaderLine('DHL-API-Key'));
    }

    public function testPickupPointsOutsideGermanyAreNotLookedUp(): void
    {
        $response = $this->carrier()->getPickupPoints(new Address(['postalCode' => '1012JS', 'countryCode' => 'NL']));

        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testConnectionErrorsAreTransportFailures(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueException(new ConnectException('Could not resolve host', new PsrRequest('GET', 'https://api.dhl.com/')));

        $response = $carrier->getPickupPoints(new Address(['postalCode' => '10115', 'countryCode' => 'DE']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame(Failure::CATEGORY_TRANSPORT, $response->getFailures()[0]->getCategory());
    }

    public function testProductionUsesTheProductionHosts(): void
    {
        $carrier = $this->carrier(['isProduction' => true, 'apiKey' => 'production-key']);

        $this->assertSame('https://api-eu.dhl.com/parcel/de/tracking/v0/', (string)$carrier->getTrackingHttpClient()->getConfig('base_uri'));

        $this->transport->queueFixture('dhl-parcel-germany/token.json');
        $this->transport->queueFixture('dhl-parcel-germany/orders-zpl.json');

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'V01PAK'));

        $this->assertSame('https://api-eu.dhl.com/parcel/de/account/auth/ropc/v1/token', (string)$this->transport->requests()[0]->getUri());
        $this->assertSame('https://api-eu.dhl.com/parcel/de/shipping/v2/orders', (string)$this->transport->lastRequest()->getUri());
    }


    // Private Methods
    // =========================================================================

    private function carrier(array $config = []): DHLParcelGermany
    {
        return new DHLParcelGermany(array_merge([
            'apiKey' => 'test-key',
            'apiSecret' => 'test-secret',
            'username' => 'user-valid',
            'password' => 'test-password',
            'accountNumber' => '3333333333',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function rate(DHLParcelGermany $carrier, string $serviceCode): Rate
    {
        return new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]);
    }

    private function shipment(array $packages = []): Shipment
    {
        return new Shipment([
            'from' => new Address(['companyName' => 'Acme GmbH', 'firstName' => 'Sam', 'lastName' => 'Seller', 'email' => 'shop@example.com', 'phone' => '+49 228 000000', 'street1' => 'Sträßchensweg 10', 'city' => 'Bonn', 'postalCode' => '53113', 'countryCode' => 'DE']),
            'to' => new Address(['firstName' => 'Maria', 'lastName' => 'Musterfrau', 'email' => 'maria@example.com', 'street1' => 'Kurt-Schumacher-Str. 20', 'city' => 'Bonn', 'postalCode' => '53113', 'countryCode' => 'DE']),
            'packages' => $packages ?: [
                new Package(['weight' => '1.5', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
