<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\CanadaPost;
use verbb\shippy\models\Address;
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
        $this->assertCount(1, $response->getErrors());
        $this->assertStringStartsWith('400 Client error', $response->getErrors()[0]);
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

    private function rate(): Rate
    {
        return new Rate([
            'carrier' => $this->carrier,
            'serviceCode' => 'DOM.EP',
        ]);
    }

    private function shipment(string $fromPostalCode = 'K1A0B1', string $toPostalCode = 'M5V3L9'): Shipment
    {
        return new Shipment([
            'from' => new Address(['firstName' => 'Sam', 'lastName' => 'Sender', 'street1' => '111 Wellington St', 'city' => 'Ottawa', 'stateProvince' => 'ON', 'postalCode' => $fromPostalCode, 'countryCode' => 'CA']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'street1' => '290 Bremner Blvd', 'city' => 'Toronto', 'stateProvince' => 'ON', 'postalCode' => $toPostalCode, 'countryCode' => 'CA']),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
