<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\Bring;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class BringTest extends TestCase
{
    private FakeTransport $transport;
    private Bring $carrier;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();

        $this->carrier = new Bring([
            'username' => 'test@example.com',
            'apiKey' => 'test-key',
            'customerNumber' => '5',
            'clientUrl' => 'https://shop.test',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    public function testTrackingUrlUsesThePublicTrackingPage(): void
    {
        $this->assertSame('https://tracking.bring.com/tracking/TESTPACKAGEDELIVERED', Bring::getTrackingUrl('TESTPACKAGEDELIVERED'));
    }

    public function testRateServiceNameIsReadFromDisplayName(): void
    {
        $this->transport->queueJson($this->products([
            'displayName' => 'Home mailbox parcel',
            'productName' => 'PAKKE I POSTKASSEN',
        ]));

        $rates = $this->carrier->getRates($this->shipment())->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('Home mailbox parcel', $rates[0]->getServiceName());
    }

    public function testRateServiceNameFallsBackToProductName(): void
    {
        $this->transport->queueJson($this->products([
            'productName' => 'PAKKE I POSTKASSEN',
        ]));

        $rates = $this->carrier->getRates($this->shipment())->getRates();

        $this->assertSame('PAKKE I POSTKASSEN', $rates[0]->getServiceName());
    }

    public function testTrackingEventsAreReadFromThePackage(): void
    {
        $this->transport->queueJson([
            'apiVersion' => '2',
            'consignmentSet' => [
                [
                    'consignmentId' => '70438101015432281',
                    'packageSet' => [
                        [
                            'packageNumber' => 'TESTPACKAGEDELIVERED',
                            'eventSet' => [
                                [
                                    'description' => 'The shipment has been delivered.',
                                    'status' => 'DELIVERED',
                                    'city' => 'OSLO',
                                    'postalCode' => '0150',
                                    'country' => 'Norway',
                                    'countryCode' => 'NO',
                                    'dateIso' => '2026-12-08T14:22:00+01:00',
                                ],
                                [
                                    'description' => 'The shipment has been handed in.',
                                    'status' => 'HANDED_IN',
                                    'city' => 'BERGEN',
                                    'postalCode' => '5003',
                                    'country' => 'Norway',
                                    'countryCode' => 'NO',
                                    'dateIso' => '2026-12-07T09:10:00+01:00',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $tracking = $this->carrier->getTrackingStatus(['TESTPACKAGEDELIVERED'])->getTracking();

        $this->assertCount(1, $tracking);
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());

        $details = $tracking[0]->getDetails();
        $this->assertCount(2, $details);
        $this->assertSame('The shipment has been delivered.', $details[0]->getDescription());
        $this->assertSame('OSLO, 0150, Norway', $details[0]->getLocation());
        $this->assertSame('BERGEN, 5003, Norway', $details[1]->getLocation());
    }

    public function testBookingErrorsAreReported(): void
    {
        $this->transport->queueJson([
            'consignments' => [
                [
                    'correlationId' => 'INTERNAL-123',
                    'confirmation' => null,
                    'errors' => [
                        [
                            'uniqueId' => '7a52b0c8-7c7b-4c3a-9a3e-0d0c0b0a0e0f',
                            'code' => 'BOOK-INPUT-001',
                            'messages' => [
                                ['lang' => 'en', 'message' => 'Recipient postal code is invalid.'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $response = $this->carrier->getLabels($this->shipment(), new Rate([
            'carrier' => $this->carrier,
            'serviceCode' => '5800',
        ]));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['Recipient postal code is invalid.'], $response->getErrors());
        $this->assertCount(1, $response->getFailures());
    }

    private function products(array $guiInformation): array
    {
        return [
            'consignments' => [
                [
                    'id' => '1',
                    'products' => [
                        [
                            'id' => '3584',
                            'guiInformation' => $guiInformation,
                            'price' => [
                                'listPrice' => [
                                    'currencyCode' => 'NOK',
                                    'priceWithoutAdditionalServices' => [
                                        'amountWithoutVAT' => '103.20',
                                        'vat' => '25.80',
                                        'amountWithVAT' => '129.00',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address(['firstName' => 'Sam', 'lastName' => 'Sender', 'street1' => 'Testsvingen 12', 'city' => 'Oslo', 'postalCode' => '0150', 'countryCode' => 'NO']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'street1' => 'Strandkaien 2', 'city' => 'Bergen', 'postalCode' => '5003', 'countryCode' => 'NO']),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
