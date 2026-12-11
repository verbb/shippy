<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\AbstractCarrier;
use verbb\shippy\carriers\FedEx;
use verbb\shippy\events\PickupPointEvent;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\TestCarrier;

class PickupPointTest extends TestCase
{
    public function testCarriersDontSupportPickupPointsByDefault(): void
    {
        $carrier = new FedEx();

        $this->assertFalse(FedEx::supportsPickupPoints());
        $this->assertFalse($carrier->canFetchPickupPoints());
        $this->assertSame([], FedEx::getPickupPointServiceCodes());

        $response = $carrier->getPickupPoints(new Address(['postalCode' => '10115', 'countryCode' => 'DE']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame(['FedEx doesn’t support pickup points.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame(Failure::OPERATION_PICKUP_POINTS, $response->getFailures()[0]->getOperation());
    }

    public function testPickupPointsAreFetchedThroughThePipeline(): void
    {
        $transport = new FakeTransport();
        $carrier = new TestCarrier(['httpHandler' => $transport->handler()]);
        $carrier->pickupPoints = true;

        $events = [];

        $carrier->on(AbstractCarrier::EVENT_BEFORE_FETCH_PICKUP_POINTS, function(PickupPointEvent $event) use (&$events) {
            $events[] = 'before:' . $event->getRequest()->getEndpoint();
        });

        $carrier->on(AbstractCarrier::EVENT_AFTER_FETCH_PICKUP_POINTS, function(PickupPointEvent $event) use (&$events) {
            $events[] = 'after:' . count($event->getData()['points']);
        });

        $transport->queueJson(['points' => [[
            'id' => 'BER123', 'name' => 'Packstation 123', 'street' => 'Invalidenstraße 1', 'city' => 'Berlin',
            'postcode' => '10115', 'country' => 'DE', 'lat' => '52.5321', 'lng' => 13.3849, 'distance' => 412.6,
        ]]]);

        $response = $carrier->getPickupPoints(new Address(['postalCode' => '10115', 'countryCode' => 'DE']));

        $this->assertSame(['before:points', 'after:1'], $events);
        $this->assertSame([], $response->getErrors());
        $this->assertStringContainsString('postcode=10115', (string)$transport->lastRequest()->getUri());

        $point = $response->getPickupPoints()[0];

        $this->assertSame('BER123', $point->getId());
        $this->assertSame('BER123', (string)$point);
        $this->assertSame(PickupPoint::TYPE_LOCKER, $point->getType());
        $this->assertSame('Berlin', $point->getAddress()->getCity());
        $this->assertSame(52.5321, $point->getLatitude());
        $this->assertSame(413, $point->getDistance());
        $this->assertArrayNotHasKey('carrier', $point->toArray());
        $this->assertArrayNotHasKey('response', $point->toArray());
    }

    public function testPickupPointHttpErrorsAreReported(): void
    {
        $transport = new FakeTransport();
        $carrier = new TestCarrier(['httpHandler' => $transport->handler()]);
        $carrier->pickupPoints = true;

        $transport->queueJson(['message' => 'Unauthorized'], 401);

        $response = $carrier->getPickupPoints(new Address(['postalCode' => '10115', 'countryCode' => 'DE']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
        $this->assertSame(Failure::OPERATION_PICKUP_POINTS, $response->getFailures()[0]->getOperation());
    }

    public function testCarriersMarkPickupPointOnlyServices(): void
    {
        $carrier = new TestCarrier();

        $this->assertTrue($carrier->isPickupPointService('locker'));
        $this->assertFalse($carrier->isPickupPointService('standard'));
    }

    public function testTheLabelOptionAcceptsAPointItsConfigOrItsId(): void
    {
        $carrier = new TestCarrier();
        $point = new PickupPoint(['id' => 'BER123', 'name' => 'Packstation 123']);

        $this->assertSame($point, $carrier->pickupPointOption(['pickupPoint' => $point]));
        $this->assertSame('Packstation 123', $carrier->pickupPointOption(['pickupPoint' => ['id' => 'BER123', 'name' => 'Packstation 123']])->getName());
        $this->assertSame('42', $carrier->pickupPointOption(['pickupPoint' => 42])->getId());
        $this->assertNull($carrier->pickupPointOption(['pickupPoint' => '']));
        $this->assertNull($carrier->pickupPointOption([]));
    }

    public function testThePickupPointNeverReachesACarriersOwnOptions(): void
    {
        $carrier = new TestCarrier();

        $this->assertSame(['layout' => 'A6'], $carrier->labelOptions(['pickupPoint' => 'BER123', 'layout' => 'A6']));
    }
}
