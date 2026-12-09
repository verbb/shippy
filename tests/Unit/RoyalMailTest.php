<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\RoyalMail;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class RoyalMailTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testNullStatusCategoryIsTrackedAsUnknown(): void
    {
        $carrier = $this->carrier(['clientId' => 'test-id', 'clientSecret' => 'test-secret']);

        // Tracking API v2 `mailpieces/{id}/events` shape, with a present but null `statusCategory`
        $this->transport->queueJson([
            'mailPieces' => [
                'mailPieceId' => 'AB123456789GB',
                'carrierShortName' => 'RM',
                'summary' => [
                    'uniqueItemId' => 'AB123456789GB',
                    'lastEventCode' => 'EVNMI',
                    'lastEventName' => 'Forwarded Abroad',
                    'statusDescription' => 'It’s being forwarded',
                    'statusCategory' => null,
                ],
                'estimatedDelivery' => ['date' => '2026-12-12'],
                'events' => [
                    [
                        'eventCode' => 'EVNMI',
                        'eventName' => 'Forwarded Abroad',
                        'eventDateTime' => '2026-12-09T10:04:00+00:00',
                        'locationName' => 'Stafford DO',
                    ],
                ],
            ],
        ]);

        $response = $carrier->getTrackingStatus(['AB123456789GB']);

        $tracking = $response->getTracking();
        $this->assertCount(1, $tracking);
        $this->assertSame(Tracking::STATUS_UNKNOWN, $tracking[0]->getStatus());
        $this->assertSame([], $response->getErrors());
    }

    public function testTrackingKeepsTheErrorsOfEveryNumber(): void
    {
        $carrier = $this->carrier(['clientId' => 'test-id', 'clientSecret' => 'test-secret']);

        $this->transport->queueJson(['httpCode' => 500, 'message' => 'Internal Server Error'], 500);
        $this->transport->queueJson([
            'mailPieces' => [
                'mailPieceId' => 'CD987654321GB',
                'summary' => ['statusCategory' => 'DELIVERED'],
                'events' => [],
            ],
        ]);

        $response = $carrier->getTrackingStatus(['AB123456789GB', 'CD987654321GB']);

        $this->assertCount(1, $response->getTracking());
        $this->assertSame('CD987654321GB', $response->getTracking()[0]->getTrackingNumber());
        $this->assertCount(1, $response->getErrors());
        $this->assertStringStartsWith('500 ', $response->getErrors()[0]);
        $this->assertSame('AB123456789GB', $response->getFailures()[0]->getReference());
    }

    public function testEmptyClickAndDropKeyIsRejectedBeforeAnyRequest(): void
    {
        $carrier = $this->carrier(['useClickAndDropLabels' => true, 'clickAndDropApiKey' => '']);
        $this->transport->queue(401);

        $this->assertFalse($carrier->canCreateLabels());

        try {
            $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'tracked-24']));
            $this->fail('An empty Click & Drop key should be rejected.');
        } catch (InvalidRequestException $exception) {
            $this->assertSame('The clickAndDropApiKey parameter is required', $exception->getMessage());
        }

        $this->assertSame([], $this->transport->requests());
    }

    public function testTrackingIsOnlyAvailableWithApiCredentials(): void
    {
        $this->assertFalse($this->carrier(['clickAndDropApiKey' => 'test-key'])->canFetchTrackingStatus());
        $this->assertFalse($this->carrier(['clientId' => 'test-id'])->canFetchTrackingStatus());
        $this->assertFalse($this->carrier(['clientSecret' => 'test-secret'])->canFetchTrackingStatus());
        $this->assertTrue($this->carrier(['clientId' => 'test-id', 'clientSecret' => 'test-secret'])->canFetchTrackingStatus());
    }

    public function testNullRatesTypeUsesOnlineRates(): void
    {
        $online = $this->carrier(['ratesType' => 'online'])->getRates($this->shipment());
        $default = $this->carrier(['ratesType' => null])->getRates($this->shipment());

        $this->assertNotEmpty($online->getRates());
        $this->assertSame($this->rateValues($online->getRates()), $this->rateValues($default->getRates()));
    }

    public function testPostOfficeRatesTypeStillReturnsRates(): void
    {
        $response = $this->carrier(['ratesType' => 'postOffice'])->getRates($this->shipment());

        $this->assertNotEmpty($response->getRates());
    }

    public function testUnknownRatesTypeIsRejected(): void
    {
        $this->expectException(InvalidRequestException::class);

        $this->carrier(['ratesType' => 'post-office'])->getRates($this->shipment());
    }

    private function carrier(array $config = []): RoyalMail
    {
        return new RoyalMail(array_merge(['httpHandler' => $this->transport->handler()], $config));
    }

    private function shipment(): Shipment
    {
        $shipment = new Shipment([
            'from' => new Address(['countryCode' => 'GB', 'postalCode' => 'SW1A 1AA', 'city' => 'London']),
            'to' => new Address(['countryCode' => 'GB', 'postalCode' => 'G1 1AA', 'city' => 'Glasgow']),
        ]);

        $shipment->addPackage(new Package([
            'length' => '200', 'width' => '150', 'height' => '50', 'weight' => '500', 'price' => '10',
            'dimensionUnit' => 'mm', 'weightUnit' => 'g',
        ]));

        return $shipment;
    }

    private function rateValues(array $rates): array
    {
        return array_map(fn(Rate $rate) => [$rate->getServiceCode(), $rate->getRate()], $rates);
    }
}
