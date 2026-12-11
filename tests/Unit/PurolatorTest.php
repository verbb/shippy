<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use verbb\shippy\carriers\Purolator;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\exceptions\UnsupportedLabelFormatException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\models\TrackingDetail;
use verbb\shippy\tests\Support\FakeTransport;

/**
 * The fixtures in `tests/fixtures/purolator/` are written for these tests, in the shapes Purolator's REST sandbox
 * returns. Those differ from Purolator's OpenAPI documents in places, such as estimates and taxes wrapped in their own
 * objects and tracking numbers sent as `{value}` objects. `PurolatorSpecTest` checks them against the documents and
 * names each difference.
 */
class PurolatorTest extends TestCase
{
    private const LABEL_PDF = "%PDF-1.4\n% Shippy test label\n";

    private static int $clientCount = 0;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testTrackingUrlUsesPurolatorsTracker(): void
    {
        $this->assertSame('https://www.purolator.com/en/shipping/tracker?pin=520000123456', Purolator::getTrackingUrl('520000123456'));
    }

    public function testCapabilities(): void
    {
        $this->assertTrue(Purolator::supportsRates());
        $this->assertTrue(Purolator::supportsTrackingStatus());
        $this->assertTrue(Purolator::supportsLabels());
        $this->assertFalse(Purolator::supportsPickupPoints());
        $this->assertSame(['pdf'], Purolator::getSupportedLabelFormats());
        $this->assertSame('Purolator Express 10:30AM', Purolator::getServiceCodes()['PurolatorExpress10:30AM']);
    }

    public function testATokenIsFetchedWithClientCredentialsBeforeTheEstimate(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/estimate.json');

        $carrier->getRates($this->shipment());

        [$token, $estimate] = $this->transport->requests();

        $this->assertSame('POST', $token->getMethod());
        $this->assertSame('https://shipapi-sandbox.purolator.com/auth/v1/token', (string)$token->getUri());
        $this->assertSame('Basic ' . base64_encode($carrier->getClientId() . ':client-secret'), $token->getHeaderLine('Authorization'));
        $this->assertSame('api-key-123', $token->getHeaderLine('x-api-key'));
        $this->assertSame(['grant_type' => 'client_credentials'], $this->payload($token));

        $this->assertSame('POST', $estimate->getMethod());
        $this->assertSame('https://shipapi-sandbox.purolator.com/rate/v1/shipment', (string)$estimate->getUri());
        $this->assertSame('Bearer sandbox-access-token-1', $estimate->getHeaderLine('Authorization'));
        $this->assertSame('api-key-123', $estimate->getHeaderLine('x-api-key'));
        $this->assertSame('application/json', $estimate->getHeaderLine('Accept'));
    }

    public function testTheTokenIsReusedUntilItExpires(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/estimate.json');
        $this->transport->queueFixture('purolator/estimate.json');

        $carrier->getRates($this->shipment());
        $carrier->getRates($this->shipment());

        $paths = array_map(fn(RequestInterface $request) => $request->getUri()->getPath(), $this->transport->requests());
        $this->assertSame(['/auth/v1/token', '/rate/v1/shipment', '/rate/v1/shipment'], $paths);
    }

    public function testProductionUsesThePurolatorHost(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/estimate.json');

        $this->carrier(['isProduction' => true])->getRates($this->shipment());

        foreach ($this->transport->requests() as $request) {
            $this->assertSame('shipapi.purolator.com', $request->getUri()->getHost());
        }
    }

    public function testEstimatePayloadUsesPoundsInchesAndPlainStreetLines(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/estimate.json');

        $this->carrier()->getRates($this->shipment());

        $this->assertSame([
            'lineOfBusiness' => 'Courier',
            'outboundShipment' => [
                'billingInformation' => [
                    'billingAccountNumber' => '9999999999',
                ],
                'senderInformation' => [
                    'companyName' => 'Shippy Test Inc.',
                    'streetAddress' => ['100 King Street West', 'Suite 200'],
                    'city' => 'Toronto',
                    'provinceStateCode' => 'ON',
                    'country' => 'CA',
                    'postalZipCode' => 'M5X1A9',
                ],
                'receiverInformation' => [
                    'companyName' => 'Jane Doe',
                    'streetAddress' => ['111 Wellington Street'],
                    'city' => 'Ottawa',
                    'provinceStateCode' => 'ON',
                    'country' => 'CA',
                    'postalZipCode' => 'K1A0A9',
                ],
                'shipmentInformation' => [
                    'serviceId' => 'PurolatorExpress',
                    'unitOfMeasurement' => 'IMPERIAL',
                    // Rounded up, as Purolator bills them
                    'totalWeight' => 9,
                    'totalPackages' => 2,
                    'packageInformation' => [
                        ['packageWeight' => 3, 'packageLength' => 12, 'packageWidth' => 9, 'packageHeight' => 6],
                        ['packageWeight' => 6, 'packageLength' => 20, 'packageWidth' => 16, 'packageHeight' => 12],
                    ],
                    'showAlternativeServicesIndicator' => true,
                ],
            ],
        ], $this->payload($this->transport->lastRequest()));
    }

    public function testPackagesInMetricUnitsAreConvertedAndWeighAtLeastOnePound(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/estimate.json');

        $this->carrier()->getRates($this->shipment([], [
            new Package(['weight' => '2', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            new Package(['weight' => '100', 'weightUnit' => 'g', 'dimensionUnit' => 'cm']),
        ]));

        $information = $this->payload($this->transport->lastRequest())['outboundShipment']['shipmentInformation'];

        // 2 kg is 4.41 lb, and 30 x 20 x 10 cm is 11.81 x 7.87 x 3.94 in
        $this->assertSame(['packageWeight' => 5, 'packageLength' => 12, 'packageWidth' => 8, 'packageHeight' => 4], $information['packageInformation'][0]);
        $this->assertSame(['packageWeight' => 1], $information['packageInformation'][1]);
        $this->assertSame(6, $information['totalWeight']);
    }

    public function testEstimateAsksForTheExpressServiceOfTheDestinationsRegion(): void
    {
        $cases = [
            [['countryCode' => 'US', 'stateProvince' => 'NY', 'postalCode' => '10118', 'city' => 'New York'], [], 'PurolatorExpressU.S.'],
            [['countryCode' => 'GB', 'stateProvince' => '', 'postalCode' => 'SW1A 1AA', 'city' => 'London'], [], 'PurolatorExpressInternational'],
            [[], ['PurolatorGround', 'PurolatorGroundU.S.'], 'PurolatorGround'],
            [['countryCode' => 'US', 'stateProvince' => 'NY', 'postalCode' => '10118', 'city' => 'New York'], ['PurolatorGround', 'PurolatorGroundU.S.'], 'PurolatorGroundU.S.'],
        ];

        foreach ($cases as [$to, $allowed, $expected]) {
            $this->transport->queueFixture('purolator/token.json');
            $this->transport->queueFixture('purolator/estimate.json');

            $this->carrier(['allowedServiceCodes' => $allowed])->getRates($this->shipment($to));

            $payload = $this->payload($this->transport->lastRequest());
            $this->assertSame($expected, $payload['outboundShipment']['shipmentInformation']['serviceId']);
        }

        $this->assertSame('10118', $this->payload($this->transport->requests()[1])['outboundShipment']['receiverInformation']['postalZipCode']);
    }

    public function testRatesAreEstimateTotalsInCanadianDollars(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/estimate.json');

        $response = $this->carrier()->getRates($this->shipment());
        $rates = $response->getRates();

        $this->assertSame([], $response->getErrors());
        $this->assertSame(['PurolatorExpress9AM', 'PurolatorExpress', 'PurolatorGround'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));

        $this->assertSame('Purolator Express', $rates[1]->getServiceName());
        $this->assertSame(81.0, (float)$rates[1]->getRate());
        $this->assertSame('CAD', $rates[1]->getCurrency());
        $this->assertSame(1, $rates[1]->getDeliveryDays());
        $this->assertSame('2026-12-15', $rates[1]->getDeliveryDate()->format('Y-m-d'));
        $this->assertSame(71.68, $rates[1]->getResponse()['subTotal']);

        $this->assertSame(31.33, (float)$rates[2]->getRate());
        $this->assertSame(4, $rates[2]->getDeliveryDays());
    }

    public function testAllowedServiceCodesFilterTheEstimates(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/estimate.json');

        $response = $this->carrier(['allowedServiceCodes' => ['PurolatorGround']])->getRates($this->shipment());

        $this->assertSame(['PurolatorGround'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $response->getRates()));
    }

    public function testEstimateErrorsAreCarrierFailures(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/estimate-error.json', 400);

        $response = $this->carrier()->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame("9001-13: Outbound: Billing account number '1234567' is invalid.", $response->getErrors()[0]);

        $failures = $response->getFailures();
        $this->assertSame(Failure::CATEGORY_CARRIER, $failures[0]->getCategory());
        $this->assertSame(400, $failures[0]->getStatusCode());
        $this->assertSame(Failure::CATEGORY_HTTP, $failures[1]->getCategory());
    }

    public function testARefusedTokenIsAnAuthenticationFailure(): void
    {
        $this->transport->queueFixture('purolator/unauthorized.json', 401);

        $response = $this->carrier()->getRates($this->shipment());

        $this->assertCount(1, $this->transport->requests());
        $this->assertSame([], $response->getRates());
        $this->assertSame('Unauthorized', $response->getErrors()[0]);

        $categories = array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures());
        $this->assertContains(Failure::CATEGORY_AUTHENTICATION, $categories);
    }

    public function testATokenResponseWithoutATokenIsAFailure(): void
    {
        $this->transport->queueJson(['token_type' => 'Bearer']);

        $response = $this->carrier()->getRates($this->shipment());

        $this->assertCount(1, $this->transport->requests());
        $this->assertStringContainsString('access token', implode(' ', $response->getErrors()));
    }

    public function testShipmentsMustLeaveFromCanada(): void
    {
        $response = $this->carrier()->getRates($this->shipment([], null, ['countryCode' => 'US', 'stateProvince' => 'NY', 'postalCode' => '10118']));

        $this->assertSame([], $this->transport->requests());
        $this->assertSame(['Purolator only ships from addresses in Canada.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
    }

    public function testCredentialsAreRequired(): void
    {
        $this->expectException(InvalidRequestException::class);

        $this->carrier(['accountNumber' => null])->getRates($this->shipment());
    }

    public function testLabelsCreateTheShipmentThenFetchItsLabel(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/shipment-created.json');
        $this->transport->queueFixture('purolator/documents.json');

        $rate = new Rate(['serviceCode' => 'PurolatorGround']);
        $response = $this->carrier()->getLabels($this->shipment(), $rate);

        [, $create, $documents] = $this->transport->requests();

        $this->assertSame('https://shipapi-sandbox.purolator.com/ship/v1/shipment', (string)$create->getUri());
        $this->assertSame([
            'lineOfBusiness' => 'Courier',
            'shipmentDocuments' => [
                'label' => ['outputType' => 'PDF', 'printerFormat' => 'Regular', 'responseType' => 'BASE64'],
            ],
            'outboundShipment' => [
                'paymentInformation' => [
                    'registeredAccountNumber' => '9999999999',
                    'billingAccountNumber' => '9999999999',
                    'paymentType' => 'SENDER',
                ],
                'pickupType' => 'DROPOFF',
                'senderInformation' => [
                    'companyName' => 'Shippy Test Inc.',
                    'attentionTo' => 'Sam Sender',
                    'streetAddress' => ['100 King Street West', 'Suite 200'],
                    'city' => 'Toronto',
                    'provinceStateCode' => 'ON',
                    'country' => 'CA',
                    'postalZipCode' => 'M5X1A9',
                    'phoneNumber' => '4165550100',
                ],
                'receiverInformation' => [
                    'companyName' => 'Jane Doe',
                    'streetAddress' => ['111 Wellington Street'],
                    'city' => 'Ottawa',
                    'provinceStateCode' => 'ON',
                    'country' => 'CA',
                    'postalZipCode' => 'K1A0A9',
                    'phoneNumber' => '6135550199',
                ],
                'shipmentInformation' => [
                    'descriptionOfGoods' => 'Books',
                    'serviceId' => 'PurolatorGround',
                    'unitOfMeasurement' => 'IMPERIAL',
                    'totalWeight' => 9,
                    'totalPackages' => 2,
                    'packageInformation' => [
                        ['packageWeight' => 3, 'packageLength' => 12, 'packageWidth' => 9, 'packageHeight' => 6, 'packageReference1' => 'ORDER-1001-1'],
                        ['packageWeight' => 6, 'packageLength' => 20, 'packageWidth' => 16, 'packageHeight' => 12],
                    ],
                ],
            ],
        ], $this->payload($create));

        $this->assertSame('https://shipapi-sandbox.purolator.com/ship/v1/documents', (string)$documents->getUri());
        $this->assertSame([
            'lineOfBusiness' => 'Courier',
            'documentCriteria' => [
                ['shipmentPIN' => '520000123456', 'documentType' => ['DomesticBillOfLading']],
            ],
        ], $this->payload($documents));

        $this->assertSame([], $response->getErrors());
        $labels = $response->getLabels();
        $this->assertCount(1, $labels);
        $this->assertSame('520000123456', $labels[0]->getTrackingNumber());
        $this->assertSame('520000123456', $labels[0]->getLabelId());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
        $this->assertSame(self::LABEL_PDF, base64_decode($labels[0]->getLabelData()));
        $this->assertSame($rate, $labels[0]->getRate());
    }

    public function testAThermalLabelInTheShipmentResponseIsUsed(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/shipment-with-label.json');

        $response = $this->carrier()->getLabels($this->shipment(), new Rate(['serviceCode' => 'PurolatorExpress']), ['format' => 'pdf', 'size' => '4x6']);

        $this->assertCount(2, $this->transport->requests());
        $this->assertSame('Thermal', $this->payload($this->transport->lastRequest())['shipmentDocuments']['label']['printerFormat']);
        $this->assertSame(self::LABEL_PDF, base64_decode($response->getLabels()[0]->getLabelData()));
    }

    public function testThermalLabelsAskForTheThermalDocument(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/shipment-created.json');
        $this->transport->queueFixture('purolator/documents.json');

        $response = $this->carrier()->getLabels($this->shipment(), new Rate(['serviceCode' => 'PurolatorExpress']), ['printerFormat' => 'thermal']);

        $documents = $this->transport->lastRequest();
        $this->assertSame(['DomesticBillOfLadingThermal'], $this->payload($documents)['documentCriteria'][0]['documentType']);

        // The documents response only has the regular label, so none is returned
        $this->assertSame([], $response->getLabels());
        $this->assertSame(['Purolator has no label for shipment 520000123456.'], $response->getErrors());
        $this->assertSame('520000123456', $response->getFailures()[0]->getReference());
    }

    public function testLabelOptionsAreAddedToTheShipment(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/shipment-with-label.json');

        $this->carrier()->getLabels($this->shipment(), new Rate(['serviceCode' => 'PurolatorExpress']), [
            'shipmentOptions' => ['SaturdayDelivery' => true, 'ResidentialSignatureDomestic' => 'true'],
            'shipmentDate' => '2026-12-14',
            'outboundShipment' => [
                'customerReferenceInformation' => ['shipmentReference1' => 'ORDER-1001'],
            ],
        ]);

        $payload = $this->payload($this->transport->lastRequest());

        $this->assertSame([
            ['optionId' => 'SaturdayDelivery', 'optionIdValue' => 'true'],
            ['optionId' => 'ResidentialSignatureDomestic', 'optionIdValue' => 'true'],
        ], $payload['outboundShipment']['shipmentInformation']['shipmentOptionsInformation']);
        $this->assertSame('2026-12-14', $payload['shipmentDate']);
        $this->assertSame(['shipmentReference1' => 'ORDER-1001'], $payload['outboundShipment']['customerReferenceInformation']);
        $this->assertArrayNotHasKey('shipmentOptions', $payload);
    }

    public function testLabelsAreOnlyForShipmentsWithinCanada(): void
    {
        $response = $this->carrier()->getLabels($this->shipment(['countryCode' => 'US', 'stateProvince' => 'NY', 'postalCode' => '10118', 'city' => 'New York']), new Rate(['serviceCode' => 'PurolatorExpressU.S.']));

        $this->assertSame([], $this->transport->requests());
        $this->assertSame(['Purolator labels are only available for shipments within Canada.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
    }

    public function testARejectedShipmentFetchesNoLabel(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/shipment-error.json', 400);

        $response = $this->carrier()->getLabels($this->shipment(), new Rate(['serviceCode' => 'PurolatorExpress']));

        $this->assertCount(2, $this->transport->requests());
        $this->assertSame([], $response->getLabels());
        $this->assertStringStartsWith('9001-254: Outbound: The billing account', $response->getErrors()[0]);
    }

    public function testAPendingLabelKeepsTheShipmentsTrackingNumber(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/shipment-created.json');
        $this->transport->queueFixture('purolator/documents-pending.json');

        $response = $this->carrier()->getLabels($this->shipment(), new Rate(['serviceCode' => 'PurolatorExpress']));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['Purolator has no label for shipment 520000123456 (Pending).'], $response->getErrors());
        $this->assertSame('520000123456', $response->getFailures()[0]->getReference());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
        $this->assertSame(520000123456, $response->getResponse()['shipmentDetails']['shipmentPIN']['value']);
    }

    public function testALabelUrlIsDownloaded(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueJson([
            'shipmentDetails' => ['shipmentPIN' => '520000123456'],
            'shipmentDocuments' => [
                ['shipmentPIN' => '520000123456', 'documents' => [['documentType' => 'DomesticBillOfLading', 'documentStatus' => 'Completed', 'url' => 'https://documents.example.com/520000123456.pdf']]],
            ],
        ]);
        $this->transport->queue(200, self::LABEL_PDF, ['Content-Type' => 'application/pdf']);

        $response = $this->carrier()->getLabels($this->shipment(), new Rate(['serviceCode' => 'PurolatorExpress']));

        $download = $this->transport->lastRequest();
        $this->assertSame('GET', $download->getMethod());
        $this->assertSame('https://documents.example.com/520000123456.pdf', (string)$download->getUri());
        $this->assertSame('', $download->getHeaderLine('Authorization'));
        $this->assertSame(self::LABEL_PDF, base64_decode($response->getLabels()[0]->getLabelData()));
    }

    public function testOnlyPdfLabelsAreSupported(): void
    {
        $this->expectException(UnsupportedLabelFormatException::class);

        $this->carrier()->getLabels($this->shipment(), new Rate(['serviceCode' => 'PurolatorExpress']), ['format' => 'zpl']);
    }

    public function testTrackingSendsEveryNumberInOneSearch(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/tracking-out-for-delivery.json');

        $carrier->getTrackingStatus(['5200 0012 3456', '520000999999']);

        $request = $this->transport->lastRequest();
        $this->assertSame('https://shipapi-sandbox.purolator.com/track/v1/shipment', (string)$request->getUri());
        $this->assertSame([
            'language' => 'en',
            'search' => [
                ['trackingId' => '520000123456'],
                ['trackingId' => '520000999999'],
            ],
        ], $this->payload($request));
    }

    public function testTrackingSearchesInBatches(): void
    {
        $numbers = array_map(fn($index) => (string)(520000100000 + $index), range(1, 26));
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/tracking-not-found.json');
        $this->transport->queueFixture('purolator/tracking-not-found.json');

        $response = $this->carrier()->getTrackingStatus($numbers);

        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);
        $this->assertCount(25, $this->payload($requests[1])['search']);
        $this->assertCount(1, $this->payload($requests[2])['search']);
        $this->assertCount(26, $response->getTracking());
    }

    public function testTrackingOutForDelivery(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/tracking-out-for-delivery.json');

        $response = $this->carrier()->getTrackingStatus(['520000123456']);
        $tracking = $response->getTracking()[0];

        $this->assertSame([], $response->getErrors());
        $this->assertSame('520000123456', $tracking->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking->getStatus());
        $this->assertSame('Out for Delivery', $tracking->getStatusDetail());
        $this->assertSame('2026-12-15', $tracking->getEstimatedDelivery()->format('Y-m-d'));
        $this->assertNull($tracking->getSignedBy());

        // Newest first
        $details = $tracking->getDetails();
        $this->assertSame(['On vehicle for delivery', 'Arrived at sort facility', 'Picked up by Purolator'], array_map(fn(TrackingDetail $detail) => $detail->getDescription(), $details));
        $this->assertSame([Tracking::STATUS_OUT_FOR_DELIVERY, Tracking::STATUS_IN_TRANSIT, Tracking::STATUS_IN_TRANSIT], array_map(fn(TrackingDetail $detail) => $detail->getStatus(), $details));
        $this->assertSame('OTTAWA ON', $details[0]->getLocation());
    }

    public function testTrackingADeliveredShipmentAndItsPackages(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/tracking-delivered.json');

        $response = $this->carrier()->getTrackingStatus(['520000223451', '520000223469']);
        [$shipment, $package] = $response->getTracking();

        $this->assertSame(Tracking::STATUS_DELIVERED, $shipment->getStatus());
        $this->assertSame('J SMITH', $shipment->getSignedBy());
        // The shipment number tracks every package, so it lists all their events
        $this->assertCount(4, $shipment->getDetails());

        $this->assertSame('520000223469', $package->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $package->getStatus());
        $this->assertCount(2, $package->getDetails());
        $this->assertSame('Delivered to receiver', $package->getDetails()[0]->getDescription());
        $this->assertSame(Tracking::STATUS_DELIVERED, $package->getDetails()[0]->getStatus());
        $this->assertSame('VANCOUVER BC', $package->getDetails()[0]->getLocation());
    }

    public function testTrackingANumberPurolatorDoesntKnow(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/tracking-not-found.json');

        $response = $this->carrier()->getTrackingStatus(['520000999999']);
        $tracking = $response->getTracking()[0];

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking->getStatus());
        $this->assertSame('3001: No tracking information was found for this number.', $tracking->getStatusDetail());
        $this->assertSame([], $tracking->getDetails());
    }

    public function testAFailedTrackingRequestIsUnknownForEachNumber(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueJson(['message' => 'Forbidden'], 403);

        $response = $this->carrier()->getTrackingStatus(['520000123456', '520000223451']);

        $this->assertSame([Tracking::STATUS_UNKNOWN, Tracking::STATUS_UNKNOWN], array_map(fn(Tracking $tracking) => $tracking->getStatus(), $response->getTracking()));
        $this->assertContains('Forbidden', $response->getErrors());
        $this->assertSame('520000123456', $response->getFailures()[0]->getReference());
    }

    public function testPickupPointsAreUnsupported(): void
    {
        $carrier = $this->carrier();
        $response = $carrier->getPickupPoints(new Address(['postalCode' => 'K1A 0A9', 'countryCode' => 'CA']));

        $this->assertFalse($carrier->canFetchPickupPoints());
        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame([], $this->transport->requests());
    }

    private function carrier(array $config = []): Purolator
    {
        // Tokens are cached for each client, so every carrier gets its own
        self::$clientCount++;

        return new Purolator(array_replace([
            'clientId' => 'client-' . self::$clientCount . '-' . uniqid(),
            'clientSecret' => 'client-secret',
            'apiKey' => 'api-key-123',
            'accountNumber' => ' 9999999999 ',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(array $to = [], ?array $packages = null, array $from = []): Shipment
    {
        return new Shipment([
            'from' => new Address(array_replace([
                'firstName' => 'Sam',
                'lastName' => 'Sender',
                'companyName' => 'Shippy Test Inc.',
                'street1' => '100 King Street West',
                'street2' => 'Suite 200',
                'city' => 'Toronto',
                'stateProvince' => 'ON',
                'postalCode' => 'M5X 1A9',
                'countryCode' => 'CA',
                'phone' => '+1 (416) 555-0100',
            ], $from)),
            'to' => new Address(array_replace([
                'firstName' => 'Jane',
                'lastName' => 'Doe',
                'street1' => '111 Wellington Street',
                'city' => 'Ottawa',
                'stateProvince' => 'on',
                'postalCode' => 'k1a 0a9',
                'countryCode' => 'CA',
                'phone' => '613-555-0199',
                'isResidential' => true,
            ], $to)),
            'packages' => $packages ?? [
                new Package(['weight' => '2.2', 'length' => '11.5', 'width' => '8.5', 'height' => '6', 'weightUnit' => 'lb', 'dimensionUnit' => 'in', 'reference' => 'ORDER/1001-1', 'description' => 'Books']),
                new Package(['weight' => '6', 'length' => '20', 'width' => '16', 'height' => '12', 'weightUnit' => 'lb', 'dimensionUnit' => 'in']),
            ],
        ]);
    }

    private function payload(RequestInterface $request): array
    {
        return json_decode((string)$request->getBody(), true) ?? [];
    }
}
