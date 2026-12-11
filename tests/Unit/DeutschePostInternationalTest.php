<?php
namespace verbb\shippy\tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\DeutschePostInternational;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Label;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class DeutschePostInternationalTest extends TestCase
{
    private const PDF = "%PDF-1.4\n% Shippy test label\n";

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRatesNeedAPriceTable(): void
    {
        $carrier = $this->carrier();

        $this->assertFalse($carrier->canFetchRates());

        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testRatesComeFromThePriceTableInEuros(): void
    {
        $carrier = $this->carrier([
            'priceTable' => [
                'rows' => [
                    ['service' => 'GPT', 'countries' => 'FR', 'maxWeight' => 2, 'price' => 9.85],
                    ['service' => 'GMP', 'countries' => 'FR', 'maxWeight' => 2, 'price' => 7.40],
                    ['service' => 'GMP', 'countries' => 'US', 'maxWeight' => 2, 'price' => 12.10],
                    ['service' => 'UNKNOWN', 'countries' => 'FR', 'maxWeight' => 2, 'price' => 1.00],
                ],
            ],
        ]);

        $this->assertTrue($carrier->canFetchRates());

        $rates = $carrier->getRates($this->shipment())->getRates();

        $this->assertSame(['GPT', 'GMP'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertSame('EUR', $rates[0]->getCurrency());

        // Each package is priced, and the shipment has two
        $this->assertEquals(19.70, $rates[0]->getRate());
    }

    public function testCapabilitiesFollowTheCredentials(): void
    {
        $carrier = new DeutschePostInternational();

        $this->assertFalse($carrier->canCreateLabels());
        $this->assertFalse($carrier->canFetchTrackingStatus());
        $this->assertFalse($carrier->canFetchPickupPoints());

        $carrier = $this->carrier();

        $this->assertTrue($carrier->canCreateLabels());
        $this->assertTrue($carrier->canFetchTrackingStatus());
        $this->assertSame([Label::FORMAT_PDF, Label::FORMAT_ZPL, Label::FORMAT_PNG], $carrier->getAvailableLabelFormats());

        // Labels also need the customer number and a contact for the paperwork
        $this->assertFalse($this->carrier(['contactName' => null])->canCreateLabels());
        $this->assertFalse($this->carrier(['accountNumber' => null])->canCreateLabels());
    }

    public function testLabelsCreateAnOrderAndDownloadEachLabel(): void
    {
        $carrier = $this->carrier(['apiKey' => 'labels-key']);

        $this->queueToken();
        $this->transport->queueFixture('deutsche-post-international/order-created.json');
        $this->transport->queue(200, self::PDF, ['Content-Type' => 'application/pdf']);
        $this->transport->queue(200, self::PDF, ['Content-Type' => 'application/pdf']);
        $this->transport->queue(200, '%PDF-1.4 AWB', ['Content-Type' => 'application/pdf']);

        $shipment = $this->shipment([
            new Package(['weight' => '1.5', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm', 'reference' => 'Order 100045']),
            new Package(['weight' => '0.2499', 'weightUnit' => 'kg']),
        ]);

        $response = $carrier->getLabels($shipment, $this->rate($carrier, 'GPT'));

        [$tokenRequest, $orderRequest, $labelRequest, $secondLabelRequest, $awbRequest] = $this->transport->requests();

        // The token takes the consumer key and secret as Basic authentication
        $this->assertSame('GET', $tokenRequest->getMethod());
        $this->assertSame('https://api-sandbox.dhl.com/dpi/v1/auth/accesstoken', (string)$tokenRequest->getUri());
        $this->assertSame('Basic ' . base64_encode('labels-key:test-secret'), $tokenRequest->getHeaderLine('Authorization'));

        $this->assertSame('POST', $orderRequest->getMethod());
        $this->assertSame('https://api-sandbox.dhl.com/dpi/shipping/v1/orders', (string)$orderRequest->getUri());
        $this->assertSame('Bearer 8CyAkmSppbfG5KAQ4AinTZ8RVJnD', $orderRequest->getHeaderLine('Authorization'));

        $payload = json_decode((string)$orderRequest->getBody(), true);
        $this->assertSame('9012345678', $payload['customerEkp']);
        $this->assertSame('FINALIZE', $payload['orderStatus']);
        $this->assertSame(['contactName' => 'Max Mustermann', 'awbCopyCount' => 1, 'pickupType' => 'CUSTOMER_DROP_OFF', 'telephoneNumber' => '+4922899999999'], $payload['paperwork']);
        $this->assertSame([
            'product' => 'GPT',
            'serviceLevel' => 'PRIORITY',
            'recipient' => 'Jean Dupont',
            'addressLine1' => '5 Rue de Lobau',
            'addressLine2' => 'Bâtiment B',
            'addressLine3' => 'Dupont SARL',
            'city' => 'Paris',
            'postalCode' => '75004',
            'destinationCountry' => 'FR',
            'recipientPhone' => '+33 1 23 45 67 89',
            'recipientEmail' => 'jean@example.com',
            'custRef' => 'Order 100045',
            'shipmentGrossWeight' => 1500,
        ], $payload['items'][0]);

        // Weights are rounded up to whole grams
        $this->assertSame(250, $payload['items'][1]['shipmentGrossWeight']);
        $this->assertArrayNotHasKey('custRef', $payload['items'][1]);

        $this->assertSame('https://api-sandbox.dhl.com/dpi/shipping/v1/items/123456/label', (string)$labelRequest->getUri());
        $this->assertSame('application/pdf', $labelRequest->getHeaderLine('Accept'));
        $this->assertSame('https://api-sandbox.dhl.com/dpi/shipping/v1/items/123457/label', (string)$secondLabelRequest->getUri());
        $this->assertSame('https://api-sandbox.dhl.com/dpi/shipping/v1/shipments/9980000123456/awblabels', (string)$awbRequest->getUri());

        $labels = $response->getLabels();
        $this->assertCount(2, $labels);
        $this->assertSame('LX123456785DE', $labels[0]->getTrackingNumber());
        $this->assertSame('123456', $labels[0]->getLabelId());
        $this->assertSame(self::PDF, base64_decode($labels[0]->getLabelData()));
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
        $this->assertSame('9980000123456', $labels[0]->getResponse()['awb']);
        $this->assertSame('LX123456799DE', $labels[1]->getTrackingNumber());

        $this->assertSame(['9980000123456' => base64_encode('%PDF-1.4 AWB')], $response->getResponse()['awbLabels']);
        $this->assertSame([], $response->getErrors());
    }

    public function testTokensAreCachedPerApiKey(): void
    {
        $carrier = $this->carrier(['apiKey' => 'cached-key']);

        $this->queueToken();

        foreach ([1, 2] as $attempt) {
            $this->transport->queueFixture('deutsche-post-international/order-created.json');
            $this->transport->queue(200, self::PDF);
            $this->transport->queue(200, self::PDF);
        }

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'GMP'), ['awbLabel' => false]);
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'GMP'), ['awbLabel' => false]);

        $this->assertCount(7, $this->transport->requests());
        $this->assertStringEndsWith('/orders', (string)$this->transport->requests()[4]->getUri());
    }

    public function testZplLabelsAreRequestedWithTheirAcceptHeader(): void
    {
        $carrier = $this->carrier(['apiKey' => 'zpl-key']);

        $this->queueToken();
        $this->transport->queueFixture('deutsche-post-international/order-created.json');
        $this->transport->queue(200, '^XA^XZ');
        $this->transport->queue(200, '^XA^XZ');
        $this->transport->queue(200, '%PDF-1.4 AWB');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'GPT'), ['format' => 'zpl']);

        $this->assertSame('application/zpl', $this->transport->requests()[2]->getHeaderLine('Accept'));
        $this->assertSame('application/pdf', $this->transport->lastRequest()->getHeaderLine('Accept'));
        $this->assertSame('^XA^XZ', base64_decode($response->getLabels()[0]->getLabelData()));
        $this->assertSame('application/octet-stream', $response->getLabels()[0]->getLabelMime());
    }

    public function testDeutschePostLabelTypesCanBeRequested(): void
    {
        $carrier = $this->carrier(['apiKey' => 'accept-key']);

        $this->queueToken();
        $this->transport->queueFixture('deutsche-post-international/order-created.json');
        $this->transport->queue(200, 'PNG');
        $this->transport->queue(200, 'PNG');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'GPT'), ['accept' => 'image/png+6x4', 'awbLabel' => false]);

        $this->assertSame('image/png+6x4', $this->transport->lastRequest()->getHeaderLine('Accept'));
        $this->assertSame('image/png', $response->getLabels()[0]->getLabelMime());
        $this->assertCount(4, $this->transport->requests());
    }

    public function testItemAndPaperworkOptionsAreMerged(): void
    {
        $carrier = $this->carrier(['apiKey' => 'options-key']);

        $this->queueToken();
        $this->transport->queueJson(['shipments' => []]);

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'GMR'), [
            'item' => [
                'shipmentNaturetype' => 'SALE_GOODS',
                'shipmentCurrency' => 'EUR',
                'contents' => [
                    ['contentPieceDescription' => 'Trousers', 'contentPieceValue' => '45.00', 'contentPieceNetweight' => 1200, 'contentPieceOrigin' => 'DE', 'contentPieceAmount' => 1],
                ],
            ],
            'paperwork' => [
                'awbCopyCount' => 2,
                'jobReference' => 'Batch 7',
            ],
        ]);

        $payload = json_decode((string)$this->transport->lastRequest()->getBody(), true);

        $this->assertSame('REGISTERED', $payload['items'][0]['serviceLevel']);
        $this->assertSame('SALE_GOODS', $payload['items'][0]['shipmentNaturetype']);
        $this->assertSame('Trousers', $payload['items'][0]['contents'][0]['contentPieceDescription']);
        $this->assertSame(2, $payload['paperwork']['awbCopyCount']);
        $this->assertSame('Batch 7', $payload['paperwork']['jobReference']);
    }

    public function testDeutschePostErrorsAreReported(): void
    {
        $carrier = $this->carrier(['apiKey' => 'error-key']);

        $this->queueToken();
        $this->transport->queueFixture('deutsche-post-international/order-invalid.json', 422, ['Content-Type' => 'application/json']);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'GMP'));

        $this->assertSame([], $response->getLabels());
        $this->assertContains('items[0]: Destination country is invalid for this product.', $response->getErrors());
        $this->assertSame(422, $response->getFailures()[0]->getStatusCode());
        $this->assertCount(2, $this->transport->requests());
    }

    public function testRejectedCredentialsAreAuthenticationFailures(): void
    {
        $carrier = $this->carrier(['apiKey' => 'rejected-key']);

        $this->transport->queueJson(['messages' => ['Invalid credentials']], 401);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'GMP'));

        $this->assertSame([], $response->getLabels());
        $this->assertContains(Failure::CATEGORY_AUTHENTICATION, array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures()));
        $this->assertContains('Invalid credentials', $response->getErrors());
        $this->assertCount(1, $this->transport->requests());
    }

    public function testAFailedLabelDownloadIsReportedForItsItem(): void
    {
        $carrier = $this->carrier(['apiKey' => 'download-key']);

        $this->queueToken();
        $this->transport->queueFixture('deutsche-post-international/order-created.json');
        $this->transport->queue(200, self::PDF);
        $this->transport->queueJson(['messages' => ['No item found for the given item id.']], 404);
        $this->transport->queue(200, '%PDF-1.4 AWB');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'GPT'));

        $this->assertCount(1, $response->getLabels());
        $this->assertSame('LX123456799DE', $response->getFailures()[0]->getReference());
        $this->assertSame(404, $response->getFailures()[0]->getStatusCode());
    }

    /**
     * @dataProvider labelConfigurationProvider
     */
    public function testLabelConfigurationProblemsDontContactDeutschePost(array $config, array $packages, string $message): void
    {
        $carrier = $this->carrier($config);

        $response = $carrier->getLabels($this->shipment($packages), $this->rate($carrier, 'GMP'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertStringContainsString($message, $response->getErrors()[0]);
        $this->assertCount(0, $this->transport->requests());
    }

    public static function labelConfigurationProvider(): array
    {
        return [
            'no customer number' => [['accountNumber' => null], [], '`accountNumber`'],
            'no contact name' => [['contactName' => ''], [], '`contactName`'],
            'too heavy' => [[], [new Package(['weight' => '2.1', 'weightUnit' => 'kg'])], 'Package 1 weighs 2100 g'],
        ];
    }

    public function testTrackingIsSortedNewestFirst(): void
    {
        $carrier = $this->carrier(['apiKey' => 'tracking-key']);

        $this->queueToken();
        $this->transport->queueFixture('deutsche-post-international/tracking-delivered.json');

        $response = $carrier->getTrackingStatus(['LX 123 456 785 DE'], ['language' => 'de']);

        $request = $this->transport->lastRequest();
        $this->assertSame('https://api-sandbox.dhl.com/dpi/tracking/v3/trackings/LX123456785DE?language=de', (string)$request->getUri());
        $this->assertSame('Bearer 8CyAkmSppbfG5KAQ4AinTZ8RVJnD', $request->getHeaderLine('Authorization'));

        $tracking = $response->getTracking()[0];
        $this->assertSame('LX123456785DE', $tracking->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking->getStatus());
        $this->assertSame('The item has been delivered', $tracking->getStatusDetail());

        $details = $tracking->getDetails();
        $this->assertCount(3, $details);
        $this->assertSame('2026-12-04 14:05', $details[0]->getDate()->format('Y-m-d H:i'));
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $details[1]->getStatus());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $details[2]->getStatus());
        $this->assertSame([], $response->getErrors());
    }

    public function testTrackingBeforeAcceptanceIsPreTransit(): void
    {
        $carrier = $this->carrier(['apiKey' => 'pre-transit-key']);

        $this->queueToken();
        $this->transport->queueFixture('deutsche-post-international/tracking-uploaded.json');

        $tracking = $carrier->getTrackingStatus(['LX123456799DE'])->getTracking()[0];

        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $tracking->getStatus());
        $this->assertSame('Shipment information uploaded to Deutsche Post', $tracking->getStatusDetail());
    }

    public function testUnknownBarcodesAreNotFound(): void
    {
        $carrier = $this->carrier(['apiKey' => 'not-found-key']);

        $this->queueToken();
        $this->transport->queueFixture('deutsche-post-international/tracking-not-found.json', 404, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('deutsche-post-international/tracking-uploaded.json');

        $response = $carrier->getTrackingStatus(['LX000000000DE', 'LX123456799DE']);

        [$missing, $found] = $response->getTracking();
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $missing->getStatus());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $found->getStatus());
        $this->assertContains('No tracking information for the given barcode.', $response->getErrors());
        $this->assertSame('LX000000000DE', $response->getFailures()[0]->getReference());
    }

    public function testTooManyTrackingRequestsAreReported(): void
    {
        $carrier = $this->carrier(['apiKey' => 'limit-key']);

        $this->queueToken();
        $this->transport->queue(429, '', ['Content-Type' => 'application/json']);

        $response = $carrier->getTrackingStatus(['LX123456785DE']);

        $this->assertSame(429, $response->getFailures()[0]->getStatusCode());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $response->getTracking()[0]->getStatus());
    }

    public function testConnectionErrorsAreTransportFailures(): void
    {
        $carrier = $this->carrier(['apiKey' => 'offline-key']);

        $this->transport->queueException(new ConnectException('Could not resolve host', new PsrRequest('GET', 'https://api-sandbox.dhl.com/')));

        $response = $carrier->getTrackingStatus(['LX123456785DE']);

        $this->assertSame(Failure::CATEGORY_TRANSPORT, $response->getFailures()[0]->getCategory());
    }

    public function testProductionUsesTheProductionHost(): void
    {
        $carrier = $this->carrier(['isProduction' => true, 'apiKey' => 'production-key']);

        $this->queueToken();
        $this->transport->queueFixture('deutsche-post-international/tracking-uploaded.json');

        $carrier->getTrackingStatus(['LX123456799DE']);

        $this->assertSame('https://api.dhl.com/dpi/v1/auth/accesstoken', (string)$this->transport->requests()[0]->getUri());
        $this->assertSame('https://api.dhl.com/dpi/tracking/v3/trackings/LX123456799DE?language=en', (string)$this->transport->lastRequest()->getUri());
    }


    // Private Methods
    // =========================================================================

    private function carrier(array $config = []): DeutschePostInternational
    {
        return new DeutschePostInternational(array_merge([
            'apiKey' => 'test-key',
            'apiSecret' => 'test-secret',
            'accountNumber' => '9012345678',
            'contactName' => 'Max Mustermann',
            'telephone' => '+4922899999999',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function queueToken(): void
    {
        $this->transport->queueFixture('deutsche-post-international/token.json', 200, ['Content-Type' => 'application/json']);
    }

    private function rate(DeutschePostInternational $carrier, string $serviceCode): Rate
    {
        return new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]);
    }

    private function shipment(array $packages = []): Shipment
    {
        return new Shipment([
            'from' => new Address(['companyName' => 'My Online Shop GmbH', 'street1' => 'Sträßchensweg 10', 'city' => 'Bonn', 'postalCode' => '53113', 'countryCode' => 'DE']),
            'to' => new Address(['firstName' => 'Jean', 'lastName' => 'Dupont', 'companyName' => 'Dupont SARL', 'email' => 'jean@example.com', 'phone' => '+33 1 23 45 67 89', 'street1' => '5 Rue de Lobau', 'street2' => 'Bâtiment B', 'city' => 'Paris', 'postalCode' => '75004', 'countryCode' => 'FR']),
            'packages' => $packages ?: [
                new Package(['weight' => '1.5', 'weightUnit' => 'kg']),
                new Package(['weight' => '0.25', 'weightUnit' => 'kg']),
            ],
        ]);
    }
}
