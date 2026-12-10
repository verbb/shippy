<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\FedEx;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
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

        $error = '123456789012: TRACKING.TRACKINGNUMBER.NOTFOUND: Tracking number cannot be found. Please correct the tracking number and try again.';

        $this->assertCount(1, $response->getTracking());
        $this->assertSame([$error], $response->getErrors());
        $this->assertCount(1, $response->getFailures());

        // The number has its own result, and its failure says which number it was
        $tracking = $response->getTracking()[0];
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking->getStatus());
        $this->assertSame([$error], $tracking->getErrors());
        $this->assertSame('123456789012', $response->getFailures()[0]->getReference());
        $this->assertSame('TRACKING.TRACKINGNUMBER.NOTFOUND', $response->getFailures()[0]->getCode());
        $this->assertSame(Failure::OPERATION_TRACKING, $response->getFailures()[0]->getOperation());
    }

    public function testRatesUseTheAccountRateByDefault(): void
    {
        // FedEx lists the account rate first, but the account and list rates are the same in the sandbox, so the list
        // rate is raised and moved first to tell them apart
        $data = $this->fixture('rates-domestic.json');
        $details = &$data['output']['rateReplyDetails'][0]['ratedShipmentDetails'];
        $details[1]['totalNetCharge'] = 30.5;
        $details = array_reverse($details);

        $carrier = $this->carrier();
        $this->transport->queueJson($data);

        $rates = $carrier->getRates($this->shipment('US', 'US'))->getRates();

        $this->assertSame('FEDEX_GROUND', $rates[0]->getServiceCode());
        $this->assertSame('21.93', $rates[0]->getRate());

        $carrier = $this->carrier(['rateType' => 'list']);
        $this->transport->queueJson($data);

        $this->assertSame(FedEx::RATE_TYPE_LIST, $carrier->getRateType());
        $this->assertSame('30.5', $carrier->getRates($this->shipment('US', 'US'))->getRates()[0]->getRate());
    }

    public function testRateRequestsSendFedExAddressesAndPackageCount(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('fedex/rates-domestic.json');

        $shipment = $this->shipment('US', 'AU');
        $shipment->getFrom()->setStreet2('Suite 5')->setStreet3('Level 2');
        $shipment->getTo()->setStateProvince('NSW');

        $carrier->getRates($shipment);

        $payload = $this->payload();
        $shipper = $payload['requestedShipment']['shipper']['address'];
        $recipient = $payload['requestedShipment']['recipient']['address'];

        // Empty lines are left out, and the third line is sent
        $this->assertSame(['1 Main St', 'Suite 5', 'Level 2'], $shipper['streetLines']);
        $this->assertSame(['1 High St'], $recipient['streetLines']);

        // US states are sent, but a three-letter state from elsewhere can't be shortened to a valid code
        $this->assertSame('TN', $shipper['stateOrProvinceCode']);
        $this->assertArrayNotHasKey('stateOrProvinceCode', $recipient);

        $this->assertSame(1, $payload['requestedShipment']['totalPackageCount']);
        $this->assertArrayNotHasKey('packageCount', $payload['requestedShipment']);
    }

    public function testTrackingStatusesFromTheSandbox(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('fedex/track-sandbox.json');

        $tracking = [];

        foreach ($carrier->getTrackingStatus(['122816215025810', '020207021381215', '780476696954'])->getTracking() as $result) {
            $tracking[$result->getTrackingNumber()] = $result;
        }

        $this->assertSame(Tracking::STATUS_ERROR, $tracking['122816215025810']->getStatus());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking['020207021381215']->getStatus());
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking['780476696954']->getStatus());
        $this->assertSame('A. RECIPIENT', $tracking['020207021381215']->getSignedBy());

        // Each event has its own status, such as a return to the sender
        $this->assertSame(Tracking::STATUS_RETURN_TO_SENDER, $tracking['122816215025810']->getDetails()[0]->getStatus());
    }

    public function testTrackingReadyForPickup(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('fedex/track-ready-for-pickup.json');

        $tracking = $carrier->getTrackingStatus(['111111111111'])->getTracking()[0];

        // `HL` (hold at location) used to be reported as an error
        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $tracking->getStatus());

        $statuses = array_map(fn($detail) => $detail->getStatus(), $tracking->getDetails());

        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $statuses[0]);
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $statuses[1]);
        $this->assertContains(Tracking::STATUS_IN_TRANSIT, $statuses);
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, end($statuses));
    }

    public function testTrackingSendsAtMost30NumbersInEachRequest(): void
    {
        $carrier = $this->carrier();
        $numbers = array_map(fn($number) => (string)(100000000000 + $number), range(1, 35));

        $this->transport->queueJson(['output' => ['completeTrackResults' => []]]);
        $this->transport->queueJson(['output' => ['completeTrackResults' => []]], 500);

        $response = $carrier->getTrackingStatus($numbers);

        $requests = array_values(array_filter($this->transport->requests(), fn($request) => str_contains((string)$request->getUri(), 'track/v1')));
        $this->assertCount(2, $requests);
        $this->assertCount(30, json_decode((string)$requests[0]->getBody(), true)['trackingInfo']);
        $this->assertCount(5, json_decode((string)$requests[1]->getBody(), true)['trackingInfo']);

        // The failed second request is still reported
        $this->assertCount(1, $response->getFailures());
    }

    public function testTrackingCanUseTheKeysOfATrackProject(): void
    {
        $carrier = $this->carrier(['trackingClientId' => uniqid('fedex-track-', true), 'trackingClientSecret' => 'track-secret']);
        $this->transport->queueFixture('fedex/track-ready-for-pickup.json');

        $this->assertCount(1, $carrier->getTrackingStatus(['111111111111'])->getTracking());

        parse_str((string)$this->transport->requests()[0]->getBody(), $form);
        $this->assertSame($carrier->getTrackingClientId(), $form['client_id']);
        $this->assertSame('track-secret', $form['client_secret']);
    }

    public function testLabelsHaveALabelForEachPackage(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('fedex/ship-two-packages.json');

        $shipment = $this->shipment('US', 'US', 2);
        $shipment->getFrom()->setCompanyName('Shippy Live Test');
        $response = $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'FEDEX_GROUND']));

        $this->assertSame([], $response->getErrors());
        $this->assertSame(['794920912394', '794920912409'], array_map(fn($label) => $label->getTrackingNumber(), $response->getLabels()));
        $this->assertSame('application/pdf', $response->getLabels()[1]->getLabelMime());
        $this->assertStringStartsWith('%PDF', base64_decode($response->getLabels()[1]->getLabelData()));

        // Both packages go in one request, which FedEx rejects for more than one package one label at a time
        $payload = $this->payload();
        $this->assertFalse($payload['oneLabelAtATime']);
        $this->assertSame('SYNCHRONOUS_ONLY', $payload['processingOptionType']);
        $this->assertSame(2, $payload['requestedShipment']['totalPackageCount']);
        $this->assertEquals(4.0, $payload['requestedShipment']['totalWeight']);
        $this->assertCount(2, $payload['requestedShipment']['requestedPackageLineItems']);
        $this->assertSame('Shippy Live Test', $payload['requestedShipment']['shipper']['contact']['companyName']);
        $this->assertArrayNotHasKey('companyName', $payload['requestedShipment']['recipients'][0]['contact']);
    }

    public function testShipmentsFedExIsStillProcessingAreReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson(['transactionId' => '1', 'output' => ['jobId' => 'abc123']]);

        $response = $carrier->getLabels($this->shipment('US', 'US'), new Rate(['carrier' => $carrier, 'serviceCode' => 'FEDEX_GROUND']), ['processingOptionType' => 'ALLOW_ASYNCHRONOUS']);

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['FedEx is processing the shipment in the background (job abc123), so no labels were returned.'], $response->getErrors());
    }

    public function testRequestsSendWeightsDimensionsAndValuesAsNumbers(): void
    {
        $shipment = $this->shipment('US', 'CA');
        $shipment->getPackages()[0]->setWeight('2.5');
        $shipment->getPackages()[0]->setPrice('49.95');

        $carrier = $this->carrier();
        $this->transport->queueJson(['output' => ['rateReplyDetails' => []]]);
        $carrier->getRates($shipment);
        $rates = $this->payload()['requestedShipment'];

        $carrier = $this->carrier();
        $this->transport->queueJson(['errors' => [['code' => 'STOP', 'message' => 'Stop after the request']]], 400);
        $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'FEDEX_INTERNATIONAL_PRIORITY']));
        $labels = $this->payload()['requestedShipment'];

        foreach ([$rates, $labels] as $request) {
            $package = $request['requestedPackageLineItems'][0];
            $this->assertSame(['units' => 'LB', 'value' => 2.5], $package['weight']);
            $this->assertSame(['length' => 20, 'width' => 10, 'height' => 5, 'units' => 'IN'], $package['dimensions']);

            $commodity = $request['customsClearanceDetail']['commodities'][0];
            $this->assertSame(2.5, $commodity['weight']['value']);
            $this->assertSame(49.95, $commodity['unitPrice']['amount']);
            $this->assertSame(49.95, $commodity['customsValue']['amount']);
        }
    }

    public function testLabelsOnlySendAReturnedDispositionWhenAsked(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson(['errors' => [['code' => 'STOP', 'message' => 'Stop after the request']]], 400);
        $carrier->getLabels($this->shipment('US', 'US'), new Rate(['carrier' => $carrier, 'serviceCode' => 'FEDEX_GROUND']));

        $this->assertArrayNotHasKey('returnedDispositionDetail', $this->payload()['requestedShipment']['labelSpecification']);

        $carrier = $this->carrier();
        $this->transport->queueJson(['errors' => [['code' => 'STOP', 'message' => 'Stop after the request']]], 400);
        $carrier->getLabels($this->shipment('US', 'US'), new Rate(['carrier' => $carrier, 'serviceCode' => 'FEDEX_GROUND']), ['returnedDispositionDetail' => 'RETURNED']);

        $this->assertSame('RETURNED', $this->payload()['requestedShipment']['labelSpecification']['returnedDispositionDetail']);
    }

    public function testCommoditiesDescribeWhatEachPackageHolds(): void
    {
        $shipment = $this->shipment('US', 'CA', 3);
        $shipment->getPackages()[0]->setDescription('Cotton T-shirts');
        $shipment->getPackages()[0]->setContent('Clothing');
        $shipment->getPackages()[1]->setContent('Ceramic mugs');
        $shipment->getPackages()[1]->setDescription('   ');
        $shipment->getPackages()[2]->setDescription('   ');

        $carrier = $this->carrier();
        $this->transport->queueJson(['output' => ['rateReplyDetails' => []]]);
        $carrier->getRates($shipment);
        $rates = $this->payload()['requestedShipment'];

        $carrier = $this->carrier();
        $this->transport->queueJson(['errors' => [['code' => 'STOP', 'message' => 'Stop after the request']]], 400);
        $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'FEDEX_INTERNATIONAL_PRIORITY']));
        $labels = $this->payload()['requestedShipment'];

        foreach ([$rates, $labels] as $request) {
            $descriptions = array_column($request['customsClearanceDetail']['commodities'], 'description');

            // The description wins over the content, a blank one falls back to the content, and an empty package keeps
            // the old default
            $this->assertSame(['Cotton T-shirts', 'Ceramic mugs', 'Products'], $descriptions);
        }
    }

    public function testCommodityDescriptionsAreCutToFedExsLimit(): void
    {
        $shipment = $this->shipment('US', 'CA');
        $shipment->getPackages()[0]->setDescription(str_repeat('é', 500));

        $carrier = $this->carrier();
        $this->transport->queueJson(['errors' => [['code' => 'STOP', 'message' => 'Stop after the request']]], 400);
        $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'FEDEX_INTERNATIONAL_PRIORITY']));

        $description = $this->payload()['requestedShipment']['customsClearanceDetail']['commodities'][0]['description'];
        $this->assertSame(str_repeat('é', FedEx::COMMODITY_DESCRIPTION_LENGTH), $description);
    }

    private function carrier(array $settings = []): FedEx
    {
        // Access tokens are cached per client ID, so each test needs its own to use its queued token
        $this->transport->queueJson(['access_token' => 'token', 'token_type' => 'bearer', 'expires_in' => 3599]);

        return new FedEx(array_merge([
            'clientId' => uniqid('fedex-test-', true),
            'clientSecret' => 'secret',
            'accountNumber' => '123456789',
            'httpHandler' => $this->transport->handler(),
        ], $settings));
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/fedex/' . $name), true);
    }

    private function payload(): array
    {
        return json_decode((string)$this->transport->lastRequest()->getBody(), true);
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

    private function shipment(string $fromCountry, string $toCountry, int $packages = 1): Shipment
    {
        return new Shipment([
            'currency' => 'USD',
            'from' => new Address(['street1' => '1 Main St', 'city' => 'Memphis', 'stateProvince' => 'TN', 'postalCode' => '38118', 'countryCode' => $fromCountry]),
            'to' => new Address(['street1' => '1 High St', 'city' => 'Toronto', 'stateProvince' => 'ON', 'postalCode' => 'M5V 2T6', 'countryCode' => $toCountry]),
            'packages' => array_map(fn() => new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'lb', 'dimensionUnit' => 'in']), range(1, $packages)),
        ]);
    }
}
