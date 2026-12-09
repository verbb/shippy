<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\AustraliaPost;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;

class AustraliaPostTest extends TestCase
{
    private FakeTransport $transport;
    private AustraliaPost $carrier;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();

        $this->carrier = new AustraliaPost([
            'apiKey' => 'test-key',
            'password' => 'test-password',
            'accountNumber' => '1234567890',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    public function testRejectedShipmentsKeepTheirErrors(): void
    {
        $this->transport->queueJson([
            'errors' => [
                [
                    'code' => '44013',
                    'name' => 'PRODUCT_NOT_AVAILABLE',
                    'message' => 'The product 3D55 is not available for the charge account 1234567890.',
                ],
            ],
        ], 400);

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertCount(1, $response->getErrors());
        $this->assertStringStartsWith('400 Client error', $response->getErrors()[0]);
        $this->assertCount(1, $this->transport->requests());
    }

    public function testLabelsWithoutAUrlAreReportedInsteadOfDownloaded(): void
    {
        $this->transport->queueJson([
            'shipments' => [
                [
                    'shipment_id' => 'shipment-1',
                    'items' => [
                        ['item_id' => 'item-1', 'tracking_details' => ['consignment_id' => '2JD541234567']],
                    ],
                ],
                [
                    'shipment_id' => 'shipment-2',
                    'items' => [
                        ['item_id' => 'item-2', 'tracking_details' => ['consignment_id' => '2JD549876543']],
                    ],
                ],
            ],
        ], 201);

        $this->transport->queueJson([
            'labels' => [
                [
                    'request_id' => 'request-1',
                    'status' => 'AVAILABLE',
                    'url' => 'https://labels.test/request-1.pdf',
                    'shipments' => [['shipment_id' => 'shipment-1', 'items' => [['item_id' => 'item-1']]]],
                ],
                [
                    'request_id' => 'request-2',
                    'status' => 'PENDING',
                    'shipments' => [['shipment_id' => 'shipment-2', 'items' => [['item_id' => 'item-2']]]],
                ],
            ],
        ]);

        $this->transport->queue(200, '%PDF-1.4');

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $labels = $response->getLabels();
        $this->assertCount(1, $labels);
        $this->assertSame('2JD541234567', $labels[0]->getTrackingNumber());
        $this->assertSame(base64_encode('%PDF-1.4'), $labels[0]->getLabelData());
        $this->assertSame(['Label request-2 has status PENDING.'], $response->getErrors());
    }

    public function testFailedLabelDownloadsAreReportedInsteadOfReturnedAsLabels(): void
    {
        $this->transport->queueJson([
            'shipments' => [
                [
                    'shipment_id' => 'shipment-1',
                    'items' => [
                        ['item_id' => 'item-1', 'tracking_details' => ['consignment_id' => '2JD541234567']],
                    ],
                ],
            ],
        ], 201);

        $this->transport->queueJson([
            'labels' => [
                [
                    'request_id' => 'request-1',
                    'status' => 'AVAILABLE',
                    'url' => 'https://labels.test/request-1.pdf',
                    'shipments' => [['shipment_id' => 'shipment-1', 'items' => [['item_id' => 'item-1']]]],
                ],
            ],
        ]);

        $this->transport->queue(404, 'Not Found');

        $response = $this->carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertCount(1, $response->getErrors());
        $this->assertStringStartsWith('404 ', $response->getErrors()[0]);

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_HTTP, $failure->getCategory());
        $this->assertSame(Failure::OPERATION_LABELS, $failure->getOperation());
        $this->assertSame('2JD541234567', $failure->getReference());
    }

    private function rate(): Rate
    {
        return new Rate([
            'carrier' => $this->carrier,
            'serviceCode' => '3D55',
        ]);
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address(['firstName' => 'Shop', 'street1' => '1 Main St', 'city' => 'Melbourne', 'stateProvince' => 'VIC', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'street1' => '1 High St', 'city' => 'Sydney', 'stateProvince' => 'NSW', 'postalCode' => '2000', 'countryCode' => 'AU']),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
