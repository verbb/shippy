<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\NewZealandPost;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Label;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class NewZealandPostTest extends TestCase
{
    private FakeTransport $transport;
    private NewZealandPost $carrier;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();

        // Access tokens are cached per client ID, so each test gets its own and queues the token first
        $this->carrier = new class([
            'clientId' => uniqid('nzpost-test-', true),
            'clientSecret' => 'secret',
            'accountNumber' => '91327067',
            'siteCode' => '44111',
            'httpHandler' => $this->transport->handler(),
        ]) extends NewZealandPost {
            public int $waits = 0;

            protected function waitForLabels(int $seconds): void
            {
                $this->waits += $seconds;
            }
        };

        $this->transport->queueJson(['access_token' => 'nz-token', 'token_type' => 'Bearer', 'expires_in' => 86399]);
    }

    // Rates
    // =========================================================================

    public function testDomesticRatesUseTheGstInclusivePriceWithMandatoryAddOns(): void
    {
        $this->transport->queueFixture('new-zealand-post/rates-domestic.json');

        $response = $this->carrier->getRates($this->shipment());
        $rates = $this->ratesByCode($response->getRates());

        $this->assertSame(['3HRA', 'CPOLP', 'FLWY'], array_keys($rates));
        $this->assertSame('34.6', $rates['3HRA']->getRate());
        // CP Online Parcel plus its mandatory rural delivery add-on, but not the optional signature
        $this->assertSame('9.7', $rates['CPOLP']->getRate());
        $this->assertSame('39.34', $rates['FLWY']->getRate());
        $this->assertSame('CP Online Parcel', $rates['CPOLP']->getServiceName());
        $this->assertSame('NZD', $rates['CPOLP']->getCurrency());
        $this->assertSame([], $response->getErrors());
    }

    public function testDomesticRatesKeepThePriceIncludingSurchargesWhenNzPostReturnsIt(): void
    {
        $this->transport->queueJson(['success' => true, 'services' => [
            ['service_code' => 'CPOLP', 'description' => 'CP Online Parcel', 'price_including_gst' => 6.39, 'price_including_surcharge_and_gst' => 7.25, 'addons' => [
                ['addon_code' => 'CPOLRD', 'mandatory' => true, 'price_including_gst' => 3.31],
            ]],
        ]]);

        $rates = $this->carrier->getRates($this->shipment())->getRates();

        $this->assertSame('7.25', $rates[0]->getRate());
    }

    public function testDomesticRatesSendDecimalKilogramsWholeCentimetresAndTheAccountNumber(): void
    {
        $this->transport->queueFixture('new-zealand-post/rates-domestic.json');

        $this->carrier->getRates($this->shipment([['weight' => '1.4', 'length' => '20.4', 'width' => '10.6', 'height' => '5']]));

        $request = $this->transport->lastRequest();
        parse_str($request->getUri()->getQuery(), $query);

        $this->assertSame('/shippingoptions/2.0/domestic', $request->getUri()->getPath());
        $this->assertSame('1.4', $query['weight']);
        $this->assertSame('20', $query['length']);
        $this->assertSame('11', $query['width']);
        $this->assertSame('5', $query['height']);
        $this->assertSame('91327067', $query['account_number']);
        $this->assertSame('Bearer nz-token', $request->getHeaderLine('Authorization'));
    }

    public function testPartialDomesticResultsKeepTheirRatesAndWarning(): void
    {
        $this->transport->queueFixture('new-zealand-post/rates-domestic-partial.json');

        $response = $this->carrier->getRates($this->shipment());

        $this->assertCount(1, $response->getRates());
        $this->assertSame('2.81', $response->getRates()[0]->getRate());
        $this->assertSame(['There is an issue with retrieving ALL applicable options. Try again later for all options.'], $response->getErrors());
        $this->assertSame('200001', $response->getFailures()[0]->getCode());
    }

    public function testInternationalRatesSendMillimetresDecimalKilogramsAndThePackageValue(): void
    {
        $this->transport->queueFixture('new-zealand-post/rates-international.json');

        $response = $this->carrier->getRates($this->shipment([['weight' => '2.6', 'length' => '25', 'width' => '15.5', 'height' => '5', 'price' => '42.50']], 'AU'));

        $request = $this->transport->lastRequest();
        parse_str($request->getUri()->getQuery(), $query);

        $this->assertSame('/shippingoptions/2.0/international', $request->getUri()->getPath());
        $this->assertSame('AU', $query['country_code']);
        $this->assertSame('250', $query['length']);
        $this->assertSame('155', $query['width']);
        $this->assertSame('50', $query['height']);
        $this->assertSame('2.6', $query['weight']);
        $this->assertSame('42.5', $query['value']);
        $this->assertSame('91327067', $query['account_number']);

        $rates = $this->ratesByCode($response->getRates());
        $this->assertSame('380.75', $rates['ICOU']->getRate());
        $this->assertSame('361.76', $rates['IECOP']->getRate());
    }

    public function testInternationalRatesValuePackagesWithoutAPriceAtOneHundredDollars(): void
    {
        $this->transport->queueFixture('new-zealand-post/rates-international.json');

        $this->carrier->getRates($this->shipment([['weight' => '1', 'length' => '10', 'width' => '10', 'height' => '10']], 'AU'));

        parse_str($this->transport->lastRequest()->getUri()->getQuery(), $query);
        $this->assertSame('100', $query['value']);
    }

    public function testEachPackageIsRatedOnItsOwnAndThePricesAdded(): void
    {
        $this->transport->queueFixture('new-zealand-post/rates-domestic.json');
        $this->transport->queueJson(['success' => true, 'services' => [
            ['service_code' => 'CPOLP', 'description' => 'CP Online Parcel', 'price_including_gst' => 8.1, 'addons' => []],
        ]]);

        $response = $this->carrier->getRates($this->shipment([
            ['weight' => '2', 'length' => '20', 'width' => '10', 'height' => '5'],
            ['weight' => '6', 'length' => '40', 'width' => '30', 'height' => '20'],
        ]));

        // A token request and one rate request for each package
        $this->assertCount(3, $this->transport->requests());

        parse_str($this->transport->requests()[1]->getUri()->getQuery(), $first);
        parse_str($this->transport->requests()[2]->getUri()->getQuery(), $second);
        $this->assertSame(['2', '20'], [$first['weight'], $first['length']]);
        $this->assertSame(['6', '40'], [$second['weight'], $second['length']]);

        // Only CP Online Parcel can carry both packages
        $rates = $response->getRates();
        $this->assertCount(1, $rates);
        $this->assertSame('CPOLP', $rates[0]->getServiceCode());
        $this->assertSame('17.8', $rates[0]->getRate());
    }

    public function testRateErrorsReportNzPostsDetails(): void
    {
        $this->transport->queueFixture('new-zealand-post/rates-error.json', 400, ['Content-Type' => 'application/json']);

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame('Could not calculate volume for a box. Missing or invalid Height, Length or Width.', $response->getErrors()[0]);
        $this->assertStringStartsWith('400 Client error', $response->getErrors()[1]);

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_CARRIER, $failure->getCategory());
        $this->assertSame('400001', $failure->getCode());
        $this->assertSame(Failure::OPERATION_RATES, $failure->getOperation());
    }

    public function testRatesWithoutPackagesAreAConfigurationFailure(): void
    {
        $response = $this->carrier->getRates($this->shipment([]));

        $this->assertSame(['New Zealand Post needs at least one package.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testAMissingAccessTokenIsReported(): void
    {
        $transport = new FakeTransport();
        $transport->queueJson(['error' => 'invalid_client', 'error_description' => 'Invalid client or client credentials']);

        $carrier = new NewZealandPost([
            'clientId' => uniqid('nzpost-test-', true),
            'clientSecret' => 'wrong',
            'accountNumber' => '91327067',
            'httpHandler' => $transport->handler(),
        ]);

        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertStringContainsString('New Zealand Post didn’t return an access token: Invalid client or client credentials', $response->getErrors()[0]);
        $this->assertCount(1, $transport->requests());
    }


    // Tracking
    // =========================================================================

    public function testTrackingReportsTheLatestEvent(): void
    {
        $this->transport->queueFixture('new-zealand-post/tracking-delivered.json');

        $tracking = $this->carrier->getTrackingStatus(['008942 10379306766768'])->getTracking();

        $this->assertCount(1, $tracking);
        $this->assertSame('/parceltrack/3.0/parcels/00894210379306766768', $this->transport->lastRequest()->getUri()->getPath());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
        $this->assertSame('Delivered', $tracking[0]->getStatusDetail());
        $this->assertSame('Lee Child', $tracking[0]->getSignedBy());

        $details = $tracking[0]->getDetails();
        $this->assertCount(4, $details);
        $this->assertSame('Your item’s label has been created', $details[0]->getDescription());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $details[0]->getStatus());
        $this->assertSame('Label created', $details[0]->getStatusDetail());
        $this->assertSame('2024-06-06', $details[0]->getDate()->format('Y-m-d'));
    }

    public function testTrackingUsesTheLatestEventWhicheverOrderNzPostReturns(): void
    {
        $this->transport->queueJson(['success' => true, 'results' => ['tracking_events' => [
            ['event_edifact_code' => '32', 'event_datetime' => '2024-06-07T08:33:32', 'event_description' => 'With courier'],
            ['event_edifact_code' => '13', 'event_datetime' => '2024-06-06T17:20:45', 'event_description' => 'Picked up'],
        ]]]);

        $tracking = $this->carrier->getTrackingStatus(['00894210379306766768'])->getTracking();

        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking[0]->getStatus());
    }

    /**
     * @dataProvider edifactCodes
     */
    public function testEdifactCodesMapToStatuses(string $code, string $status): void
    {
        $this->transport->queueJson(['success' => true, 'results' => ['tracking_events' => [
            ['event_edifact_code' => $code, 'event_datetime' => '2026-12-01T10:00:00', 'event_description' => 'Event'],
        ]]]);

        $tracking = $this->carrier->getTrackingStatus(['LX022120977NZ'])->getTracking();

        $this->assertSame($status, $tracking[0]->getStatus());
    }

    public static function edifactCodes(): array
    {
        return [
            'label created' => ['997', Tracking::STATUS_PRE_TRANSIT],
            'picked up' => ['13', Tracking::STATUS_IN_TRANSIT],
            'with courier for delivery' => ['32', Tracking::STATUS_OUT_FOR_DELIVERY],
            'with RuralPost for delivery' => ['142', Tracking::STATUS_OUT_FOR_DELIVERY],
            'delivered' => ['22', Tracking::STATUS_DELIVERED],
            'international delivery complete' => ['5022', Tracking::STATUS_DELIVERED],
            'international delivered' => ['6911', Tracking::STATUS_DELIVERED],
            'Fliway delivered' => ['259', Tracking::STATUS_DELIVERED],
            'delivery attempted' => ['42', Tracking::STATUS_FAILURE],
            'ParcelPod expired' => ['63', Tracking::STATUS_FAILURE],
            'ready to collect' => ['141', Tracking::STATUS_AVAILABLE_FOR_PICKUP],
            'arrived at return address' => ['67', Tracking::STATUS_RETURN_TO_SENDER],
            'returned' => ['578', Tracking::STATUS_RETURN_TO_SENDER],
            'import cancelled' => ['6910', Tracking::STATUS_CANCELLED],
            'international departure' => ['5007', Tracking::STATUS_IN_TRANSIT],
            'event not available' => ['9999', Tracking::STATUS_IN_TRANSIT],
        ];
    }

    public function testTrackingWithoutEventsIsUnknown(): void
    {
        $this->transport->queueJson(['success' => true, 'results' => ['tracking_reference' => 'LX022120977NZ']]);

        $tracking = $this->carrier->getTrackingStatus(['LX022120977NZ'])->getTracking();

        $this->assertSame(Tracking::STATUS_UNKNOWN, $tracking[0]->getStatus());
        $this->assertSame([], $tracking[0]->getDetails());
    }

    public function testUnknownTrackingNumbersAreNotFoundAndKeepEveryError(): void
    {
        // Recorded from NZ Post's UAT environment on 10 December 2026
        $this->transport->queueFixture('new-zealand-post/tracking-not-found.json', 400, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('new-zealand-post/tracking-delivered.json');
        $this->transport->queueFixture('new-zealand-post/tracking-not-found.json', 400, ['Content-Type' => 'application/json']);

        $response = $this->carrier->getTrackingStatus(['JP100000271NZ', '00894210379306766768', '00794210309523474095']);
        $tracking = $response->getTracking();

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[0]->getStatus());
        $this->assertSame('No data found for this Tracking Reference', $tracking[0]->getStatusDetail());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[1]->getStatus());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[2]->getStatus());

        $carrierFailures = array_values(array_filter($response->getFailures(), fn(Failure $failure) => $failure->getCategory() === Failure::CATEGORY_CARRIER));
        $this->assertSame(['JP100000271NZ', '00794210309523474095'], array_map(fn(Failure $failure) => $failure->getReference(), $carrierFailures));
        $this->assertSame('400002', $carrierFailures[0]->getCode());
    }

    public function testTrackingServerErrorsAreErrors(): void
    {
        $this->transport->queueJson(['success' => false, 'errors' => [
            ['code' => 500002, 'message' => 'System(s) offline', 'details' => 'There has been an issue connecting to one of our systems.'],
        ]], 500);

        $tracking = $this->carrier->getTrackingStatus(['LX022120977NZ'])->getTracking();

        $this->assertSame(Tracking::STATUS_ERROR, $tracking[0]->getStatus());
        $this->assertSame('There has been an issue connecting to one of our systems.', $tracking[0]->getStatusDetail());
    }


    // Labels
    // =========================================================================

    public function testLabelsWaitForTheConsignmentAndDownloadThePdfOnce(): void
    {
        $this->transport->queueFixture('new-zealand-post/label-created.json', 202, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('new-zealand-post/label-status-processing.json');
        $this->transport->queueFixture('new-zealand-post/label-status-complete.json');
        $this->transport->queue(200, '%PDF-1.4 consignment', ['Content-Type' => 'application/pdf']);

        $response = $this->carrier->getLabels($this->shipment([
            ['weight' => '2.6', 'length' => '20.4', 'width' => '10', 'height' => '5'],
            ['weight' => '1', 'length' => '10', 'width' => '10', 'height' => '10'],
        ]), $this->rate());

        $requests = $this->transport->requests();
        $this->assertCount(5, $requests);
        $this->assertSame(2, $this->carrier->waits);
        $this->assertSame('/parcellabel/v3/labels/X63CC2/status', $requests[2]->getUri()->getPath());
        $this->assertSame('/parcellabel/v3/labels/X63CC2/status', $requests[3]->getUri()->getPath());

        $download = $requests[4];
        $this->assertSame('https://api.uat.nzpost.co.nz/parcellabel/v3/labels/X63CC2?format=PDF', (string)$download->getUri());
        $this->assertSame('Bearer nz-token', $download->getHeaderLine('Authorization'));
        $this->assertSame('nz-token', substr($download->getHeaderLine('Authorization'), 7));
        $this->assertNotSame('', $download->getHeaderLine('client_id'));

        $labels = $response->getLabels();
        $this->assertCount(2, $labels);
        $this->assertSame(['00794210309523272387', '00794210309523272370'], array_map(fn(Label $label) => $label->getTrackingNumber(), $labels));
        $this->assertSame(['X63CC2-1', 'X63CC2-2'], array_map(fn(Label $label) => $label->getLabelId(), $labels));
        $this->assertSame('%PDF-1.4 consignment', base64_decode($labels[0]->getLabelData()));
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
        $this->assertSame([], $response->getErrors());
    }

    public function testDomesticLabelsSendTheSiteCodeAndDecimalMeasurements(): void
    {
        $this->transport->queueFixture('new-zealand-post/label-created.json', 202, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('new-zealand-post/label-status-complete.json');
        $this->transport->queue(200, '%PDF-1.4', ['Content-Type' => 'application/pdf']);

        $this->carrier->getLabels($this->shipment([['weight' => '2.6', 'length' => '20.45', 'width' => '10', 'height' => '5']]), $this->rate());

        $payload = json_decode((string)$this->transport->requests()[1]->getBody(), true);

        $this->assertSame(44111, $payload['sender_details']['site_code']);
        $this->assertSame('91327067', $payload['account_number']);
        $this->assertSame(['length_cm' => 20.5, 'width_cm' => 10, 'height_cm' => 5, 'weight_kg' => 2.6], $payload['parcel_details'][0]['dimensions']);
        $this->assertSame('CPOLP', $payload['parcel_details'][0]['service_code']);
    }

    public function testPngLabelsDownloadEachPage(): void
    {
        $this->transport->queueFixture('new-zealand-post/label-created.json', 202, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('new-zealand-post/label-status-complete.json');
        $this->transport->queue(200, 'PNG page 1', ['Content-Type' => 'image/png']);
        $this->transport->queue(200, 'PNG page 2', ['Content-Type' => 'image/png']);

        $response = $this->carrier->getLabels($this->shipment([
            ['weight' => '2', 'length' => '20', 'width' => '10', 'height' => '5'],
            ['weight' => '1', 'length' => '10', 'width' => '10', 'height' => '10'],
        ]), $this->rate(), ['format' => 'png']);

        $requests = $this->transport->requests();
        $this->assertSame('PNG', json_decode((string)$requests[1]->getBody(), true)['format']);
        $this->assertSame('format=PNG&page=1', $requests[3]->getUri()->getQuery());
        $this->assertSame('format=PNG&page=2', $requests[4]->getUri()->getQuery());

        $labels = $response->getLabels();
        $this->assertSame(['PNG page 1', 'PNG page 2'], array_map(fn(Label $label) => base64_decode($label->getLabelData()), $labels));
        $this->assertSame('image/png', $labels[1]->getLabelMime());
    }

    public function testFailedConsignmentsReportEachLabelsErrors(): void
    {
        $this->transport->queueFixture('new-zealand-post/label-created.json', 202, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('new-zealand-post/label-status-failed.json');

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['Carrier is a mandatory field.'], $response->getErrors());
        $this->assertSame('00794210309523272370', $response->getFailures()[0]->getReference());
        $this->assertSame(Failure::OPERATION_LABELS, $response->getFailures()[0]->getOperation());
        $this->assertSame('X63CC2', $response->getResponse()['consignment_id']);
        $this->assertCount(3, $this->transport->requests());
    }

    public function testFailedConsignmentsWithoutErrorsAreStillReported(): void
    {
        $this->transport->queueFixture('new-zealand-post/label-created.json', 202, ['Content-Type' => 'application/json']);
        $this->transport->queueJson(['success' => true, 'consignment_id' => 'X63CC2', 'consignment_status' => 'Failed', 'labels' => []]);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['New Zealand Post couldn’t create the labels for consignment X63CC2.'], $response->getErrors());
    }

    public function testLabelsStillProcessingAfterThirtySecondsAreReported(): void
    {
        $this->transport->queueFixture('new-zealand-post/label-created.json', 202, ['Content-Type' => 'application/json']);

        for ($i = 0; $i < NewZealandPost::LABEL_STATUS_ATTEMPTS; $i++) {
            $this->transport->queueFixture('new-zealand-post/label-status-processing.json');
        }

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame(30, $this->carrier->waits);
        $this->assertCount(32, $this->transport->requests());
        $this->assertSame([], $response->getLabels());
        $this->assertSame(['New Zealand Post is still creating the labels for consignment X63CC2.'], $response->getErrors());
        $this->assertSame('00794210309523272387', $response->getResponse()['labels'][0]['tracking_reference']);
    }

    public function testFailedLabelDownloadsAreReportedAndKeepTheConsignment(): void
    {
        $this->transport->queueFixture('new-zealand-post/label-created.json', 202, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('new-zealand-post/label-status-complete.json');
        $this->transport->queueFixture('new-zealand-post/label-download-error.json', 400, ['Content-Type' => 'application/json']);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertStringStartsWith('400 Client error', $response->getErrors()[0]);
        $this->assertSame('X63CC2', $response->getFailures()[0]->getReference());
        $this->assertSame('X63CC2', $response->getResponse()['consignment_id']);
        $this->assertSame('00794210309523272387', $response->getResponse()['labels'][0]['tracking_reference']);
    }

    public function testRejectedLabelRequestsReportNzPostsDetailsWithoutCheckingTheStatus(): void
    {
        $this->transport->queueFixture('new-zealand-post/label-error.json', 400, ['Content-Type' => 'application/json']);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertSame('For domestic parcels , the field /delivery_address/street must have a value.', $response->getErrors()[0]);
        $this->assertSame(0, $this->carrier->waits);
        $this->assertCount(2, $this->transport->requests());
    }

    public function testLabelsNeedASiteCode(): void
    {
        $this->carrier->setSiteCode('');

        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('The siteCode parameter is required');

        $this->carrier->getLabels($this->shipment(), $this->rate());
    }

    public function testAMissingSiteCodeIsAConfigurationFailureWithoutARequest(): void
    {
        $this->carrier->setSiteCode(null);

        $response = $this->shipment()->getLabels($this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }


    // Helpers
    // =========================================================================

    private function ratesByCode(array $rates): array
    {
        $byCode = [];

        foreach ($rates as $rate) {
            $byCode[$rate->getServiceCode()] = $rate;
        }

        return $byCode;
    }

    private function rate(): Rate
    {
        return new Rate([
            'carrier' => $this->carrier,
            'serviceCode' => 'CPOLP',
        ]);
    }

    private function shipment(?array $packages = null, string $toCountryCode = 'NZ'): Shipment
    {
        $packages ??= [['weight' => '2', 'length' => '20', 'width' => '10', 'height' => '5']];

        $to = $toCountryCode === 'NZ'
            ? ['street1' => '100 Cathedral Square', 'city' => 'Christchurch', 'postalCode' => '8011', 'countryCode' => 'NZ']
            : ['street1' => '1 Martin Place', 'city' => 'Sydney', 'stateProvince' => 'NSW', 'postalCode' => '2000', 'countryCode' => $toCountryCode];

        return new Shipment([
            'from' => new Address(['firstName' => 'Sam', 'lastName' => 'Sender', 'street1' => '1 Queen Street', 'city' => 'Auckland', 'postalCode' => '1010', 'countryCode' => 'NZ']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer'] + $to),
            'packages' => array_map(fn(array $package) => new Package($package + ['weightUnit' => 'kg', 'dimensionUnit' => 'cm']), $packages),
        ]);
    }
}
