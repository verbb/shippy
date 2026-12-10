<?php
namespace verbb\shippy\tests\Unit;

use DateTime;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\TNTAustralia;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;

class TNTAustraliaTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testSandboxModeUsesTheUatEnvironment(): void
    {
        $this->transport->queueFixture('tnt-australia/rates.xml');

        $this->carrier()->getRates($this->shipment());

        $this->assertSame('https://uat.tntexpress.com.au/Rttnet/inputRequest.aspx', (string)$this->transport->lastRequest()->getUri());
    }

    public function testProductionModeUsesTheProductionEnvironment(): void
    {
        $this->transport->queueFixture('tnt-australia/rates.xml');

        $this->carrier(['isProduction' => true])->getRates($this->shipment());

        $this->assertSame('https://api.tntexpress.com.au/Rttnet/inputRequest.aspx', (string)$this->transport->lastRequest()->getUri());
    }

    public function testRequestUrlEncodesTheXmlBeforeFormEncoding(): void
    {
        $this->transport->queueFixture('tnt-australia/rates.xml');

        $this->carrier()->getRates($this->shipment());

        parse_str((string)$this->transport->lastRequest()->getBody(), $form);

        $this->assertSame('test-user', $form['Username']);
        $this->assertSame('test-password', $form['Password']);

        // Form decoding leaves the XML still URL-encoded once, as RTT Net expects
        $this->assertStringStartsWith('%3C%3Fxml', $form['XMLRequest']);
        $this->assertStringContainsString('<ratedTransitTimeEnquiry>', urldecode($form['XMLRequest']));
    }

    public function testDimensionsAreRoundedUpToWholeCentimetresAndWeightKeepsDecimals(): void
    {
        $this->transport->queueFixture('tnt-australia/rates.xml');

        $this->carrier()->getRates($this->shipment(['length' => '20.2', 'width' => '0.3', 'height' => '5', 'weight' => '2.4']));

        $xml = $this->requestXml();

        $this->assertStringContainsString('<length>21</length><width>1</width><height>5</height>', $xml);
        $this->assertStringContainsString('<weight unit="kg"><weight>2.400</weight></weight>', $xml);
    }

    public function testShippingDateIsAWorkingDayAfterTodayAtTheCollectionAddress(): void
    {
        $this->transport->queueFixture('tnt-australia/rates.xml');

        $this->carrier()->getRates($this->shipment([], 'WA'));

        preg_match('/<shippingDate>(.*?)<\/shippingDate>/', $this->requestXml(), $matches);

        $timeZone = new DateTimeZone('Australia/Perth');
        $shippingDate = new DateTime($matches[1], $timeZone);

        $this->assertGreaterThan((new DateTime('today', $timeZone))->format('Y-m-d'), $shippingDate->format('Y-m-d'));
        $this->assertLessThanOrEqual(5, (int)$shippingDate->format('N'));
    }

    public function testRatesAreReadFromEveryRatedProduct(): void
    {
        // A redacted RTT Net UAT response, with broken rules noting that a weekend pushes back delivery
        $this->transport->queueFixture('tnt-australia/rates.xml');

        $response = $this->carrier()->getRates($this->shipment());

        $rates = [];

        foreach ($response->getRates() as $rate) {
            $rates[$rate->getServiceCode()] = [$rate->getServiceName(), $rate->getRate(), $rate->getCurrency()];
        }

        $this->assertSame([
            'EX10' => ['10:00 Express', '72.17', 'AUD'],
            'EX12' => ['FedEx Priority Express', '54.12', 'AUD'],
            '712' => ['FedEx First', '102.24', 'AUD'],
            '717B' => ['Technology Express - Sensitive Express', '45.36', 'AUD'],
            '73' => ['ONFC Satchel', '35.89', 'AUD'],
            '75' => ['FedEx Priority', '28.67', 'AUD'],
            '76' => ['FedEx Road Express', '34.83', 'AUD'],
        ], $rates);

        // Broken rules that come with rates are notes, not errors
        $this->assertSame([], $response->getErrors());
        $this->assertSame([], $response->getFailures());
    }

    public function testRatesHaveTheEstimatedDeliveryDateAtTheDeliveryAddress(): void
    {
        $this->transport->queueFixture('tnt-australia/rates.xml');

        $rate = $this->carrier()->getRates($this->shipment())->getRates()[0];

        $this->assertSame('2026-12-14T10:00:00+11:00', $rate->getDeliveryDate()->format('c'));
    }

    public function testASingleRatedProductReturnsOneRate(): void
    {
        $this->transport->queueFixture('tnt-australia/rates-single-product.xml');

        $rates = $this->carrier()->getRates($this->shipment())->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('EX10', $rates[0]->getServiceCode());
        $this->assertSame('72.17', $rates[0]->getRate());
    }

    public function testLoginErrorIsReportedAsAnAuthenticationFailure(): void
    {
        $this->transport->queueFixture('tnt-australia/error-login.xml');

        $response = $this->carrier()->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(['004: Username and password combination is incorrect.'], $response->getErrors());
        $this->assertCount(1, $response->getFailures());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
        $this->assertSame('004', $response->getFailures()[0]->getCode());
    }

    public function testBrokenRuleWithoutRatesIsReportedAsACarrierFailure(): void
    {
        $this->transport->queueFixture('tnt-australia/broken-rule-suburb.xml');

        $response = $this->carrier()->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(['591: The Receiver/Destination Suburb and Postcode (Auckland/1010) are invalid. Please check your details and try again.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
        $this->assertSame('591', $response->getFailures()[0]->getCode());
    }

    public function testPublicHolidayCollectionDateIsRetriedOnTheNextWorkingDay(): void
    {
        $this->transport->queueFixture('tnt-australia/broken-rule-collection-date.xml');
        $this->transport->queueFixture('tnt-australia/rates.xml');

        $response = $this->carrier()->getRates($this->shipment());

        $this->assertCount(7, $response->getRates());
        $this->assertSame([], $response->getFailures());

        $dates = $this->requestedShippingDates();

        $this->assertCount(2, $dates);
        $this->assertGreaterThan($dates[0], $dates[1]);
    }

    public function testCollectionDateRetriesStopAfterTwoMoreWorkingDays(): void
    {
        $this->transport->queueFixture('tnt-australia/broken-rule-collection-date.xml');
        $this->transport->queueFixture('tnt-australia/broken-rule-collection-date.xml');
        $this->transport->queueFixture('tnt-australia/broken-rule-collection-date.xml');
        $this->transport->queueFixture('tnt-australia/rates.xml');

        $response = $this->carrier()->getRates($this->shipment());

        $this->assertCount(3, $this->transport->requests());
        $this->assertSame([], $response->getRates());
        $this->assertSame('474', $response->getFailures()[0]->getCode());
    }

    public function testDestinationOutsideAustraliaFailsWithoutARequest(): void
    {
        $shipment = new Shipment([
            'from' => $this->address('Melbourne', 'VIC', '3000'),
            'to' => new Address(['street1' => '1 Queen Street', 'city' => 'Auckland', 'postalCode' => '1010', 'countryCode' => 'NZ']),
        ]);

        $shipment->addPackage(new Package(['length' => '20', 'width' => '15', 'height' => '5', 'weight' => '1', 'dimensionUnit' => 'cm', 'weightUnit' => 'kg']));

        $response = $this->carrier()->getRates($shipment);

        $this->assertSame([], $this->transport->requests());
        $this->assertSame(['TNT Australia only quotes shipments within Australia.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
    }

    private function carrier(array $config = []): TNTAustralia
    {
        return new TNTAustralia(array_merge([
            'accountNumber' => '12345678',
            'username' => 'test-user',
            'password' => 'test-password',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function address(string $city, string $state, string $postalCode): Address
    {
        return new Address(['street1' => '1 Test Street', 'city' => $city, 'stateProvince' => $state, 'postalCode' => $postalCode, 'countryCode' => 'AU']);
    }

    private function shipment(array $package = [], string $fromState = 'VIC'): Shipment
    {
        $shipment = new Shipment([
            'from' => $fromState === 'WA' ? $this->address('Perth', 'WA', '6000') : $this->address('Melbourne', 'VIC', '3000'),
            'to' => $this->address('Sydney', 'NSW', '2000'),
        ]);

        $shipment->addPackage(new Package(array_merge([
            'length' => '20', 'width' => '15', 'height' => '5', 'weight' => '1',
            'dimensionUnit' => 'cm', 'weightUnit' => 'kg',
        ], $package)));

        return $shipment;
    }

    private function requestXml(?int $index = null): string
    {
        $requests = $this->transport->requests();
        $request = $index === null ? end($requests) : $requests[$index];

        parse_str((string)$request->getBody(), $form);

        return urldecode($form['XMLRequest']);
    }

    private function requestedShippingDates(): array
    {
        $dates = [];

        foreach (array_keys($this->transport->requests()) as $index) {
            preg_match('/<shippingDate>(.*?)<\/shippingDate>/', $this->requestXml($index), $matches);
            $dates[] = $matches[1];
        }

        return $dates;
    }
}
