<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\Interparcel;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

/**
 * The quote and tracking fixtures in `tests/fixtures/interparcel/` are the examples in Interparcel's API docs
 * (https://au.interparcel.com/docs/api/quote/get-a-quote and https://au.interparcel.com/docs/api/tracking/track).
 * `ip-not-authorised.json` is a recorded production response, with the IP address replaced by a documentation address.
 */
class InterparcelTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testTrackingUrlUsesTheCurrentTrackingPage(): void
    {
        // The old `www.interparcel.com.au/tracking.php` page no longer answers
        $this->assertSame('https://au.interparcel.com/tracking/AU0123456789', Interparcel::getTrackingUrl('AU0123456789'));
    }

    public function testQuoteRequestUsesTheVersion3Api(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('interparcel/quote-success.json');

        $carrier->getRates($this->shipment());

        $request = $this->transport->lastRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://api.interparcel.com/quote', (string)$request->getUri());
        $this->assertSame('3', $request->getHeaderLine('X-Interparcel-API-Version'));
        $this->assertSame('test-key', $request->getHeaderLine('X-Interparcel-Auth'));
        $this->assertSame('application/json', $request->getHeaderLine('Accept'));

        // The shipment is the request body, without v2's `shipment` wrapper
        $payload = $this->lastPayload();
        $this->assertSame(['collection', 'delivery', 'parcels'], array_keys($payload));
        $this->assertSame(['city' => 'Melbourne', 'postcode' => '3000', 'state' => 'VIC', 'country' => 'AU'], $payload['collection']);
        $this->assertSame(['city' => 'Hobart', 'postcode' => '7000', 'state' => 'TAS', 'country' => 'AU'], $payload['delivery']);

        // Weight is a decimal in kilograms, and dimensions are whole centimetres, rounded up
        $this->assertSame([['weight' => 1.25, 'length' => 21, 'width' => 15, 'height' => 6]], $payload['parcels']);
    }

    public function testQuoteFiltersLeaveOutAllAndBlankValues(): void
    {
        $carrier = $this->carrier([
            'carriers' => ['*'],
            'serviceLevels' => ['', ' '],
            'pickupTypes' => ['*', 'collection'],
        ]);
        $this->transport->queueFixture('interparcel/quote-success.json');

        $carrier->getRates($this->shipment());

        $this->assertArrayNotHasKey('filter', $this->lastPayload());
    }

    public function testQuoteFiltersAreSent(): void
    {
        $carrier = $this->carrier([
            'carriers' => ['Couriers Please', 'Startrack'],
            'serviceLevels' => ['express', 'sameDay'],
            'pickupTypes' => ['dropoff'],
        ]);
        $this->transport->queueFixture('interparcel/quote-success.json');

        $carrier->getRates($this->shipment());

        $this->assertSame([
            'carriers' => ['Couriers Please', 'Startrack'],
            'serviceLevel' => ['express', 'sameday'],
            'pickupType' => ['dropoff'],
        ], $this->lastPayload()['filter']);
    }

    public function testQuoteServicesBecomeRates(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('interparcel/quote-success.json');

        $response = $carrier->getRates($this->shipment());

        $rates = $response->getRates();
        $this->assertCount(1, $rates);
        $this->assertSame('DXEXP', $rates[0]->getServiceCode());
        $this->assertSame('DX Express', $rates[0]->getServiceName());
        $this->assertSame('17.99', (string)$rates[0]->getRate());
        $this->assertSame('GBP', $rates[0]->getCurrency());
        $this->assertSame('collection', $rates[0]->getResponse()['pickupType']);
        $this->assertSame([], $response->getErrors());
    }

    public function testQuoteWithNoServicesHasNoRatesOrErrors(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('interparcel/quote-no-services.json');

        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame([], $response->getErrors());
        $this->assertSame([], $response->getFailures());
    }

    public function testQuoteErrorInTheResponseIsReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('interparcel/quote-invalid-country.json');

        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(['Invalid collection country'], $response->getErrors());

        $failures = $response->getFailures();
        $this->assertCount(1, $failures);
        $this->assertSame(Failure::CATEGORY_CARRIER, $failures[0]->getCategory());
        $this->assertSame(Failure::OPERATION_RATES, $failures[0]->getOperation());
    }

    public function testUnauthorisedRequestKeepsInterparcelsMessage(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('interparcel/ip-not-authorised.json', 403, ['Content-Type' => 'application/json']);

        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertContains('IP address 203.0.113.10 is not authorised', $response->getErrors());

        $categories = array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures());
        $this->assertContains(Failure::CATEGORY_CARRIER, $categories);
        $this->assertContains(Failure::CATEGORY_AUTHENTICATION, $categories);
    }

    public function testRatesNeedAnApiKey(): void
    {
        $carrier = new Interparcel(['httpHandler' => $this->transport->handler()]);

        $response = $this->shipment()->addCarrier($carrier)->getRates();

        $this->assertSame([], $response->getRates());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame([], $this->transport->requests());
    }

    public function testTrackingUsesTheVersion1Api(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('interparcel/track-delivered.json');

        $carrier->getTrackingStatus(['GB99 9999 9999']);

        $request = $this->transport->lastRequest();
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://api.interparcel.com/tracking/GB9999999999', (string)$request->getUri());
        $this->assertSame('1', $request->getHeaderLine('X-Interparcel-API-Version'));
        $this->assertSame('test-key', $request->getHeaderLine('X-Interparcel-Auth'));
    }

    public function testTrackingStatusesAndEvents(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('interparcel/track-delivered.json');

        $response = $carrier->getTrackingStatus(['GB9999999999']);

        $tracking = $response->getTracking();
        $this->assertCount(1, $tracking);
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
        $this->assertSame('A.N. Example', $tracking[0]->getSignedBy());

        $details = $tracking[0]->getDetails();
        $this->assertCount(4, $details);
        $this->assertSame([
            Tracking::STATUS_DELIVERED,
            Tracking::STATUS_OUT_FOR_DELIVERY,
            Tracking::STATUS_IN_TRANSIT,
            Tracking::STATUS_PRE_TRANSIT,
        ], array_map(fn($detail) => $detail->getStatus(), $details));
        $this->assertSame('On FedEx vehicle for delivery', $details[1]->getDescription());
        $this->assertSame('Rome, IT', $details[1]->getLocation());
        $this->assertSame('2023-11-09 13:26', $details[1]->getDate()->format('Y-m-d H:i'));
        $this->assertSame([], $response->getErrors());
    }

    public function testInvalidTrackingNumberIsNotFound(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('interparcel/track-invalid.json');

        $response = $carrier->getTrackingStatus(['000000000000']);

        $tracking = $response->getTracking();
        $this->assertCount(1, $tracking);
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[0]->getStatus());
        $this->assertSame('The tracking number is not valid', $tracking[0]->getStatusDetail());
        $this->assertSame(['The tracking number is not valid'], $response->getErrors());
    }

    public function testTrackingKeepsErrorsForEveryNumber(): void
    {
        $carrier = $this->carrier();
        $this->transport
            ->queueFixture('interparcel/track-invalid.json')
            ->queueFixture('interparcel/track-delivered.json');

        $response = $carrier->getTrackingStatus(['000000000000', 'GB9999999999']);

        $tracking = $response->getTracking();
        $this->assertCount(2, $tracking);
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[0]->getStatus());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[1]->getStatus());

        $failures = $response->getFailures();
        $this->assertCount(1, $failures);
        $this->assertSame('000000000000', $failures[0]->getReference());
        $this->assertSame(Failure::OPERATION_TRACKING, $failures[0]->getOperation());
    }

    private function carrier(array $config = []): Interparcel
    {
        return new Interparcel(array_merge([
            'apiKey' => 'test-key',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'currency' => 'AUD',
            'from' => new Address(['city' => 'Melbourne', 'stateProvince' => 'VIC', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['city' => 'Hobart', 'stateProvince' => 'TAS', 'postalCode' => '7000', 'countryCode' => 'AU']),
            'packages' => [
                new Package(['weight' => '1.25', 'length' => '20.2', 'width' => '15', 'height' => '5.5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }

    private function lastPayload(): array
    {
        return json_decode((string)$this->transport->lastRequest()->getBody(), true);
    }
}
