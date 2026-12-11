<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\RoyalMail;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * Royal Mail requests and the Royal Mail fixtures, checked against Royal Mail's published specs: the Click & Drop API
 * (`royal-mail/click-and-drop.json`, version 1.0.0) and the Tracking API v2 (`royal-mail/tracking-v2.json`, version
 * 1.0.38). Both are Swagger 2.0 documents, converted to OpenAPI 3.0.
 *
 * Neither spec has whole response examples, so the fixtures in `tests/fixtures/royal-mail/` are built from each
 * schema's property examples and checked against the schemas here.
 */
class RoyalMailSpecTest extends TestCase
{
    use SpecAssertions;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testFixturesMatchTheSpecs(): void
    {
        $clickAndDrop = $this->clickAndDrop();
        $tracking = $this->tracking();

        $fixtures = [
            [$clickAndDrop, 'post', '/orders', 200, 'orders-created.json'],
            [$clickAndDrop, 'post', '/orders', 200, 'orders-failed.json'],
            [$clickAndDrop, 'post', '/orders', 200, 'orders-label-error.json'],
            [$clickAndDrop, 'post', '/orders', 400, 'orders-bad-request.json'],
            [$tracking, 'get', '/{mailPieceId}/events', 200, 'tracking-events.json'],
            [$tracking, 'get', '/{mailPieceId}/events', 400, 'tracking-bad-request.json'],
            [$tracking, 'get', '/{mailPieceId}/events', 401, 'tracking-unauthorized.json'],
        ];

        foreach ($fixtures as [$spec, $method, $path, $status, $fixture]) {
            $this->assertResponseMatchesSpec($spec, $method, $path, $status, $this->fixture($fixture));
        }

        // The spec gives a not found response the same shape as a bad request
        $this->assertResponseMatchesSpec($tracking, 'get', '/{mailPieceId}/events', 400, $this->fixture('tracking-not-found.json'));
    }

    public function testLabelRequestsMatchTheSpec(): void
    {
        $spec = $this->clickAndDrop();
        $carrier = $this->carrier(['clickAndDropServiceCodes' => ['tracked-24' => 'TPN24']]);

        $shipments = [
            $this->shipment(),
            $this->shipment(['countryCode' => 'FR', 'postalCode' => '75001', 'city' => 'Paris']),
            $this->shipment([], [$this->package(200, 150, 4, 80), $this->package(500, 400, 300, 8000)]),
        ];

        foreach ($shipments as $shipment) {
            foreach (['tracked-24', 'international-tracked', 'parcelforce-express-24'] as $serviceCode) {
                $this->transport->queueFixture('royal-mail/orders-created.json');
                $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]));

                $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
            }
        }

        // Label options are order fields, so they must still match the spec
        $this->transport->queueFixture('royal-mail/orders-created.json');
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'first-class']), [
            'orderReference' => 'ORDER-1001',
            'postageDetails' => ['serviceCode' => 'CRL24', 'sendNotificationsTo' => 'recipient'],
            'label' => ['includeReturnsLabel' => false],
        ]);

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
    }

    public function testParcelforceLabelRequestsMatchTheSpec(): void
    {
        $spec = $this->clickAndDrop();
        $carrier = $this->carrier([
            'clickAndDropServiceCodes' => ['parcelforce-express-24' => 'PFE24', 'parcelforce-express-48' => 'PFE48'],
            'clickAndDropShippingAccountName' => 'Royal Mail OBA',
            'parcelforceShippingAccountName' => 'Parcelforce Worldwide',
        ]);

        $shipments = [
            $this->shipment(),
            $this->shipment(['countryCode' => 'US', 'postalCode' => '10001', 'city' => 'New York', 'stateProvince' => 'NY']),
            $this->shipment([], [$this->package(600, 400, 400, 12000), $this->package(1200, 500, 300, 30000)]),
        ];

        foreach ($shipments as $shipment) {
            foreach (array_keys(RoyalMail::getParcelforceServiceCodes()) as $serviceCode) {
                $this->transport->queueFixture('royal-mail/orders-created-parcelforce.json');
                $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]));

                $request = $this->transport->lastRequest();
                $this->assertRequestMatchesSpec($spec, $request);
                $this->assertSame('Parcelforce Worldwide', json_decode((string)$request->getBody(), true)['items'][0]['postageDetails']['shippingAccountName']);
            }
        }

        // Parcelforce's delivery options are postage details, so they must still match the spec
        $this->transport->queueFixture('royal-mail/orders-created-parcelforce.json');
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'parcelforce-express-24']), [
            'postageDetails' => [
                'sendNotificationsTo' => 'recipient',
                'receiveEmailNotification' => true,
                'receiveSmsNotification' => true,
                'requestSignatureUponDelivery' => true,
                'safePlace' => 'Front porch',
                'consequentialLoss' => 1000,
            ],
        ]);

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
    }

    public function testParcelforceOrderKeepsEveryPackagesTrackingNumber(): void
    {
        $this->assertResponseMatchesSpec($this->clickAndDrop(), 'post', '/orders', 200, $this->fixture('orders-created-parcelforce.json'));

        $carrier = $this->carrier();
        $this->transport->queueFixture('royal-mail/orders-created-parcelforce.json');

        $shipment = $this->shipment([], [$this->package(600, 400, 400, 12000), $this->package(1200, 500, 300, 30000)]);
        $response = $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'parcelforce-express-48']));
        $labels = $response->getLabels();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $labels);
        $this->assertSame('EC123456785GB', $labels[0]->getTrackingNumber());
        $this->assertSame(['EC123456785GB', 'EC123456799GB'], $labels[0]->getResponse()['trackingNumbers']);
        $this->assertSame('1002', $labels[0]->getLabelId());
    }

    public function testLabelRequestsUseTheBearerScheme(): void
    {
        // The spec's only security scheme is an `Authorization` header of `Bearer` and the key
        $scheme = $this->clickAndDrop()->getDocument()['components']['securitySchemes']['Bearer'];
        $this->assertSame('Authorization', $scheme['name']);
        $this->assertStringContainsString("'Bearer' [space] and then your token", $scheme['description']);

        foreach (['abc123', 'Bearer abc123'] as $key) {
            $carrier = $this->carrier(['clickAndDropApiKey' => $key]);
            $this->transport->queueFixture('royal-mail/orders-created.json');
            $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'tracked-24']));

            $this->assertSame('Bearer abc123', $this->transport->lastRequest()->getHeaderLine('Authorization'));
        }
    }

    public function testCreatedOrderKeepsEveryPackagesTrackingNumber(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('royal-mail/orders-created.json');

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'tracked-24']));
        $labels = $response->getLabels();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $labels);
        $this->assertSame('TT123456785GB', $labels[0]->getTrackingNumber());
        $this->assertSame(['TT123456785GB', 'TT123456799GB'], $labels[0]->getResponse()['trackingNumbers']);
        $this->assertSame('1001', $labels[0]->getLabelId());
        $this->assertSame('JVBERi0xLjQKJcOkw7zDtsOfCg==', $labels[0]->getLabelData());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
    }

    public function testFailedOrderIsReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('royal-mail/orders-failed.json');

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'tracked-24']));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['21: The service code is not valid for this account'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
    }

    public function testLabelErrorIsReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('royal-mail/orders-label-error.json');

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'tracked-24']));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['LabelGenerationFailed: No service is selected for this order'], $response->getErrors());
    }

    public function testBadRequestIsReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('royal-mail/orders-bad-request.json', 400, ['Content-Type' => 'application/json']);

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'tracked-24']));

        $this->assertSame([], $response->getLabels());
        $this->assertSame('InvalidRequest: The request body could not be parsed: items is required', $response->getErrors()[0]);
        $this->assertSame(400, $response->getFailures()[0]->getStatusCode());
    }

    public function testTrackingRequestMatchesTheSpec(): void
    {
        $spec = $this->tracking();
        $carrier = $this->carrier();
        $this->transport->queueFixture('royal-mail/tracking-events.json');

        $carrier->getTrackingStatus(['090367574000000FE1E1B']);
        $request = $this->transport->lastRequest();

        $this->assertRequestMatchesSpec($spec, $request);
        $this->assertSame('https', $request->getUri()->getScheme());
        $this->assertSame('api.royalmail.net', $request->getUri()->getHost());

        // The spec's security schemes are the client ID and secret headers
        $schemes = $spec->getDocument()['components']['securitySchemes'];
        $this->assertSame('test-id', $request->getHeaderLine($schemes['Client-Id']['name']));
        $this->assertSame('test-secret', $request->getHeaderLine($schemes['Client-Secret']['name']));
    }

    public function testTrackingResponseIsParsed(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('royal-mail/tracking-events.json');

        $response = $carrier->getTrackingStatus(['090367574000000FE1E1B']);
        $tracking = $response->getTracking();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $tracking);
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking[0]->getStatus());
        $this->assertSame('2017-02-20', $tracking[0]->getEstimatedDelivery()->format('Y-m-d'));
        $this->assertCount(2, $tracking[0]->getDetails());
        $this->assertSame('Forwarded - Mis-sort', $tracking[0]->getDetails()[0]->getDescription());
        $this->assertSame('Stafford DO', $tracking[0]->getDetails()[0]->getLocation());
        $this->assertSame('2016-10-20T10:04:00+01:00', $tracking[0]->getDetails()[0]->getDate()->format('c'));
    }

    public function testTrackingErrorsAreReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('royal-mail/tracking-not-found.json', 404, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('royal-mail/tracking-unauthorized.json', 401, ['Content-Type' => 'application/json']);

        $response = $carrier->getTrackingStatus(['AB123456789GB', 'CD123456789GB']);
        $errors = $response->getErrors();

        $this->assertSame([], $response->getTracking());
        $this->assertContains("E1142: Barcode reference AB123456789GB isn't recognised", $errors);
        $this->assertContains('Invalid client id or secret', $errors);

        $references = array_unique(array_map(fn(Failure $failure) => $failure->getReference(), $response->getFailures()));
        $this->assertSame(['AB123456789GB', 'CD123456789GB'], array_values($references));
    }

    private function clickAndDrop(): Spec
    {
        return Spec::load('royal-mail/click-and-drop.json', 'https://api.parcel.royalmail.com/doc/v1/click-and-drop-api-v1.yaml');
    }

    private function tracking(): Spec
    {
        return Spec::load('royal-mail/tracking-v2.json', 'https://developer.royalmail.net/product/175625/api/76888 (the API explorer document embedded in the page)');
    }

    private function fixture(string $file): mixed
    {
        return json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/royal-mail/' . $file));
    }

    private function carrier(array $config = []): RoyalMail
    {
        return new RoyalMail(array_merge([
            'clientId' => 'test-id',
            'clientSecret' => 'test-secret',
            'useClickAndDropLabels' => true,
            'clickAndDropApiKey' => 'test-key',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function package(int $length, int $width, int $height, int $weight): Package
    {
        return new Package([
            'length' => (string)$length, 'width' => (string)$width, 'height' => (string)$height, 'weight' => (string)$weight,
            'price' => '20', 'dimensionUnit' => 'mm', 'weightUnit' => 'g',
        ]);
    }

    private function shipment(array $to = [], ?array $packages = null): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'companyName' => 'Test Store', 'street1' => '1 Shop Street', 'city' => 'London', 'postalCode' => 'SW1A 1AA',
                'countryCode' => 'GB', 'phone' => '02079460000', 'email' => 'store@example.com',
            ]),
            'to' => new Address(array_merge([
                'firstName' => 'Sam', 'lastName' => 'Smith', 'street1' => '1 High Street', 'city' => 'Glasgow',
                'postalCode' => 'G1 1AA', 'countryCode' => 'GB', 'phone' => '01412345678', 'email' => 'sam@example.com',
            ], $to)),
            'packages' => $packages ?? [$this->package(300, 200, 100, 1500)],
        ]);
    }
}
