<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\UPS;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

/**
 * The fixtures in `tests/fixtures/ups/` follow the schemas in UPS's published OpenAPI specs
 * (https://github.com/UPS-API/api-documentation, commit 08140093b5f2adb99fb574bc870b42aebe8aa524):
 * `Shipping.yaml` for `ShipmentResponse`, `Tracking.yaml` for `trackResponse` and its error `Response`,
 * and `UPSTrackAlert.yaml` for the activity status types. Tracking numbers and label images are placeholders.
 */
class UPSTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testPackageWithoutActivityIsTrackedAsUnknown(): void
    {
        $carrier = $this->carrier();

        // Track API `trackResponse.shipment[].package[]` shape, with an empty `activity` array
        $this->transport->queueJson([
            'trackResponse' => [
                'shipment' => [
                    [
                        'inquiryNumber' => '1Z023E2X0214323462',
                        'package' => [
                            [
                                'trackingNumber' => '1Z023E2X0214323462',
                                'activity' => [],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $response = $carrier->getTrackingStatus(['1Z023E2X0214323462']);

        $tracking = $response->getTracking();
        $this->assertCount(1, $tracking);
        $this->assertSame('1Z023E2X0214323462', $tracking[0]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_UNKNOWN, $tracking[0]->getStatus());
        $this->assertSame([], $tracking[0]->getDetails());
        $this->assertSame([], $response->getErrors());
    }

    public function testLabelsAreReadForEveryPackage(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('ups/ship-two-packages.json', 200, ['Content-Type' => 'application/json']);

        $shipment = $this->shipment('US', 'US', 2);
        $response = $carrier->getLabels($shipment, $this->rate($carrier, '03'));

        $labels = $response->getLabels();
        $this->assertCount(2, $labels);
        $this->assertSame('1ZTEST000000000001', $labels[0]->getTrackingNumber());
        $this->assertSame('1ZTEST000000000002', $labels[1]->getTrackingNumber());
        $this->assertSame('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', $labels[0]->getLabelData());
        $this->assertSame('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==', $labels[1]->getLabelData());
        $this->assertSame('1ZTEST000000000001', $labels[1]->getLabelId());
        $this->assertSame('image/gif', $labels[0]->getLabelMime());
        $this->assertSame([], $response->getErrors());

        // `ShipmentRequest.Request.RequestOption` is required by the Shipping spec
        $payload = $this->lastPayload();
        $this->assertSame('nonvalidate', $payload['ShipmentRequest']['Request']['RequestOption']);
    }

    public function testShipmentWithoutLabelsIsReported(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueJson([
            'ShipmentResponse' => [
                'Response' => ['ResponseStatus' => ['Code' => '1', 'Description' => 'Success']],
                'ShipmentResults' => [
                    'ShipmentIdentificationNumber' => '1ZTEST000000000003',
                ],
            ],
        ]);

        $response = $carrier->getLabels($this->shipment('US', 'US'), $this->rate($carrier, '03'));

        $this->assertSame([], $response->getLabels());
        $this->assertCount(1, $response->getErrors());
        $this->assertStringContainsString('1ZTEST000000000003', $response->getErrors()[0]);
        $this->assertSame(Failure::CATEGORY_PARSE, $response->getFailures()[0]->getCategory());
    }

    public function testTrackingStatusTypesAreMapped(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('ups/track-statuses.json', 200, ['Content-Type' => 'application/json']);

        $tracking = $carrier->getTrackingStatus(['1ZTEST000000000010'])->getTracking();

        $this->assertCount(4, $tracking);

        // Out for delivery is an "I" activity with the "OT" code
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking[0]->getStatus());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $tracking[0]->getDetails()[1]->getStatus());

        // Without any activity, the package's current status is used
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $tracking[1]->getStatus());

        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking[2]->getStatus());
        $this->assertSame(Tracking::STATUS_CANCELLED, $tracking[3]->getStatus());
    }

    public function testTrackingNumberNotFoundHasNotFoundStatus(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('ups/track-not-found.json', 404, ['Content-Type' => 'application/json']);

        $response = $carrier->getTrackingStatus(['1ZTEST000000000099']);

        $tracking = $response->getTracking();
        $this->assertCount(1, $tracking);
        $this->assertSame('1ZTEST000000000099', $tracking[0]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[0]->getStatus());
        $this->assertSame('TW0001: Tracking Information Not Found', $tracking[0]->getStatusDetail());

        // The request's own failure is still reported
        $this->assertCount(1, $response->getFailures());
        $this->assertSame(404, $response->getFailures()[0]->getStatusCode());
    }

    public function testRatesHaveServiceNamesForEuropeanAndOtherOrigins(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueJson($this->rateResponse(['70', '74', '96']));
        $rates = $carrier->getRates($this->shipment('DE', 'FR'))->getRates();

        $this->assertSame('UPS Access Point Economy', $rates[0]->getServiceName());
        $this->assertSame('UPS Express 12:00', $rates[1]->getServiceName());
        $this->assertSame('UPS Worldwide Express Freight', $rates[2]->getServiceName());

        $this->transport->queueJson($this->rateResponse(['65', '71']));
        $rates = $carrier->getRates($this->shipment('GB', 'US'))->getRates();

        $this->assertSame('UPS Worldwide Saver', $rates[0]->getServiceName());
        $this->assertSame('UPS Worldwide Express Freight Midday', $rates[1]->getServiceName());
    }

    public function testRatesUseDailyPickupWhenPickupTypeIsBlank(): void
    {
        $carrier = $this->carrier(['pickupType' => null]);
        $this->transport->queueJson($this->rateResponse(['03']));

        $carrier->getRates($this->shipment('US', 'US'));

        $this->assertSame('01', $this->lastPayload()['RateRequest']['PickupType']['Code']);
    }

    public function testTokenRequestSendsAccountNumberAsMerchantId(): void
    {
        $carrier = $this->carrier(['accountNumber' => 'A1B2C3']);
        $this->transport->queueJson($this->rateResponse(['03']));

        $carrier->getRates($this->shipment('US', 'US'));

        $tokenRequest = $this->transport->requests()[0];
        $this->assertSame('A1B2C3', $tokenRequest->getHeaderLine('x-merchant-id'));

        $carrier = $this->carrier(['accountNumber' => null]);
        $this->transport->queueJson($this->rateResponse(['03']));

        $carrier->getRates($this->shipment('US', 'US'));

        $tokenRequest = $this->transport->requests()[2];
        $this->assertFalse($tokenRequest->hasHeader('x-merchant-id'));
    }

    public function testContactsUseTheCompanyNameWithinUpsLimits(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson($this->rateResponse(['03']));

        $shipment = $this->shipment('US', 'US');
        $shipment->getFrom()->setCompanyName('Verbb Testing Supplies and Equipment Company');
        $shipment->getFrom()->setFirstName('Josh');
        $shipment->getTo()->setFirstName('Jane');
        $shipment->getTo()->setLastName('Citizen');

        $carrier->getRates($shipment);

        $payload = $this->lastPayload()['RateRequest']['Shipment'];
        $this->assertSame('Verbb Testing Supplies and Equipmen', $payload['Shipper']['Name']);
        $this->assertSame('Josh', $payload['Shipper']['AttentionName']);
        $this->assertSame('Jane Citizen', $payload['ShipTo']['Name']);
        $this->assertSame('Jane Citizen', $payload['ShipTo']['AttentionName']);
    }

    public function testSignatureIsNotRequestedByDefault(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson($this->rateResponse(['03']));

        $carrier->getRates($this->shipment('US', 'US'));

        $payload = $this->lastPayload()['RateRequest']['Shipment'];
        $this->assertArrayNotHasKey('ShipmentServiceOptions', $payload);
        $this->assertArrayNotHasKey('PackageServiceOptions', $payload['Package'][0]);
    }

    public function testSignatureIsRequestedPerPackageWithinTheUnitedStates(): void
    {
        $carrier = $this->carrier(['requireSignature' => 'required']);
        $this->transport->queueJson($this->rateResponse(['03']));

        $carrier->getRates($this->shipment('US', 'PR', 2));

        $payload = $this->lastPayload()['RateRequest']['Shipment'];
        $this->assertSame('2', $payload['Package'][0]['PackageServiceOptions']['DeliveryConfirmation']['DCISType']);
        $this->assertSame('2', $payload['Package'][1]['PackageServiceOptions']['DeliveryConfirmation']['DCISType']);
        $this->assertArrayNotHasKey('ShipmentServiceOptions', $payload);

        $carrier = $this->carrier(['requireSignature' => 'adult', 'accountNumber' => 'A1B2C3']);
        $this->transport->queueJson(['ShipmentResponse' => ['ShipmentResults' => []]]);

        $carrier->getLabels($this->shipment('US', 'US'), $this->rate($carrier, '03'));

        $payload = $this->lastPayload()['ShipmentRequest']['Shipment'];
        $this->assertSame('3', $payload['Package'][0]['PackageServiceOptions']['DeliveryConfirmation']['DCISType']);
    }

    public function testSignatureIsRequestedPerShipmentOutsideTheUnitedStates(): void
    {
        $carrier = $this->carrier(['requireSignature' => 'adult']);
        $this->transport->queueJson($this->rateResponse(['11']));

        $carrier->getRates($this->shipment('AU', 'AU'));

        $payload = $this->lastPayload()['RateRequest']['Shipment'];
        $this->assertSame('2', $payload['ShipmentServiceOptions']['DeliveryConfirmation']['DCISType']);
        $this->assertArrayNotHasKey('PackageServiceOptions', $payload['Package'][0]);

        $carrier = $this->carrier(['requireSignature' => 'required', 'accountNumber' => 'A1B2C3']);
        $this->transport->queueJson(['ShipmentResponse' => ['ShipmentResults' => []]]);

        $carrier->getLabels($this->shipment('US', 'CA'), $this->rate($carrier, '11'));

        $payload = $this->lastPayload()['ShipmentRequest']['Shipment'];
        $this->assertSame('1', $payload['ShipmentServiceOptions']['DeliveryConfirmation']['DCISType']);
    }

    public function testIncludeInsuranceSendsTheDeclaredValue(): void
    {
        $carrier = $this->carrier(['includeInsurance' => true]);
        $this->transport->queueJson($this->rateResponse(['03']));

        $carrier->getRates($this->shipment('US', 'US'));

        $declaredValue = $this->lastPayload()['RateRequest']['Shipment']['Package'][0]['PackageServiceOptions']['DeclaredValue'];
        $this->assertSame(['CurrencyCode' => 'USD', 'MonetaryValue' => '50'], $declaredValue);
    }

    public function testCrossBorderLabelsDescribeTheirGoods(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson(['ShipmentResponse' => ['ShipmentResults' => []]]);

        $shipment = $this->shipment('US', 'CA', 2);
        $shipment->getPackages()[0]->setDescription('Cotton t-shirts');
        $shipment->getPackages()[1]->setContent('Ceramic mugs and other kitchen homewares for testing');

        $carrier->getLabels($shipment, $this->rate($carrier, '11'));

        $this->assertSame('Cotton t-shirts, Ceramic mugs and other kitchen ho', $this->lastPayload()['ShipmentRequest']['Shipment']['Description']);

        // Domestic labels, and packages without a description, are sent as before
        $carrier = $this->carrier();
        $this->transport->queueJson(['ShipmentResponse' => ['ShipmentResults' => []]]);

        $shipment = $this->shipment('US', 'US');
        $shipment->getPackages()[0]->setDescription('Cotton t-shirts');

        $carrier->getLabels($shipment, $this->rate($carrier, '03'));

        $this->assertArrayNotHasKey('Description', $this->lastPayload()['ShipmentRequest']['Shipment']);

        $carrier = $this->carrier();
        $this->transport->queueJson(['ShipmentResponse' => ['ShipmentResults' => []]]);

        $carrier->getLabels($this->shipment('US', 'CA'), $this->rate($carrier, '11'));

        $this->assertArrayNotHasKey('Description', $this->lastPayload()['ShipmentRequest']['Shipment']);
    }

    public function testRateRequestsUseTheRatingApiShapes(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson($this->rateResponse(['03']));

        $shipment = $this->shipment('US', 'US', 2);
        $shipment->getFrom()->setPhone('4045550100');
        $shipment->getFrom()->setEmail('store@example.com');
        $shipment->getTo()->setPhone('7045550100');
        $shipment->getTo()->setEmail('customer@example.com');

        $carrier->getRates($shipment);

        $request = $this->lastPayload()['RateRequest']['Shipment'];

        // The piece count is a string, and the payment details a list of charges
        $this->assertSame('2', $request['NumOfPieces']);
        $this->assertSame([['Type' => '01', 'BillShipper' => ['AccountNumber' => 'A1B2C3']]], $request['PaymentDetails']['ShipmentCharge']);

        // Rating has no phone or email fields
        foreach (['Shipper', 'ShipFrom', 'ShipTo'] as $contact) {
            $this->assertArrayNotHasKey('Phone', $request[$contact]);
            $this->assertArrayNotHasKey('EMailAddress', $request[$contact]);
        }

        // Rating still takes dimensions to two decimal places
        $this->assertSame('20.00', $request['Package'][0]['Dimensions']['Length']);
    }

    public function testLabelRequestsUseTheShippingApiShapes(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson(['ShipmentResponse' => ['ShipmentResults' => []]]);

        $shipment = $this->shipment('US', 'US', 2);
        $shipment->getTo()->setPhone('7045550100');
        $shipment->getPackages()[0]->setLength('19.6');
        $shipment->getPackages()[0]->setWidth('10.4');
        $shipment->getPackages()[0]->setHeight('0.5');

        $carrier->getLabels($shipment, $this->rate($carrier, '03'));

        $request = $this->lastPayload()['ShipmentRequest']['Shipment'];

        // Shipping has no shipment piece count, and takes dimensions as whole numbers
        $this->assertArrayNotHasKey('NumOfPieces', $request);
        $this->assertSame(['Length' => '20', 'Width' => '10', 'Height' => '1'], array_intersect_key($request['Package'][0]['Dimensions'], array_flip(['Length', 'Width', 'Height'])));
        $this->assertSame(['Length' => '20', 'Width' => '10', 'Height' => '5'], array_intersect_key($request['Package'][1]['Dimensions'], array_flip(['Length', 'Width', 'Height'])));

        // Labels still send the phone number and a single charge
        $this->assertSame(['Number' => '7045550100'], $request['ShipTo']['Phone']);
        $this->assertSame('01', $request['PaymentInformation']['ShipmentCharge']['Type']);
    }

    public function testLabelPhoneNumbersAreSentAsDigits(): void
    {
        $phones = ['+1 (704) 555-0100' => '17045550100', '+44 (0)20 7946 0000' => '442079460000', '704-555-0100 ext. 12' => '7045550100', '704-555-0100 x12' => '7045550100', '1234567890123456' => null, 'n/a' => null];

        foreach ($phones as $phone => $expected) {
            $carrier = $this->carrier();
            $this->transport->queueJson(['ShipmentResponse' => ['ShipmentResults' => []]]);

            $shipment = $this->shipment('US', 'US');
            $shipment->getTo()->setPhone((string)$phone);
            $carrier->getLabels($shipment, $this->rate($carrier, '03'));

            $this->assertSame($expected, $this->lastPayload()['ShipmentRequest']['Shipment']['ShipTo']['Phone']['Number'] ?? null);
        }
    }

    public function testOnlyResidentialRecipientsAreFlagged(): void
    {
        $shipment = $this->shipment('US', 'US');
        $shipment->getFrom()->setIsResidential(true);
        $shipment->getTo()->setIsResidential(true);

        $carrier = $this->carrier();
        $this->transport->queueJson($this->rateResponse(['03']));
        $carrier->getRates($shipment);
        $rateRequest = $this->lastPayload()['RateRequest']['Shipment'];

        $carrier = $this->carrier();
        $this->transport->queueJson(['ShipmentResponse' => ['ShipmentResults' => []]]);
        $carrier->getLabels($shipment, $this->rate($carrier, '03'));
        $labelRequest = $this->lastPayload()['ShipmentRequest']['Shipment'];

        foreach ([$rateRequest, $labelRequest] as $request) {
            $this->assertSame('Y', $request['ShipTo']['Address']['ResidentialAddressIndicator']);
            $this->assertArrayNotHasKey('ResidentialAddressIndicator', $request['Shipper']['Address']);
            $this->assertArrayNotHasKey('ResidentialAddressIndicator', $request['ShipFrom']['Address']);
        }

        // A business recipient isn't flagged
        $shipment->getTo()->setIsResidential(false);
        $carrier = $this->carrier();
        $this->transport->queueJson($this->rateResponse(['03']));
        $carrier->getRates($shipment);

        $this->assertArrayNotHasKey('ResidentialAddressIndicator', $this->lastPayload()['RateRequest']['Shipment']['ShipTo']['Address']);
    }

    private function carrier(array $config = []): UPS
    {
        // Access tokens are cached per client ID, so each carrier needs its own to use its queued token
        $this->transport->queueJson(['token_type' => 'Bearer', 'access_token' => 'test-token', 'expires_in' => '14399', 'status' => 'approved']);

        return new UPS(array_merge([
            'clientId' => uniqid('ups-test-', true),
            'clientSecret' => 'test-secret',
            'accountNumber' => 'A1B2C3',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function rate(UPS $carrier, string $serviceCode): Rate
    {
        return new Rate([
            'carrier' => $carrier,
            'serviceCode' => $serviceCode,
            'serviceName' => 'UPS',
            'rate' => '10.00',
        ]);
    }

    private function rateResponse(array $serviceCodes): array
    {
        return [
            'RateResponse' => [
                'Response' => ['ResponseStatus' => ['Code' => '1', 'Description' => 'Success']],
                'RatedShipment' => array_map(fn($code) => [
                    'Service' => ['Code' => $code, 'Description' => ''],
                    'TotalCharges' => ['CurrencyCode' => 'USD', 'MonetaryValue' => '20.00'],
                ], $serviceCodes),
            ],
        ];
    }

    private function shipment(string $fromCountry, string $toCountry, int $packageCount = 1): Shipment
    {
        $packages = [];

        for ($i = 0; $i < $packageCount; $i++) {
            $packages[] = new Package(['weight' => '3', 'width' => '10', 'length' => '20', 'height' => '5', 'price' => '50', 'weightUnit' => 'lb', 'dimensionUnit' => 'in']);
        }

        return new Shipment([
            'currency' => 'USD',
            'from' => new Address(['firstName' => 'Store', 'street1' => '1 Main St', 'city' => 'Atlanta', 'stateProvince' => 'GA', 'postalCode' => '30004', 'countryCode' => $fromCountry]),
            'to' => new Address(['firstName' => 'Customer', 'street1' => '1 High St', 'city' => 'Charlotte', 'stateProvince' => 'NC', 'postalCode' => '28202', 'countryCode' => $toCountry]),
            'packages' => $packages,
        ]);
    }

    private function lastPayload(): array
    {
        return json_decode((string)$this->transport->lastRequest()->getBody(), true);
    }
}
