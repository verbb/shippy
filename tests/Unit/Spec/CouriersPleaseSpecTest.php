<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\CouriersPlease;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * CouriersPlease quote requests and the documented responses, checked against an OpenAPI document written from the
 * Domestic Quote API documentation, version 2.0.1 (`couriersplease/domestic-quote-v2.json`).
 */
class CouriersPleaseSpecTest extends TestCase
{
    use SpecAssertions;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testQuoteRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier();

        $packages = [
            [new Package(['weight' => '1.4', 'width' => '10.2', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm'])],
            [new Package(['weight' => '0.004', 'width' => '0.3', 'length' => '1', 'height' => '1', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm'])],
            [
                new Package(['weight' => '0.5', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
                new Package(['weight' => '31.999', 'width' => '179.5', 'length' => '60', 'height' => '40', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ];

        foreach ($packages as $set) {
            $this->transport->queueJson(['responseCode' => 'SUCCESS', 'msg' => '', 'data' => []]);
            $carrier->getRates($this->shipment($set));

            $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
        }
    }

    public function testSuccessExampleIsParsedWithFuelAndGst(): void
    {
        $spec = $this->spec();
        $spec->queueExample($this->transport, 'post', '/domestic/quote', 200);

        $response = $this->carrier()->getRates($this->shipment());
        $rates = $response->getRates();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(5, $rates);
        $this->assertSame('DSL', $rates[0]->getServiceCode());
        $this->assertSame('Domestic Priority - Signature Required', $rates[0]->getServiceName());

        // (70.55 + 6.70) + 10% GST
        $this->assertSame(84.98, (float)$rates[0]->getRate());
        $this->assertSame('Domestic Saver - Signature Required', $rates[3]->getServiceName());
        $this->assertSame(50.05, (float)$rates[3]->getRate());
    }

    public function testInvalidInputExampleIsReported(): void
    {
        $spec = $this->spec();
        $spec->queueExample($this->transport, 'post', '/domestic/quote', 400);

        $response = $this->carrier()->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame('Please select To Postcode.', $response->getErrors()[0]);
        $this->assertSame('Please select To Suburb.', $response->getErrors()[1]);
        $this->assertSame('INVALID_INPUT', $response->getFailures()[0]->getCode());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
    }

    public function testUnauthorizedExampleIsReported(): void
    {
        $spec = $this->spec();
        $spec->queueExample($this->transport, 'post', '/domestic/quote', 401);

        $response = $this->carrier()->getRates($this->shipment());
        $categories = array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures());

        $this->assertSame([], $response->getRates());
        $this->assertSame('Not a valid token.', $response->getErrors()[0]);
        $this->assertSame([Failure::CATEGORY_CARRIER, Failure::CATEGORY_AUTHENTICATION], $categories);
    }

    private function spec(): Spec
    {
        return Spec::load('couriersplease/domestic-quote-v2.json', 'https://www.couriersplease.com.au/ (API developer portal, CP_API_ALL.zip)');
    }

    private function carrier(): CouriersPlease
    {
        return new CouriersPlease([
            'accountNumber' => 'W99999',
            'apiKey' => 'ABC123456789',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function shipment(?array $packages = null): Shipment
    {
        return new Shipment([
            'from' => new Address(['city' => 'Melbourne', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['city' => 'Sydney', 'postalCode' => '2000', 'countryCode' => 'AU']),
            'packages' => $packages ?? [
                new Package(['weight' => '1.4', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
