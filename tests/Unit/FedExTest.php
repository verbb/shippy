<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\FedEx;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;

class FedExTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRatesFallBackToFedExServiceNames(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueJson([
            'output' => [
                'rateReplyDetails' => [
                    $this->rateReply('FEDEX_GROUND', 'FedEx Ground®', 10),
                    $this->rateReply('FEDEX_INTERNATIONAL_PRIORITY', 'FedEx International Priority®', 50),
                ],
            ],
        ]);

        $rates = $carrier->getRates($this->shipment('US', 'CA'))->getRates();

        // Names from Shippy's own list still win
        $this->assertSame('FedEx Ground', $rates[0]->getServiceName());
        $this->assertSame('FedEx International Priority®', $rates[1]->getServiceName());
    }

    public function testRatesFromGreatBritainHaveServiceNames(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueJson([
            'output' => [
                'rateReplyDetails' => [
                    $this->rateReply('FEDEX_NEXT_DAY_AFTERNOON', 'FedEx Next Day by 5pm', 12),
                ],
            ],
        ]);

        $rates = $carrier->getRates($this->shipment('GB', 'GB'))->getRates();

        $this->assertSame('FedEx Next Day by 5pm', $rates[0]->getServiceName());
    }

    public function testPerNumberTrackingErrorsAreReported(): void
    {
        $carrier = $this->carrier();

        // Shape from the FedEx Track API, where an unknown number is a 200 with an error on its result
        $this->transport->queueJson([
            'transactionId' => '624deea6-b709-470c-8c39-4b5511281492',
            'output' => [
                'completeTrackResults' => [
                    [
                        'trackingNumber' => '123456789012',
                        'trackResults' => [
                            [
                                'trackingNumberInfo' => ['trackingNumber' => '123456789012'],
                                'error' => [
                                    'code' => 'TRACKING.TRACKINGNUMBER.NOTFOUND',
                                    'message' => 'Tracking number cannot be found. Please correct the tracking number and try again.',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $response = $carrier->getTrackingStatus(['123456789012']);

        $this->assertCount(1, $response->getTracking());
        $this->assertSame(['123456789012: TRACKING.TRACKINGNUMBER.NOTFOUND: Tracking number cannot be found. Please correct the tracking number and try again.'], $response->getErrors());
        $this->assertCount(1, $response->getFailures());
    }

    private function carrier(): FedEx
    {
        // Access tokens are cached per client ID, so each test needs its own to use its queued token
        $this->transport->queueJson(['access_token' => 'token', 'token_type' => 'bearer', 'expires_in' => 3599]);

        return new FedEx([
            'clientId' => uniqid('fedex-test-', true),
            'clientSecret' => 'secret',
            'accountNumber' => '123456789',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function rateReply(string $serviceType, string $serviceName, float $amount): array
    {
        return [
            'serviceType' => $serviceType,
            'serviceName' => $serviceName,
            'packagingType' => 'YOUR_PACKAGING',
            'ratedShipmentDetails' => [
                [
                    'rateType' => 'LIST',
                    'totalNetCharge' => $amount,
                    'shipmentRateDetail' => ['currency' => 'USD'],
                ],
            ],
        ];
    }

    private function shipment(string $fromCountry, string $toCountry): Shipment
    {
        return new Shipment([
            'currency' => 'USD',
            'from' => new Address(['street1' => '1 Main St', 'city' => 'Memphis', 'stateProvince' => 'TN', 'postalCode' => '38118', 'countryCode' => $fromCountry]),
            'to' => new Address(['street1' => '1 High St', 'city' => 'Toronto', 'stateProvince' => 'ON', 'postalCode' => 'M5V 2T6', 'countryCode' => $toCountry]),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'lb', 'dimensionUnit' => 'in']),
            ],
        ]);
    }
}
