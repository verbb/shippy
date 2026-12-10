<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\Bring;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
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

    public function testRequestsSendTheClientUrlHeader(): void
    {
        $this->transport->queueFixture('bring/rates-list-price.json');

        $this->carrier->getRates($this->shipment());

        $request = $this->transport->lastRequest();
        $this->assertSame('https://shop.test', $request->getHeaderLine('X-Bring-Client-URL'));
        $this->assertFalse($request->hasHeader('X-Bring-HttpClient-URL'));
    }

    public function testRateWeightsAreSentInGrams(): void
    {
        $this->transport->queueFixture('bring/rates-list-price.json');

        $this->carrier->getRates($this->shipment('2.5'));

        $package = $this->requestJson()['consignments'][0]['packages'][0];
        $this->assertSame(2500, $package['grossWeight']);
        $this->assertSame(20.5, $package['length']);
        $this->assertEquals(10, $package['width']);
        $this->assertEquals(5, $package['height']);
    }

    public function testRateOptionsAreSentBesideTheConsignments(): void
    {
        $this->transport->queueFixture('bring/rates-list-price.json');

        $this->carrier->getRates($this->shipment('2.5'));

        // The Shipping Guide request holds the options, and each package's `id` is a string
        $json = $this->requestJson();
        $this->assertSame(false, $json['postingAtPostoffice']);
        $this->assertSame(true, $json['withExpectedDelivery']);
        $this->assertSame(true, $json['withGuiInformation']);
        $this->assertSame(true, $json['withPrice']);
        $this->assertArrayNotHasKey('withPrice', $json['consignments'][0]);
        $this->assertArrayNotHasKey('postingAtPostoffice', $json['consignments'][0]);
        $this->assertSame('1', $json['consignments'][0]['packages'][0]['id']);
    }

    public function testMailboxParcelNamesMatchBringsProducts(): void
    {
        // 3570 is the RFID-tagged mailbox parcel with full tracking, and 3584 the plain one
        $this->assertSame('Pakke i postkassen (sporbar)', Bring::getServiceCodes()['3570']);
        $this->assertSame('Pakke i postkassen', Bring::getServiceCodes()['3584']);
    }

    public function testRatesRequestOnlyCurrentServices(): void
    {
        $this->transport->queueFixture('bring/rates-list-price.json');

        $this->carrier->getRates($this->shipment());

        $productIds = array_column($this->requestJson()['consignments'][0]['products'], 'id');
        $this->assertSame(array_map('strval', array_keys(Bring::getServiceCodes())), $productIds);

        foreach (['0334', '0335', '0339', '0345', '0348', '1000', '1002', '1020', '1202', '1206', '1312', '1736', '1885', '1988', '3110', 'MAIL', 'VIP25'] as $retiredCode) {
            $this->assertNotContains($retiredCode, $productIds);
            $this->assertArrayNotHasKey($retiredCode, Bring::getServiceCodes());
        }

        $this->assertArrayNotHasKey('customerNumber', $this->requestJson()['consignments'][0]['products'][0]);
    }

    public function testRatesOnlyRequestAllowedServices(): void
    {
        $this->transport->queueFixture('bring/rates-list-price.json');
        $this->carrier->setAllowedServiceCodes(['5800', 3584, '1000']);

        $this->carrier->getRates($this->shipment());

        $productIds = array_column($this->requestJson()['consignments'][0]['products'], 'id');
        $this->assertSame(['3584', '5800'], $productIds);
    }

    public function testRatesWithNoAllowedBringServicesSendNoRequest(): void
    {
        $this->carrier->setAllowedServiceCodes(['PLACEHOLDER']);

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame([], $response->getErrors());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testRatesUseTheListPriceWithVatAndItsCurrency(): void
    {
        $this->transport->queueFixture('bring/rates-list-price.json');

        $rates = $this->carrier->getRates($this->shipment())->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('5800', $rates[0]->getServiceCode());
        $this->assertSame('185.04', $rates[0]->getRate());
        $this->assertSame('NOK', $rates[0]->getCurrency());
    }

    public function testRatesCanExcludeVat(): void
    {
        $this->transport->queueFixture('bring/rates-list-price.json');
        $this->carrier->setIncludeVat(false);

        $rates = $this->carrier->getRates($this->shipment())->getRates();

        $this->assertSame('148.03', $rates[0]->getRate());
    }

    public function testNetPricesSendTheCustomerNumberAndUseTheAgreementPrice(): void
    {
        $data = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/bring/rates-net-price.json'), true);
        $data['consignments'][0]['products'][0]['price']['netPrice']['priceWithoutAdditionalServices']['amountWithVAT'] = '199.50';
        $this->transport->queueJson($data);

        $this->carrier->setUseNetPrices(true);
        $rates = $this->carrier->getRates($this->shipment())->getRates();

        $this->assertSame('5', $this->requestJson()['consignments'][0]['products'][0]['customerNumber']);
        $this->assertSame('199.50', $rates[0]->getRate());
        $this->assertSame('NOK', $rates[0]->getCurrency());
    }

    public function testNetPricesFallBackToTheListPrice(): void
    {
        $this->transport->queueFixture('bring/rates-list-price.json');

        $this->carrier->setUseNetPrices(true);
        $rates = $this->carrier->getRates($this->shipment())->getRates();

        $this->assertSame('185.04', $rates[0]->getRate());
    }

    public function testNetPricesWithoutACustomerNumberAreAConfigurationFailure(): void
    {
        $this->carrier->setCustomerNumber(null);
        $this->carrier->setUseNetPrices(true);

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertCount(0, $this->transport->requests());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
    }

    public function testServiceErrorsAreReportedWithoutARate(): void
    {
        $data = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/bring/rates-product-unknown.json'), true);
        $data['consignments'][0]['products'][0]['errors'][] = [
            'code' => 'INVALID_ARGUMENT',
            'errorCode' => 'PACKAGE_TOO_BIG',
            'description' => 'Package is too big.',
        ];
        $this->transport->queueJson($data);

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame([
            '5800: PRODUCT_UNKNOWN: Unknown product ID or product ? not applicable for given EDI flag.',
            '5800: PACKAGE_TOO_BIG: Package is too big.',
        ], $response->getErrors());

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_CARRIER, $failure->getCategory());
        $this->assertSame('PRODUCT_UNKNOWN', $failure->getCode());
    }

    public function testRateFieldErrorsAreReported(): void
    {
        $this->transport->queueFixture('bring/rates-package-details-missing.json', 400);

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame('Package details missing for consignment 1', $response->getErrors()[0]);
        $this->assertSame('INVALID_ARGUMENT', $response->getFailures()[0]->getCode());
    }

    public function testRatesHaveDeliveryDays(): void
    {
        $data = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/bring/rates-list-price.json'), true);
        $data['consignments'][0]['products'][0]['expectedDelivery'] = [
            'workingDays' => '2',
            'formattedExpectedDeliveryDate' => '15.12.2026 16:00',
        ];
        $this->transport->queueJson($data);

        $rates = $this->carrier->getRates($this->shipment())->getRates();

        $this->assertSame(2, $rates[0]->getDeliveryDays());
        $this->assertSame('2026-12-15 16:00', $rates[0]->getDeliveryDate()->format('Y-m-d H:i'));
    }

    public function testTrackingLoadedForDeliveryIsOutForDelivery(): void
    {
        $this->transport->queueFixture('bring/tracking-loaded-for-delivery.json');

        $tracking = $this->carrier->getTrackingStatus(['TESTPACKAGELOADEDFORDELIVERY'])->getTracking();

        $this->assertCount(1, $tracking);
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking[0]->getStatus());
        $this->assertCount(2, $tracking[0]->getDetails());
        $this->assertSame('OSLO, 0001, Norway', $tracking[0]->getDetails()[0]->getLocation());
    }

    public function testTrackingHasTheEstimatedDelivery(): void
    {
        $this->transport->queueFixture('bring/tracking-with-eta.json');

        $tracking = $this->carrier->getTrackingStatus(['TESTPARCELWITHETA'])->getTracking();

        $this->assertSame('2021-04-20', $tracking[0]->getEstimatedDelivery()->format('Y-m-d'));
    }

    public function testTrackingNumbersBringCantFindAreReported(): void
    {
        $this->transport->queueFixture('bring/tracking-loaded-for-delivery.json');
        $this->transport->queueFixture('bring/tracking-not-found.json', 404);

        $response = $this->carrier->getTrackingStatus(['TESTPACKAGELOADEDFORDELIVERY', 'NOSUCHNUMBER']);
        $tracking = $response->getTracking();

        $this->assertCount(2, $tracking);
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking[0]->getStatus());
        $this->assertSame('NOSUCHNUMBER', $tracking[1]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[1]->getStatus());

        $this->assertSame('No shipments found', $response->getErrors()[0]);

        $failure = $response->getFailures()[0];
        $this->assertSame('404', $failure->getCode());
        $this->assertSame('NOSUCHNUMBER', $failure->getReference());
    }

    public function testConsignmentTrackingCoversEveryPackage(): void
    {
        $this->transport->queueJson($this->consignment());

        $tracking = $this->carrier->getTrackingStatus(['70438101015432281'])->getTracking();

        $this->assertCount(1, $tracking);
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking[0]->getStatus());

        // The shared consignment event is listed once, and events are newest first
        $descriptions = array_map(fn($detail) => $detail->getDescription(), $tracking[0]->getDetails());
        $this->assertSame(['Delivered.', 'In transit.', 'Handed in.'], $descriptions);
    }

    public function testPackageTrackingCoversOnlyThatPackage(): void
    {
        $this->transport->queueJson($this->consignment());

        $tracking = $this->carrier->getTrackingStatus(['PACKAGE1'])->getTracking();

        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
        $this->assertCount(2, $tracking[0]->getDetails());
    }

    public function testDeliveredToSenderIsReturnToSender(): void
    {
        $data = $this->consignment();
        $data['consignmentSet'][0]['packageSet'] = [$data['consignmentSet'][0]['packageSet'][0]];
        $data['consignmentSet'][0]['packageSet'][0]['eventSet'][0]['status'] = 'DELIVERED_SENDER';
        $this->transport->queueJson($data);

        $tracking = $this->carrier->getTrackingStatus(['PACKAGE1'])->getTracking();

        $this->assertSame(Tracking::STATUS_RETURN_TO_SENDER, $tracking[0]->getStatus());
    }

    public function testLabelRequestsUseTheBookingEndpointAndTestHeader(): void
    {
        $this->transport->queueFixture('bring/booking-created.json');
        $this->transport->queue(200, '%PDF-1.4 label', ['Content-Type' => 'application/pdf']);

        $this->carrier->getLabels($this->shipment('2.345', '10.2'), $this->rate());

        $request = $this->transport->requests()[0];
        $this->assertSame('https://api.bring.com/booking/api/create', (string)$request->getUri());
        $this->assertSame('true', $request->getHeaderLine('X-Bring-Test-Indicator'));
        $this->assertSame('https://shop.test', $request->getHeaderLine('X-Bring-Client-URL'));

        $payload = json_decode((string)$request->getBody(), true);
        $this->assertArrayNotHasKey('testIndicator', $payload);

        $consignment = $payload['consignments'][0];
        $package = $consignment['packages'][0];
        $this->assertArrayNotHasKey('packageType', $package);
        $this->assertSame(2.345, $package['weightInKg']);
        $this->assertSame(['heightInCm' => 5, 'lengthInCm' => 21, 'widthInCm' => 11], $package['dimensions']);
        $this->assertSame('+4791234567', $consignment['parties']['recipient']['contact']['phoneNumber']);
        $this->assertSame('5', $consignment['product']['customerNumber']);
        $this->assertSame('5800', $consignment['product']['id']);
    }

    public function testProductionLabelsAreNotMarkedAsTests(): void
    {
        $this->transport->queueFixture('bring/booking-created.json');
        $this->transport->queue(200, '%PDF-1.4 label', ['Content-Type' => 'application/pdf']);
        $this->carrier->setIsProduction(true);

        $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertFalse($this->transport->requests()[0]->hasHeader('X-Bring-Test-Indicator'));
    }

    public function testLabelsAreDownloadedFromTheBookingLink(): void
    {
        $this->transport->queueFixture('bring/booking-created.json');
        $this->transport->queue(200, '%PDF-1.4 label', ['Content-Type' => 'application/pdf']);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());
        $labels = $response->getLabels();

        $this->assertCount(1, $labels);
        $this->assertSame('70438101263797410', $labels[0]->getTrackingNumber());
        $this->assertSame(base64_encode('%PDF-1.4 label'), $labels[0]->getLabelData());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
        $this->assertSame('http://www.bring.no/label.pdf', (string)$this->transport->requests()[1]->getUri());
    }

    public function testBase64LabelsAreUsedWithoutADownload(): void
    {
        $data = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/bring/booking-created.json'), true);
        $data['consignments'][0]['confirmation']['labels'] = ['base64' => base64_encode('%PDF-1.4 label')];
        $this->transport->queueJson($data);

        $labels = $this->carrier->getLabels($this->shipment(), $this->rate())->getLabels();

        $this->assertSame(base64_encode('%PDF-1.4 label'), $labels[0]->getLabelData());
        $this->assertCount(1, $this->transport->requests());
    }

    public function testBookingsWithoutALabelAreReported(): void
    {
        $data = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/bring/booking-created.json'), true);
        unset($data['consignments'][0]['confirmation']['links']);
        $this->transport->queueJson($data);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['Bring returned a booking without a label.'], $response->getErrors());
        $this->assertSame('70438101263797410', $response->getFailures()[0]->getReference());
        $this->assertCount(1, $this->transport->requests());
    }

    public function testRejectedBookingsReportBringsError(): void
    {
        $this->transport->queueFixture('bring/booking-unauthorised.json', 401, ['Content-Type' => 'application/json']);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertSame('Did not find user on request/session', $response->getErrors()[0]);
        $this->assertSame('BOOK-AUTHORIZATION-001', $response->getFailures()[0]->getCode());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[1]->getCategory());
    }

    public function testRejectedBookingListsReportBringsErrors(): void
    {
        $this->transport->queueJson([[
            'consignments' => [[
                'confirmation' => null,
                'errors' => [[
                    'code' => 'BOOK-INPUT-001',
                    'messages' => [['lang' => 'en', 'message' => 'Recipient postal code is invalid.']],
                ]],
            ]],
        ]], 400);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertSame('Recipient postal code is invalid.', $response->getErrors()[0]);
        $this->assertSame('BOOK-INPUT-001', $response->getFailures()[0]->getCode());
    }

    private function requestJson(): array
    {
        return json_decode((string)$this->transport->lastRequest()->getBody(), true);
    }

    private function rate(): Rate
    {
        return new Rate([
            'carrier' => $this->carrier,
            'serviceCode' => '5800',
        ]);
    }

    private function consignment(): array
    {
        $event = function(string $status, string $description, string $date) {
            return [
                'description' => $description,
                'status' => $status,
                'city' => 'OSLO',
                'postalCode' => '0150',
                'country' => 'Norway',
                'dateIso' => $date,
            ];
        };

        $handedIn = $event('HANDED_IN', 'Handed in.', '2026-12-07T09:10:00+01:00');

        return [
            'apiVersion' => '2',
            'consignmentSet' => [
                [
                    'consignmentId' => '70438101015432281',
                    'packageSet' => [
                        [
                            'packageNumber' => 'PACKAGE1',
                            'eventSet' => [$event('DELIVERED', 'Delivered.', '2026-12-09T14:22:00+01:00'), $handedIn],
                        ],
                        [
                            'packageNumber' => 'PACKAGE2',
                            'eventSet' => [$event('IN_TRANSIT', 'In transit.', '2026-12-08T11:00:00+01:00'), $handedIn],
                        ],
                    ],
                ],
            ],
        ];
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

    private function shipment(string $weight = '2', string $width = '10'): Shipment
    {
        return new Shipment([
            'from' => new Address(['firstName' => 'Sam', 'lastName' => 'Sender', 'street1' => 'Testsvingen 12', 'city' => 'Oslo', 'postalCode' => '0150', 'countryCode' => 'NO', 'phone' => '+4712345678']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'street1' => 'Strandkaien 2', 'city' => 'Bergen', 'postalCode' => '5003', 'countryCode' => 'NO', 'phone' => '+4791234567']),
            'packages' => [
                new Package(['weight' => $weight, 'width' => $width, 'length' => '20.5', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
