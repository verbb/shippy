<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\USPS;
use verbb\shippy\events\LabelEvent;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class USPSTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testPaymentAuthorizationErrorIsReportedWithoutRequestingALabel(): void
    {
        // Tokens are cached per client ID, so each test uses its own
        $carrier = $this->carrier('usps-payment-error');

        $this->queueToken();

        // Payments v3 `ErrorMessage` shape
        $this->transport->queueJson([
            'apiVersion' => '/payments/v3',
            'error' => [
                'code' => '400',
                'message' => 'Invalid CRID.',
                'errors' => [['status' => '400', 'code' => '400', 'title' => 'Invalid CRID.', 'detail' => 'The CRID is not valid.']],
            ],
        ], 400);

        // Only reached if the label request is still sent
        $this->transport->queueJson(['error' => ['code' => '401', 'message' => 'Unauthorized']], 401);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier));

        $this->assertSame([], $response->getLabels());

        $failures = $response->getFailures();
        $this->assertCount(1, $failures);
        $this->assertSame(Failure::CATEGORY_HTTP, $failures[0]->getCategory());
        $this->assertSame(Failure::OPERATION_LABELS, $failures[0]->getOperation());
        $this->assertSame(400, $failures[0]->getStatusCode());
        $this->assertStringContainsString('payments/v3/payment-authorization', $failures[0]->getMessage());
        $this->assertSame([(string)$failures[0]], $response->getErrors());

        $this->assertCount(2, $this->transport->requests());
        $this->assertStringEndsWith('payments/v3/payment-authorization', (string)$this->transport->lastRequest()->getUri());
    }

    public function testLabelRequestErrorIsReportedWithoutALabel(): void
    {
        $carrier = $this->carrier('usps-label-error');

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);

        // Labels v3 `ErrorMessage` shape
        $this->transport->queueJson([
            'apiVersion' => '/labels/v3',
            'error' => [
                'code' => '400',
                'message' => 'Invalid ZIP Code.',
                'errors' => [['status' => '400', 'code' => '400', 'title' => 'Invalid ZIP Code.', 'detail' => 'The ZIP Code is not valid.']],
            ],
        ], 400);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier));

        $this->assertSame([], $response->getLabels());

        $failures = $response->getFailures();
        $this->assertCount(1, $failures);
        $this->assertSame(Failure::CATEGORY_HTTP, $failures[0]->getCategory());
        $this->assertSame(400, $failures[0]->getStatusCode());
        $this->assertStringContainsString('labels/v3/label', $failures[0]->getMessage());

        $this->assertSame('payment-token', $this->transport->lastRequest()->getHeaderLine('X-Payment-Authorization-Token'));
    }

    public function testSuccessfulLabelIsReturned(): void
    {
        $carrier = $this->carrier('usps-label-success');

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);

        $boundary = 'usps-boundary';
        $body = implode("\r\n", [
            "--$boundary",
            'Content-Type: application/json',
            '',
            json_encode(['trackingNumber' => '9400100000000000000000', 'SKU' => 'DVXR0XXXXC04080', 'postage' => 5.6]),
            "--$boundary",
            'Content-Type: application/pdf',
            '',
            'JVBERi0xLjQK',
            "--$boundary--",
            '',
        ]);

        $this->transport->queue(200, $body, ['Content-Type' => "multipart/form-data; boundary=\"$boundary\""]);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier));

        $this->assertSame([], $response->getErrors());

        $labels = $response->getLabels();
        $this->assertCount(1, $labels);
        $this->assertSame('9400100000000000000000', $labels[0]->getTrackingNumber());
        // USPS's SKU names the price, not the label, so the tracking number is the label's ID
        $this->assertSame('9400100000000000000000', $labels[0]->getLabelId());
        $this->assertSame('JVBERi0xLjQK', $labels[0]->getLabelData());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
    }

    public function testLabelWithoutASkuUsesTheTrackingNumberAsItsId(): void
    {
        $carrier = $this->carrier(uniqid('usps-label-no-sku-', true));

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);

        $boundary = 'usps-boundary';
        $body = implode("\r\n", [
            "--$boundary",
            'Content-Type: application/json',
            '',
            json_encode(['trackingNumber' => '9400100000000000000009', 'postage' => 5.6]),
            "--$boundary",
            'Content-Type: application/pdf',
            '',
            'JVBERi0xLjQK',
            "--$boundary--",
            '',
        ]);

        $this->transport->queue(200, $body, ['Content-Type' => "multipart/form-data; boundary=\"$boundary\""]);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier));

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $response->getLabels());
        $this->assertSame('9400100000000000000009', $response->getLabels()[0]->getLabelId());
    }

    public function testTrackingKeepsTheErrorsOfEveryChunk(): void
    {
        $carrier = $this->carrier(uniqid('usps-tracking-', true));
        $trackingNumbers = array_map(fn($index) => sprintf('9400100000000000%06d', $index), range(1, 36));

        $this->queueToken();

        // Tracking 3.2 takes 35 numbers per request, so 36 need two requests
        $this->transport->queueJson(['error' => ['code' => '500', 'message' => 'Internal Server Error']], 500);
        $this->transport->queueJson([['trackingNumber' => $trackingNumbers[35], 'statusCategory' => 'Delivered', 'trackingEvents' => []]], 207);

        $response = $carrier->getTrackingStatus($trackingNumbers);

        $this->assertCount(3, $this->transport->requests());
        $this->assertCount(1, $response->getErrors());
        $this->assertStringStartsWith('500 ', $response->getErrors()[0]);
        $this->assertSame(implode(', ', array_slice($trackingNumbers, 0, 35)), $response->getFailures()[0]->getReference());
    }

    public function testSandboxModeUsesTheTestEnvironmentForRatesAndLabels(): void
    {
        $carrier = $this->carrier(uniqid('usps-tem-', true));

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => []]);
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);
        $this->transport->queueJson(['error' => ['code' => '400', 'message' => 'Invalid ZIP Code.']], 400);

        $carrier->getRates($this->shipment());
        $carrier->getLabels($this->shipment(), $this->rate($carrier));

        $this->assertSame([
            'https://apis-tem.usps.com/oauth2/v3/token',
            'https://apis-tem.usps.com/prices/v3/base-rates-list/search',
            'https://apis-tem.usps.com/payments/v3/payment-authorization',
            'https://apis-tem.usps.com/labels/v3/label',
        ], $this->requestedUrls());
    }

    public function testSandboxModeUsesTheTestEnvironmentForInternationalRates(): void
    {
        $carrier = $this->carrier(uniqid('usps-tem-intl-', true));

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => []]);

        $carrier->getRates($this->shipment('CA'));

        $this->assertSame([
            'https://apis-tem.usps.com/oauth2/v3/token',
            'https://apis-tem.usps.com/international-prices/v3/base-rates-list/search',
        ], $this->requestedUrls());
    }

    public function testProductionModeUsesTheProductionEnvironment(): void
    {
        $carrier = $this->carrier(uniqid('usps-production-', true), ['isProduction' => true]);

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => []]);
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);
        $this->transport->queueJson(['error' => ['code' => '400', 'message' => 'Invalid ZIP Code.']], 400);
        $this->transport->queueJson([['trackingNumber' => '9400100000000000000001', 'statusCategory' => 'Delivered']]);

        $carrier->getRates($this->shipment());
        $carrier->getLabels($this->shipment(), $this->rate($carrier));
        $carrier->getTrackingStatus(['9400100000000000000001']);

        $this->assertSame([
            'https://apis.usps.com/oauth2/v3/token',
            'https://apis.usps.com/prices/v3/base-rates-list/search',
            'https://apis.usps.com/payments/v3/payment-authorization',
            'https://apis.usps.com/labels/v3/label',
            'https://apis.usps.com/tracking/v3r2/tracking',
        ], $this->requestedUrls());
    }

    public function testLegacyApiUsesItsHostInProductionAndTheTestEnvironmentInSandbox(): void
    {
        $production = $this->carrier(uniqid('usps-legacy-production-', true), ['isProduction' => true, 'useLegacyApi' => true]);
        $sandbox = $this->carrier(uniqid('usps-legacy-sandbox-', true), ['useLegacyApi' => true]);

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => []]);
        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => []]);

        $production->getRates($this->shipment());
        $sandbox->getRates($this->shipment());

        $this->assertSame([
            'https://api.usps.com/oauth2/v3/token',
            'https://api.usps.com/prices/v3/base-rates-list/search',
            'https://apis-tem.usps.com/oauth2/v3/token',
            'https://apis-tem.usps.com/prices/v3/base-rates-list/search',
        ], $this->requestedUrls());
    }

    public function testSandboxModeTracksOnProductionBecauseTrackingHasNoTestEnvironment(): void
    {
        $carrier = $this->carrier(uniqid('usps-tem-tracking-', true));

        $this->queueToken();
        $this->transport->queueJson([['trackingNumber' => '9400100000000000000001', 'statusCategory' => 'Delivered']]);
        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => []]);

        $carrier->getTrackingStatus(['9400100000000000000001']);
        $carrier->getRates($this->shipment());

        $this->assertSame([
            'https://apis.usps.com/oauth2/v3/token',
            'https://apis.usps.com/tracking/v3r2/tracking',
            'https://apis-tem.usps.com/oauth2/v3/token',
            'https://apis-tem.usps.com/prices/v3/base-rates-list/search',
        ], $this->requestedUrls());
    }

    public function testLabelPackageKeepsDecimalWeightAndDimensions(): void
    {
        $carrier = $this->carrier(uniqid('usps-label-weight-', true));
        $shipment = $this->shipment();
        $shipment->setPackages([new Package([
            'length' => '6.5', 'width' => '11.25', 'height' => '2.4', 'weight' => '0.4',
            'dimensionUnit' => 'in', 'weightUnit' => 'lb',
        ])]);

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);
        $this->transport->queueJson(['error' => ['code' => '400', 'message' => 'Invalid ZIP Code.']], 400);

        $carrier->getLabels($shipment, $this->rate($carrier));

        $package = $this->lastJson()['packageDescription'];
        $this->assertSame(0.4, $package['weight']);

        // USPS takes the longest side as the length and the next longest as the width
        $this->assertSame(11.25, $package['length']);
        $this->assertSame(6.5, $package['width']);
        $this->assertSame(2.4, $package['height']);
    }

    public function testRateRequestSendsTheLongestSideAsTheLength(): void
    {
        $carrier = $this->carrier(uniqid('usps-rate-dimensions-', true));
        $shipment = $this->shipment();
        $shipment->setPackages([new Package([
            'length' => '4', 'width' => '18', 'height' => '9', 'weight' => '2',
            'dimensionUnit' => 'in', 'weightUnit' => 'lb',
        ])]);

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => []]);

        $carrier->getRates($shipment);

        $payload = $this->lastJson();
        $this->assertEquals([18, 9, 4], [$payload['length'], $payload['width'], $payload['height']]);
    }

    public function testRatesReturnOneRatePerServiceCodePreferringTheStandardEntry(): void
    {
        $carrier = $this->carrier(uniqid('usps-rates-', true));

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => [
            $this->rateOption('USPS_GROUND_ADVANTAGE', 'SP', 5.10, 'DESTINATION_DELIVERY_UNIT', 'USPS Ground Advantage Machinable DDU Single-piece'),
            $this->rateOption('USPS_GROUND_ADVANTAGE', 'SP', 7.45, 'NONE', 'USPS Ground Advantage Machinable Single-piece'),
            $this->rateOption('USPS_GROUND_ADVANTAGE', 'SP', 7.95, 'NONE', 'USPS Ground Advantage Nonstandard Single-piece', 'NONSTANDARD'),
            $this->rateOption('PRIORITY_MAIL', 'O1', 30.20, 'DESTINATION_SECTIONAL_CENTER_FACILITY', 'PMOD DSCF Full Tray Box'),
            $this->rateOption('PRIORITY_MAIL', 'O1', 28.10, 'DESTINATION_SECTIONAL_CENTER_FACILITY', 'PMOD DSCF Full Tray Box'),
        ]]);

        $response = $carrier->getRates($this->shipment());

        $rates = [];

        foreach ($response->getRates() as $rate) {
            $rates[$rate->getServiceCode()] = [$rate->getRate(), $rate->getServiceName()];
        }

        $this->assertSame([
            'USPS_GROUND_ADVANTAGE__SP' => ['7.45', 'USPS Ground Advantage Machinable Single-piece'],
            // A service only offered with destination entry keeps its cheapest rate
            'PRIORITY_MAIL__O1' => ['28.1', 'PMOD DSCF Full Tray Box'],
        ], $rates);
    }

    public function testRatesQuoteTheTotalIncludingFees(): void
    {
        $carrier = $this->carrier(uniqid('usps-rates-fees-', true));

        // From a TEM response for a parcel over 2 cubic feet: USPS adds a nonstandard volume fee to the postage
        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => [[
            'rates' => [[
                'mailClass' => 'PRIORITY_MAIL',
                'priceType' => 'COMMERCIAL',
                'rateIndicator' => 'SP',
                'processingCategory' => 'NONSTANDARD',
                'destinationEntryFacilityType' => 'NONE',
                'description' => 'Priority Mail Nonstandard Single-piece',
                'fees' => [['name' => 'Nonstandard Volume > 2 cu ft', 'SKU' => 'D813XXNXXXX0000', 'price' => 35]],
                'SKU' => 'DPXX0XXXXC08400',
                'price' => 164.36,
                'weight' => 39.68,
            ]],
            'totalBasePrice' => 199.36,
        ]]]);

        $rates = $carrier->getRates($this->shipment())->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('199.36', $rates[0]->getRate());
    }

    public function testRatesQuoteTheTotalIncludingPoundPostage(): void
    {
        $carrier = $this->carrier(uniqid('usps-rates-pound-', true));

        // From a TEM response for 4.41 lb of Heavy Printed Matter: a piece price, and a pound price of 0.272 per pound
        $rate = fn(float $price, string $sku) => [
            'mailClass' => 'MARKETING_MAIL_PARCELS',
            'priceType' => 'COMMERCIAL',
            'rateIndicator' => 'PR',
            'processingCategory' => 'MACHINABLE',
            'destinationEntryFacilityType' => 'NONE',
            'description' => 'USPS Marketing Mail Heavy Printed Matter Commercial Machinable Presorted',
            'fees' => null,
            'SKU' => $sku,
            'price' => $price,
            'weight' => 4.41,
        ];

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => [[
            'rates' => [$rate(2.393, 'DSPP0XXN1C00150'), $rate(0.272, 'DSPP0XXN1D00150')],
            'totalBasePrice' => 3.59,
        ]]]);

        $rates = $carrier->getRates($this->shipment())->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('MARKETING_MAIL_PARCELS__PR', $rates[0]->getServiceCode());
        $this->assertSame('3.59', $rates[0]->getRate());
    }

    public function testRatesWithoutATotalAddTheFeesToThePostage(): void
    {
        $carrier = $this->carrier(uniqid('usps-rates-no-total-', true));

        $withFee = $this->rateOption('PRIORITY_MAIL', 'SP', 164.36, 'NONE', 'Priority Mail Nonstandard Single-piece', 'NONSTANDARD');
        $withFee['rates'][0]['fees'] = [['name' => 'Nonstandard Volume > 2 cu ft', 'price' => 35]];
        unset($withFee['totalBasePrice']);

        $withoutFees = $this->rateOption('USPS_GROUND_ADVANTAGE', 'SP', 7.45, 'NONE', 'USPS Ground Advantage Machinable Single-piece');
        $withoutFees['rates'][0]['fees'] = null;
        unset($withoutFees['totalBasePrice']);

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => [$withFee, $withoutFees]]);

        $rates = [];

        foreach ($carrier->getRates($this->shipment())->getRates() as $rate) {
            $rates[$rate->getServiceCode()] = $rate->getRate();
        }

        $this->assertSame(['PRIORITY_MAIL__SP' => '199.36', 'USPS_GROUND_ADVANTAGE__SP' => '7.45'], $rates);
    }

    public function testRatesChooseEachServicesOptionByItsTotal(): void
    {
        $carrier = $this->carrier(uniqid('usps-rates-choose-total-', true));

        // The machinable option has the lower postage, but a fee makes it dearer than the nonstandard one
        $machinable = $this->rateOption('USPS_GROUND_ADVANTAGE', 'SP', 7.45, 'NONE', 'USPS Ground Advantage Machinable Single-piece');
        $machinable['rates'][0]['fees'] = [['name' => 'Nonstandard Length > 22 in', 'price' => 4.0]];
        $machinable['totalBasePrice'] = 11.45;

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => [
            $machinable,
            $this->rateOption('USPS_GROUND_ADVANTAGE', 'SP', 7.95, 'NONE', 'USPS Ground Advantage Nonstandard Single-piece', 'NONSTANDARD'),
        ]]);

        $rates = $carrier->getRates($this->shipment())->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('7.95', $rates[0]->getRate());
        $this->assertSame('USPS Ground Advantage Nonstandard Single-piece', $rates[0]->getServiceName());
    }

    public function testRatesQuoteEachPackageAndAddThePrices(): void
    {
        foreach (['US' => 'prices/v3/', 'CA' => 'international-prices/v3/'] as $countryCode => $endpoint) {
            $this->transport = new FakeTransport();
            $carrier = $this->carrier(uniqid('usps-rates-packages-', true));

            $shipment = $this->shipment($countryCode);
            $shipment->setPackages([$this->package('12', '2'), $this->package('28', '15')]);

            $this->queueToken();
            $this->transport->queueJson(['rateOptions' => [
                $this->rateOption('PRIORITY_MAIL', 'SP', 10.10, 'NONE', 'Priority Mail Machinable Single-piece'),
            ]]);
            $this->transport->queueJson(['rateOptions' => [
                // The second package uses its own cheapest option
                $this->rateOption('PRIORITY_MAIL', 'SP', 44.20, 'NONE', 'Priority Mail Dimensional Nonstandard', 'NONSTANDARD'),
                $this->rateOption('PRIORITY_MAIL', 'SP', 40.20, 'NONE', 'Priority Mail Nonstandard Single-piece', 'NONSTANDARD'),
            ]]);

            $rates = $carrier->getRates($shipment)->getRates();

            $requests = array_slice($this->transport->requests(), 1);
            $this->assertCount(2, $requests);

            $sent = [];

            foreach ($requests as $request) {
                $this->assertStringContainsString("usps.com/$endpoint", (string)$request->getUri());

                $payload = json_decode((string)$request->getBody(), true);
                $sent[] = [$payload['length'], $payload['width'], $payload['height'], $payload['weight']];
            }

            $this->assertEquals([[12, 10, 8, 2], [28, 10, 8, 15]], $sent);

            $this->assertCount(1, $rates);
            $this->assertSame('PRIORITY_MAIL__SP', $rates[0]->getServiceCode());
            $this->assertSame('Priority Mail Machinable Single-piece', $rates[0]->getServiceName());
            $this->assertSame('50.3', $rates[0]->getRate());
        }
    }

    public function testRatesForIdenticalPackagesShareARequest(): void
    {
        $carrier = $this->carrier(uniqid('usps-rates-identical-', true));

        $shipment = $this->shipment();
        $shipment->setPackages([$this->package('12', '2'), $this->package('28', '15'), $this->package('12', '2')]);

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => [$this->rateOption('PRIORITY_MAIL', 'SP', 10.10, 'NONE', 'Priority Mail')]]);
        $this->transport->queueJson(['rateOptions' => [$this->rateOption('PRIORITY_MAIL', 'SP', 40.20, 'NONE', 'Priority Mail')]]);

        $rates = $carrier->getRates($shipment)->getRates();

        $this->assertCount(3, $this->transport->requests());
        $this->assertCount(1, $rates);
        $this->assertSame('60.4', $rates[0]->getRate());
    }

    public function testRatesLeaveOutAServiceThatCantCarryEveryPackage(): void
    {
        $carrier = $this->carrier(uniqid('usps-rates-missing-service-', true));

        $shipment = $this->shipment();
        $shipment->setPackages([$this->package('12', '2'), $this->package('28', '15')]);

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => [
            $this->rateOption('PRIORITY_MAIL', 'FB', 18.10, 'NONE', 'Priority Mail Medium Flat Rate Box'),
            $this->rateOption('PRIORITY_MAIL', 'SP', 10.10, 'NONE', 'Priority Mail'),
        ]]);
        $this->transport->queueJson(['rateOptions' => [
            $this->rateOption('PRIORITY_MAIL', 'SP', 40.20, 'NONE', 'Priority Mail'),
            $this->rateOption('PARCEL_SELECT', 'SP', 30.20, 'NONE', 'Parcel Select'),
        ]]);

        $rates = $carrier->getRates($shipment)->getRates();

        $this->assertSame(['PRIORITY_MAIL__SP'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
    }

    public function testRatesLeaveOutAServiceWithoutAPriceForEveryPackage(): void
    {
        foreach ([[10.10, 0], [0, 10.10]] as $prices) {
            $this->transport = new FakeTransport();
            $carrier = $this->carrier(uniqid('usps-rates-no-price-', true));

            $shipment = $this->shipment();
            $shipment->setPackages([$this->package('12', '2'), $this->package('28', '15')]);

            $this->queueToken();

            foreach ($prices as $price) {
                $this->transport->queueJson(['rateOptions' => [$this->rateOption('PRIORITY_MAIL', 'SP', $price, 'NONE', 'Priority Mail')]]);
            }

            $this->assertSame([], $carrier->getRates($shipment)->getRates());
        }
    }

    public function testRatesReportAPackageThatFailsWithoutQuotingTheOthers(): void
    {
        foreach ([0, 1] as $failing) {
            $this->transport = new FakeTransport();
            $carrier = $this->carrier(uniqid('usps-rates-package-error-', true));

            $shipment = $this->shipment();
            $shipment->setPackages([$this->package('12', '2'), $this->package('28', '15')]);

            $this->queueToken();

            foreach ([0, 1] as $index) {
                if ($index === $failing) {
                    $this->transport->queueJson(['error' => ['code' => '400', 'message' => 'Weight is too high.']], 400);
                } else {
                    $this->transport->queueJson(['rateOptions' => [$this->rateOption('PRIORITY_MAIL', 'SP', 10.10, 'NONE', 'Priority Mail')]]);
                }
            }

            $response = $carrier->getRates($shipment);

            $this->assertSame([], $response->getRates());
            $this->assertCount(1, $response->getErrors());
            $this->assertCount(1, $response->getFailures());
            $this->assertSame(Failure::OPERATION_RATES, $response->getFailures()[0]->getOperation());
        }
    }

    public function testLabelUsesTheProcessingCategoryAndEntryFacilityOfTheQuotedRate(): void
    {
        $carrier = $this->carrier(uniqid('usps-label-rate-', true));
        $rate = new Rate([
            'carrier' => $carrier,
            'serviceCode' => 'USPS_GROUND_ADVANTAGE__SP',
            'response' => $this->rateOption('USPS_GROUND_ADVANTAGE', 'SP', 7.95, 'NONE', 'USPS Ground Advantage Nonstandard Single-piece', 'NONSTANDARD'),
        ]);

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);
        $this->transport->queueJson(['error' => ['code' => '400', 'message' => 'Invalid ZIP Code.']], 400);

        $carrier->getLabels($this->shipment(), $rate);

        $package = $this->lastJson()['packageDescription'];
        $this->assertSame('NONSTANDARD', $package['processingCategory']);
        $this->assertSame('NONE', $package['destinationEntryFacilityType']);
    }

    public function testLabelSendsTheCompanyAsTheFirm(): void
    {
        $carrier = $this->carrier(uniqid('usps-label-firm-', true));
        $shipment = $this->shipment();
        $shipment->getTo()->setCompanyName('Acme Widgets');

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);
        $this->transport->queueJson(['error' => ['code' => '400', 'message' => 'Invalid ZIP Code.']], 400);

        $carrier->getLabels($shipment, $this->rate($carrier));

        $payload = $this->lastJson();
        $this->assertSame('Acme Widgets', $payload['toAddress']['firm']);
        $this->assertArrayNotHasKey('firm', $payload['fromAddress']);
    }

    public function testLabelTrimsLongNames(): void
    {
        $carrier = $this->carrier(uniqid('usps-label-names-', true));
        $shipment = $this->shipment();

        // Cut at 50 characters, which is after the space before "de"
        $shipment->getTo()->setFirstName('José María Francisco Xavier Antonio de la Trinité de Borja');
        $shipment->getTo()->setLastName(str_repeat('é', 60));

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);
        $this->transport->queueJson(['error' => ['code' => '400', 'message' => 'Invalid ZIP Code.']], 400);

        $carrier->getLabels($shipment, $this->rate($carrier));

        $payload = $this->lastJson();
        $this->assertSame('José María Francisco Xavier Antonio de la Trinité', $payload['toAddress']['firstName']);
        $this->assertSame(str_repeat('é', 50), $payload['toAddress']['lastName']);
        $this->assertSame('Store', $payload['fromAddress']['firstName']);
    }

    public function testInternationalLabelSendsTheInternationalLabelShape(): void
    {
        $carrier = $this->carrier(uniqid('usps-label-international-', true));
        $rate = new Rate(['carrier' => $carrier, 'serviceCode' => 'PRIORITY_MAIL_INTERNATIONAL__SP']);
        $this->addCustomsFormInEvent($carrier);

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);
        $this->transport->queueJson(['error' => ['code' => '400', 'message' => 'Invalid postal code.']], 400);

        $carrier->getLabels($this->shipment('CA'), $rate);

        $this->assertSame('https://apis-tem.usps.com/international-labels/v3/international-label', (string)$this->transport->lastRequest()->getUri());

        $payload = $this->lastJson();

        // International labels take the destination as an international address, with the country
        $this->assertSame([
            'firstName' => 'Jane',
            'lastName' => 'Customer',
            'streetAddress' => '111 Wellington St',
            'secondaryAddress' => '',
            'city' => 'Ottawa',
            'province' => 'ON',
            'postalCode' => 'K1A0A9',
            'country' => 'Canada',
            'countryISOAlpha2Code' => 'CA',
        ], $payload['toAddress']);

        // The origin is still a US address
        $this->assertSame('DC', $payload['fromAddress']['state']);
        $this->assertSame('20260', $payload['fromAddress']['ZIPCode']);

        // International labels don't take the domestic image options
        $this->assertSame(['imageType' => 'PDF', 'labelType' => '4X6LABEL', 'suppressPostage' => false], $payload['imageInfo']);
        $this->assertSame('PRIORITY_MAIL_INTERNATIONAL', $payload['packageDescription']['mailClass']);
    }

    public function testInternationalLabelWithoutACustomsFormIsAConfigurationFailure(): void
    {
        $carrier = $this->carrier(uniqid('usps-label-no-customs-', true));
        $rate = new Rate(['carrier' => $carrier, 'serviceCode' => 'PRIORITY_MAIL_INTERNATIONAL__SP']);

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);

        $response = $carrier->getLabels($this->shipment('CA'), $rate);

        // USPS refuses international labels without a customs form, so the label request isn't sent
        $this->assertSame(['https://apis-tem.usps.com/oauth2/v3/token', 'https://apis-tem.usps.com/payments/v3/payment-authorization'], $this->requestedUrls());
        $this->assertSame([], $response->getLabels());
        $this->assertCount(1, $response->getFailures());

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $failure->getCategory());
        $this->assertSame(Failure::OPERATION_LABELS, $failure->getOperation());
        $this->assertStringContainsString('customs form', $failure->getMessage());
        $this->assertStringContainsString('beforeFetchLabels', $failure->getMessage());
        $this->assertSame([$failure->getMessage()], $response->getErrors());
    }

    public function testInternationalLabelWithACustomsFormFromTheEventIsSent(): void
    {
        $carrier = $this->carrier(uniqid('usps-label-event-customs-', true));
        $rate = new Rate(['carrier' => $carrier, 'serviceCode' => 'PRIORITY_MAIL_INTERNATIONAL__SP']);
        $this->addCustomsFormInEvent($carrier);

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);
        $this->transport->queueJson(['error' => ['code' => '400', 'message' => 'Invalid postal code.']], 400);

        $response = $carrier->getLabels($this->shipment('CA'), $rate);

        $this->assertSame('https://apis-tem.usps.com/international-labels/v3/international-label', (string)$this->transport->lastRequest()->getUri());
        $this->assertSame('MERCHANDISE', $this->lastJson()['customsForm']['customsContentType']);

        // USPS's own error is reported, not the customs form failure
        $this->assertNotSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertStringContainsString('Invalid postal code.', $response->getErrors()[0]);
    }

    public function testDomesticLabelDoesNotNeedACustomsForm(): void
    {
        $carrier = $this->carrier(uniqid('usps-label-domestic-customs-', true));

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);
        $this->transport->queueJson(['error' => ['code' => '400', 'message' => 'Invalid ZIP Code.']], 400);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier));

        $this->assertSame('https://apis-tem.usps.com/labels/v3/label', (string)$this->transport->lastRequest()->getUri());
        $this->assertArrayNotHasKey('customsForm', $this->lastJson());
        $this->assertStringContainsString('Invalid ZIP Code.', $response->getErrors()[0]);
    }

    public function testDomesticLabelKeepsTheDomesticLabelShape(): void
    {
        $carrier = $this->carrier(uniqid('usps-label-domestic-', true));

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);
        $this->transport->queueJson(['error' => ['code' => '400', 'message' => 'Invalid ZIP Code.']], 400);

        $carrier->getLabels($this->shipment(), $this->rate($carrier));

        $payload = $this->lastJson();
        $this->assertSame('20500', $payload['toAddress']['ZIPCode']);
        $this->assertSame('DC', $payload['toAddress']['state']);
        $this->assertArrayNotHasKey('country', $payload['toAddress']);
        $this->assertTrue($payload['imageInfo']['shipInfo']);
        $this->assertSame('NONE', $payload['imageInfo']['receiptOption']);
    }

    public function testInternationalLabelReadsTheInternationalTrackingNumber(): void
    {
        $carrier = $this->carrier(uniqid('usps-label-international-success-', true));
        $rate = new Rate(['carrier' => $carrier, 'serviceCode' => 'PRIORITY_MAIL_INTERNATIONAL__SP']);
        $this->addCustomsFormInEvent($carrier);

        $this->queueToken();
        $this->transport->queueJson(['paymentAuthorizationToken' => 'payment-token']);

        // International label metadata names the tracking number `internationalTrackingNumber`
        $boundary = 'usps-boundary';
        $body = implode("\r\n", [
            "--$boundary",
            'Content-Type: application/json',
            '',
            json_encode(['internationalTrackingNumber' => 'EZ000012162US', 'SKU' => 'IEXX0XXXXX', 'postage' => 64.6]),
            "--$boundary",
            'Content-Type: application/pdf',
            '',
            'JVBERi0xLjQK',
            "--$boundary--",
            '',
        ]);

        $this->transport->queue(201, $body, ['Content-Type' => "multipart/form-data; boundary=\"$boundary\""]);

        $response = $carrier->getLabels($this->shipment('CA'), $rate);

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $response->getLabels());
        $this->assertSame('EZ000012162US', $response->getLabels()[0]->getTrackingNumber());
        $this->assertSame('EZ000012162US', $response->getLabels()[0]->getLabelId());
    }

    public function testTrackingMapsStatusCategoriesAndExpectedDelivery(): void
    {
        $carrier = $this->carrier(uniqid('usps-tracking-status-', true));

        $this->queueToken();

        // From the USPS Tracking 3.2 examples, plus the other status categories
        $this->transport->queueJson([
            [
                'trackingNumber' => '9400100000000000000001',
                'status' => 'USPS in possession of item',
                'statusCategory' => 'Accepted',
                'deliveryDateExpectation' => ['expectedDeliveryDate' => '2026-12-14'],
                'trackingEvents' => [],
            ],
            ['trackingNumber' => '9400100000000000000002', 'statusCategory' => 'Out for Delivery'],
            ['trackingNumber' => '9400100000000000000003', 'statusCategory' => 'Pre-Shipment'],
            ['trackingNumber' => '9400100000000000000004', 'statusCategory' => 'Available for Pickup'],
            ['trackingNumber' => '9400100000000000000005', 'statusCategory' => 'Return to Sender'],
            ['trackingNumber' => '9400100000000000000006', 'statusCategory' => 'Delivered'],
            ['trackingNumber' => '9400100000000000000007', 'statusCategory' => 'In Transit'],
        ]);

        $response = $carrier->getTrackingStatus(array_map(fn($index) => '940010000000000000000' . $index, range(1, 7)));
        $tracking = $response->getTracking();

        $this->assertSame([
            Tracking::STATUS_IN_TRANSIT,
            Tracking::STATUS_OUT_FOR_DELIVERY,
            Tracking::STATUS_PRE_TRANSIT,
            Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            Tracking::STATUS_RETURN_TO_SENDER,
            Tracking::STATUS_DELIVERED,
            Tracking::STATUS_IN_TRANSIT,
        ], array_map(fn(Tracking $item) => $item->getStatus(), $tracking));

        $this->assertSame('2026-12-14', $tracking[0]->getEstimatedDelivery()?->format('Y-m-d'));
    }

    public function testTrackingReadsASingleTrackingObject(): void
    {
        $carrier = $this->carrier(uniqid('usps-tracking-single-', true));

        $this->queueToken();
        $this->transport->queueJson(['trackingNumber' => '9400100000000000000001', 'statusCategory' => 'Delivered', 'trackingEvents' => []]);

        $response = $carrier->getTrackingStatus(['9400100000000000000001']);

        $this->assertCount(1, $response->getTracking());
        $this->assertSame('9400100000000000000001', $response->getTracking()[0]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $response->getTracking()[0]->getStatus());
    }

    public function testLegacyTrackingReportsAFailedNumberWithItsNumberAndStatus(): void
    {
        $carrier = $this->carrier(uniqid('usps-legacy-tracking-', true), ['useLegacyApi' => true]);

        $this->queueToken();
        $this->transport->queueJson(['error' => ['code' => '404', 'message' => 'Not found']], 404);
        $this->transport->queueJson(['trackingNumber' => '9400100000000000000002', 'statusCategory' => 'Delivered', 'trackingEvents' => []]);

        $response = $carrier->getTrackingStatus(['9400100000000000000001', '9400100000000000000002']);
        $tracking = $response->getTracking();

        $this->assertCount(2, $tracking);
        $this->assertSame('9400100000000000000001', $tracking[0]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[0]->getStatus());
        $this->assertNotEmpty($tracking[0]->getErrors());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[1]->getStatus());
    }

    public function testTrackingFallbackKeepsTheTracking32ErrorWhenTracking30AlsoFails(): void
    {
        $carrier = $this->carrier(uniqid('usps-tracking-fallback-', true), ['isProduction' => true]);

        $this->queueToken();
        $this->transport->queueJson(['error' => ['code' => '403', 'message' => 'Not authorized for this Mailer ID.']], 403);
        $this->transport->queueJson(['error' => ['code' => '401', 'message' => 'Access to Tracking 3.0 is closed.']], 401);

        $response = $carrier->getTrackingStatus(['9400100000000000000001']);
        $errors = implode("\n", $response->getErrors());

        $this->assertStringContainsString('tracking/v3r2/tracking', $errors);
        $this->assertStringContainsString('tracking/v3/tracking/9400100000000000000001', $errors);
        $this->assertCount(1, $response->getTracking());
    }

    public function testTrackingFallbackDropsTheTracking32ErrorWhenTracking30Succeeds(): void
    {
        $carrier = $this->carrier(uniqid('usps-tracking-fallback-ok-', true), ['isProduction' => true]);

        $this->queueToken();
        $this->transport->queueJson(['error' => ['code' => '403', 'message' => 'Not enabled for Tracking 3.2.']], 403);
        $this->transport->queueJson(['trackingNumber' => '9400100000000000000001', 'statusCategory' => 'Delivered', 'trackingEvents' => []]);

        $response = $carrier->getTrackingStatus(['9400100000000000000001']);

        $this->assertSame([], $response->getErrors());
        $this->assertSame(Tracking::STATUS_DELIVERED, $response->getTracking()[0]->getStatus());
    }

    public function testTrackingFallbackKeepsResultsFromEarlierChunks(): void
    {
        $carrier = $this->carrier(uniqid('usps-tracking-fallback-chunks-', true), ['isProduction' => true]);
        $trackingNumbers = array_map(fn($index) => sprintf('9400100000000000%06d', $index), range(1, 36));

        $this->queueToken();
        $this->transport->queueJson(array_map(fn($number) => ['trackingNumber' => $number, 'statusCategory' => 'Delivered'], array_slice($trackingNumbers, 0, 35)), 200);
        $this->transport->queueJson(['error' => ['code' => '403', 'message' => 'Not authorized for this Mailer ID.']], 403);
        $this->transport->queueJson(['trackingNumber' => $trackingNumbers[35], 'statusCategory' => 'Delivered', 'trackingEvents' => []]);

        $response = $carrier->getTrackingStatus($trackingNumbers);

        // Only the number from the failed chunk is looked up again
        $this->assertCount(4, $this->transport->requests());
        $this->assertCount(36, $response->getTracking());
        $this->assertSame([], $response->getErrors());
    }

    public function testServiceCodesMatchTheMailClassesUSPSReturns(): void
    {
        $serviceCodes = USPS::getServiceCodes()['US'];

        // Returned by the Domestic Prices API in December 2026
        foreach (['MEDIA_MAIL__SP', 'LIBRARY_MAIL__SP', 'PRIORITY_MAIL__P6', 'MARKETING_MAIL_PARCELS__PR', 'MARKETING_MAIL_PARCELS__NP', 'MARKETING_MAIL_PARCELS__PN', 'MARKETING_MAIL_PARCELS__NN', 'MARKETING_MAIL_PARCELS__3D'] as $serviceCode) {
            $this->assertArrayHasKey($serviceCode, $serviceCodes);
        }

        // `SA` and `USPS_MARKETING_MAIL` aren't USPS mail classes, so these never matched a rate
        foreach (array_keys($serviceCodes) as $serviceCode) {
            $this->assertStringStartsNotWith('SA__', $serviceCode);
            $this->assertStringStartsNotWith('USPS_MARKETING_MAIL__', $serviceCode);
        }
    }

    private function carrier(string $clientId, array $config = []): USPS
    {
        return new USPS(array_merge([
            'clientId' => $clientId,
            'clientSecret' => 'test-secret',
            'accountNumber' => '1000000000',
            'customerRegistrationId' => '12345678',
            'mailerId' => '900000000',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function requestedUrls(): array
    {
        return array_map(fn($request) => (string)$request->getUri()->withQuery(''), $this->transport->requests());
    }

    private function lastJson(): array
    {
        return json_decode((string)$this->transport->lastRequest()->getBody(), true);
    }

    private function rateOption(string $mailClass, string $rateIndicator, float $price, string $entryFacility, string $description, string $processingCategory = 'MACHINABLE'): array
    {
        return [
            'totalBasePrice' => $price,
            'rates' => [[
                'mailClass' => $mailClass,
                'priceType' => 'COMMERCIAL',
                'rateIndicator' => $rateIndicator,
                'processingCategory' => $processingCategory,
                'destinationEntryFacilityType' => $entryFacility,
                'description' => $description,
                'price' => $price,
                'fees' => [],
            ]],
        ];
    }

    private function queueToken(): void
    {
        $this->transport->queueJson(['access_token' => 'test-token', 'token_type' => 'Bearer', 'expires_in' => 28799]);
    }

    private function addCustomsFormInEvent(USPS $carrier): void
    {
        $carrier->on(USPS::EVENT_BEFORE_FETCH_LABELS, function(LabelEvent $event) {
            $payload = $event->getRequest()->getPayload();
            $payload['json']['customsForm'] = [
                'customsContentType' => 'MERCHANDISE',
                'AESITN' => 'NO EEI 30.37(a)',
                'contents' => [
                    ['itemDescription' => 'Cotton T-shirt', 'itemQuantity' => 1, 'itemTotalValue' => 25, 'itemTotalWeight' => 2, 'countryofOrigin' => 'US'],
                ],
            ];

            $event->getRequest()->setPayload($payload);
        });
    }

    private function rate(USPS $carrier): Rate
    {
        return new Rate(['carrier' => $carrier, 'serviceCode' => 'USPS_GROUND_ADVANTAGE__SP']);
    }

    private function package(string $length, string $weight): Package
    {
        return new Package([
            'length' => $length, 'width' => '10', 'height' => '8', 'weight' => $weight,
            'dimensionUnit' => 'in', 'weightUnit' => 'lb',
        ]);
    }

    private function shipment(string $countryCode = 'US'): Shipment
    {
        $to = $countryCode === 'US'
            ? new Address(['firstName' => 'Jane', 'lastName' => 'Customer', 'street1' => '1600 Pennsylvania Ave NW', 'city' => 'Washington', 'stateProvince' => 'DC', 'postalCode' => '20500', 'countryCode' => 'US'])
            : new Address(['firstName' => 'Jane', 'lastName' => 'Customer', 'street1' => '111 Wellington St', 'city' => 'Ottawa', 'stateProvince' => 'ON', 'postalCode' => 'K1A 0A9', 'countryCode' => $countryCode]);

        $shipment = new Shipment([
            'from' => new Address(['firstName' => 'Store', 'lastName' => 'Owner', 'street1' => '475 L Enfant Plz SW', 'city' => 'Washington', 'stateProvince' => 'DC', 'postalCode' => '20260', 'countryCode' => 'US']),
            'to' => $to,
        ]);

        $shipment->addPackage(new Package([
            'length' => '10', 'width' => '8', 'height' => '4', 'weight' => '2',
            'dimensionUnit' => 'in', 'weightUnit' => 'lb',
        ]));

        return $shipment;
    }
}
