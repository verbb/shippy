<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\DeutschePostInternational;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * Deutsche Post International requests and fixtures, checked against the Deutsche Post International Shipping API spec
 * (`deutsche-post-international/dpi.json`, version 5.7.10, from developer.dhl.com, converted from Swagger 2.0).
 */
class DeutschePostInternationalSpecTest extends TestCase
{
    use SpecAssertions;

    private static int $carriers = 0;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testLabelRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();

        $cases = [
            'packet tracked' => ['GPT', []],
            'packet priority as ZPL' => ['GMP', ['format' => 'zpl']],
            'business mail priority' => ['GMM', ['accept' => 'application/pdf+singlepage+6x4']],
            'business mail registered with customs' => ['GMR', [
                'item' => [
                    'shipmentNaturetype' => 'SALE_GOODS',
                    'shipmentAmount' => 45.0,
                    'shipmentCurrency' => 'EUR',
                    'contents' => [
                        ['contentPieceHsCode' => '620342', 'contentPieceDescription' => 'Trousers', 'contentPieceValue' => '45.00', 'contentPieceNetweight' => 1200, 'contentPieceOrigin' => 'DE', 'contentPieceAmount' => 1],
                    ],
                ],
                'paperwork' => ['awbCopyCount' => 2, 'jobReference' => 'Batch 7'],
            ]],
        ];

        foreach ($cases as $name => [$product, $options]) {
            $this->transport = new FakeTransport();
            $carrier = $this->carrier();
            $this->queueToken();
            $this->transport->queueFixture('deutsche-post-international/order-created.json');
            $this->transport->queue(200, 'label');
            $this->transport->queue(200, 'label');
            $this->transport->queue(200, 'awb');

            $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => $product]), $options);

            [$token, $order, $label, , $awb] = $this->transport->requests();

            // The spec requires `orderId` for new orders and `item` for each content piece, though neither schema has
            // that property, and Deutsche Post creates the order ID
            $known = ['$.orderId: is required.', '$.items[0].contents[0].item: is required.', '$.items[1].contents[0].item: is required.'];

            $this->assertRequestMatchesSpec($spec, $token);
            $this->assertRequestMatchesSpec($spec, $order, $known);
            $this->assertRequestMatchesSpec($spec, $label);
            $this->assertRequestMatchesSpec($spec, $awb);
            $this->assertSame($product, $this->requestPayload($order)['items'][0]['product'], $name);
        }
    }

    public function testTrackingRequestMatchesTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier();
        $this->queueToken();
        $this->transport->queueFixture('deutsche-post-international/tracking-delivered.json');

        $carrier->getTrackingStatus(['LX123456785DE']);

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
    }

    public function testFixturesMatchTheSpec(): void
    {
        $spec = $this->spec();

        $this->assertResponseMatchesSpec($spec, 'get', '/dpi/v1/auth/accesstoken', 200, $this->fixture('token.json'));
        $this->assertResponseMatchesSpec($spec, 'post', '/dpi/shipping/v1/orders', 200, $this->fixture('order-created.json'));
        $this->assertResponseMatchesSpec($spec, 'post', '/dpi/shipping/v1/orders', 422, $this->fixture('order-invalid.json'));
        $this->assertResponseMatchesSpec($spec, 'get', '/dpi/tracking/v3/trackings/{barcode}', 200, $this->fixture('tracking-delivered.json'));
        $this->assertResponseMatchesSpec($spec, 'get', '/dpi/tracking/v3/trackings/{barcode}', 200, $this->fixture('tracking-uploaded.json'));
        $this->assertResponseMatchesSpec($spec, 'get', '/dpi/tracking/v3/trackings/{barcode}', 404, $this->fixture('tracking-not-found.json'));
    }

    public function testTokenExampleIsUsed(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier();
        $spec->queueExample($this->transport, 'get', '/dpi/v1/auth/accesstoken');
        $this->transport->queueFixture('deutsche-post-international/tracking-uploaded.json');

        $response = $carrier->getTrackingStatus(['LX123456799DE']);

        $this->assertSame('Bearer 8CyAkmSppbfG5KAQ4AinTZ8RVJnD', $this->transport->lastRequest()->getHeaderLine('Authorization'));
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $response->getTracking()[0]->getStatus());
    }

    public function testServiceLevelsAreInTheSpec(): void
    {
        $schema = $this->spec()->getDocument()['components']['schemas']['ItemData']['properties'];

        foreach (array_keys(DeutschePostInternational::getServiceCodes()) as $product) {
            $this->assertStringContainsString($product, $schema['product']['description']);
        }

        $this->assertSame(['PRIORITY', 'REGISTERED'], $schema['serviceLevel']['enum']);
    }


    // Private Methods
    // =========================================================================

    private function spec(): Spec
    {
        return Spec::load('deutsche-post-international/dpi.json', 'https://developer.dhl.com/api-reference/deutsche-post-international-post-parcel-germany');
    }

    private function fixture(string $name): mixed
    {
        return json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/deutsche-post-international/' . $name));
    }

    private function queueToken(): void
    {
        $this->transport->queueFixture('deutsche-post-international/token.json', 200, ['Content-Type' => 'application/json']);
    }

    /**
     * Each carrier has its own API key, so tokens cached by an earlier test aren't reused.
     */
    private function carrier(): DeutschePostInternational
    {
        self::$carriers++;

        return new DeutschePostInternational([
            'apiKey' => 'spec-key-' . self::$carriers,
            'apiSecret' => 'spec-secret',
            'accountNumber' => '9012345678',
            'contactName' => 'Max Mustermann',
            'telephone' => '+4922899999999',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address(['companyName' => 'My Online Shop GmbH', 'street1' => 'Sträßchensweg 10', 'city' => 'Bonn', 'postalCode' => '53113', 'countryCode' => 'DE']),
            'to' => new Address(['firstName' => 'Doris', 'lastName' => 'Bronson', 'email' => 'doris@example.com', 'phone' => '+441234567890', 'street1' => 'Uptown street 10', 'street2' => '2nd floor', 'city' => 'London', 'postalCode' => 'SW1A 2AA', 'countryCode' => 'GB']),
            'packages' => [
                new Package(['weight' => '1.5', 'weightUnit' => 'kg', 'reference' => 'BRE-2021-XIT']),
                new Package(['weight' => '0.3', 'weightUnit' => 'kg']),
            ],
        ]);
    }
}
