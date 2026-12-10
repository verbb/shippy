<?php
namespace verbb\shippy\tests\Unit;

use DateTime;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Query;
use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\DHLExpress;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class DHLExpressTest extends TestCase
{
    private FakeTransport $transport;
    private DHLExpress $carrier;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();

        $this->carrier = new DHLExpress([
            'username' => 'test-key',
            'password' => 'test-secret',
            'accountNumber' => '123456789',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    public function testRateCurrencyIsReadFromPriceCurrency(): void
    {
        // MyDHL 2.7.0 `totalPrice` entries carry `priceCurrency`, not `currency`
        $this->transport->queueJson([
            'products' => [
                [
                    'productName' => 'EXPRESS WORLDWIDE',
                    'productCode' => 'P',
                    'totalPrice' => [
                        ['currencyType' => 'BILLC', 'priceCurrency' => 'AUD', 'price' => 123.45],
                    ],
                ],
            ],
        ]);

        $rates = $this->carrier->getRates($this->shipment())->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('AUD', $rates[0]->getCurrency());
    }

    public function testFailedLabelRequestsKeepDhlsErrorWithoutALabel(): void
    {
        $this->transport->queueJson([
            'instance' => '/expressapi/shipments',
            'detail' => 'Missing or invalid receiver details',
            'title' => 'Unprocessable Entity',
            'message' => 'Unprocessable Entity',
            'status' => '422',
        ], 422);

        $response = $this->carrier->getLabels($this->shipment(), new Rate([
            'carrier' => $this->carrier,
            'serviceCode' => 'P',
        ]));

        $this->assertSame([], $response->getLabels());
        $this->assertCount(1, $response->getErrors());
        $this->assertStringStartsWith('422 Client error', $response->getErrors()[0]);
    }


    /**
     * @dataProvider blankShipDateProvider
     */
    public function testBlankShipDatesAreIgnored(mixed $value): void
    {
        // Postie sends `false` for a blank ship time, which used to throw a TypeError while creating the carrier
        $carrier = new DHLExpress(['shipDateTime' => $value]);

        $this->assertNull($carrier->getShipDateTime());
    }

    public static function blankShipDateProvider(): array
    {
        return [
            'false' => [false],
            'empty string' => [''],
            'null' => [null],
            'invalid string' => ['not a date'],
        ];
    }

    public function testShipDatesAcceptStringsAndImmutableDates(): void
    {
        $fromString = new DHLExpress(['shipDateTime' => '2027-01-04 10:30:00']);
        $fromImmutable = new DHLExpress(['shipDateTime' => new DateTimeImmutable('2027-01-05 09:00:00')]);
        $fromDateTime = new DHLExpress(['shipDateTime' => new DateTime('2027-01-06 08:00:00')]);

        $this->assertSame('2027-01-04 10:30:00', $fromString->getShipDateTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-05 09:00:00', $fromImmutable->getShipDateTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-06 08:00:00', $fromDateTime->getShipDateTime()->format('Y-m-d H:i:s'));
    }

    public function testPackagesAreSentToTheGramWithoutAPackagingType(): void
    {
        $this->transport->queueJson(['products' => []]);

        $this->carrier->getRates($this->shipment([
            new Package(['weight' => '1.4', 'width' => '10.25', 'length' => '20.5', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
        ]));

        $package = $this->lastPayload()['packages'][0];

        // Weights used to be sent as whole kilograms, so 1.4 kg was quoted as 1 kg
        $this->assertSame(1.4, $package['weight']);
        $this->assertSame(['length' => 20.5, 'width' => 10.25, 'height' => 5], $package['dimensions']);

        // `3BX` is DHL's own Box 3, which the spec says to send only for DHL packaging
        $this->assertArrayNotHasKey('typeCode', $package);
    }

    public function testRateAddressesKeepAnEmptyPostalCode(): void
    {
        $this->transport->queueJson(['products' => []]);

        $shipment = $this->shipment();
        $shipment->setTo(new Address(['street1' => '1 Queen\'s Road', 'city' => 'Hong Kong', 'postalCode' => '', 'countryCode' => 'HK']));

        $this->carrier->getRates($shipment);

        $receiver = $this->lastPayload()['customerDetails']['receiverDetails'];

        // `postalCode` is required, and may be empty for places without postcodes
        $this->assertSame('', $receiver['postalCode']);
        $this->assertSame('Hong Kong', $receiver['cityName']);
        $this->assertArrayNotHasKey('addressLine2', $receiver);
    }

    public function testRequestsSendTheApiVersion(): void
    {
        $this->transport->queueJson(['products' => []]);

        $this->carrier->getRates($this->shipment());

        $this->assertSame(DHLExpress::MYDHL_API_VERSION, $this->transport->lastRequest()->getHeaderLine('x-version'));
    }

    public function testRatesUseTheBillingCurrencyPrice(): void
    {
        $this->transport->queueJson([
            'products' => [
                [
                    'productName' => 'EXPRESS WORLDWIDE',
                    'productCode' => 'P',
                    'totalPrice' => [
                        ['currencyType' => 'PULCL', 'priceCurrency' => 'AUD', 'price' => 150],
                        ['currencyType' => 'BILLC', 'priceCurrency' => 'AUD', 'price' => 123.45],
                        ['currencyType' => 'BASEC', 'priceCurrency' => 'EUR', 'price' => 80.1],
                    ],
                ],
                [
                    'productName' => 'EXPRESS 12:00',
                    'productCode' => 'Y',
                    'totalPrice' => [
                        ['currencyType' => 'PULCL', 'priceCurrency' => 'AUD', 'price' => 175],
                    ],
                ],
            ],
        ]);

        $rates = $this->carrier->getRates($this->shipment())->getRates();

        $this->assertSame(123.45, (float)$rates[0]->getRate());
        $this->assertSame('AUD', $rates[0]->getCurrency());

        // Without a billing currency price, the first price is used
        $this->assertSame(175.0, (float)$rates[1]->getRate());
    }

    public function testLabelContactsFallBackAndLeaveOutEmptyFields(): void
    {
        $this->transport->queueJson(['shipmentTrackingNumber' => '1234567890', 'documents' => []], 201);

        $shipment = $this->shipment();
        $shipment->setFrom(new Address(['companyName' => 'Acme Pty Ltd', 'phone' => '0390000000', 'street1' => '1 Main St', 'city' => 'Melbourne', 'postalCode' => '3000', 'countryCode' => 'AU']));
        $shipment->setTo(new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'phone' => '+44 20 7946 0000', 'street1' => '1 High St', 'city' => 'London', 'postalCode' => 'SW1A 1AA', 'countryCode' => 'GB']));

        $this->carrier->getLabels($shipment, new Rate(['carrier' => $this->carrier, 'serviceCode' => 'P']));

        $payload = $this->lastPayload();

        // A business without a contact person, and a person without a business
        $this->assertSame(['phone' => '0390000000', 'companyName' => 'Acme Pty Ltd', 'fullName' => 'Acme Pty Ltd'], $payload['customerDetails']['shipperDetails']['contactInformation']);
        $this->assertSame(['phone' => '+44 20 7946 0000', 'companyName' => 'Jane Buyer', 'fullName' => 'Jane Buyer'], $payload['customerDetails']['receiverDetails']['contactInformation']);

        $this->assertSame('SW1A1AA', $payload['customerDetails']['receiverDetails']['postalAddress']['postalCode']);
        $this->assertEquals(2, $payload['content']['packages'][0]['weight']);
        $this->assertArrayNotHasKey('typeCode', $payload['content']['packages'][0]);
    }

    public function testTrackingUsesMyDhlWithoutAClientId(): void
    {
        $this->transport->queueJson([
            'shipments' => [
                [
                    'shipmentTrackingNumber' => '1234567890',
                    'status' => 'Success',
                    'events' => [
                        ['date' => '2027-01-04', 'time' => '13:56:21', 'typeCode' => 'PU', 'description' => 'Shipment picked up', 'serviceArea' => [['code' => 'SYD', 'description' => 'SYDNEY-AU']]],
                        ['date' => '2027-01-05', 'time' => '10:50:14', 'GMTOffset' => '+13:00', 'typeCode' => 'WC', 'description' => 'Shipment is out with courier for delivery', 'serviceArea' => [['code' => 'AKL', 'description' => 'AUCKLAND-NZ']]],
                    ],
                ],
                [
                    'shipmentTrackingNumber' => '2345678901',
                    'events' => [
                        ['date' => '2027-01-05', 'time' => '11:59:23', 'typeCode' => 'OK', 'description' => 'Delivered', 'serviceArea' => [['code' => 'AKL', 'description' => 'AUCKLAND-NZ']]],
                    ],
                ],
            ],
        ]);

        $response = $this->carrier->getTrackingStatus(['1234567890', '2345678901', '9999999999']);
        $request = $this->transport->lastRequest();

        // One MyDHL request with the same Basic auth credentials as rates and labels
        $this->assertCount(1, $this->transport->requests());
        $this->assertSame('/mydhlapi/test/tracking', $request->getUri()->getPath());
        $this->assertSame(['1234567890', '2345678901', '9999999999'], Query::parse($request->getUri()->getQuery())['shipmentTrackingNumber']);
        $this->assertStringStartsWith('Basic ', $request->getHeaderLine('Authorization'));
        $this->assertTrue($this->carrier->canFetchTrackingStatus());

        $tracking = $response->getTracking();
        $this->assertCount(3, $tracking);

        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking[0]->getStatus());
        $this->assertSame('Shipment is out with courier for delivery', $tracking[0]->getStatusDetail());
        $this->assertCount(2, $tracking[0]->getDetails());
        $this->assertSame('AUCKLAND-NZ', $tracking[0]->getDetails()[0]->getLocation());
        $this->assertSame('2027-01-05T10:50:14+13:00', $tracking[0]->getDetails()[0]->getDate()->format('c'));
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking[0]->getDetails()[1]->getStatus());

        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[1]->getStatus());

        // Numbers MyDHL didn't return are reported as not found
        $this->assertSame('9999999999', $tracking[2]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[2]->getStatus());
        $this->assertSame([], $response->getErrors());
    }

    public function testMyDhlTrackingAsksForEachEventsGmtOffset(): void
    {
        $this->transport->queueJson(['shipments' => []]);

        $this->carrier->getTrackingStatus(['1234567890']);

        $query = Query::parse($this->transport->lastRequest()->getUri()->getQuery());
        $this->assertSame('true', $query['requestGMTOffsetPerEvent']);
    }

    public function testMyDhlEventsListedNewestFirstAreReadFromTheLatest(): void
    {
        // DHL's examples are oldest first, but other MyDHL clients read events newest first
        $this->transport->queueJson([
            'shipments' => [
                [
                    'shipmentTrackingNumber' => '1234567890',
                    'events' => [
                        ['date' => '2027-01-05', 'time' => '11:59:23', 'GMTOffset' => '+13:00', 'typeCode' => 'OK', 'description' => 'Delivered'],
                        ['date' => '2027-01-05', 'time' => '08:10:00', 'GMTOffset' => '+13:00', 'typeCode' => 'WC', 'description' => 'With delivering courier'],
                        ['date' => '2027-01-04', 'time' => '13:56:21', 'GMTOffset' => '+11:00', 'typeCode' => 'PU', 'description' => 'Shipment picked up'],
                    ],
                ],
                [
                    'shipmentTrackingNumber' => '2345678901',
                    'events' => [
                        ['date' => '2027-01-05', 'time' => '11:59:23', 'typeCode' => 'OK', 'description' => 'Delivered'],
                        ['date' => '2027-01-04', 'time' => '13:56:21', 'typeCode' => 'PU', 'description' => 'Shipment picked up'],
                    ],
                ],
            ],
        ]);

        $tracking = $this->carrier->getTrackingStatus(['1234567890', '2345678901'])->getTracking();

        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
        $this->assertSame('Delivered', $tracking[0]->getStatusDetail());
        $this->assertSame(['Delivered', 'With delivering courier', 'Shipment picked up'], array_map(fn($detail) => $detail->getDescription(), $tracking[0]->getDetails()));

        // Without GMT offsets, the list is only reversed when it's oldest first
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[1]->getStatus());
        $this->assertSame('Delivered', $tracking[1]->getDetails()[0]->getDescription());
    }

    public function testMyDhlEventsAtTheSameTimeKeepTheirOrder(): void
    {
        $this->transport->queueJson([
            'shipments' => [
                [
                    'shipmentTrackingNumber' => '1234567890',
                    'events' => [
                        ['date' => '2027-01-05', 'time' => '10:00:00', 'GMTOffset' => '+13:00', 'typeCode' => 'AR', 'description' => 'Arrived'],
                        ['date' => '2027-01-05', 'time' => '10:00:00', 'GMTOffset' => '+13:00', 'typeCode' => 'WC', 'description' => 'With delivering courier'],
                    ],
                ],
            ],
        ]);

        $tracking = $this->carrier->getTrackingStatus(['1234567890'])->getTracking();

        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking[0]->getStatus());
    }

    /**
     * @dataProvider myDhlEventCodes
     */
    public function testMyDhlEventCodesMapToStatuses(string $typeCode, string $status): void
    {
        $this->transport->queueJson([
            'shipments' => [
                ['shipmentTrackingNumber' => '1234567890', 'events' => [['date' => '2027-01-05', 'time' => '10:00:00', 'typeCode' => $typeCode]]],
            ],
        ]);

        $tracking = $this->carrier->getTrackingStatus(['1234567890'])->getTracking();

        $this->assertSame($status, $tracking[0]->getStatus());
    }

    public function myDhlEventCodes(): array
    {
        // Customer-visible codes from the MyDHL reference data (`trackingEventCode`)
        return [
            'information received' => ['DUMMY_PU', Tracking::STATUS_PRE_TRANSIT],
            'in clearance' => ['IC', Tracking::STATUS_IN_TRANSIT],
            'broker release' => ['BR', Tracking::STATUS_IN_TRANSIT],
            'clearance delay' => ['CD', Tracking::STATUS_IN_TRANSIT],
            'uncontrollable clearance delay' => ['UD', Tracking::STATUS_IN_TRANSIT],
            'forward destination' => ['FD', Tracking::STATUS_IN_TRANSIT],
            'transfer' => ['TR', Tracking::STATUS_IN_TRANSIT],
            'agreed delivery' => ['AD', Tracking::STATUS_IN_TRANSIT],
            'not delivered' => ['ND', Tracking::STATUS_FAILURE],
            'missed delivery cycle' => ['MD', Tracking::STATUS_FAILURE],
            'shipment stopped' => ['SS', Tracking::STATUS_FAILURE],
            'destroyed' => ['DS', Tracking::STATUS_FAILURE],
            'delivered' => ['OK', Tracking::STATUS_DELIVERED],
        ];
    }

    public function testEachLabelPageIsItsOwnLabel(): void
    {
        // DHL's `linkLabelsByPieces` example, with one label document per piece
        $this->transport->queueJson([
            'shipmentTrackingNumber' => '5374534616',
            'documents' => [
                ['imageFormat' => 'PDF', 'content' => 'cGllY2Ux', 'typeCode' => 'label', 'packageReferenceNumber' => 1],
                ['imageFormat' => 'PDF', 'content' => 'cGllY2Uy', 'typeCode' => 'label', 'packageReferenceNumber' => 2],
                ['imageFormat' => 'PDF', 'content' => 'd2F5YmlsbA==', 'typeCode' => 'waybillDoc'],
            ],
        ], 201);

        $rate = new Rate(['carrier' => $this->carrier, 'serviceCode' => 'P']);
        $labels = $this->carrier->getLabels($this->shipment(), $rate)->getLabels();

        $this->assertCount(2, $labels);
        $this->assertSame(['cGllY2Ux', 'cGllY2Uy'], array_map(fn($label) => $label->getLabelData(), $labels));
        $this->assertSame(['5374534616', '5374534616'], array_map(fn($label) => $label->getTrackingNumber(), $labels));
    }

    public function testServiceNamesMatchDhlsProductCodes(): void
    {
        $services = DHLExpress::getServiceCodes();

        $this->assertSame('Express Domestic 12:00', $services['1']);
        $this->assertSame('Parcel Product', $services['9']);
        $this->assertSame('Express Domestic 9:00', $services['I']);
        $this->assertSame('Express Domestic 10:30', $services['O']);
        $this->assertSame('Globalmail', $services['R']);
        $this->assertSame('Economy Breakbulk', $services['A']);
    }

    public function testMyDhlTrackingReportsNoShipmentsFound(): void
    {
        $this->transport->queueJson([
            'instance' => '/expressapi/tracking',
            'detail' => 'No Shipments Found for shipmentTrackingNumber | 9999999999',
            'title' => 'Not data found',
            'message' => 'Not data found',
            'status' => '404',
        ], 404);

        $response = $this->carrier->getTrackingStatus(['9999999999']);

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $response->getTracking()[0]->getStatus());
        $this->assertCount(1, $response->getFailures());
        $this->assertSame(404, $response->getFailures()[0]->getStatusCode());
    }

    public function testTrackingUsesTheUnifiedApiWithAClientId(): void
    {
        $carrier = new DHLExpress([
            'clientId' => 'unified-key',
            'username' => 'test-key',
            'password' => 'test-secret',
            'httpHandler' => $this->transport->handler(),
        ]);

        $this->transport->queueJson(['shipments' => [['id' => '1234567890', 'status' => ['statusCode' => 'delivered'], 'events' => []]]]);

        $tracking = $carrier->getTrackingStatus(['1234567890'])->getTracking();
        $request = $this->transport->lastRequest();

        $this->assertSame('api-eu.dhl.com', $request->getUri()->getHost());
        $this->assertSame('unified-key', $request->getHeaderLine('DHL-API-Key'));
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
    }

    public function testTrackingNeedsCredentials(): void
    {
        $carrier = new DHLExpress(['accountNumber' => '123456789']);

        $this->assertFalse($carrier->canFetchTrackingStatus());
    }

    private function shipment(?array $packages = null): Shipment
    {
        return new Shipment([
            'from' => new Address(['street1' => '1 Main St', 'city' => 'Melbourne', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'street1' => '1 High St', 'city' => 'London', 'postalCode' => 'SW1A 1AA', 'countryCode' => 'GB']),
            'packages' => $packages ?? [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }

    private function lastPayload(): array
    {
        return json_decode((string)$this->transport->lastRequest()->getBody(), true);
    }
}
