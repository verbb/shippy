<?php
namespace verbb\shippy\tests\Unit;

use GuzzleHttp\Psr7\Query;
use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\Aramex;
use verbb\shippy\carriers\AramexAustralia;
use verbb\shippy\carriers\AramexNewZealand;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class AramexTest extends TestCase
{
    public static function carrierProvider(): array
    {
        return [
            'Australia' => [AramexAustralia::class],
            'New Zealand' => [AramexNewZealand::class],
        ];
    }

    /**
     * @dataProvider carrierProvider
     */
    public function testFailedLabelDownloadsAreReportedInsteadOfReturnedAsLabels(string $carrierClass): void
    {
        $transport = new FakeTransport();

        // Access tokens are cached per client ID, so use a unique one to consume the queued token
        $carrier = new $carrierClass([
            'clientId' => uniqid('aramex-test-', true),
            'clientSecret' => 'secret',
            'httpHandler' => $transport->handler(),
        ]);

        $transport->queueJson(['access_token' => 'token', 'expires_in' => 3600, 'token_type' => 'Bearer']);
        $transport->queueJson(['data' => ['conId' => 4321, 'items' => [['label' => 'MP0012345678']]]]);
        $transport->queueJson(['errors' => [['code' => 'NotFound', 'message' => 'Consignment labels not found.']]], 404);

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'P']));

        $this->assertSame([], $response->getLabels());
        $this->assertCount(1, $response->getErrors());
        $this->assertStringStartsWith('404 Client error', $response->getErrors()[0]);
        $this->assertSame(Failure::CATEGORY_HTTP, $response->getFailures()[0]->getCategory());
        $this->assertSame(4321, $response->getResponse()['data']['conId']);
    }

    public function testAustraliaUsesTheAramexConnectHostsAndScope(): void
    {
        $transport = new FakeTransport();
        $carrier = $this->carrier(AramexAustralia::class, $transport);
        $transport->queueJson(['data' => ['price' => 10, 'tax' => 1, 'total' => 11]]);

        $carrier->getRates($this->shipment());
        [$token, $quote] = $transport->requests();

        $this->assertSame('https://identity.aramexconnect.com.au/connect/token', (string)$token->getUri());
        $this->assertSame('ac-api-au', Query::parse((string)$token->getBody())['scope']);
        $this->assertSame('https://api.aramexconnect.com.au/api/consignments/quote', (string)$quote->getUri());
    }

    public function testAustraliaFallsBackToTheFastwayScopeWhenTheNewScopeIsRefused(): void
    {
        $transport = new FakeTransport();
        $carrier = new AramexAustralia([
            'clientId' => uniqid('aramex-test-', true),
            'clientSecret' => 'secret',
            'httpHandler' => $transport->handler(),
        ]);

        $transport->queueJson(['error' => 'invalid_scope'], 400);
        $transport->queueJson(['access_token' => 'legacy-token', 'expires_in' => 3600, 'token_type' => 'Bearer']);
        $transport->queueJson(['data' => ['price' => 10, 'tax' => 1, 'total' => 11]]);

        $response = $carrier->getRates($this->shipment());
        [$refused, $legacy, $quote] = $transport->requests();

        $this->assertSame([], $response->getErrors());
        $this->assertSame(11.0, (float)$response->getRates()[0]->getRate());
        $this->assertSame('ac-api-au', Query::parse((string)$refused->getBody())['scope']);
        $this->assertSame('fw-fl2-api-au', Query::parse((string)$legacy->getBody())['scope']);
        $this->assertSame('https://identity.aramexconnect.com.au/connect/token', (string)$legacy->getUri());
        $this->assertSame('Bearer legacy-token', $quote->getHeaderLine('Authorization'));
    }

    public function testAustraliaDoesNotRetryOtherTokenErrors(): void
    {
        $transport = new FakeTransport();
        $carrier = new AramexAustralia([
            'clientId' => uniqid('aramex-test-', true),
            'clientSecret' => 'secret',
            'httpHandler' => $transport->handler(),
        ]);

        $transport->queueJson(['error' => 'invalid_client'], 400);

        $response = $carrier->getRates($this->shipment());

        $this->assertCount(1, $transport->requests());
        $this->assertSame([], $response->getRates());
        $this->assertCount(1, $response->getErrors());
    }

    /**
     * @dataProvider carrierProvider
     */
    public function testPackagesAreSentAsNumbersWithTheReceiversEmail(string $carrierClass): void
    {
        $transport = new FakeTransport();
        $carrier = $this->carrier($carrierClass, $transport);
        $transport->queueJson(['data' => ['price' => 10, 'tax' => 1, 'total' => 11]]);

        $response = $carrier->getRates($this->shipment());
        $payload = json_decode((string)$transport->lastRequest()->getBody(), true);

        $this->assertSame(11.0, (float)$response->getRates()[0]->getRate());
        $this->assertSame('jane@example.com', $payload['To']['Email']);
        $this->assertSame(['StreetAddress', 'Locality', 'StateOrProvince', 'PostalCode', 'Country'], array_keys($payload['To']['Address']));
        $this->assertSame(2, $payload['Items'][0]['WeightDead']);
        $this->assertSame(20, $payload['Items'][0]['Length']);
        $this->assertSame(10, $payload['Items'][0]['Width']);
        $this->assertSame(5, $payload['Items'][0]['Height']);
    }

    /**
     * @dataProvider carrierProvider
     */
    public function testReceiversWithoutAnEmailSendNone(string $carrierClass): void
    {
        $transport = new FakeTransport();
        $carrier = $this->carrier($carrierClass, $transport);
        $transport->queueJson(['data' => ['total' => 11]]);

        $shipment = $this->shipment();
        $shipment->getTo()->setEmail('');
        $carrier->getRates($shipment);
        $payload = json_decode((string)$transport->lastRequest()->getBody(), true);

        $this->assertArrayNotHasKey('Email', $payload['To']);
    }

    /**
     * @dataProvider carrierProvider
     */
    public function testErrorObjectsAreReportedAsReadableMessages(string $carrierClass): void
    {
        $transport = new FakeTransport();
        $carrier = $this->carrier($carrierClass, $transport);
        $transport->queueJson(['errors' => [
            ['code' => 'PSC_LOC_MIS', 'message' => 'Locality Mismatch detected', 'suggestedValues' => ['SYDNEY', '', 'THE ROCKS']],
            ['code' => 'VAL_REQ', 'message' => 'Required Value Missing', 'suggestedValues' => []],
            ['code' => '', 'message' => ''],
        ]], 400);

        $response = $carrier->getRates($this->shipment());
        $failures = $response->getFailures();

        $this->assertSame([], $response->getRates());
        $this->assertSame('PSC_LOC_MIS: Locality Mismatch detected (suggested: SYDNEY, THE ROCKS)', $response->getErrors()[0]);
        $this->assertSame('VAL_REQ: Required Value Missing', $response->getErrors()[1]);
        $this->assertStringStartsWith('400 Client error', $response->getErrors()[2]);
        $this->assertCount(3, $failures);
        $this->assertSame(Failure::CATEGORY_CARRIER, $failures[0]->getCategory());
        $this->assertSame('PSC_LOC_MIS', $failures[0]->getCode());
        $this->assertSame(400, $failures[0]->getStatusCode());
        $this->assertSame(Failure::CATEGORY_HTTP, $failures[2]->getCategory());
    }

    /**
     * @dataProvider carrierProvider
     */
    public function testPickupScansAreInTransitAndTheLatestScanWins(string $carrierClass): void
    {
        $transport = new FakeTransport();
        $carrier = $this->carrier($carrierClass, $transport);
        $transport->queueJson(['data' => [
            ['scanType' => 'P', 'description' => 'Picked up', 'franchiseName' => 'Sydney', 'scannedDateTime' => '2026-12-01T09:15:00'],
        ]]);
        $transport->queueJson(['data' => [
            ['scanType' => 'P', 'description' => 'Picked up', 'franchiseName' => 'Sydney', 'scannedDateTime' => '2026-12-01T09:15:00'],
            ['scanType' => 'D', 'description' => 'Signature Obtained', 'franchiseName' => 'Sydney', 'scannedDateTime' => '2026-12-02T13:05:00'],
        ]]);
        $transport->queueJson(['errors' => [['code' => 'REC_NF', 'message' => 'Record not found']]], 404);

        $response = $carrier->getTrackingStatus(['MP 001', 'MP002', 'MP003']);
        [$first, $second, $third] = $response->getTracking();

        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $first->getStatus());
        $this->assertSame('Picked up', $first->getStatusDetail());
        $this->assertSame('MP001', $first->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $second->getStatus());
        $this->assertSame('Signature Obtained', $second->getStatusDetail());
        $this->assertSame(Tracking::STATUS_DELIVERED, $second->getDetails()[0]->getStatus());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $second->getDetails()[1]->getStatus());
        $this->assertSame('Sydney', $second->getDetails()[1]->getLocation());
        $this->assertSame(Tracking::STATUS_UNKNOWN, $third->getStatus());
        $this->assertSame('REC_NF: Record not found', $response->getErrors()[0]);
    }

    /**
     * @dataProvider carrierProvider
     */
    public function testConsignmentsWithLabelNumbersNeedNoLookup(string $carrierClass): void
    {
        $transport = new FakeTransport();
        $carrier = $this->carrier($carrierClass, $transport);
        $transport->queueJson(['data' => ['conId' => 4321, 'items' => [['label' => 'MP0012345678']]]]);
        $transport->queue(200, '%PDF-1.4', ['Content-Type' => 'application/pdf']);

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Postage']));

        $this->assertCount(3, $transport->requests());
        $this->assertSame('MP0012345678', $response->getLabels()[0]->getTrackingNumber());
        $this->assertSame([], $response->getErrors());
    }

    /**
     * @dataProvider carrierProvider
     */
    public function testAFailedLabelNumberLookupStillReturnsTheLabel(string $carrierClass): void
    {
        $transport = new FakeTransport();
        $carrier = $this->carrier($carrierClass, $transport);
        $transport->queueJson(['data' => ['consignmentId' => 4321]]);
        $transport->queue(200, '%PDF-1.4', ['Content-Type' => 'application/pdf']);
        $transport->queueJson(['errors' => [['code' => 'REC_NF', 'message' => 'Record not found']]], 404);

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Postage']));

        $this->assertCount(1, $response->getLabels());
        $this->assertSame('', $response->getLabels()[0]->getTrackingNumber());
        $this->assertSame('REC_NF: Record not found', $response->getErrors()[0]);
        $this->assertSame('4321', $response->getFailures()[0]->getReference());
    }

    public function testGlobalTrackingSendsOneListAndParsesSingleAndRepeatedResults(): void
    {
        $transport = new FakeTransport();
        $carrier = new Aramex(['username' => 'user', 'password' => 'secret', 'source' => ' 24 ', 'httpHandler' => $transport->handler()]);

        // Any prefix can be used for the arrays namespace
        $update = fn(string $code, string $date) => "<TrackingResult><WaybillNumber>1</WaybillNumber><UpdateCode>{$code}</UpdateCode><UpdateDescription>{$code} scan</UpdateDescription><UpdateDateTime>{$date}</UpdateDateTime><UpdateLocation>Dubai</UpdateLocation></TrackingResult>";
        $transport->queue(200, '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><ShipmentTrackingResponse xmlns="http://ws.aramex.net/ShippingAPI/v1/"><Notifications/><HasErrors>false</HasErrors>'
            . '<TrackingResults xmlns:b="http://schemas.microsoft.com/2003/10/Serialization/Arrays">'
            . '<b:KeyValueOfstringArrayOfTrackingResultmFAkxlpY><b:Key>111</b:Key><b:Value>' . $update('SH001', '2026-12-01T10:00:00') . $update('SH005', '2026-12-02T10:00:00') . '</b:Value></b:KeyValueOfstringArrayOfTrackingResultmFAkxlpY>'
            . '<b:KeyValueOfstringArrayOfTrackingResultmFAkxlpY><b:Key>222</b:Key><b:Value>' . $update('SH003', '2026-12-02T08:00:00') . '</b:Value></b:KeyValueOfstringArrayOfTrackingResultmFAkxlpY>'
            . '</TrackingResults><NonExistingWaybills xmlns:b="http://schemas.microsoft.com/2003/10/Serialization/Arrays"><b:string>333</b:string></NonExistingWaybills></ShipmentTrackingResponse></s:Body></s:Envelope>');

        $response = $carrier->getTrackingStatus(['111', '2 22', '333', '111']);
        $xml = (string)$transport->lastRequest()->getBody();

        $this->assertSame(1, substr_count($xml, '<Shipments>'));
        $this->assertStringContainsString('<Shipments><arr:string>111</arr:string><arr:string>222</arr:string><arr:string>333</arr:string></Shipments>', $xml);
        $this->assertStringContainsString('<Source>24</Source>', $xml);

        [$first, $second, $third] = $response->getTracking();
        $this->assertCount(3, $response->getTracking());
        $this->assertSame(Tracking::STATUS_DELIVERED, $first->getStatus());
        $this->assertSame('SH005 scan', $first->getStatusDetail());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $first->getDetails()[1]->getStatus());
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $second->getStatus());
        $this->assertSame('Dubai', $second->getDetails()[0]->getLocation());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $third->getStatus());
        $this->assertSame([], $response->getErrors());
    }

    public function testGlobalTrackingReportsNotificationsFaultsAndEmptyResults(): void
    {
        $transport = new FakeTransport();
        $carrier = new Aramex(['username' => 'user', 'password' => 'secret', 'httpHandler' => $transport->handler()]);
        $envelope = fn(string $body) => '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>' . $body . '</s:Body></s:Envelope>';

        $transport->queue(200, $envelope('<ShipmentTrackingResponse xmlns="http://ws.aramex.net/ShippingAPI/v1/"><Notifications><Notification><Code>ERR01</Code><Message>Invalid credentials</Message></Notification><Notification><Code>ERR02</Code><Message>Account locked</Message></Notification></Notifications><HasErrors>true</HasErrors><TrackingResults/></ShipmentTrackingResponse>'));
        $transport->queue(500, $envelope('<s:Fault><faultcode>s:Client</faultcode><faultstring xml:lang="en-US">The formatter threw an exception.</faultstring></s:Fault>'));
        $transport->queue(200, $envelope('<ShipmentTrackingResponse xmlns="http://ws.aramex.net/ShippingAPI/v1/"><Notifications/><HasErrors>false</HasErrors><TrackingResults/></ShipmentTrackingResponse>'));

        $response = $carrier->getTrackingStatus(['111']);
        $this->assertSame(['ERR01: Invalid credentials', 'ERR02: Account locked'], $response->getErrors());
        $this->assertSame(Tracking::STATUS_UNKNOWN, $response->getTracking()[0]->getStatus());

        $response = $carrier->getTrackingStatus(['111']);
        $this->assertSame('The formatter threw an exception.', $response->getErrors()[0]);
        $this->assertStringStartsWith('500 Server error', $response->getErrors()[1]);

        $response = $carrier->getTrackingStatus(['111']);
        $this->assertSame([], $response->getErrors());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $response->getTracking()[0]->getStatus());
    }

    public function testGlobalRatesNameTheProductAndUseTheDomesticProductOnceSet(): void
    {
        $transport = new FakeTransport();
        $carrier = new Aramex(['username' => 'user', 'password' => 'secret', 'source' => '', 'httpHandler' => $transport->handler()]);
        $international = $this->globalShipment('JO');
        $domestic = $this->globalShipment('AE');

        foreach (range(1, 4) as $i) {
            $transport->queueJson(['HasErrors' => false, 'TotalAmount' => ['CurrencyCode' => 'AED', 'Value' => 50]]);
        }

        $rate = $carrier->getRates($international)->getRates()[0];
        $payload = json_decode((string)$transport->lastRequest()->getBody(), true);

        $this->assertSame('PPX', $rate->getServiceCode());
        $this->assertSame('Priority Parcel Express', $rate->getServiceName());
        $this->assertSame(['EXP', 'PPX'], [$payload['ShipmentDetails']['ProductGroup'], $payload['ShipmentDetails']['ProductType']]);
        $this->assertArrayNotHasKey('Source', $payload['ClientInfo']);

        // Without a domestic product, domestic shipments are quoted as before
        $carrier->getRates($domestic);
        $payload = json_decode((string)$transport->lastRequest()->getBody(), true);
        $this->assertSame(['EXP', 'PPX'], [$payload['ShipmentDetails']['ProductGroup'], $payload['ShipmentDetails']['ProductType']]);

        $carrier->setDomesticProductType('ONP');
        $carrier->setSource('7');
        $rate = $carrier->getRates($domestic)->getRates()[0];
        $payload = json_decode((string)$transport->lastRequest()->getBody(), true);

        $this->assertSame(['DOM', 'ONP'], [$payload['ShipmentDetails']['ProductGroup'], $payload['ShipmentDetails']['ProductType']]);
        $this->assertSame('ONP', $rate->getServiceCode());
        $this->assertSame('ONP', $rate->getServiceName());
        $this->assertSame(7, $payload['ClientInfo']['Source']);

        $carrier->getRates($international);
        $payload = json_decode((string)$transport->lastRequest()->getBody(), true);
        $this->assertSame(['EXP', 'PPX'], [$payload['ShipmentDetails']['ProductGroup'], $payload['ShipmentDetails']['ProductType']]);
    }

    public function testGlobalProductNamesMatchAramexsOwnIntegrations(): void
    {
        // As named in Aramex's WooCommerce, Magento and PrestaShop extensions
        $this->assertSame([
            'PPX' => 'Priority Parcel Express',
            'DPX' => 'Value Express Parcels',
            'GPX' => 'Ground Parcel Express',
        ], Aramex::getServiceCodes());
    }

    private function globalShipment(string $to): Shipment
    {
        return new Shipment([
            'from' => new Address(['street1' => '1 Sheikh Zayed Rd', 'city' => 'Dubai', 'countryCode' => 'AE']),
            'to' => new Address(['street1' => '2 Main St', 'city' => 'Amman', 'countryCode' => $to]),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
            'currency' => 'AED',
        ]);
    }

    private function carrier(string $carrierClass, FakeTransport $transport): AramexAustralia|AramexNewZealand
    {
        // Access tokens are cached per client ID, so use a unique one to consume the queued token
        $carrier = new $carrierClass([
            'clientId' => uniqid('aramex-test-', true),
            'clientSecret' => 'secret',
            'httpHandler' => $transport->handler(),
        ]);

        $transport->queueJson(['access_token' => 'token', 'expires_in' => 3600, 'token_type' => 'Bearer']);

        return $carrier;
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address(['street1' => '1 Main St', 'city' => 'Melbourne', 'stateProvince' => 'VIC', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'phone' => '0400000000', 'email' => 'jane@example.com', 'street1' => '1 High St', 'city' => 'Sydney', 'stateProvince' => 'NSW', 'postalCode' => '2000', 'countryCode' => 'AU']),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
