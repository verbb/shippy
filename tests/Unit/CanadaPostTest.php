<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\CanadaPost;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class CanadaPostTest extends TestCase
{
    private FakeTransport $transport;
    private CanadaPost $carrier;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();

        $this->carrier = new CanadaPost([
            'username' => 'test-user',
            'password' => 'test-password',
            'customerNumber' => '0001234567',
            'contractId' => '0040012345',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    public function testASinglePriceQuoteBecomesOneRate(): void
    {
        $this->transport->queue(200, $this->priceQuotes([
            ['DOM.EP', 'Expedited Parcel', '10.84'],
        ]));

        $response = $this->carrier->getRates($this->shipment());

        $rates = $response->getRates();
        $this->assertCount(1, $rates);
        $this->assertSame('DOM.EP', $rates[0]->getServiceCode());
        $this->assertSame('Expedited Parcel', $rates[0]->getServiceName());
        $this->assertSame('10.84', $rates[0]->getRate());
        $this->assertSame([], $response->getErrors());
    }

    public function testSeveralPriceQuotesBecomeOneRateEach(): void
    {
        $this->transport->queue(200, $this->priceQuotes([
            ['DOM.EP', 'Expedited Parcel', '10.84'],
            ['DOM.RP', 'Regular Parcel', '9.20'],
        ]));

        $rates = $this->carrier->getRates($this->shipment())->getRates();

        $this->assertSame(['DOM.EP', 'DOM.RP'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
    }

    public function testRatesSendUppercaseCanadianPostalCodes(): void
    {
        $this->transport->queue(200, $this->priceQuotes([
            ['DOM.EP', 'Expedited Parcel', '10.84'],
            ['DOM.RP', 'Regular Parcel', '9.20'],
        ]));

        $this->carrier->getRates($this->shipment('k1a 0b1', 'm5v3l9'));

        $body = (string)$this->transport->lastRequest()->getBody();
        $this->assertStringContainsString('<origin-postal-code>K1A0B1</origin-postal-code>', $body);
        $this->assertStringContainsString('<postal-code>M5V3L9</postal-code>', $body);
    }

    public function testASingleTrackingOccurrenceBecomesOneDetail(): void
    {
        $this->transport->queue(200, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tracking-detail xmlns="http://www.canadapost.ca/ws/track-v2">
    <pin>1371134583769923</pin>
    <active-exists>1</active-exists>
    <archive-exists/>
    <changed-expected-date/>
    <destination-postal-id>M5V</destination-postal-id>
    <expected-delivery-date>2026-12-08</expected-delivery-date>
    <service-name>Expedited Parcels</service-name>
    <significant-events>
        <occurrence>
            <event-identifier>1496</event-identifier>
            <event-date>2026-12-08</event-date>
            <event-time>14:22:11</event-time>
            <event-time-zone>EST</event-time-zone>
            <event-description>Item successfully delivered</event-description>
            <signatory-name/>
            <event-site>TORONTO</event-site>
            <event-province>ON</event-province>
            <event-retail-location-id/>
            <event-retail-name/>
        </occurrence>
    </significant-events>
</tracking-detail>
XML);

        $tracking = $this->carrier->getTrackingStatus(['1371134583769923'])->getTracking();

        $this->assertCount(1, $tracking);
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());

        $details = $tracking[0]->getDetails();
        $this->assertCount(1, $details);
        $this->assertSame('Item successfully delivered', $details[0]->getDescription());
        $this->assertSame('TORONTO ON', $details[0]->getLocation());
    }

    public function testFailedLabelRequestsKeepTheirErrorWithoutDownloadingALabel(): void
    {
        $this->transport->queue(400, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<messages xmlns="http://www.canadapost.ca/ws/messages">
    <message>
        <code>Server</code>
        <description>/shipment/delivery-spec/destination/address-details/postal-zip-code: cvc-pattern-valid</description>
    </message>
</messages>
XML);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertCount(2, $response->getErrors());
        $this->assertSame('Server: /shipment/delivery-spec/destination/address-details/postal-zip-code: cvc-pattern-valid', $response->getErrors()[0]);
        $this->assertStringStartsWith('400 Client error', $response->getErrors()[1]);
        $this->assertCount(1, $this->transport->requests());
    }

    public function testLabelsSendUppercaseCanadianPostalCodes(): void
    {
        $this->transport->queue(200, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<shipment-info xmlns="http://www.canadapost.ca/ws/shipment-v8">
    <shipment-id>347881315405043891</shipment-id>
    <shipment-status>created</shipment-status>
    <tracking-pin>123456789012</tracking-pin>
    <links>
        <link rel="self" href="https://ct.soa-gw.canadapost.ca/rs/0001234567/0001234567/shipment/347881315405043891" media-type="application/vnd.cpc.shipment-v8+xml"/>
        <link rel="price" href="https://ct.soa-gw.canadapost.ca/rs/0001234567/0001234567/shipment/347881315405043891/price" media-type="application/vnd.cpc.shipment-v8+xml"/>
        <link rel="label" href="https://ct.soa-gw.canadapost.ca/ers/artifact/c70da5ed5a0d2c32/20238/0" media-type="application/pdf" index="0"/>
    </links>
</shipment-info>
XML);
        $this->transport->queue(200, '%PDF-1.4 label', ['Content-Type' => 'application/pdf']);

        $response = $this->carrier->getLabels($this->shipment('k1a0b1', 'm5v 3l9'), $this->rate());

        $body = (string)$this->transport->requests()[0]->getBody();
        $this->assertStringContainsString('<postal-zip-code>K1A0B1</postal-zip-code>', $body);
        $this->assertStringContainsString('<postal-zip-code>M5V3L9</postal-zip-code>', $body);

        $labels = $response->getLabels();
        $this->assertCount(1, $labels);
        $this->assertSame('123456789012', $labels[0]->getTrackingNumber());
        $this->assertSame(base64_encode('%PDF-1.4 label'), $labels[0]->getLabelData());
    }

    public function testRecordedRatesBecomeOneRateEach(): void
    {
        $this->transport->queueFixture('canada-post/rates-domestic.xml');

        $response = $this->carrier->getRates($this->shipment());

        $rates = [];

        foreach ($response->getRates() as $rate) {
            $rates[$rate->getServiceCode()] = [$rate->getServiceName(), $rate->getRate(), $rate->getDeliveryDate()?->format('Y-m-d')];
        }

        $this->assertSame([
            'DOM.EP' => ['Expedited Parcel', '25.91', '2026-12-15'],
            'DOM.PC' => ['Priority', '67.24', '2026-12-10'],
            'DOM.RP' => ['Regular Parcel', '25.91', '2026-12-18'],
            'DOM.XP' => ['Xpresspost', '26.63', '2026-12-11'],
        ], $rates);
        $this->assertSame([], $response->getErrors());
        $this->assertSame('https://ct.soa-gw.canadapost.ca/rs/ship/price', (string)$this->transport->lastRequest()->getUri());
    }

    public function testARecordedSinglePriceQuoteBecomesOneRate(): void
    {
        $this->transport->queueFixture('canada-post/rates-single-quote.xml');

        $rates = $this->carrier->getRates($this->shipment('K1A0B1', '8001', 'ZA'))->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('INT.IP.AIR', $rates[0]->getServiceCode());
        $this->assertSame('557.9', $rates[0]->getRate());
    }

    public function testRatesSendTheContractIdForContractPrices(): void
    {
        $this->transport->queueFixture('canada-post/rates-domestic.xml');
        $this->carrier->getRates($this->shipment());

        $this->assertStringContainsString('<contract-id>0040012345</contract-id>', (string)$this->transport->lastRequest()->getBody());

        $this->carrier->setContractId(null);
        $this->transport->queueFixture('canada-post/rates-domestic.xml');
        $this->carrier->getRates($this->shipment());

        $this->assertStringNotContainsString('<contract-id>', (string)$this->transport->lastRequest()->getBody());
    }

    public function testRatesSendWeightAndDimensionsWithTheLongestSideFirst(): void
    {
        $this->transport->queueFixture('canada-post/rates-domestic.xml');

        $shipment = $this->shipment();
        $shipment->setPackages([
            new Package(['weight' => '2.25', 'width' => '20.32', 'length' => '10.16', 'height' => '5.08', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
        ]);

        $this->carrier->getRates($shipment);

        $body = (string)$this->transport->lastRequest()->getBody();
        $this->assertStringContainsString('<parcel-characteristics><weight>2.250</weight><dimensions><length>20.3</length><width>10.2</width><height>5.1</height></dimensions></parcel-characteristics>', $body);
    }

    public function testRatesLeaveOutDimensionsAPackageDoesNotHave(): void
    {
        $this->transport->queueFixture('canada-post/rates-domestic.xml');

        $shipment = $this->shipment();
        $shipment->setPackages([
            new Package(['weight' => '2', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
        ]);

        $this->carrier->getRates($shipment);

        $this->assertStringContainsString('<parcel-characteristics><weight>2.000</weight></parcel-characteristics>', (string)$this->transport->lastRequest()->getBody());
    }

    public function testEachPackageIsRatedOnItsOwnAndThePricesAdded(): void
    {
        // Canada Post's response for each of the live two-parcel scenario's parcels
        $this->transport->queueFixture('canada-post/rates-two-parcels.xml');
        $this->transport->queueFixture('canada-post/rates-two-parcels.xml');

        $shipment = $this->shipment();
        $shipment->setPackages([
            new Package(['weight' => '3', 'width' => '30', 'length' => '30', 'height' => '20', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            new Package(['weight' => '3', 'width' => '30', 'length' => '30', 'height' => '20', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
        ]);

        $rates = $this->carrier->getRates($shipment)->getRates();

        $this->assertCount(2, $this->transport->requests());
        $this->assertStringContainsString('<weight>3.000</weight>', (string)$this->transport->requests()[0]->getBody());

        $prices = [];

        foreach ($rates as $rate) {
            $prices[$rate->getServiceCode()] = $rate->getRate();
        }

        // Matches the live run's totals
        $this->assertSame('67.36', $prices['DOM.EP']);
        $this->assertSame('63.40', $prices['DOM.RP']);
        $this->assertSame('138.10', $prices['DOM.XP']);
        $this->assertSame('214.28', $prices['DOM.PC']);
    }

    public function testAServiceThatCannotCarryEveryPackageIsLeftOut(): void
    {
        $this->transport->queueFixture('canada-post/rates-domestic.xml');
        $this->transport->queue(200, $this->priceQuotes([
            ['DOM.EP', 'Expedited Parcel', '10.84'],
        ]));

        $shipment = $this->shipment();
        $shipment->addPackage(new Package(['weight' => '1', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']));

        $rates = $this->carrier->getRates($shipment)->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('DOM.EP', $rates[0]->getServiceCode());
        $this->assertSame('36.75', $rates[0]->getRate());
        $this->assertSame('2026-12-15', $rates[0]->getDeliveryDate()?->format('Y-m-d'));
    }

    public function testCanadaPostErrorsAreReportedWithTheirCode(): void
    {
        $this->transport->queueFixture('canada-post/rates-no-services-error.xml', 400);

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame('9111: No services are appropriate for the shipment of the defined parcel. Validate the parcel criteria against product specifications.', $response->getErrors()[0]);
        $this->assertStringStartsWith('400 Client error', $response->getErrors()[1]);

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_CARRIER, $failure->getCategory());
        $this->assertSame('9111', $failure->getCode());
        $this->assertSame(400, $failure->getStatusCode());
        $this->assertSame(Failure::OPERATION_RATES, $failure->getOperation());
    }

    public function testSchemaErrorsAreReported(): void
    {
        $this->transport->queueFixture('canada-post/rates-schema-error.xml', 400);

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame("Server: /rs/ship/price: cvc-simple-type 1: element {http://www.canadapost.ca/ws/ship/rate-v4}weight is not a valid instance of the element type. Value is '250.000'", $response->getErrors()[0]);
    }

    public function testAShipmentWithoutPackagesIsNotSent(): void
    {
        $shipment = $this->shipment();
        $shipment->setPackages([]);

        $response = $this->carrier->getRates($shipment);

        $this->assertSame([], $response->getRates());
        $this->assertSame(['Canada Post needs at least one package.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());

        $labelResponse = $this->carrier->getLabels($shipment, $this->rate());

        $this->assertSame(['Canada Post needs at least one package.'], $labelResponse->getErrors());
        $this->assertSame(Failure::OPERATION_LABELS, $labelResponse->getFailures()[0]->getOperation());
        $this->assertSame([], $this->transport->requests());
    }

    public function testCoverageIsBoughtForThePackageValue(): void
    {
        $this->carrier->setAdditionalOptions(['SO', 'COV']);

        $shipment = $this->shipment();
        $shipment->setPackages([
            new Package(['weight' => '2', 'price' => '149.5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
        ]);

        $this->transport->queueFixture('canada-post/rates-domestic.xml');
        $this->carrier->getRates($shipment);

        $this->assertStringContainsString('<options><option><option-code>SO</option-code></option><option><option-code>COV</option-code><option-amount>149.5</option-amount></option></options>', (string)$this->transport->lastRequest()->getBody());

        // Without a value, coverage stays at $100
        $this->transport->queueFixture('canada-post/rates-domestic.xml');
        $this->carrier->getRates($this->shipment());

        $this->assertStringContainsString('<option-code>COV</option-code><option-amount>100</option-amount>', (string)$this->transport->lastRequest()->getBody());
    }

    public function testRetiredServiceCodesAreNotListed(): void
    {
        $serviceCodes = array_merge(...array_values(CanadaPost::getServiceCodes()));

        foreach (['DOM.DT', 'USA.PW.ENV', 'USA.PW.PAK', 'USA.PW_PARCEL', 'USA.SP.AIR.LVM', 'INT.PW.ENV', 'INT.PW.PAK', 'INT.PW.PARCEL'] as $serviceCode) {
            $this->assertArrayNotHasKey($serviceCode, $serviceCodes);
        }

        $this->assertSame('Tracked Packet - USA (LVM)', $serviceCodes['USA.TP.LVM']);
    }

    public function testRecordedTrackingDetails(): void
    {
        $this->transport->queueFixture('canada-post/tracking-delivered.xml');

        $tracking = $this->carrier->getTrackingStatus(['1371134583769923'])->getTracking();

        $this->assertSame('https://ct.soa-gw.canadapost.ca/vis/track/pin/1371134583769923/detail', (string)$this->transport->lastRequest()->getUri());
        $this->assertCount(1, $tracking);
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());

        $details = $tracking[0]->getDetails();
        $this->assertCount(13, $details);
        $this->assertSame('Item successfully delivered', $details[0]->getDescription());
        $this->assertSame('DARTMOUTH NS', $details[0]->getLocation());
        $this->assertSame('2013-01-13T13:23:49-04:00', $details[0]->getDate()->format('c'));
        $this->assertSame(Tracking::STATUS_DELIVERED, $details[0]->getStatus());
        $this->assertNull($details[1]->getStatus());
        $this->assertSame('COLE HARBOUR PO DARTMOUTH NS', $details[2]->getLocation());
        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $details[2]->getStatus());
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $details[5]->getStatus());
        $this->assertSame('2013-01-08T16:12:59-05:00', $details[10]->getDate()->format('c'));
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $details[12]->getStatus());
    }

    public function testRecordedUnknownTrackingNumbersAreNotFound(): void
    {
        $this->transport->queueFixture('canada-post/tracking-not-found.xml', 404);
        $this->transport->queueFixture('canada-post/tracking-delivered.xml');

        $response = $this->carrier->getTrackingStatus(['7023210039414604', '1371134583769923']);
        $tracking = $response->getTracking();

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[0]->getStatus());
        $this->assertSame('004: No Pin History', $tracking[0]->getStatusDetail());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[1]->getStatus());

        $this->assertSame('004: No Pin History', $response->getErrors()[0]);
        $this->assertSame('004', $response->getFailures()[0]->getCode());
        $this->assertSame('7023210039414604', $response->getFailures()[0]->getReference());
    }

    /**
     * @dataProvider trackingStatusProvider
     */
    public function testTrackingStatusComesFromTheNewestEventWithAStatus(array $eventIdentifiers, string $status): void
    {
        $occurrences = '';

        foreach ($eventIdentifiers as $eventIdentifier) {
            $occurrences .= "<occurrence><event-identifier>{$eventIdentifier}</event-identifier><event-date>2026-12-08</event-date><event-time>09:00:00</event-time><event-time-zone>EST</event-time-zone><event-description>Event</event-description></occurrence>";
        }

        $this->transport->queue(200, '<?xml version="1.0" encoding="UTF-8"?><tracking-detail xmlns="http://www.canadapost.ca/ws/track-v2"><pin>1234567890123</pin><significant-events>' . $occurrences . '</significant-events></tracking-detail>');

        $tracking = $this->carrier->getTrackingStatus(['1234567890123'])->getTracking();

        $this->assertSame($status, $tracking[0]->getStatus());
    }

    public static function trackingStatusProvider(): array
    {
        return [
            'electronic information' => [['3000'], Tracking::STATUS_PRE_TRANSIT],
            'processed' => [['0100', '3000'], Tracking::STATUS_IN_TRANSIT],
            'out for delivery' => [['0174', '0175'], Tracking::STATUS_OUT_FOR_DELIVERY],
            'signature recorded after delivery' => [['20', '1496'], Tracking::STATUS_DELIVERED],
            'delivered to a parcel locker' => [['1405', '0174'], Tracking::STATUS_DELIVERED],
            'picked up from a parcel locker' => [['1406', '1705'], Tracking::STATUS_DELIVERED],
            'delivered to a mailroom' => [['1463', '0174'], Tracking::STATUS_DELIVERED],
            'delivered to a concierge' => [['1461'], Tracking::STATUS_DELIVERED],
            'notice card left' => [['1488', '0174'], Tracking::STATUS_AVAILABLE_FOR_PICKUP],
            'returned' => [['2600', '1417'], Tracking::STATUS_RETURN_TO_SENDER],
            'not home' => [['1417', '0174'], Tracking::STATUS_FAILURE],
            'unrecognised event' => [['0173'], Tracking::STATUS_IN_TRANSIT],
            'no events' => [[], Tracking::STATUS_UNKNOWN],
        ];
    }

    public function testTrackingEventsWithoutADateHaveNoDate(): void
    {
        $this->transport->queue(200, '<?xml version="1.0" encoding="UTF-8"?><tracking-detail xmlns="http://www.canadapost.ca/ws/track-v2"><pin>1234567890123</pin><significant-events><occurrence><event-identifier>4000</event-identifier><event-date/><event-time/><event-time-zone/><event-description>Item arrived in destination country</event-description></occurrence><occurrence><event-identifier>0100</event-identifier><event-date>2026-12-08</event-date><event-time>09:00:00</event-time><event-time-zone/><event-description>Item processed</event-description></occurrence></significant-events></tracking-detail>');

        $details = $this->carrier->getTrackingStatus(['1234567890123'])->getTracking()[0]->getDetails();

        $this->assertNull($details[0]->getDate());
        $this->assertSame('2026-12-08 09:00:00', $details[1]->getDate()->format('Y-m-d H:i:s'));
    }

    public function testLabelsSendTheSenderAndDestinationDetails(): void
    {
        $this->queueShipment();

        $shipment = $this->shipment();
        $shipment->getFrom()->setCompanyName('Maple Goods')->setPhone('613-555-0100')->setStreet2('Suite 200');
        $shipment->getTo()->setCompanyName('Buyer Co')->setPhone('416-555-0199')->setStreet2('Unit 4');
        $shipment->setPackages([
            new Package(['weight' => '2.25', 'width' => '20.32', 'length' => '10.16', 'height' => '5.08', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
        ]);

        $this->carrier->getLabels($shipment, $this->rate());

        $body = (string)$this->transport->requests()[0]->getBody();
        $this->assertStringContainsString('<group-id>4326432</group-id>', $body);
        $this->assertStringContainsString('<requested-shipping-point>K1A0B1</requested-shipping-point>', $body);
        $this->assertStringContainsString('<sender><name>Sam Sender</name><company>Maple Goods</company><contact-phone>613-555-0100</contact-phone><address-details><address-line-1>111 Wellington St</address-line-1><address-line-2>Suite 200</address-line-2><city>Ottawa</city><prov-state>ON</prov-state><postal-zip-code>K1A0B1</postal-zip-code><country-code>CA</country-code></address-details></sender>', $body);
        $this->assertStringContainsString('<destination><name>Jane Buyer</name><company>Buyer Co</company><client-voice-number>416-555-0199</client-voice-number><address-details><address-line-1>290 Bremner Blvd</address-line-1><address-line-2>Unit 4</address-line-2>', $body);
        $this->assertStringContainsString('<parcel-characteristics><weight>2.250</weight><dimensions><length>20.3</length><width>10.2</width><height>5.1</height></dimensions></parcel-characteristics>', $body);
    }

    public function testLabelsUseTheSenderNameWithoutACompany(): void
    {
        $this->queueShipment();

        $shipment = $this->shipment();
        $shipment->getTo()->setStreet1(str_repeat('Long Street ', 5));

        $this->carrier->getLabels($shipment, $this->rate(), ['requestedShippingPoint' => 'H2B1A0']);

        $body = (string)$this->transport->requests()[0]->getBody();
        $this->assertStringContainsString('<company>Sam Sender</company><contact-phone></contact-phone>', $body);
        $this->assertStringContainsString('<destination><name>Jane Buyer</name><address-details><address-line-1>' . mb_substr(str_repeat('Long Street ', 5), 0, 44) . '</address-line-1>', $body);
        $this->assertStringContainsString('<requested-shipping-point>H2B1A0</requested-shipping-point>', $body);
    }

    public function testLabelBooleansAreSentAsTrueAndFalse(): void
    {
        $this->queueShipment();

        $this->carrier->getLabels($this->shipment(), $this->rate());

        // The shipment schema fixes `cpc-pickup-indicator` and `transmit-shipment` to the literal `true`
        $body = (string)$this->transport->requests()[0]->getBody();
        $this->assertStringContainsString('<cpc-pickup-indicator>true</cpc-pickup-indicator>', $body);
        $this->assertStringContainsString('<preferences><show-packing-instructions>true</show-packing-instructions><show-postage-rate>false</show-postage-rate><show-insured-value>true</show-insured-value></preferences>', $body);
    }

    public function testLabelsCanBeTransmittedWhenCreated(): void
    {
        $this->queueShipment();

        $this->carrier->getLabels($this->shipment(), $this->rate(), ['transmitShipment' => true]);

        $body = (string)$this->transport->requests()[0]->getBody();
        $this->assertStringContainsString('<transmit-shipment>true</transmit-shipment>', $body);
        $this->assertStringNotContainsString('<group-id>', $body);
    }

    public function testEachPackageIsItsOwnShipmentWithItsOwnLabel(): void
    {
        $this->queueShipment('123456789012');
        $this->queueShipment('123456789013');

        $shipment = $this->shipment();
        $shipment->addPackage(new Package(['weight' => '1', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']));

        $response = $this->carrier->getLabels($shipment, $this->rate());

        $this->assertCount(4, $this->transport->requests());
        $this->assertStringContainsString('<weight>1.000</weight>', (string)$this->transport->requests()[2]->getBody());
        $this->assertSame(['123456789012', '123456789013'], array_map(fn($label) => $label->getTrackingNumber(), $response->getLabels()));
        $this->assertSame([], $response->getErrors());
    }

    public function testLabelsStopAtThePackageThatFails(): void
    {
        $this->queueShipment('123456789012');
        $this->transport->queueFixture('canada-post/rates-schema-error.xml', 400);

        $shipment = $this->shipment();
        $shipment->addPackage(new Package(['weight' => '1', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']));
        $shipment->addPackage(new Package(['weight' => '1', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']));

        $response = $this->carrier->getLabels($shipment, $this->rate());

        $this->assertCount(3, $this->transport->requests());
        $this->assertCount(1, $response->getLabels());
        $this->assertStringStartsWith('Server: ', $response->getErrors()[0]);
    }

    /**
     * @dataProvider labelsOutsideCanadaProvider
     */
    public function testLabelsOutsideCanadaNeedTheRecipientsPhone(string $toPostalCode, string $toCountryCode): void
    {
        $response = $this->carrier->getLabels($this->shipment('K1A0B1', $toPostalCode, $toCountryCode), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['Canada Post needs the recipient’s phone number for labels sent outside Canada.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame(Failure::OPERATION_LABELS, $response->getFailures()[0]->getOperation());
        $this->assertSame([], $this->transport->requests());
    }

    /**
     * @dataProvider labelsOutsideCanadaProvider
     */
    public function testLabelsOutsideCanadaSendTheRecipientsPhone(string $toPostalCode, string $toCountryCode): void
    {
        $this->queueShipment();

        $shipment = $this->shipment('K1A0B1', $toPostalCode, $toCountryCode);
        $shipment->getTo()->setPhone('212-555-0142');

        $response = $this->carrier->getLabels($shipment, $this->rate());

        $this->assertCount(1, $response->getLabels());
        $this->assertSame([], $response->getErrors());
        $this->assertStringContainsString('<client-voice-number>212-555-0142</client-voice-number>', (string)$this->transport->requests()[0]->getBody());
    }

    public function labelsOutsideCanadaProvider(): array
    {
        return [
            'United States' => ['10001', 'US'],
            'International' => ['SW1A 1AA', 'GB'],
        ];
    }

    public function testDomesticLabelsDoNotNeedTheRecipientsPhone(): void
    {
        $this->queueShipment();

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertCount(1, $response->getLabels());
        $this->assertSame([], $response->getErrors());
        $this->assertStringNotContainsString('<client-voice-number>', (string)$this->transport->requests()[0]->getBody());
    }

    private function priceQuotes(array $quotes): string
    {
        $xml = '';

        foreach ($quotes as [$code, $name, $due]) {
            $xml .= <<<XML
    <price-quote>
        <service-code>{$code}</service-code>
        <service-link rel="service" href="https://ct.soa-gw.canadapost.ca/rs/ship/service/{$code}?country=CA" media-type="application/vnd.cpc.ship.rate-v4+xml"/>
        <service-name>{$name}</service-name>
        <price-details>
            <base>9.59</base>
            <taxes>
                <gst>0.00</gst>
                <pst>0.00</pst>
                <hst>1.25</hst>
            </taxes>
            <due>{$due}</due>
        </price-details>
        <weight-details/>
        <service-standard>
            <am-delivery>false</am-delivery>
            <guaranteed-delivery>true</guaranteed-delivery>
            <expected-transit-time>1</expected-transit-time>
            <expected-delivery-date>2026-12-11</expected-delivery-date>
        </service-standard>
    </price-quote>

XML;
        }

        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<price-quotes xmlns="http://www.canadapost.ca/ws/ship/rate-v4">
{$xml}</price-quotes>
XML;
    }

    private function queueShipment(string $trackingPin = '123456789012'): void
    {
        $this->transport->queue(200, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<shipment-info xmlns="http://www.canadapost.ca/ws/shipment-v8">
    <shipment-id>347881315405043891</shipment-id>
    <shipment-status>created</shipment-status>
    <tracking-pin>{$trackingPin}</tracking-pin>
    <links>
        <link rel="self" href="https://ct.soa-gw.canadapost.ca/rs/0001234567/0001234567/shipment/347881315405043891" media-type="application/vnd.cpc.shipment-v8+xml"/>
        <link rel="label" href="https://ct.soa-gw.canadapost.ca/ers/artifact/c70da5ed5a0d2c32/20238/0" media-type="application/pdf" index="0"/>
    </links>
</shipment-info>
XML);
        $this->transport->queue(200, '%PDF-1.4 label', ['Content-Type' => 'application/pdf']);
    }

    private function rate(): Rate
    {
        return new Rate([
            'carrier' => $this->carrier,
            'serviceCode' => 'DOM.EP',
        ]);
    }

    private function shipment(string $fromPostalCode = 'K1A0B1', string $toPostalCode = 'M5V3L9', string $toCountryCode = 'CA'): Shipment
    {
        return new Shipment([
            'from' => new Address(['firstName' => 'Sam', 'lastName' => 'Sender', 'street1' => '111 Wellington St', 'city' => 'Ottawa', 'stateProvince' => 'ON', 'postalCode' => $fromPostalCode, 'countryCode' => 'CA']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'street1' => '290 Bremner Blvd', 'city' => 'Toronto', 'stateProvince' => 'ON', 'postalCode' => $toPostalCode, 'countryCode' => $toCountryCode]),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
