<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\PostNord;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Label;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

/**
 * PostNord through FakeTransport. Fixtures in `tests/fixtures/postnord/` are the examples from PostNord's public API
 * guide, with label data shortened.
 */
class PostNordTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRatesNeedAPriceTable(): void
    {
        $carrier = $this->carrier();
        $response = $carrier->getRates($this->shipment());

        $this->assertFalse($carrier->canFetchRates());
        $this->assertSame([], $response->getRates());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame(Failure::OPERATION_RATES, $response->getFailures()[0]->getOperation());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testRatesComeFromThePriceTableInTheSendersCurrency(): void
    {
        $carrier = $this->carrier(['priceTable' => [
            'rows' => [
                ['service' => '19', 'countries' => 'domestic', 'maxWeight' => 5, 'price' => 79],
                ['service' => '17', 'countries' => 'domestic', 'maxWeight' => 5, 'price' => 99],
                // Not a PostNord service, so it's ignored
                ['service' => 'express', 'countries' => 'domestic', 'maxWeight' => 5, 'price' => 10],
            ],
        ]]);

        $rates = $carrier->getRates($this->shipment())->getRates();

        $this->assertTrue($carrier->canFetchRates());
        $this->assertSame(['19', '17'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        // Each package is priced from the table, so two packages cost twice the row's price
        $this->assertSame(158.0, (float)$rates[0]->getRate());
        $this->assertSame('SEK', $rates[0]->getCurrency());
    }

    public function testTrackingReadsTheItemAndItsEventsNewestFirst(): void
    {
        $this->transport->queueFixture('postnord/tracking-delivered.json');

        $response = $this->carrier()->getTrackingStatus(['96932007 555SE']);
        $request = $this->transport->lastRequest();
        parse_str($request->getUri()->getQuery(), $query);

        $this->assertSame('atapi2.postnord.com', $request->getUri()->getHost());
        $this->assertSame('/rest/shipment/v5/trackandtrace/findByIdentifier.json', $request->getUri()->getPath());
        $this->assertSame(['id' => '96932007555SE', 'locale' => 'en', 'apikey' => 'test-key'], $query);

        $tracking = $response->getTracking();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $tracking);
        $this->assertSame('96932007555SE', $tracking[0]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());

        $details = $tracking[0]->getDetails();

        $this->assertCount(17, $details);
        $this->assertSame('2020-09-08 19:24', $details[0]->getDate()->format('Y-m-d H:i'));
        $this->assertSame('2020-09-03 09:11', end($details)->getDate()->format('Y-m-d H:i'));
        $this->assertSame('PostNord, Sweden', $details[0]->getLocation());
    }

    public function testShipmentIdsTrackTheShipmentStatus(): void
    {
        $this->transport->queueJson(['TrackingInformationResponse' => ['shipments' => [
            [
                'shipmentId' => '00373501093057988987',
                'status' => 'AVAILABLE_FOR_DELIVERY',
                'items' => [
                    ['itemId' => '00373501093057988994', 'status' => 'AVAILABLE_FOR_DELIVERY', 'events' => [['eventTime' => '2026-12-01T10:00:00', 'eventCode' => '20', 'eventDescription' => 'Ready for collection']]],
                    ['itemId' => '00373501093057989007', 'status' => 'EN_ROUTE', 'events' => [['eventTime' => '2026-11-30T10:00:00', 'eventCode' => '31', 'eventDescription' => 'On its way']]],
                ],
            ],
        ]]]);

        $tracking = $this->carrier()->getTrackingStatus(['00373501093057988987'])->getTracking();

        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $tracking[0]->getStatus());
        $this->assertSame(['Ready for collection', 'On its way'], array_map(fn($detail) => $detail->getDescription(), $tracking[0]->getDetails()));
    }

    public function testAnUnknownNumberIsNotFound(): void
    {
        $this->transport->queueJson(['TrackingInformationResponse' => ['shipments' => []]]);

        $response = $this->carrier()->getTrackingStatus(['00000000000000000000']);

        $this->assertSame([], $response->getErrors());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $response->getTracking()[0]->getStatus());
    }

    public function testTrackingFaultsAreReported(): void
    {
        $this->transport->queueFixture('postnord/tracking-fault.json');

        $response = $this->carrier()->getTrackingStatus(['123']);
        $failure = $response->getFailures()[0];

        $this->assertSame([], $response->getTracking());
        $this->assertSame(['Customer number not valid'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $failure->getCategory());
        $this->assertSame('invalidCustomerNumber', $failure->getCode());
        $this->assertSame('123', $failure->getReference());
    }

    public function testProductionUsesTheProductionHost(): void
    {
        $this->transport->queueJson(['TrackingInformationResponse' => ['shipments' => []]]);

        $this->carrier(['isProduction' => true])->getTrackingStatus(['96932007555SE']);

        $this->assertSame('api2.postnord.com', $this->transport->lastRequest()->getUri()->getHost());
    }

    public function testPickupPointsAreReadFromTheNearestServicePoints(): void
    {
        $this->transport->queueFixture('postnord/servicepoints-nearest.json');

        $carrier = $this->carrier();
        $response = $carrier->getPickupPoints(new Address(['street1' => 'Holmengatan 14', 'city' => 'Gislaved', 'postalCode' => '332 34', 'countryCode' => 'SE']), ['limit' => 3, 'agreementCountry' => 'SE']);
        $request = $this->transport->lastRequest();
        parse_str($request->getUri()->getQuery(), $query);

        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertSame('/rest/businesslocation/v5/servicepoints/nearest/byaddress', $request->getUri()->getPath());
        $this->assertSame([
            'returnType' => 'json',
            'countryCode' => 'SE',
            'agreementCountry' => 'SE',
            'city' => 'Gislaved',
            'postalCode' => '33234',
            'streetName' => 'Holmengatan 14',
            'numberOfServicePoints' => '3',
            'context' => 'optionalservicepoint',
            'responseFilter' => 'public',
            'apikey' => 'test-key',
        ], $query);

        $points = $response->getPickupPoints();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(3, $points);
        $this->assertSame('376062', $points[0]->getId());
        $this->assertSame('ICA KVANTUM GISLAVED', $points[0]->getName());
        $this->assertSame(PickupPoint::TYPE_SHOP, $points[0]->getType());
        $this->assertSame('Stinsgatan 2', $points[0]->getAddress()->getStreet1());
        $this->assertSame('33230', $points[0]->getAddress()->getPostalCode());
        $this->assertSame('SE', $points[0]->getAddress()->getCountryCode());
        $this->assertEqualsWithDelta(57.3039, $points[0]->getLatitude(), 0.0001);
        $this->assertEqualsWithDelta(13.5433, $points[0]->getLongitude(), 0.0001);
        $this->assertSame(1235, $points[1]->getDistance());
        $this->assertCount(7, $points[0]->getOpeningHours());
        $this->assertSame(['day' => 1, 'open' => '07:00', 'close' => '20:00'], $points[0]->getOpeningHours()[0]);
        $this->assertSame(['day' => 7, 'open' => '08:00', 'close' => '18:00'], $points[0]->getOpeningHours()[6]);
    }

    public function testPickupPointFaultsAreReported(): void
    {
        $this->transport->queueFixture('postnord/servicepoints-bad-request.json', 400);

        $response = $this->carrier()->getPickupPoints(new Address(['city' => 'Gislaved']));
        $failures = $response->getFailures();

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame("Required String parameter 'countryCode' is not present", $response->getErrors()[0]);
        $this->assertSame('API-400', $failures[0]->getCode());
        $this->assertSame(Failure::OPERATION_PICKUP_POINTS, $failures[0]->getOperation());
        $this->assertSame(Failure::CATEGORY_HTTP, $failures[1]->getCategory());
    }

    public function testPdfLabelsAreBookedThroughAnEdiInstruction(): void
    {
        $this->transport->queueFixture('postnord/labels-pdf.json');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => '18']), ['reference' => 'ORDER-1001']);
        $request = $this->transport->lastRequest();
        parse_str($request->getUri()->getQuery(), $query);
        $payload = json_decode((string)$request->getBody(), true);
        $shipment = $payload['shipment'][0];

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/rest/shipment/v3/edi/labels/pdf', $request->getUri()->getPath());
        $this->assertSame('A4', $query['paperSize']);
        $this->assertSame('test-key', $query['apikey']);

        $this->assertSame('Instruction', $payload['messageFunction']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{14}$/', $payload['messageId']);
        $this->assertSame(['applicationId' => 1438, 'name' => 'Shippy'], $payload['application']);
        $this->assertSame(['basicServiceCode' => '18'], $shipment['service']);
        $this->assertSame(['value' => 2], $shipment['numberOfPackages']);
        $this->assertSame(['value' => 3.25, 'unit' => 'KGM'], $shipment['totalGrossWeight']);
        $this->assertSame([['referenceNo' => 'ORDER-1001', 'referenceType' => 'CU']], $shipment['references']);
        $this->assertSame('Z12', $shipment['parties']['consignor']['issuerCode']);
        $this->assertSame(['partyId' => '1111111111', 'partyIdType' => '160'], $shipment['parties']['consignor']['partyIdentification']);
        $this->assertSame('Shippy Test AB', $shipment['parties']['consignor']['party']['nameIdentification']['name']);
        $this->assertSame(['streets' => ['Teststreet 2', 'Lgh 1101'], 'postalCode' => '11759', 'city' => 'Stockholm', 'countryCode' => 'SE'], $shipment['parties']['consignee']['party']['address']);
        $this->assertSame(['contactName' => 'Test Testsson', 'emailAddress' => 'test@example.com', 'phoneNo' => '+46701234567', 'smsNo' => '+46701234567'], $shipment['parties']['consignee']['party']['contact']);
        $this->assertArrayNotHasKey('deliveryParty', $shipment['parties']);

        // Dimensions are rounded up to whole centimetres
        $this->assertSame(['height' => ['value' => 5, 'unit' => 'CMT'], 'width' => ['value' => 11, 'unit' => 'CMT'], 'length' => ['value' => 21, 'unit' => 'CMT']], $shipment['goodsItem'][0]['items'][0]['dimensions']);
        $this->assertSame(['itemId' => '0'], $shipment['goodsItem'][0]['items'][0]['itemIdentification']);
        $this->assertSame(['value' => 1.25, 'unit' => 'KGM'], $shipment['goodsItem'][1]['items'][0]['grossWeight']);

        $labels = $response->getLabels();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $labels);
        $this->assertSame('00373501093057988987', $labels[0]->getTrackingNumber());
        $this->assertSame('0BQAS89SM5ZQ5K56U48IJXDZ8SGYFB', $labels[0]->getLabelId());
        $this->assertSame('JVBERi0xLjQKJcOkw7zDtsOfCg==', $labels[0]->getLabelData());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
    }

    public function testZplLabelsAreEncodedAsBase64(): void
    {
        $this->transport->queueFixture('postnord/labels-zpl.json');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => '17']), ['format' => Label::FORMAT_ZPL]);
        $request = $this->transport->lastRequest();
        parse_str($request->getUri()->getQuery(), $query);

        $this->assertSame([Label::FORMAT_PDF, Label::FORMAT_ZPL], $carrier->getAvailableLabelFormats());
        $this->assertSame('/rest/shipment/v3/edi/labels/zpl', $request->getUri()->getPath());
        $this->assertSame('8dpmm', $query['dpmm']);
        $this->assertArrayNotHasKey('paperSize', $query);
        $this->assertSame("^XA\n^FO50,50^FDPostNord test label^FS\n^XZ", base64_decode($response->getLabels()[0]->getLabelData()));
        $this->assertSame('00373501093057988970', $response->getLabels()[0]->getTrackingNumber());
    }

    public function testAChosenServicePointIsTheDeliveryParty(): void
    {
        $this->transport->queueFixture('postnord/servicepoints-nearest.json');
        $carrier = $this->carrier();
        $point = $carrier->getPickupPoints(new Address(['postalCode' => '33234', 'countryCode' => 'SE']))->getPickupPoints()[0];

        $this->assertTrue($carrier->isPickupPointService('19'));
        $this->assertFalse($carrier->isPickupPointService('17'));

        $this->transport->queueFixture('postnord/labels-pdf.json');
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => '19']), ['pickupPoint' => $point, 'additionalServiceCodes' => ['A3']]);
        $shipment = json_decode((string)$this->transport->lastRequest()->getBody(), true)['shipment'][0];

        $this->assertSame(['basicServiceCode' => '19', 'additionalServiceCode' => ['A3', 'A7']], $shipment['service']);
        $this->assertSame([
            'partyIdentification' => ['partyId' => '376062', 'partyIdType' => '156'],
            'party' => [
                'nameIdentification' => ['name' => 'ICA KVANTUM GISLAVED'],
                'address' => ['streets' => ['Stinsgatan 2'], 'postalCode' => '33230', 'city' => 'GISLAVED', 'countryCode' => 'SE'],
            ],
        ], $shipment['parties']['deliveryParty']);

        // PostNord needs the point's name, so a point given only by its ID is looked up first
        $this->transport->queueFixture('postnord/servicepoints-nearest.json');
        $this->transport->queueFixture('postnord/labels-pdf.json');
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => '19']), ['pickupPoint' => '376062']);
        $requests = $this->transport->requests();
        $lookup = $requests[count($requests) - 2];
        parse_str($lookup->getUri()->getQuery(), $query);

        $this->assertStringEndsWith('/servicepoints/ids', $lookup->getUri()->getPath());
        $this->assertSame(['376062', 'SE'], [$query['ids'], $query['countryCode']]);
        $this->assertSame($shipment['parties']['deliveryParty'], json_decode((string)$this->transport->lastRequest()->getBody(), true)['shipment'][0]['parties']['deliveryParty']);

        // Services that don't deliver to service points ignore the option
        $this->transport->queueFixture('postnord/labels-pdf.json');
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => '17']), ['pickupPoint' => $point]);
        $shipment = json_decode((string)$this->transport->lastRequest()->getBody(), true)['shipment'][0];

        $this->assertArrayNotHasKey('deliveryParty', $shipment['parties']);
        $this->assertSame(['basicServiceCode' => '17'], $shipment['service']);
    }

    public function testAnUnknownServicePointIsReportedWithoutBooking(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson(['servicePointInformationResponse' => ['servicePoints' => []]]);

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => '19']), ['pickupPoint' => '1']);

        $this->assertSame([], $response->getLabels());
        $this->assertStringContainsString('no service point', $response->getErrors()[0]);
        $this->assertCount(1, $this->transport->requests());
    }

    public function testRulesPostNordOnlyLogsAreNotErrors(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson(['message' => 'Invalid data', 'compositeFault' => ['faults' => [
            ['explanationText' => 'A delivery party is needed', 'faultCode' => 'A-1', 'faultReferences' => [['key' => 'type', 'value' => 'DELIVERY_PARTY_FAULTY']]],
            ['explanationText' => 'Only logged for now', 'faultCode' => 'A-2', 'faultReferences' => [['key' => 'RuleAction', 'value' => 'LOG_MODE']]],
        ]]], 400);

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => '19']));
        $codes = array_filter(array_map(fn(Failure $failure) => $failure->getCode(), $response->getFailures()));

        $this->assertContains('A-1', $codes);
        $this->assertNotContains('A-2', $codes);
    }

    public function testLabelsNeedANordicSender(): void
    {
        $carrier = $this->carrier();
        $shipment = $this->shipment();
        $shipment->getFrom()->setCountryCode('DE');

        $response = $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => '18']));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());

        // The issuer code can be given for a sender elsewhere
        $this->transport->queueFixture('postnord/labels-pdf.json');
        $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => '18']), ['issuerCode' => 'Z11']);

        $this->assertSame('Z11', json_decode((string)$this->transport->lastRequest()->getBody(), true)['shipment'][0]['parties']['consignor']['issuerCode']);
    }

    public function testLabelsNeedACustomerNumberAndApplicationId(): void
    {
        $carrier = $this->carrier(['customerNumber' => null]);

        $this->assertFalse($carrier->canCreateLabels());
        $this->assertSame([], $carrier->getAvailableLabelFormats());

        $this->expectException(InvalidRequestException::class);
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => '18']));
    }

    public function testItemsPostNordCouldNotPrintAreReported(): void
    {
        $this->transport->queueJson([
            'bookingResponse' => ['bookingId' => 'ABC', 'idInformation' => [['status' => 'OK', 'ids' => [['idType' => 'itemId', 'value' => '00373501093057988987']]]]],
            'labelPrintout' => [['itemIds' => [['itemIds' => '00373501093057988987', 'status' => 'ERROR']]]],
        ]);

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => '18']));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['PostNord couldn’t print a label for 00373501093057988987: ERROR.'], $response->getErrors());
        $this->assertSame('ERROR', $response->getFailures()[0]->getCode());
    }

    public function testABookingWithoutALabelIsReported(): void
    {
        $this->transport->queueJson(['bookingResponse' => ['bookingId' => 'ABC', 'idInformation' => [['status' => 'OK']]], 'labelPrintout' => []]);

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => '18']));

        $this->assertSame(['PostNord returned a booking without a label.'], $response->getErrors());
        $this->assertSame(Failure::OPERATION_LABELS, $response->getFailures()[0]->getOperation());
    }

    public function testBookingFaultsAreReported(): void
    {
        $this->transport->queueJson(['compositeFault' => ['faults' => [['faultCode' => 'invalidPartyId', 'explanationText' => 'Customer number is not valid']]]], 400);

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => '18']));

        $this->assertSame('Customer number is not valid', $response->getErrors()[0]);
        $this->assertSame('invalidPartyId', $response->getFailures()[0]->getCode());
        $this->assertSame(400, $response->getFailures()[0]->getStatusCode());
    }

    public function testTheApiKeyIsAddedOnlyToTheSentRequest(): void
    {
        $this->transport->queueJson(['TrackingInformationResponse' => ['shipments' => []]]);

        $payloads = [];
        $carrier = $this->carrier();
        $carrier->on(PostNord::EVENT_BEFORE_FETCH_TRACKING, function($event) use (&$payloads) {
            $payloads[] = $event->getRequest()->getPayload();
        });

        $carrier->getTrackingStatus(['96932007555SE']);

        $this->assertSame([['query' => ['id' => '96932007555SE', 'locale' => 'en']]], $payloads);
        $this->assertSame(1, substr_count($this->transport->lastRequest()->getUri()->getQuery(), 'apikey=test-key'));
    }

    private function carrier(array $config = []): PostNord
    {
        return new PostNord(array_replace([
            'apiKey' => 'test-key',
            'customerNumber' => '1111111111',
            'applicationId' => '1438',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address(['companyName' => 'Shippy Test AB', 'firstName' => 'Sam', 'lastName' => 'Sender', 'street1' => 'Terminalvägen 14', 'city' => 'Solna', 'postalCode' => '17173', 'countryCode' => 'SE', 'email' => 'sender@example.com']),
            'to' => new Address(['firstName' => 'Test', 'lastName' => 'Testsson', 'street1' => 'Teststreet 2', 'street2' => 'Lgh 1101', 'city' => 'Stockholm', 'postalCode' => '11759', 'countryCode' => 'SE', 'email' => 'test@example.com', 'phone' => '+46701234567']),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10.5', 'length' => '20.2', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
                new Package(['weight' => '1.25', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
