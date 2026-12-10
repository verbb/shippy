<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\Aramex;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\SpecAssertions;
use verbb\shippy\tests\Support\XsdSchema;

/**
 * Aramex (global) requests and responses, checked against the XSD files its WCF services publish at
 * `ws.aramex.net/ShippingAPI.V2/{service}/Service_1_0.svc?xsd=xsdN` (`aramex/Tracking`, `aramex/RateCalculator`).
 *
 * Aramex publishes no response samples, so the responses here are written to the XSD and validated against it first.
 */
class AramexSpecTest extends TestCase
{
    use SpecAssertions;

    private const SOURCE = 'https://ws.aramex.net/ShippingAPI.V2/Tracking/Service_1_0.svc?wsdl';
    private const ARRAYS = 'http://schemas.microsoft.com/2003/10/Serialization/Arrays';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testTrackingRequestsMatchTheSchema(): void
    {
        $xsd = $this->trackingSchema();

        foreach ([['12345678901'], ['12345678901', '1234 5678 902', '12345678903']] as $numbers) {
            $this->transport->queue(200, $this->trackingResponse(''));
            $this->carrier(['source' => '24'])->getTrackingStatus($numbers);

            $xml = (string)$this->transport->lastRequest()->getBody();
            $this->assertSame([], $xsd->validateXml($xml, 'ShipmentTrackingRequest'));

            // One `Shipments` list holds every number
            $this->assertSame(1, substr_count($xml, '<Shipments>'));
            $this->assertSame(count($numbers), substr_count($xml, '<arr:string>'));
            $this->assertStringContainsString('<Source>24</Source>', $xml);
            $this->assertStringNotContainsString('1234 5678', $xml);
        }
    }

    public function testABlankSourceIsLeftOut(): void
    {
        $xsd = $this->trackingSchema();

        $this->transport->queue(200, $this->trackingResponse(''));
        $this->carrier(['source' => ''])->getTrackingStatus(['12345678901']);
        $xml = (string)$this->transport->lastRequest()->getBody();

        $this->assertSame([], $xsd->validateXml($xml, 'ShipmentTrackingRequest'));
        $this->assertStringNotContainsString('<Source', $xml);
    }

    public function testSchemaValidTrackingResponsesAreParsed(): void
    {
        $xsd = $this->trackingSchema();

        $results = $this->result('12345678901', [
            $this->update('12345678901', 'SH003', 'Out for Delivery', '2026-12-02T08:00:00', 'Dubai'),
            $this->update('12345678901', 'SH005', 'Delivered', '2026-12-02T14:30:00', 'Dubai'),
            $this->update('12345678901', 'SH001', 'Record created', '2026-12-01T10:00:00', 'Amman'),
        ]) . $this->result('12345678902', [
            $this->update('12345678902', 'SH001', 'Record created', '2026-12-01T10:00:00', 'Amman'),
        ]);

        $body = $this->trackingResponse($results, ['99999999999']);
        $this->assertSame([], $xsd->validateXml($body, 'ShipmentTrackingResponse'));
        $this->transport->queue(200, $body);

        $response = $this->carrier()->getTrackingStatus(['12345678901', '12345678902', '99999999999']);
        [$first, $second, $third] = $response->getTracking();

        $this->assertSame([], $response->getErrors());
        $this->assertSame('12345678901', $first->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $first->getStatus());
        $this->assertSame('Delivered', $first->getStatusDetail());
        $this->assertCount(3, $first->getDetails());
        $this->assertSame('Out for Delivery', $first->getDetails()[1]->getDescription());
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $first->getDetails()[1]->getStatus());
        $this->assertSame('Dubai', $first->getDetails()[1]->getLocation());

        // A single update decodes as the update itself, not a list
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $second->getStatus());
        $this->assertCount(1, $second->getDetails());
        $this->assertSame('Amman', $second->getDetails()[0]->getLocation());

        $this->assertSame('99999999999', $third->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $third->getStatus());
    }

    public function testTrackingNotificationsAreReported(): void
    {
        $xsd = $this->trackingSchema();

        $body = $this->trackingResponse('', [], '<Notification><Code>ERR01</Code><Message>Invalid user name or password</Message></Notification>');
        $this->assertSame([], $xsd->validateXml($body, 'ShipmentTrackingResponse'));
        $this->transport->queue(200, $body);

        $response = $this->carrier()->getTrackingStatus(['12345678901']);

        $this->assertSame(['ERR01: Invalid user name or password'], $response->getErrors());
        $this->assertSame(Tracking::STATUS_UNKNOWN, $response->getTracking()[0]->getStatus());
    }

    public function testRateRequestsMatchTheSchema(): void
    {
        $xsd = XsdSchema::load('aramex/RateCalculator', 'https://ws.aramex.net/ShippingAPI.V2/RateCalculator/Service_1_0.svc?wsdl');

        foreach (['24' => true, '' => false] as $source => $hasSource) {
            $carrier = $this->carrier(['source' => (string)$source, 'domesticProductType' => 'ONP']);

            foreach ([$this->shipment('AE', 'JO'), $this->shipment('AE', 'AE')] as $shipment) {
                $this->transport->queueJson(['HasErrors' => false, 'Notifications' => [], 'TotalAmount' => ['CurrencyCode' => 'AED', 'Value' => 120.5]]);
                $carrier->getRates($shipment);

                $body = $this->requestBody($this->transport->lastRequest());
                $this->assertSame([], $xsd->validateJson($body, 'RateCalculatorRequest'));
                $this->assertSame($hasSource, isset($body->ClientInfo->Source));
            }
        }
    }

    public function testSchemaValidRateResponsesAreParsed(): void
    {
        $xsd = XsdSchema::load('aramex/RateCalculator', 'https://ws.aramex.net/ShippingAPI.V2/RateCalculator/Service_1_0.svc?wsdl');
        $data = ['Transaction' => null, 'Notifications' => [], 'HasErrors' => false, 'TotalAmount' => ['CurrencyCode' => 'AED', 'Value' => 120.5], 'RateDetails' => null, 'AdditionalCharges' => null];
        $error = ['Transaction' => null, 'Notifications' => [['Code' => 'ERR52', 'Message' => 'Destination country is invalid']], 'HasErrors' => true, 'TotalAmount' => null, 'RateDetails' => null, 'AdditionalCharges' => null];

        $this->assertSame([], $xsd->validateJson(json_decode(json_encode($data)), 'RateCalculatorResponse'));
        $this->assertSame([], $xsd->validateJson(json_decode(json_encode($error)), 'RateCalculatorResponse'));

        $this->transport->queueJson($data);
        $this->transport->queueJson($error);
        $carrier = $this->carrier();

        $rates = $carrier->getRates($this->shipment('AE', 'JO'))->getRates();
        $this->assertCount(1, $rates);
        $this->assertSame('PPX', $rates[0]->getServiceCode());
        $this->assertSame(120.5, (float)$rates[0]->getRate());
        $this->assertSame('AED', $rates[0]->getCurrency());

        $response = $carrier->getRates($this->shipment('AE', 'JO'));
        $this->assertSame([], $response->getRates());
        $this->assertSame(['ERR52: Destination country is invalid'], $response->getErrors());
    }

    private function trackingSchema(): XsdSchema
    {
        return XsdSchema::load('aramex/Tracking', self::SOURCE);
    }

    private function carrier(array $config = []): Aramex
    {
        return new Aramex(array_merge([
            'username' => 'user@example.com',
            'password' => 'secret',
            'version' => 'v1.0',
            'accountNumber' => '20016',
            'accountPin' => '331421',
            'accountEntity' => 'AMM',
            'accountCountryCode' => 'JO',
            'isProduction' => true,
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(string $from, string $to): Shipment
    {
        return new Shipment([
            'from' => new Address(['street1' => '1 Sheikh Zayed Rd', 'city' => 'Dubai', 'countryCode' => $from]),
            'to' => new Address(['street1' => '2 King Hussein St', 'city' => $to === 'AE' ? 'Abu Dhabi' : 'Amman', 'countryCode' => $to]),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
            'currency' => 'AED',
        ]);
    }

    private function trackingResponse(string $results, array $missing = [], string $notifications = ''): string
    {
        $missing = implode('', array_map(fn($number) => "<a:string>{$number}</a:string>", $missing));
        $hasErrors = $notifications !== '' ? 'true' : 'false';

        return '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
            . '<ShipmentTrackingResponse xmlns="http://ws.aramex.net/ShippingAPI/v1/" xmlns:i="http://www.w3.org/2001/XMLSchema-instance">'
            . '<Transaction i:nil="true"/>'
            . "<Notifications>{$notifications}</Notifications>"
            . "<HasErrors>{$hasErrors}</HasErrors>"
            . '<TrackingResults xmlns:a="' . self::ARRAYS . '">' . $results . '</TrackingResults>'
            . '<NonExistingWaybills xmlns:a="' . self::ARRAYS . '">' . $missing . '</NonExistingWaybills>'
            . '</ShipmentTrackingResponse></s:Body></s:Envelope>';
    }

    private function result(string $number, array $updates): string
    {
        return '<a:KeyValueOfstringArrayOfTrackingResultmFAkxlpY>'
            . "<a:Key>{$number}</a:Key>"
            . '<a:Value>' . implode('', $updates) . '</a:Value>'
            . '</a:KeyValueOfstringArrayOfTrackingResultmFAkxlpY>';
    }

    private function update(string $number, string $code, string $description, string $date, string $location): string
    {
        return '<TrackingResult>'
            . "<WaybillNumber>{$number}</WaybillNumber>"
            . "<UpdateCode>{$code}</UpdateCode>"
            . "<UpdateDescription>{$description}</UpdateDescription>"
            . "<UpdateDateTime>{$date}</UpdateDateTime>"
            . "<UpdateLocation>{$location}</UpdateLocation>"
            . '<Comments i:nil="true"/>'
            . '<ProblemCode i:nil="true"/>'
            . '<GrossWeight>2</GrossWeight>'
            . '<ChargeableWeight>2</ChargeableWeight>'
            . '<WeightUnit>KG</WeightUnit>'
            . '<UpdateTimeZone i:nil="true"/>'
            . '</TrackingResult>';
    }
}
