<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\UPS;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class UPSTest extends TestCase
{
    public function testPackageWithoutActivityIsTrackedAsUnknown(): void
    {
        $transport = new FakeTransport();

        // Tokens are cached per client ID, so each test uses its own
        $carrier = new UPS([
            'clientId' => 'ups-empty-activity',
            'clientSecret' => 'test-secret',
            'httpHandler' => $transport->handler(),
        ]);

        $transport->queueJson(['token_type' => 'Bearer', 'access_token' => 'test-token', 'expires_in' => '14399', 'status' => 'approved']);

        // Track API `trackResponse.shipment[].package[]` shape, with an empty `activity` array
        $transport->queueJson([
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
}
