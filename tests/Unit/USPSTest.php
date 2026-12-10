<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\USPS;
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
        $this->assertSame('DVXR0XXXXC04080', $labels[0]->getLabelId());
        $this->assertSame('JVBERi0xLjQK', $labels[0]->getLabelData());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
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

    private function queueToken(): void
    {
        $this->transport->queueJson(['access_token' => 'test-token', 'token_type' => 'Bearer', 'expires_in' => 28799]);
    }

    private function rate(USPS $carrier): Rate
    {
        return new Rate(['carrier' => $carrier, 'serviceCode' => 'USPS_GROUND_ADVANTAGE__SP']);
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
