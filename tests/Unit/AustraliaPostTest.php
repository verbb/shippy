<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\AbstractCarrier;
use verbb\shippy\carriers\AustraliaPost;
use verbb\shippy\events\LabelEvent;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class AustraliaPostTest extends TestCase
{
    private FakeTransport $transport;
    private AustraliaPost $carrier;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();

        $this->carrier = new AustraliaPost([
            'apiKey' => 'test-key',
            'password' => 'test-password',
            'accountNumber' => '1234567890',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    public function testRejectedShipmentsKeepTheirErrors(): void
    {
        $this->transport->queueJson([
            'errors' => [
                [
                    'code' => '44013',
                    'name' => 'PRODUCT_NOT_AVAILABLE',
                    'message' => 'The product 3D55 is not available for the charge account 1234567890.',
                ],
            ],
        ], 400);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertCount(2, $response->getErrors());
        $this->assertSame('44013: The product 3D55 is not available for the charge account 1234567890.', $response->getErrors()[0]);
        $this->assertStringStartsWith('400 Client error', $response->getErrors()[1]);
        $this->assertCount(1, $this->transport->requests());

        $failures = $response->getFailures();
        $this->assertSame(Failure::CATEGORY_CARRIER, $failures[0]->getCategory());
        $this->assertSame(Failure::OPERATION_LABELS, $failures[0]->getOperation());
        $this->assertSame(Failure::CATEGORY_HTTP, $failures[1]->getCategory());
    }

    public function testLabelsFireLabelEventsAndReportLabelFailures(): void
    {
        $rateEvents = 0;
        $labelEvents = 0;

        $this->carrier->on(AbstractCarrier::EVENT_BEFORE_FETCH_RATES, function() use (&$rateEvents) {
            $rateEvents++;
        });

        $this->carrier->on(AbstractCarrier::EVENT_BEFORE_FETCH_LABELS, function(LabelEvent $event) use (&$labelEvents) {
            $labelEvents++;
        });

        $this->transport->queueJson(['errors' => [['code' => '40002', 'message' => 'A mandatory field is missing.']]], 400);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame(0, $rateEvents);
        $this->assertSame(1, $labelEvents);
        $this->assertSame(Failure::OPERATION_LABELS, $response->getFailures()[0]->getOperation());
    }

    public function testLabelsUseTheConsignmentOfTheShipmentTheyCover(): void
    {
        $this->queueShipments();

        // Labels list only their shipment IDs, without items
        $this->transport->queueJson([
            'labels' => [
                [
                    'request_id' => 'request-1',
                    'status' => 'AVAILABLE',
                    'url' => 'https://labels.test/request-1.pdf',
                    'shipment_ids' => ['shipment-1'],
                ],
            ],
        ]);

        $this->transport->queue(200, '%PDF-1.4');

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $response->getLabels());
        $this->assertSame('2JD541234567', $response->getLabels()[0]->getTrackingNumber());
    }

    public function testLabelRequestsMatchTheShippingApiReference(): void
    {
        $this->queueShipments();
        $this->transport->queueJson(['labels' => []]);

        $shipment = $this->shipment();
        $shipment->getTo()->setFirstName('Jacqueline-Anne');
        $shipment->getTo()->setLastName('Montgomery-Fitzwilliam');
        $shipment->getTo()->setCompanyName('Buyer Pty Ltd');
        $shipment->getTo()->setStreet1('');
        $shipment->getTo()->setStreet2('Unit 4');
        $shipment->getTo()->setStreet3('1 High St');
        $shipment->getPackages()[0]->setLength('20.456');

        $this->carrier->getLabels($shipment, $this->rate());

        [$shipmentsRequest, $labelsRequest] = $this->transport->requests();
        $shipmentPayload = json_decode((string)$shipmentsRequest->getBody(), true)['shipments'][0];
        $labelPayload = json_decode((string)$labelsRequest->getBody(), true);

        $this->assertSame('Jacqueline-Anne Montgomery-Fitzwill', $shipmentPayload['to']['name']);
        $this->assertSame('Buyer Pty Ltd', $shipmentPayload['to']['business_name']);
        $this->assertSame(['Unit 4', '1 High St'], $shipmentPayload['to']['lines']);
        $this->assertArrayNotHasKey('business_name', $shipmentPayload['from']);
        $this->assertSame('20.5', $shipmentPayload['items'][0]['length']);
        $this->assertSame('2.000', $shipmentPayload['items'][0]['weight']);

        $this->assertSame([0], array_keys($labelPayload['preferences']));
        $this->assertSame('PRINT', $labelPayload['preferences'][0]['type']);
        $this->assertSame([['shipment_id' => 'shipment-1']], $labelPayload['shipments']);
    }

    public function testShippingRatesAreTheTotalForEveryItem(): void
    {
        $this->transport->queueJson([
            'items' => [
                [
                    'prices' => [
                        ['product_id' => '3D55', 'product_type' => 'Parcel Post', 'calculated_price' => 9.5],
                        ['product_id' => '3J55', 'product_type' => 'Express Post', 'calculated_price' => 14],
                    ],
                ],
                [
                    'prices' => [
                        ['product_id' => '3D55', 'product_type' => 'Parcel Post', 'calculated_price' => 11.25],
                    ],
                ],
            ],
        ]);

        $response = $this->carrier->getRates($this->shipment(2));

        $rates = $response->getRates();
        $this->assertCount(1, $rates);
        $this->assertSame('3D55', $rates[0]->getServiceCode());
        $this->assertSame('Parcel Post', $rates[0]->getServiceName());
        $this->assertSame('20.75', $rates[0]->getRate());
    }

    public function testShippingRateWeightsKeepThreeDecimalPlaces(): void
    {
        $this->transport->queueJson(['items' => []]);

        $shipment = $this->shipment();
        $shipment->getPackages()[0]->setWeight('0.54');

        $this->carrier->getRates($shipment);

        $payload = json_decode((string)$this->transport->requests()[0]->getBody(), true);
        $this->assertSame('0.540', $payload['items'][0]['weight']);
    }

    public function testShippingRateItemErrorsAreReported(): void
    {
        $this->transport->queueJson([
            'items' => [
                [
                    'errors' => [
                        ['code' => '42007', 'name' => 'MAX_WEIGHT_EXCEEDED', 'message' => 'The weight exceeds the maximum.'],
                    ],
                ],
            ],
        ]);

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(['42007: The weight exceeds the maximum.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
    }

    public function testPostageRatesQuoteEachPackage(): void
    {
        $carrier = $this->postageCarrier();

        $this->transport->queueJson(['services' => ['service' => [
            ['code' => 'AUS_PARCEL_REGULAR', 'name' => 'Parcel Post', 'price' => '18.50'],
            ['code' => 'AUS_PARCEL_EXPRESS', 'name' => 'Express Post', 'price' => '25.00'],
        ]]]);

        $this->transport->queueJson(['services' => ['service' => [
            'code' => 'AUS_PARCEL_REGULAR', 'name' => 'Parcel Post', 'price' => '20.10',
        ]]]);

        $response = $carrier->getRates($this->shipment(2));

        $requests = $this->transport->requests();
        $this->assertCount(2, $requests);
        parse_str($requests[0]->getUri()->getQuery(), $query);
        $this->assertSame('5.0', $query['height']);
        $this->assertSame('2.0', $query['weight']);

        $rates = $response->getRates();
        $this->assertCount(1, $rates);
        $this->assertSame('AUS_PARCEL_REGULAR', $rates[0]->getServiceCode());
        $this->assertSame('38.60', $rates[0]->getRate());
    }

    public function testPostageRatesForASinglePackageAreUnchanged(): void
    {
        $carrier = $this->postageCarrier();

        $this->transport->queueJson(['services' => ['service' => [
            'code' => 'AUS_PARCEL_REGULAR', 'name' => 'Parcel Post', 'price' => '18.50',
        ]]]);

        $response = $carrier->getRates($this->shipment());

        $this->assertCount(1, $this->transport->requests());
        $this->assertSame('18.50', $response->getRates()[0]->getRate());
        $this->assertSame('AUS_PARCEL_REGULAR', $response->getResponse()['services']['service']['code']);
    }

    public function testPostageErrorsAreReported(): void
    {
        $carrier = $this->postageCarrier();

        $this->transport->queueJson(['error' => ['errorMessage' => 'Please enter a valid To postcode.']], 404);

        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame('Please enter a valid To postcode.', $response->getErrors()[0]);
    }

    public function testInternationalPostageRatesUseInternationalServiceNames(): void
    {
        $carrier = $this->postageCarrier();

        $this->transport->queueJson(['services' => ['service' => [
            'code' => 'INT_PARCEL_STD_OWN_PACKAGING', 'name' => 'Standard', 'price' => '40.00',
        ]]]);

        $shipment = $this->shipment();
        $shipment->getTo()->setCountryCode('NZ');

        $response = $carrier->getRates($shipment);

        $this->assertSame('International Standard', $response->getRates()[0]->getServiceName());
    }

    public function testConsignmentTrackingUsesItsArticles(): void
    {
        $this->transport->queueJson([
            'tracking_results' => [
                [
                    'tracking_id' => '2JD541234567',
                    'status' => 'Track items for detailed delivery information',
                    'trackable_items' => [
                        [
                            'consignment_id' => '2JD541234567',
                            'items' => [
                                [
                                    'article_id' => '2JD541234567FPP00001',
                                    'status' => 'In transit',
                                    'events' => [
                                        ['location' => 'MELBOURNE VIC', 'description' => 'Item processed', 'date' => '2026-12-09T10:00:00+11:00'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $response = $this->carrier->getTrackingStatus(['2JD541234567']);

        $tracking = $response->getTracking()[0];
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking->getStatus());
        $this->assertCount(1, $tracking->getDetails());
        $this->assertSame('Item processed', $tracking->getDetails()[0]->getDescription());
    }

    public function testStarTrackConsignmentsUseTheirOwnStatusAndEvents(): void
    {
        $this->transport->queueJson([
            'tracking_results' => [
                [
                    'tracking_id' => 'ZQK10002345',
                    'consignment' => [
                        'status' => 'Delivered in Full',
                        'events' => [
                            ['location' => 'ADL', 'description' => 'Item Delivered', 'date' => '2026-12-08T13:20:00+10:30'],
                        ],
                    ],
                    'trackable_items' => [
                        [
                            'article_id' => 'ZQK10002345FPP00001',
                            'product_type' => 'FPP',
                            'status' => 'Item Delivered',
                            'events' => [
                                ['location' => 'ADL', 'description' => 'On Board for Delivery', 'date' => '2026-12-08T08:05:00+10:30'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $tracking = $this->carrier->getTrackingStatus(['ZQK10002345'])->getTracking()[0];

        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking->getStatus());
        $this->assertSame(['Item Delivered', 'On Board for Delivery'], array_map(fn($detail) => $detail->getDescription(), $tracking->getDetails()));
    }

    /**
     * @dataProvider starTrackStatuses
     */
    public function testStarTrackStatusesAreMapped(string $status, string $expected): void
    {
        $this->transport->queueJson([
            'tracking_results' => [
                ['tracking_id' => 'ZQK10002345', 'consignment' => ['status' => $status, 'events' => []]],
            ],
        ]);

        $tracking = $this->carrier->getTrackingStatus(['ZQK10002345'])->getTracking()[0];

        $this->assertSame($expected, $tracking->getStatus());
    }

    public function starTrackStatuses(): array
    {
        return [
            ['Unconfirmed', Tracking::STATUS_PENDING],
            ['Confirmed', Tracking::STATUS_PRE_TRANSIT],
            ['Ready for Pickup', Tracking::STATUS_PRE_TRANSIT],
            ['Picked Up', Tracking::STATUS_IN_TRANSIT],
            ['At Delivery Depot', Tracking::STATUS_IN_TRANSIT],
            ['Booked In', Tracking::STATUS_IN_TRANSIT],
            ['Partial Delivery', Tracking::STATUS_IN_TRANSIT],
            ['On Board for Delivery', Tracking::STATUS_OUT_FOR_DELIVERY],
            ['Delivered in Full', Tracking::STATUS_DELIVERED],
            ['Item Delivered', Tracking::STATUS_DELIVERED],
            ['Unsuccessful Delivery', Tracking::STATUS_FAILURE],
            ['To be Re-Delivered', Tracking::STATUS_FAILURE],
            ['Deleted', Tracking::STATUS_CANCELLED],
        ];
    }

    public function testTrackingErrorsWithoutAMessageUseTheirName(): void
    {
        $this->transport->queueJson([
            'tracking_results' => [
                ['tracking_id' => 'AB0000', 'errors' => [['code' => 'ESB-10001', 'name' => 'Invalid tracking ID']]],
            ],
        ]);

        $tracking = $this->carrier->getTrackingStatus(['AB0000'])->getTracking()[0];

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking->getStatus());
        $this->assertSame('Invalid tracking ID', $tracking->getErrors()[0]['description']);
    }

    public function testRateLimitErrorsKeepTheirCode(): void
    {
        $this->transport->queueJson(['errors' => [['message' => 'Too many requests', 'error_code' => 'API_002', 'error_name' => 'Too many requests']]], 429);

        $response = $this->carrier->getTrackingStatus(['AB00000001']);

        $this->assertSame('API_002: Too many requests', $response->getErrors()[0]);
        $this->assertSame('API_002', $response->getFailures()[0]->getCode());
    }

    public function testTrackingSendsAtMostTenNumbersPerRequest(): void
    {
        $numbers = array_map(fn($i) => 'AB' . str_pad((string)$i, 8, '0', STR_PAD_LEFT), range(1, 12));

        $this->transport->queueJson(['tracking_results' => array_map(fn($number) => ['tracking_id' => $number, 'status' => 'Delivered'], array_slice($numbers, 0, 10))]);
        $this->transport->queueJson(['errors' => [['code' => 'ESB-20010', 'message' => 'System error']]], 500);

        $response = $this->carrier->getTrackingStatus($numbers);

        $requests = $this->transport->requests();
        $this->assertCount(2, $requests);
        parse_str($requests[1]->getUri()->getQuery(), $query);
        $this->assertSame('AB00000011,AB00000012', $query['tracking_ids']);

        $this->assertCount(10, $response->getTracking());
        $this->assertSame('ESB-20010: System error', $response->getErrors()[0]);
        $this->assertSame('AB00000011,AB00000012', $response->getFailures()[0]->getReference());
    }

    public function testTrackingAndLabelsNeedShippingCredentials(): void
    {
        $carrier = $this->postageCarrier();

        $this->assertTrue($carrier->canFetchRates());
        $this->assertFalse($carrier->canFetchTrackingStatus());
        $this->assertFalse($carrier->canCreateLabels());
        $this->assertTrue($this->carrier->canFetchTrackingStatus());
        $this->assertTrue($this->carrier->canCreateLabels());

        // A Postage Assessment Calculator key alone is a configuration failure, without a request
        $response = $carrier->getTrackingStatus(['2JD541234567']);

        $this->assertSame([], $response->getTracking());
        $this->assertCount(1, $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame(Failure::OPERATION_TRACKING, $response->getFailures()[0]->getOperation());
        $this->assertSame([], $this->transport->requests());
    }

    public function testTrackingWithoutAnApiKeyThrows(): void
    {
        $carrier = new AustraliaPost([
            'httpHandler' => $this->transport->handler(),
        ]);

        $this->expectException(InvalidRequestException::class);

        $carrier->getTrackingStatus(['2JD541234567']);
    }

    public function testShortAccountNumbersArePadded(): void
    {
        $this->carrier->setAccountNumber('1234567');
        $this->transport->queueJson(['items' => []]);

        $this->carrier->getRates($this->shipment());

        $this->assertSame('0001234567', $this->transport->lastRequest()->getHeaderLine('Account-Number'));
    }

    public function testStarTrackAccountNumbersAreUnchanged(): void
    {
        $this->carrier->setAccountNumber('10123456');
        $this->transport->queueJson(['items' => []]);

        $this->carrier->getRates($this->shipment());

        $this->assertSame('10123456', $this->transport->lastRequest()->getHeaderLine('Account-Number'));
    }

    public function testLabelsWithoutAUrlAreReportedInsteadOfDownloaded(): void
    {
        $this->transport->queueJson([
            'shipments' => [
                [
                    'shipment_id' => 'shipment-1',
                    'items' => [
                        ['item_id' => 'item-1', 'tracking_details' => ['consignment_id' => '2JD541234567']],
                    ],
                ],
                [
                    'shipment_id' => 'shipment-2',
                    'items' => [
                        ['item_id' => 'item-2', 'tracking_details' => ['consignment_id' => '2JD549876543']],
                    ],
                ],
            ],
        ], 201);

        $this->transport->queueJson([
            'labels' => [
                [
                    'request_id' => 'request-1',
                    'status' => 'AVAILABLE',
                    'url' => 'https://labels.test/request-1.pdf',
                    'shipments' => [['shipment_id' => 'shipment-1', 'items' => [['item_id' => 'item-1']]]],
                ],
                [
                    'request_id' => 'request-2',
                    'status' => 'PENDING',
                    'shipments' => [['shipment_id' => 'shipment-2', 'items' => [['item_id' => 'item-2']]]],
                ],
            ],
        ]);

        $this->transport->queue(200, '%PDF-1.4');

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $labels = $response->getLabels();
        $this->assertCount(1, $labels);
        $this->assertSame('2JD541234567', $labels[0]->getTrackingNumber());
        $this->assertSame(base64_encode('%PDF-1.4'), $labels[0]->getLabelData());
        $this->assertSame(['Label request-2 has status PENDING.'], $response->getErrors());
    }

    public function testFailedLabelDownloadsAreReportedInsteadOfReturnedAsLabels(): void
    {
        $this->transport->queueJson([
            'shipments' => [
                [
                    'shipment_id' => 'shipment-1',
                    'items' => [
                        ['item_id' => 'item-1', 'tracking_details' => ['consignment_id' => '2JD541234567']],
                    ],
                ],
            ],
        ], 201);

        $this->transport->queueJson([
            'labels' => [
                [
                    'request_id' => 'request-1',
                    'status' => 'AVAILABLE',
                    'url' => 'https://labels.test/request-1.pdf',
                    'shipments' => [['shipment_id' => 'shipment-1', 'items' => [['item_id' => 'item-1']]]],
                ],
            ],
        ]);

        $this->transport->queue(404, 'Not Found');

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertCount(1, $response->getErrors());
        $this->assertStringStartsWith('404 ', $response->getErrors()[0]);

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_HTTP, $failure->getCategory());
        $this->assertSame(Failure::OPERATION_LABELS, $failure->getOperation());
        $this->assertSame('2JD541234567', $failure->getReference());
    }

    public function testRecordedLabelsReturnTheConsignmentAndFile(): void
    {
        $labelEvents = 0;

        $this->carrier->on(AbstractCarrier::EVENT_AFTER_FETCH_LABELS, function() use (&$labelEvents) {
            $labelEvents++;
        });

        $this->transport->queueFixture('australia-post/shipments.json', 201);
        $this->transport->queueFixture('australia-post/labels.json');
        $this->transport->queue(200, '%PDF-1.4', ['Content-Type' => 'application/pdf']);

        $response = $this->carrier->getLabels($this->shipment(2), $this->rate());

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $response->getLabels());
        $this->assertSame('111JD9366744', $response->getLabels()[0]->getTrackingNumber());
        $this->assertSame('4af11284-fcb8-4d7e-97c7-43d9ab4f61ef', $response->getLabels()[0]->getLabelId());
        $this->assertSame(3, $labelEvents);

        $payload = json_decode((string)$this->transport->requests()[0]->getBody(), true);
        $this->assertSame(['20.0', '10.0', '5.0'], [$payload['shipments'][0]['items'][0]['length'], $payload['shipments'][0]['items'][0]['width'], $payload['shipments'][0]['items'][0]['height']]);
    }

    public function testRecordedShipmentErrorsKeepTheirCode(): void
    {
        $this->transport->queueFixture('australia-post/shipments-product-error.json', 412);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertStringStartsWith('42012: The product 3D55 you have entered is not available', $response->getErrors()[0]);

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_CARRIER, $failure->getCategory());
        $this->assertSame('42012', $failure->getCode());
        $this->assertSame(412, $failure->getStatusCode());
    }

    public function testRecordedTrackingResponse(): void
    {
        $this->transport->queueFixture('australia-post/track-items.json');

        $response = $this->carrier->getTrackingStatus(['111JD9366743', '111JD936674301000931506', '7XX1000634011427']);

        $tracking = $response->getTracking();
        $this->assertCount(3, $tracking);
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
        $this->assertCount(9, $tracking[0]->getDetails());
        $this->assertSame('YERONG CREEK NSW', $tracking[0]->getDetails()[0]->getLocation());
    }

    public function testRecordedTooManyTrackingNumbersError(): void
    {
        $this->transport->queueFixture('australia-post/track-items-too-many.json', 400);

        $response = $this->carrier->getTrackingStatus(['7XX1000634011427']);

        $this->assertStringStartsWith('51101: The request must contain 10 or less', $response->getErrors()[0]);
        $this->assertSame('51101', $response->getFailures()[0]->getCode());
    }

    public function testRecordedItemPricesAreTotalled(): void
    {
        $this->transport->queueFixture('australia-post/item-prices.json');

        $rates = $this->carrier->getRates($this->shipment(2))->getRates();

        $this->assertCount(5, $rates);
        $this->assertSame('3K55', $rates[0]->getServiceCode());
        $this->assertSame('EXPRESS POST + SIGNATURE', $rates[0]->getServiceName());
        $this->assertSame('166.92', $rates[0]->getRate());
    }

    public function testRecordedPostageRates(): void
    {
        $this->transport->queueFixture('australia-post/pac-domestic.json');

        $rates = $this->postageCarrier()->getRates($this->shipment())->getRates();

        $this->assertCount(8, $rates);
        $this->assertSame(['AUS_PARCEL_EXPRESS', 'Express Post', '24.75'], [$rates[0]->getServiceCode(), $rates[0]->getServiceName(), $rates[0]->getRate()]);
    }

    public function testRecordedPostageErrorIsReported(): void
    {
        $this->transport->queueFixture('australia-post/pac-domestic-error.json', 404);

        $response = $this->postageCarrier()->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame('The maximum weight of a parcel is 22 kg.', $response->getErrors()[0]);
    }

    public function testShipmentPricesAreOptIn(): void
    {
        $this->assertFalse($this->carrier->getUseShipmentPrices());

        $this->carrier->setUseShipmentPrices(true);
        $this->transport->queueFixture('australia-post/shipment-prices.json');

        $rates = $this->carrier->getRates($this->shipment(2))->getRates();

        $request = $this->transport->lastRequest();
        $this->assertStringEndsWith('shipping/v1/prices/shipments', $request->getUri()->getPath());

        $payload = json_decode((string)$request->getBody(), true)['shipments'][0];
        $this->assertSame(['suburb' => 'Sydney', 'state' => 'NSW', 'postcode' => '2000'], $payload['to']);
        $this->assertArrayNotHasKey('product_id', $payload['items'][0]);

        // Totals include surcharges such as fuel
        $this->assertSame([['EL1', 'EL1', '21.44'], ['7E55', '7E55', '46.06'], ['3K55', '3K55', '68.04']], array_map(function($rate) {
            return [$rate->getServiceCode(), $rate->getServiceName(), $rate->getRate()];
        }, $rates));
    }

    public function testShippingRatesAreOnlyForAustralianDestinations(): void
    {
        $shipment = $this->shipment();
        $shipment->getTo()->setCountryCode('NZ');
        $shipment->getTo()->setPostalCode('1010');

        $response = $this->carrier->getRates($shipment);

        $this->assertSame([], $this->transport->requests());
        $this->assertSame([], $response->getRates());
        $this->assertSame(['Australia Post Shipping and Tracking rates are only available for destinations in Australia.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
    }

    public function testLabelsPrintEveryGroup(): void
    {
        $groups = $this->labelGroups();

        $this->assertSame(['Parcel Post', 'Express Post', 'International', 'Commercial', 'StarTrack', 'Startrack Courier', 'On Demand'], array_column($groups, 'group'));
        $this->assertSame(['A4-1pp'], array_values(array_unique(array_column($groups, 'layout'))));
        $this->assertSame(['group' => 'Parcel Post', 'layout' => 'A4-1pp', 'branded' => true, 'left_offset' => 0, 'top_offset' => 0], $groups[0]);
    }

    /**
     * @dataProvider groupLayoutProvider
     */
    public function testLayoutsAreValidForEachGroup(array $options, array $expected): void
    {
        $groups = $this->labelGroups($options);

        $this->assertSame($expected, array_column($groups, 'layout', 'group'));
    }

    public static function groupLayoutProvider(): array
    {
        return [
            'Australia Post layout' => [['layoutType' => 'A4-3pp'], [
                'Parcel Post' => 'A4-3pp',
                'Express Post' => 'A4-3pp',
                'International' => 'A4-1pp',
                'Commercial' => 'A4-1pp',
                'StarTrack' => 'A4-1pp',
                'Startrack Courier' => 'A4-1pp',
                'On Demand' => 'A4-1pp',
            ]],
            'StarTrack layout' => [['layoutType' => 'A4-2pp landscape'], [
                'Parcel Post' => 'A4-1pp',
                'Express Post' => 'A4-1pp',
                'International' => 'A4-1pp',
                'Commercial' => 'A4-1pp',
                'StarTrack' => 'A4-2pp landscape',
                'Startrack Courier' => 'A4-1pp',
                'On Demand' => 'A4-1pp',
            ]],
            'A6 layout' => [['layoutType' => 'a6-1pp'], [
                'Parcel Post' => 'a6-1pp',
                'Express Post' => 'a6-1pp',
                'International' => 'THERMAL-LABEL-A6-1PP',
                'Commercial' => 'a6-1pp',
                'StarTrack' => 'a6-1pp',
                'Startrack Courier' => 'a6-1pp',
                'On Demand' => 'a6-1pp',
            ]],
            'Layout per group' => [['layoutType' => 'A4-4pp', 'layoutTypes' => ['Express Post' => 'A4-3pp', 'StarTrack' => 'A4-2pp']], [
                'Parcel Post' => 'A4-4pp',
                'Express Post' => 'A4-3pp',
                'International' => 'A4-4pp',
                'Commercial' => 'A4-4pp',
                'StarTrack' => 'A4-2pp',
                'Startrack Courier' => 'A4-4pp',
                'On Demand' => 'A4-4pp',
            ]],
            'ZPL' => [['format' => 'ZPL'], [
                'Parcel Post' => 'THERMAL-LABEL-A6-1PP',
                'Express Post' => 'THERMAL-LABEL-A6-1PP',
                'International' => 'THERMAL-LABEL-A6-1PP',
                'Commercial' => 'THERMAL-LABEL-A6-1PP',
                'StarTrack' => 'A6-1pp',
            ]],
        ];
    }

    public function testRecordedLabelGroupErrorIsReported(): void
    {
        $this->queueShipments();
        $this->transport->queueFixture('australia-post/labels-group-error.json', 400);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertSame('400: Invalid print preference group. Check validity of group and format combination.', $response->getErrors()[0]);
        $this->assertSame(Failure::OPERATION_LABELS, $response->getFailures()[0]->getOperation());
    }

    public function testStarTrackIsOptIn(): void
    {
        $this->assertFalse($this->carrier->isStarTrack());

        $this->queueShipments();
        $this->transport->queueJson(['labels' => []]);
        $this->carrier->getLabels($this->shipment(), $this->rate());

        $payload = json_decode((string)$this->transport->requests()[0]->getBody(), true)['shipments'][0];
        $this->assertArrayNotHasKey('consolidate', $payload);
        $this->assertArrayNotHasKey('packaging_type', $payload['items'][0]);

        $this->transport->queueJson(['items' => []]);
        $this->carrier->getRates($this->shipment());

        $this->assertStringEndsWith('shipping/v1/prices/items', $this->transport->lastRequest()->getUri()->getPath());
    }

    public function testStarTrackLabelsSendPackagingTypesWithoutConsolidating(): void
    {
        $this->carrier->setIsStarTrack(true);
        $this->queueShipments();
        $this->transport->queueJson(['labels' => []]);

        $shipment = $this->shipment(3);
        $shipment->getPackages()[0]->setPackageType('sat');
        $shipment->getPackages()[1]->setPackageType('Medium Box');

        $this->carrier->getLabels($shipment, new Rate(['carrier' => $this->carrier, 'serviceCode' => 'EXP']));

        $payload = json_decode((string)$this->transport->requests()[0]->getBody(), true)['shipments'][0];
        $this->assertFalse($payload['consolidate']);
        $this->assertSame(['SAT', 'CTN', 'CTN'], array_column($payload['items'], 'packaging_type'));
        $this->assertSame('EXP', $payload['items'][0]['product_id']);
    }

    public function testStarTrackLabelsCanConsolidate(): void
    {
        $this->carrier->setIsStarTrack(true);
        $this->carrier->setStarTrackPackagingType('BAG');
        $this->queueShipments();
        $this->transport->queueJson(['labels' => []]);

        $this->carrier->getLabels($this->shipment(), $this->rate(), ['consolidate' => true]);

        $payload = json_decode((string)$this->transport->requests()[0]->getBody(), true)['shipments'][0];
        $this->assertTrue($payload['consolidate']);
        $this->assertSame('BAG', $payload['items'][0]['packaging_type']);
    }

    public function testStarTrackRatesUseShipmentPrices(): void
    {
        $carrier = new AustraliaPost([
            'apiKey' => 'test-key',
            'password' => 'test-password',
            'accountNumber' => '1234567',
            'isStarTrack' => true,
            'httpHandler' => $this->transport->handler(),
        ]);

        $this->transport->queueJson([
            'shipments' => [
                ['items' => [['product_id' => 'EXP']], 'shipment_summary' => ['total_cost' => 31.9]],
                ['items' => [['product_id' => 'PRM']], 'shipment_summary' => ['total_cost' => 44.55]],
                ['items' => [['product_id' => 'S10']], 'shipment_summary' => ['total_cost' => 12.1]],
            ],
        ]);

        $rates = $carrier->getRates($this->shipment(2))->getRates();

        $request = $this->transport->lastRequest();
        $this->assertStringEndsWith('shipping/v1/prices/shipments', $request->getUri()->getPath());
        $this->assertSame('1234567', $request->getHeaderLine('Account-Number'));

        $payload = json_decode((string)$request->getBody(), true)['shipments'][0];
        $this->assertSame(['suburb' => 'Melbourne', 'state' => 'VIC', 'postcode' => '3000'], $payload['from']);
        $this->assertSame(['CTN', 'CTN'], array_column($payload['items'], 'packaging_type'));

        $this->assertSame([['EXP', 'StarTrack Road Express', '31.9'], ['PRM', 'StarTrack Premium', '44.55'], ['S10', 'S10', '12.1']], array_map(function($rate) {
            return [$rate->getServiceCode(), $rate->getServiceName(), $rate->getRate()];
        }, $rates));
    }

    public function testRecordedUnsupportedStarTrackProductIsReported(): void
    {
        $this->transport->queueFixture('australia-post/shipments-unsupported-product.json', 412);

        $response = $this->carrier->getLabels($this->shipment(), new Rate(['carrier' => $this->carrier, 'serviceCode' => 'EXP']));

        $this->assertSame('42023: The product EXP you have entered is not supported.', $response->getErrors()[0]);
        $this->assertSame('42023', $response->getFailures()[0]->getCode());
    }

    private function labelGroups(array $options = []): array
    {
        $this->queueShipments();
        $this->transport->queueJson(['labels' => []]);

        $this->carrier->getLabels($this->shipment(), $this->rate(), $options);

        return json_decode((string)$this->transport->requests()[1]->getBody(), true)['preferences'][0]['groups'];
    }

    private function queueShipments(): void
    {
        $this->transport->queueJson([
            'shipments' => [
                [
                    'shipment_id' => 'shipment-1',
                    'items' => [
                        ['item_id' => 'item-1', 'tracking_details' => ['article_id' => '2JD541234567FPP00001', 'consignment_id' => '2JD541234567']],
                    ],
                ],
            ],
        ], 201);
    }

    private function postageCarrier(): AustraliaPost
    {
        return new AustraliaPost([
            'apiKey' => 'test-key',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function rate(): Rate
    {
        return new Rate([
            'carrier' => $this->carrier,
            'serviceCode' => '3D55',
        ]);
    }

    private function shipment(int $packages = 1): Shipment
    {
        return new Shipment([
            'from' => new Address(['firstName' => 'Shop', 'street1' => '1 Main St', 'city' => 'Melbourne', 'stateProvince' => 'VIC', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'street1' => '1 High St', 'city' => 'Sydney', 'stateProvince' => 'NSW', 'postalCode' => '2000', 'countryCode' => 'AU']),
            'packages' => array_map(function() {
                return new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']);
            }, range(1, $packages)),
        ]);
    }
}
