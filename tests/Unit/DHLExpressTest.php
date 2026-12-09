<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\DHLExpress;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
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

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address(['street1' => '1 Main St', 'city' => 'Melbourne', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'street1' => '1 High St', 'city' => 'London', 'postalCode' => 'SW1A 1AA', 'countryCode' => 'GB']),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
