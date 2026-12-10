<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\CouriersPlease;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;

class CouriersPleaseTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testQuotesAreReadFromDataWithFuelAndGst(): void
    {
        $this->transport->queueJson(['responseCode' => 'SUCCESS', 'msg' => '', 'data' => [
            ['CalculatedFreightCharge' => '19.00', 'CalculatedFuelCharge' => '1.81', 'RateCardCode' => 'DSL', 'RateCardDescription' => 'Domestic Priority '],
            ['CalculatedFreightCharge' => '10.00', 'RateCardCode' => 'REC', 'RateCardDescription' => 'Domestic Saver'],
        ]]);

        $response = $this->carrier()->getRates($this->shipment());
        $rates = $response->getRates();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(2, $rates);

        // The documented example: ($19.00 + $1.81) + 10% GST = $22.89
        $this->assertSame(22.89, (float)$rates[0]->getRate());
        $this->assertSame('DSL', $rates[0]->getServiceCode());
        $this->assertSame('Domestic Priority', $rates[0]->getServiceName());
        $this->assertSame(11.0, (float)$rates[1]->getRate());
    }

    public function testRequestsSendExactWeightsWholeCentimetresAndAcceptJson(): void
    {
        $this->transport->queueJson(['responseCode' => 'SUCCESS', 'msg' => '', 'data' => []]);

        $this->carrier()->getRates($this->shipment([
            new Package(['weight' => '1.4', 'width' => '10.2', 'length' => '20', 'height' => '0.2', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            new Package(['weight' => '0.001', 'width' => '1', 'length' => '1', 'height' => '1', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
        ]));

        $request = $this->transport->lastRequest();
        $payload = json_decode((string)$request->getBody(), true);

        $this->assertSame('application/json', $request->getHeaderLine('Accept'));
        $this->assertSame('Basic ' . base64_encode('W99999:ABC123456789'), $request->getHeaderLine('Authorization'));
        $this->assertSame('https://api-test.couriersplease.com.au/v2/domestic/quote', (string)$request->getUri());
        $this->assertSame('0800', $payload['toPostcode']);
        $this->assertSame(['quantity' => 1, 'length' => 20, 'height' => 1, 'width' => 11, 'physicalWeight' => 1.4], $payload['items'][0]);
        $this->assertSame(0.01, $payload['items'][1]['physicalWeight']);
    }

    public function testInvalidInputIsReportedFromItsErrors(): void
    {
        $this->transport->queueJson(['responseCode' => 'INVALID_INPUT', 'msg' => 'Data Validation Error', 'data' => ['errors' => [
            ['type' => 'Required Field', 'field' => 'toSuburb', 'description' => 'Please select To Suburb.'],
        ]]], 400);

        $response = $this->carrier()->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame('Please select To Suburb.', $response->getErrors()[0]);
        $this->assertStringStartsWith('400 Client error', $response->getErrors()[1]);
        $this->assertSame('INVALID_INPUT', $response->getFailures()[0]->getCode());
        $this->assertSame(400, $response->getFailures()[0]->getStatusCode());
    }

    public function testAFailureWithoutErrorsUsesItsMessage(): void
    {
        $this->transport->queueJson(['responseCode' => 'SERVICE_UNAVAILABLE', 'msg' => '', 'data' => null]);
        $this->transport->queueJson(['responseCode' => 'UNAUTHORIZED', 'msg' => 'Not a valid token.', 'data' => ''], 401);

        $response = $this->carrier()->getRates($this->shipment());
        $this->assertSame(['SERVICE_UNAVAILABLE'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());

        $response = $this->carrier()->getRates($this->shipment());
        $this->assertSame('Not a valid token.', $response->getErrors()[0]);
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[1]->getCategory());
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
            'to' => new Address(['city' => 'Darwin', 'postalCode' => '0800', 'countryCode' => 'AU']),
            'packages' => $packages ?? [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
