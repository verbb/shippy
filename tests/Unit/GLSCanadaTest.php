<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\GLSCanada;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\exceptions\UnsupportedLabelFormatException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

/**
 * The fixtures in `tests/fixtures/gls-canada/` are built from the property examples in GLS Canada's Smart4Integration
 * v1 Swagger document (https://smart4i-documentation.gls-canada.com/doc/id/Production/Dicom_Smart4Integration),
 * which has no whole response examples. `invalid-data.json` is the spec's own 400 example. `unauthorized.json` is the
 * standard ASP.NET Web API body for a refused login, which the spec documents only as "Invalid username/password".
 * `GLSCanadaSpecTest` checks the fixtures and requests against the spec.
 */
class GLSCanadaTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testTrackingUrlUsesTheCanadianTrackingPage(): void
    {
        $this->assertSame('https://gls-group.com/CA/en/send-and-receive/track-a-shipment/?match=W1234567', GLSCanada::getTrackingUrl('W1234567'));
    }

    public function testRatesQuoteEachDeliveryTypeInTheSandbox(): void
    {
        $this->transport->queueFixture('gls-canada/rate-ground.json');
        $this->transport->queueFixture('gls-canada/rate-air.json');

        $this->carrier()->getRates($this->shipment());

        $requests = $this->transport->requests();
        $this->assertCount(2, $requests);

        foreach ($requests as $request) {
            $this->assertSame('POST', $request->getMethod());
            $this->assertSame('https://sandbox-smart4i.gls-canada.com/v1/rate', (string)$request->getUri());
            $this->assertSame('Basic ' . base64_encode('api-user:secret'), $request->getHeaderLine('Authorization'));
            $this->assertSame('application/json', $request->getHeaderLine('Accept'));
        }

        $this->assertSame('GRD', $this->payload($requests[0])['deliveryType']);
        $this->assertSame('AIR', $this->payload($requests[1])['deliveryType']);
    }

    public function testRatePayloadUsesKilogramsCentimetresAndPostalCodesWithoutSpaces(): void
    {
        $this->transport->queueFixture('gls-canada/rate-ground.json');

        $this->carrier(['allowedServiceCodes' => ['GRD']])->getRates($this->shipment());

        $this->assertSame([
            'category' => 'Parcel',
            'paymentType' => 'Prepaid',
            'deliveryType' => 'GRD',
            'unitOfMeasurement' => 'KC',
            'sender' => ['postalCode' => 'M5H2N2', 'provinceCode' => 'ON', 'countryCode' => 'CA'],
            'consignee' => ['postalCode' => 'H9P2T7', 'provinceCode' => 'QC', 'countryCode' => 'CA'],
            'parcels' => [
                ['parcelType' => 'Box', 'quantity' => 1, 'weight' => 1.25, 'length' => 30, 'width' => 20.5, 'depth' => 15],
            ],
        ], $this->payload($this->transport->lastRequest()));
    }

    public function testBillingAccountAndResidentialSurchargeAreSentWhenSet(): void
    {
        $this->transport->queueFixture('gls-canada/rate-ground.json');

        $carrier = $this->carrier(['billingAccount' => ' 300081 ', 'allowedServiceCodes' => ['GRD']]);
        $carrier->getRates($this->shipment(['isResidential' => true]));

        $payload = $this->payload($this->transport->lastRequest());
        $this->assertSame('300081', $payload['billing']);
        $this->assertSame([['type' => 'PHD']], $payload['surcharges']);
    }

    public function testAllowedServiceCodesLimitTheDeliveryTypesQuoted(): void
    {
        $this->transport->queueFixture('gls-canada/rate-air.json');

        $response = $this->carrier(['allowedServiceCodes' => ['AIR']])->getRates($this->shipment());

        $this->assertCount(1, $this->transport->requests());
        $this->assertSame('AIR', $this->payload($this->transport->lastRequest())['deliveryType']);
        $this->assertSame(['AIR'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $response->getRates()));
    }

    public function testRatesUseTheNegotiatedTotalWithTaxesInCanadianDollars(): void
    {
        $this->transport->queueFixture('gls-canada/rate-ground.json');
        $this->transport->queueFixture('gls-canada/rate-air.json');

        $response = $this->carrier()->getRates($this->shipment());
        $rates = $response->getRates();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(2, $rates);

        // The ground response has general and negotiated prices, and the account pays the negotiated one
        $this->assertSame('GRD', $rates[0]->getServiceCode());
        $this->assertSame('Ground', $rates[0]->getServiceName());
        $this->assertSame(30.5, (float)$rates[0]->getRate());
        $this->assertSame('CAD', $rates[0]->getCurrency());
        $this->assertSame(2, $rates[0]->getDeliveryDays());
        $this->assertSame('NEG', $rates[0]->getResponse()['accountType']);

        // Without transit days on the quote, the response's delay is used
        $this->assertSame('AIR', $rates[1]->getServiceCode());
        $this->assertSame('Air', $rates[1]->getServiceName());
        $this->assertSame(64.17, (float)$rates[1]->getRate());
        $this->assertSame(1, $rates[1]->getDeliveryDays());

        $this->assertSame(['GRD', 'AIR'], array_keys($response->getResponse()));
    }

    public function testNoRatesAvailableIsNotAnError(): void
    {
        $this->transport->queue(204);

        $response = $this->carrier(['allowedServiceCodes' => ['GRD']])->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame([], $response->getErrors());
        $this->assertSame([], $response->getFailures());
    }

    public function testRateWarningWithoutRatesIsReported(): void
    {
        $this->transport->queueJson(['rates' => [], 'warning' => 'Service not available for this destination.']);

        $response = $this->carrier(['allowedServiceCodes' => ['AIR']])->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(['Service not available for this destination.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
        $this->assertSame('AIR', $response->getFailures()[0]->getReference());
    }

    public function testInvalidDataNamesEachField(): void
    {
        $this->transport->queueFixture('gls-canada/invalid-data.json', 400, ['Content-Type' => 'application/json']);

        $response = $this->carrier(['allowedServiceCodes' => ['GRD']])->getRates($this->shipment());
        $failures = $response->getFailures();

        $this->assertSame([], $response->getRates());
        $this->assertSame([
            'object.property: The property is invalid',
            'object.property: Must be between X and Y',
            'object.property2: Invalid value was sent',
        ], array_slice($response->getErrors(), 0, 3));

        $this->assertSame(Failure::CATEGORY_CARRIER, $failures[0]->getCategory());
        $this->assertSame(400, $failures[0]->getStatusCode());
        $this->assertSame('GRD', $failures[0]->getReference());
        $this->assertSame(Failure::CATEGORY_HTTP, $failures[3]->getCategory());
    }

    public function testModelStateErrorsAreReadToo(): void
    {
        $this->transport->queueJson([
            'Message' => 'The request is invalid.',
            'ModelState' => ['rate.consignee.postalCode' => ['Invalid postal code.']],
        ], 400);

        $response = $this->carrier(['allowedServiceCodes' => ['GRD']])->getRates($this->shipment());

        $this->assertSame('rate.consignee.postalCode: Invalid postal code.', $response->getErrors()[0]);
    }

    public function testRefusedLoginIsAnAuthenticationFailure(): void
    {
        $this->transport->queueFixture('gls-canada/unauthorized.json', 401, ['Content-Type' => 'application/json']);

        $response = $this->carrier(['allowedServiceCodes' => ['GRD']])->getRates($this->shipment());
        $categories = array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures());

        $this->assertSame('Authorization has been denied for this request.', $response->getErrors()[0]);
        $this->assertSame([Failure::CATEGORY_CARRIER, Failure::CATEGORY_AUTHENTICATION], $categories);
    }

    public function testRatesOutsideCanadaAndTheUnitedStatesAreNotRequested(): void
    {
        $shipment = $this->shipment([], ['street1' => '1 Martin Place', 'city' => 'Sydney', 'stateProvince' => 'NSW', 'postalCode' => '2000', 'countryCode' => 'AU']);

        $response = $this->carrier()->getRates($shipment);

        $this->assertSame([], $this->transport->requests());
        $this->assertSame(['GLS Canada only ships between addresses in Canada and the United States.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
    }

    public function testUsZipCodesAreSentAsFiveDigits(): void
    {
        $this->transport->queue(204);

        $shipment = $this->shipment([], ['street1' => '350 5th Avenue', 'city' => 'New York', 'stateProvince' => 'ny', 'postalCode' => '10118-0110', 'countryCode' => 'us']);
        $this->carrier(['allowedServiceCodes' => ['GRD']])->getRates($shipment);

        $this->assertSame(['postalCode' => '10118', 'provinceCode' => 'NY', 'countryCode' => 'US'], $this->payload($this->transport->lastRequest())['consignee']);
    }

    public function testProductionUsesTheProductionHost(): void
    {
        $this->transport->queue(204);

        $this->carrier(['isProduction' => true, 'allowedServiceCodes' => ['GRD']])->getRates($this->shipment());

        $this->assertSame('https://smart4i.gls-canada.com/v1/rate', (string)$this->transport->lastRequest()->getUri());
    }

    public function testCredentialsAreRequired(): void
    {
        $this->expectException(InvalidRequestException::class);

        (new GLSCanada(['username' => 'api-user', 'httpHandler' => $this->transport->handler()]))->getRates($this->shipment());
    }

    public function testTrackingSendsTheBillingAccountForFullDetails(): void
    {
        $this->transport->queueFixture('gls-canada/tracking-delivered.json');

        $this->carrier(['billingAccount' => '400040'])->getTrackingStatus(['W 1234567']);

        $request = $this->transport->lastRequest();
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://sandbox-smart4i.gls-canada.com/v1/tracking/W1234567?property=400040', (string)$request->getUri());
    }

    public function testTrackingPropertyOptionReplacesTheBillingAccount(): void
    {
        $this->transport->queueFixture('gls-canada/tracking-delivered.json');
        $this->transport->queueFixture('gls-canada/tracking-delivered.json');

        $this->carrier(['billingAccount' => '400040'])->getTrackingStatus(['W1234567'], ['property' => 'H9P2T7']);
        $this->assertSame('property=H9P2T7', $this->transport->lastRequest()->getUri()->getQuery());

        $this->carrier()->getTrackingStatus(['W1234567']);
        $this->assertSame('', $this->transport->lastRequest()->getUri()->getQuery());
    }

    public function testTrackingActivitiesAreNewestFirst(): void
    {
        $this->transport->queueFixture('gls-canada/tracking-delivered.json');

        $response = $this->carrier()->getTrackingStatus(['W1234567']);
        $tracking = $response->getTracking()[0];
        $details = $tracking->getDetails();

        $this->assertSame([], $response->getErrors());
        $this->assertSame('W1234567', $tracking->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking->getStatus());
        $this->assertSame('Delivered', $tracking->getStatusDetail());
        $this->assertSame('Georges', $tracking->getSignedBy());

        $this->assertSame(['Delivered', 'In transit', 'Picked up'], array_map(fn($detail) => $detail->getDescription(), $details));
        $this->assertSame('Shipper Release NSR', $details[0]->getStatusDetail());
        $this->assertSame('MTL', $details[0]->getLocation());
        $this->assertSame('2026-12-10 16:27:31', $details[0]->getDate()->format('Y-m-d H:i:s'));
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $details[1]->getStatus());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $details[2]->getStatus());
    }

    public function testTrackingWithoutActivityIsNotFound(): void
    {
        $this->transport->queue(204);

        $tracking = $this->carrier()->getTrackingStatus(['W0000000'])->getTracking()[0];

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking->getStatus());
        $this->assertSame('No tracking activity found.', $tracking->getStatusDetail());
    }

    public function testShipmentWithoutActivityIsPreTransit(): void
    {
        $this->transport->queueFixture('gls-canada/tracking-created.json');

        $tracking = $this->carrier()->getTrackingStatus(['W1234567'])->getTracking()[0];

        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $tracking->getStatus());
    }

    public function testExceptionsAndOutForDeliveryAreMapped(): void
    {
        $this->transport->queueJson(['trackingNumber' => 'W1', 'activities' => [
            ['activityDate' => '2026-12-10T10:00:00Z', 'status' => 'Out for delivery', 'group' => 'DL', 'code' => 'OD'],
        ]]);
        $this->transport->queueJson(['trackingNumber' => 'W2', 'activities' => [
            ['activityDate' => '2026-12-10T10:00:00Z', 'status' => 'Address problem', 'group' => 'EX', 'code' => 'EX'],
        ]]);

        $tracking = $this->carrier()->getTrackingStatus(['W1', 'W2'])->getTracking();

        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking[0]->getStatus());
        $this->assertSame(Tracking::STATUS_FAILURE, $tracking[1]->getStatus());
    }

    public function testTrackingErrorsKeepTheirTrackingNumber(): void
    {
        $this->transport->queueFixture('gls-canada/unauthorized.json', 401, ['Content-Type' => 'application/json']);

        $response = $this->carrier()->getTrackingStatus(['W1234567']);

        $this->assertSame(Tracking::STATUS_UNKNOWN, $response->getTracking()[0]->getStatus());
        $this->assertSame('W1234567', $response->getFailures()[0]->getReference());
        $this->assertSame(Failure::OPERATION_TRACKING, $response->getFailures()[0]->getOperation());
    }

    public function testPhoneNumbersOutsideNorthAmericaAreLeftOut(): void
    {
        $this->transport->queueFixture('gls-canada/shipment-created.json', 201, ['Content-Type' => 'application/json', 'Location' => 'https://sandbox-smart4i.gls-canada.com/v1/shipment/78852145']);
        $this->transport->queue(200, '%PDF-1.4 label', ['Content-Type' => 'application/pdf']);

        $carrier = $this->carrier(['billingAccount' => '400040']);
        $carrier->getLabels($this->shipment(['phone' => '+44 20 7946 0000']), new Rate(['carrier' => $carrier, 'serviceCode' => 'GRD']));

        $this->assertArrayNotHasKey('telephone', $this->payload($this->transport->requests()[0])['consignee']['contact']);
    }

    public function testLabelsCreateOneShipmentAndDownloadItsLabel(): void
    {
        $this->transport->queueFixture('gls-canada/shipment-created.json', 201, ['Content-Type' => 'application/json', 'Location' => 'https://sandbox-smart4i.gls-canada.com/v1/shipment/78852145']);
        $this->transport->queue(200, '%PDF-1.4 label', ['Content-Type' => 'application/pdf']);

        $carrier = $this->carrier(['billingAccount' => '400040']);
        $shipment = $this->shipment([], [], [$this->package(), $this->package('3')]);
        $response = $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'GRD']));

        [$create, $download] = $this->transport->requests();

        $this->assertSame('POST', $create->getMethod());
        $this->assertSame('https://sandbox-smart4i.gls-canada.com/v1/shipment', (string)$create->getUri());

        $payload = $this->payload($create);
        $this->assertSame('Parcel', $payload['category']);
        $this->assertSame('Prepaid', $payload['paymentType']);
        $this->assertSame('400040', $payload['billingAccount']);
        $this->assertSame('GRD', $payload['deliveryType']);
        $this->assertSame('KC', $payload['unitOfMeasurement']);
        $this->assertCount(2, $payload['parcels']);
        $this->assertSame(3.0, (float)$payload['parcels'][1]['weight']);
        $this->assertArrayNotHasKey('surcharges', $payload);

        $this->assertSame([
            'customerName' => 'Shippy Live Test',
            'addressLine1' => '100 Queen Street West',
            'addressLine2' => 'Suite 400',
            'city' => 'Toronto',
            'provinceCode' => 'ON',
            'postalCode' => 'M5H2N2',
            'countryCode' => 'CA',
            'contact' => ['fullName' => 'Shippy Test', 'email' => 'live-test@example.com', 'telephone' => '4165550100'],
        ], $payload['sender']);

        // Without a company, the person's name is the customer name
        $this->assertSame('Jean Tremblay', $payload['consignee']['customerName']);
        $this->assertSame('5145550199', $payload['consignee']['contact']['telephone']);

        $this->assertSame('GET', $download->getMethod());
        $this->assertSame('https://sandbox-smart4i.gls-canada.com/v1/shipment/label/78852145', (string)$download->getUri());
        $this->assertSame('application/pdf', $download->getHeaderLine('Accept'));

        $label = $response->getLabels()[0];
        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $response->getLabels());
        $this->assertSame('W1234567', $label->getTrackingNumber());
        $this->assertSame('78852145', $label->getLabelId());
        $this->assertSame('%PDF-1.4 label', base64_decode($label->getLabelData()));
        $this->assertSame('application/pdf', $label->getLabelMime());
    }

    public function testLabelOptionsGoToTheShipmentAndDownload(): void
    {
        $this->transport->queueFixture('gls-canada/shipment-created.json', 201);
        $this->transport->queue(200, '%PDF-1.4 label', ['Content-Type' => 'application/pdf']);

        $carrier = $this->carrier(['billingAccount' => '400040']);
        $carrier->getLabels($this->shipment(['isResidential' => true]), new Rate(['carrier' => $carrier, 'serviceCode' => 'AIR']), [
            'format' => 'pdf',
            'labelType' => 'EightFiveByEleven',
            'rotation' => 'RotateRight',
            'surcharges' => ['SNR', ['type' => 'dcv', 'value' => 150]],
            'note' => 'Leave at reception',
        ]);

        [$create, $download] = $this->transport->requests();
        $payload = $this->payload($create);

        $this->assertSame('AIR', $payload['deliveryType']);
        $this->assertSame('Leave at reception', $payload['note']);
        $this->assertSame([['type' => 'PHD'], ['type' => 'SNR'], ['type' => 'DCV', 'value' => 150]], $payload['surcharges']);
        $this->assertArrayNotHasKey('labelType', $payload);
        $this->assertArrayNotHasKey('format', $payload);
        $this->assertSame('labelType=EightFiveByEleven&rotation=RotateRight', $download->getUri()->getQuery());
    }

    public function testShipmentIdIsReadFromTheLocationHeader(): void
    {
        $this->transport->queue(201, json_encode(['trackingNumber' => 'W1234567']), ['Content-Type' => 'application/json', 'Location' => 'https://sandbox-smart4i.gls-canada.com/v1/shipment/99887766']);
        $this->transport->queue(200, '%PDF-1.4 label', ['Content-Type' => 'application/pdf']);

        $carrier = $this->carrier(['billingAccount' => '400040']);
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'GRD']));

        $this->assertSame('https://sandbox-smart4i.gls-canada.com/v1/shipment/label/99887766', (string)$this->transport->lastRequest()->getUri());
        $this->assertSame('99887766', $response->getLabels()[0]->getLabelId());
    }

    public function testFailedLabelDownloadKeepsTheTrackingNumber(): void
    {
        $this->transport->queueFixture('gls-canada/shipment-created.json', 201);
        $this->transport->queue(404, '', []);

        $carrier = $this->carrier(['billingAccount' => '400040']);
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'GRD']));

        $this->assertSame([], $response->getLabels());
        $this->assertSame('W1234567', $response->getFailures()[0]->getReference());
        $this->assertSame(404, $response->getFailures()[0]->getStatusCode());
        $this->assertSame('78852145', $response->getResponse()['ID']);
    }

    public function testRejectedShipmentDownloadsNoLabel(): void
    {
        $this->transport->queueFixture('gls-canada/invalid-data.json', 400, ['Content-Type' => 'application/json']);

        $carrier = $this->carrier(['billingAccount' => '400040']);
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'GRD']));

        $this->assertCount(1, $this->transport->requests());
        $this->assertSame([], $response->getLabels());
        $this->assertSame('object.property: The property is invalid', $response->getErrors()[0]);
        $this->assertSame(Failure::OPERATION_LABELS, $response->getFailures()[0]->getOperation());
    }

    public function testLabelsNeedABillingAccount(): void
    {
        $this->expectException(InvalidRequestException::class);

        $carrier = $this->carrier();
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'GRD']));
    }

    public function testLabelsOutsideCanadaAreNotCreated(): void
    {
        $carrier = $this->carrier(['billingAccount' => '400040']);
        $shipment = $this->shipment([], ['street1' => '350 5th Avenue', 'city' => 'New York', 'stateProvince' => 'NY', 'postalCode' => '10118', 'countryCode' => 'US']);

        $response = $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'GRD']));

        $this->assertSame([], $this->transport->requests());
        $this->assertSame(['GLS Canada labels are only available for shipments within Canada.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
    }

    public function testOnlyPdfLabelsAreSupported(): void
    {
        $this->expectException(UnsupportedLabelFormatException::class);

        $carrier = $this->carrier(['billingAccount' => '400040']);
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'GRD']), ['format' => 'zpl']);
    }

    public function testTooManyPackagesAreNotSent(): void
    {
        $packages = array_fill(0, GLSCanada::MAX_PARCELS + 1, $this->package());

        $response = $this->carrier()->getRates($this->shipment([], [], $packages));

        $this->assertSame([], $this->transport->requests());
        $this->assertSame(['GLS Canada accepts up to 99 packages in a shipment.'], $response->getErrors());
    }

    private function carrier(array $config = []): GLSCanada
    {
        return new GLSCanada(array_merge([
            'username' => 'api-user',
            'password' => 'secret',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(array $to = [], array $toOverride = [], ?array $packages = null): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'firstName' => 'Shippy',
                'lastName' => 'Test',
                'companyName' => 'Shippy Live Test',
                'email' => 'live-test@example.com',
                'phone' => '+1 (416) 555-0100',
                'street1' => '100 Queen Street West',
                'street2' => 'Suite 400',
                'city' => 'Toronto',
                'stateProvince' => 'ON',
                'postalCode' => 'M5H 2N2',
                'countryCode' => 'CA',
            ]),
            'to' => new Address(array_merge([
                'firstName' => 'Jean',
                'lastName' => 'Tremblay',
                'phone' => '514-555-0199',
                'street1' => '10500 Côte-de-Liesse',
                'city' => 'Dorval',
                'stateProvince' => 'QC',
                'postalCode' => 'h9p 2t7',
                'countryCode' => 'CA',
            ], $toOverride, $to)),
            'packages' => $packages ?? [$this->package()],
        ]);
    }

    private function package(string $weight = '1.25'): Package
    {
        return new Package(['weight' => $weight, 'length' => '30', 'width' => '20.5', 'height' => '15', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']);
    }

    private function payload($request): array
    {
        return json_decode((string)$request->getBody(), true) ?? [];
    }
}
