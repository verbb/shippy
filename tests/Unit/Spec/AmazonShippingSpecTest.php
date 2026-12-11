<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\AmazonShipping;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * Amazon Shipping requests, fixtures and Amazon's own response examples, checked against Amazon's Shipping API v2
 * model from https://github.com/amzn/selling-partner-api-models at commit 040090b166546e0a5b03ed454581fdac880d609b,
 * converted from Swagger 2.0. The model isn't committed, so these tests need it in the `SHIPPY_SPECS` folder as
 * `amazon-shipping/shippingV2.json`, and are skipped without it.
 *
 * The model's response examples leave out the `payload` that wraps every Selling Partner API result, and differ from
 * its schemas in places, so they're parsed but not validated. The fixtures, in the shapes of Amazon's tutorials, are
 * validated instead.
 */
class AmazonShippingSpecTest extends TestCase
{
    use SpecAssertions;

    private const SOURCE = 'https://github.com/amzn/selling-partner-api-models/blob/main/models/shipping-api-model/shippingV2.json';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRateRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();

        foreach (['US', 'GB'] as $country) {
            $carrier = $this->carrier($country);
            $this->transport->queueFixture('amazon-shipping/rates-us.json');
            $carrier->getRates($this->shipment($country));

            $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
        }
    }

    public function testPurchaseRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();

        foreach ([[], ['format' => 'zpl', 'resolution' => 203], ['format' => 'png']] as $options) {
            $carrier = $this->carrier('GB');
            $this->transport->queueFixture('amazon-shipping/rates-uk.json');
            $this->transport->queueFixture('amazon-shipping/purchase-shipment.json');

            $carrier->getLabels($this->shipment('GB'), $this->rate($carrier, 'SWA-UK-PREM'), $options + [
                'pickupPoint' => '00000000-0000-4000-8000-000000000001',
            ]);

            $requests = $this->apiRequests();
            $this->assertRequestMatchesSpec($spec, $requests[0]);
            $this->assertRequestMatchesSpec($spec, $requests[1]);
        }
    }

    public function testTrackingRequestMatchesTheSpec(): void
    {
        $carrier = $this->carrier('GB');
        $this->transport->queueFixture('amazon-shipping/tracking-in-transit.json');

        $carrier->getTrackingStatus(['TBA000000000001']);

        $this->assertRequestMatchesSpec($this->spec(), $this->transport->lastRequest());
    }

    public function testAccessPointRequestMatchesTheSpec(): void
    {
        $carrier = $this->carrier('GB');
        $this->transport->queueFixture('amazon-shipping/access-points.json');

        $carrier->getPickupPoints(new Address(['postalCode' => 'WC2N 5DN', 'countryCode' => 'GB']));

        $this->assertRequestMatchesSpec($this->spec(), $this->transport->lastRequest());
    }

    public function testFixturesMatchTheResponseSchemas(): void
    {
        $fixtures = [
            ['post', '/shipping/v2/shipments/rates', 200, 'rates-us.json'],
            ['post', '/shipping/v2/shipments/rates', 200, 'rates-uk.json'],
            ['post', '/shipping/v2/shipments/rates', 200, 'rates-uk-second-package.json'],
            ['post', '/shipping/v2/shipments/rates', 200, 'rates-uk-ineligible.json'],
            ['post', '/shipping/v2/shipments/rates', 400, 'rates-invalid-request.json'],
            ['post', '/shipping/v2/shipments', 200, 'purchase-shipment.json'],
            ['post', '/shipping/v2/shipments', 400, 'purchase-shipment-token-expired.json'],
            ['get', '/shipping/v2/tracking', 200, 'tracking-in-transit.json'],
            ['get', '/shipping/v2/tracking', 200, 'tracking-returned.json'],
            ['get', '/shipping/v2/tracking', 404, 'tracking-not-found.json'],
            ['get', '/shipping/v2/accessPoints', 200, 'access-points.json'],
        ];

        // The model types `driveTime` as an integer, but Amazon's counter tutorial and its own example send "0.0"
        $known = [
            '$.payload.accessPointsMap.HELIX[0].accessibilityAttributes.driveTime: expected integer, got "0.0".',
            '$.payload.accessPointsMap.HELIX[1].accessibilityAttributes.driveTime: expected integer, got "0.0".',
        ];

        foreach ($fixtures as [$method, $path, $status, $fixture]) {
            $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/amazon-shipping/' . $fixture));

            $this->assertResponseMatchesSpec($this->spec(), $method, $path, $status, $data, $known);
        }
    }

    public function testTheSpecsRateExampleIsParsed(): void
    {
        $carrier = $this->carrier('US');
        $this->spec()->queueExample($this->transport, 'post', '/shipping/v2/shipments/rates');

        $rates = $carrier->getRates($this->shipment('US'))->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('FOORSID', $rates[0]->getServiceCode());
        $this->assertSame('FOO RS ID', $rates[0]->getServiceName());
        $this->assertSame('7.00', $rates[0]->getRate());
        $this->assertSame('USD', $rates[0]->getCurrency());
        $this->assertSame('6DCCEDD3FF961C15FEB94F342D41C', $rates[0]->getResponse()['packages'][0]['requestToken']);
    }

    public function testTheSpecsPurchaseExampleIsParsed(): void
    {
        $carrier = $this->carrier('US');
        $this->spec()->queueExample($this->transport, 'post', '/shipping/v2/shipments/rates');
        $this->spec()->queueExample($this->transport, 'post', '/shipping/v2/shipments');

        $response = $carrier->getLabels($this->shipment('US'), $this->rate($carrier, 'FOORSID'), ['format' => 'png']);
        $labels = $response->getLabels();

        // The example's rate offers PNG and ZPL, at 4 × 6 inches
        $purchase = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame('F4B68849F969E239FF9FCA9C12E35', $purchase['rateId']);
        $this->assertSame('6DCCEDD3FF961C15FEB94F342D41C', $purchase['requestToken']);
        $this->assertSame('PNG', $purchase['requestedDocumentSpecification']['format']);

        // The example gives the tracking ID as a number
        $this->assertCount(1, $labels);
        $this->assertSame('1578648261977', $labels[0]->getTrackingNumber());
        $this->assertSame('87852211788104', $labels[0]->getLabelId());
        $this->assertSame('image/png', $labels[0]->getLabelMime());
    }

    public function testTheSpecsTrackingExampleIsParsed(): void
    {
        $carrier = $this->carrier('GB');
        $this->spec()->queueExample($this->transport, 'get', '/shipping/v2/tracking');

        $tracking = $carrier->getTrackingStatus(['23AA47DE2B3B6'])->getTracking()[0];

        // The parcel couldn't be delivered, and its return was delivered
        $this->assertSame(Tracking::STATUS_RETURN_TO_SENDER, $tracking->getStatus());
        $this->assertCount(3, $tracking->getDetails());
        $this->assertSame('EX33 2JL GB', $tracking->getDetails()[0]->getLocation());
    }

    public function testTheSpecsAccessPointExampleIsParsed(): void
    {
        $carrier = $this->carrier('GB');
        $this->spec()->queueExample($this->transport, 'get', '/shipping/v2/accessPoints');

        $points = $carrier->getPickupPoints(new Address(['postalCode' => 'EX33 2JL', 'countryCode' => 'GB']))->getPickupPoints();

        $this->assertCount(1, $points);
        $this->assertSame('00046c4b-bb0a-4c03-831e-5633e142f16a', $points[0]->getId());
        $this->assertSame(PickupPoint::TYPE_SHOP, $points[0]->getType());
        $this->assertSame('Exeter Road', $points[0]->getAddress()->getStreet1());
        $this->assertSame('EX332JL', $points[0]->getAddress()->getPostalCode());
        $this->assertSame(51.1076671, $points[0]->getLatitude());
        $this->assertNotEmpty($points[0]->getOpeningHours());
    }


    private function spec(): Spec
    {
        return Spec::load('amazon-shipping/shippingV2.json', self::SOURCE);
    }

    private function carrier(string $country): AmazonShipping
    {
        // Each carrier has its own refresh token, so its token response is queued first
        $this->transport->queueJson(['access_token' => 'Atza|test-access-token', 'token_type' => 'bearer', 'expires_in' => 3600]);

        return new AmazonShipping([
            'clientId' => 'amzn1.application-oa2-client.test',
            'clientSecret' => 'test-secret',
            'refreshToken' => 'Atzr|' . uniqid('', true),
            'shippingBusinessId' => $country === 'US' ? AmazonShipping::BUSINESS_US : AmazonShipping::BUSINESS_UK,
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function apiRequests(): array
    {
        return array_values(array_filter($this->transport->requests(), fn($request) => $request->getUri()->getHost() !== 'api.amazon.com'));
    }

    private function shipment(string $country): Shipment
    {
        $addresses = [
            'US' => [
                ['firstName' => 'Shippy', 'lastName' => 'Test', 'street1' => '400 Broad Street', 'city' => 'Seattle', 'stateProvince' => 'WA', 'postalCode' => '98109', 'countryCode' => 'US', 'phone' => '2065550100'],
                ['firstName' => 'Test', 'lastName' => 'Customer', 'street1' => '350 5th Avenue', 'street2' => 'Floor 2', 'city' => 'New York', 'stateProvince' => 'NY', 'postalCode' => '10118', 'countryCode' => 'US', 'email' => 'customer@example.com'],
            ],
            'GB' => [
                ['firstName' => 'Shippy', 'lastName' => 'Test', 'companyName' => 'Shippy Live Test', 'street1' => 'Trafalgar Square', 'city' => 'London', 'postalCode' => 'WC2N 5DN', 'countryCode' => 'GB', 'phone' => '02070000000', 'email' => 'live-test@example.com'],
                ['firstName' => 'Test', 'lastName' => 'Customer', 'street1' => '253 High Street', 'city' => 'Edinburgh', 'postalCode' => 'EH1 1YJ', 'countryCode' => 'GB', 'email' => 'customer@example.com', 'phone' => '01310000000'],
            ],
        ];

        $shipment = new Shipment([
            'from' => new Address($addresses[$country][0]),
            'to' => new Address($addresses[$country][1]),
            'currency' => $country === 'US' ? 'USD' : 'GBP',
        ]);

        $shipment->addPackage(new Package([
            'weight' => '1500',
            'length' => '30',
            'width' => '20',
            'height' => '10',
            'price' => '40',
            'weightUnit' => 'g',
            'dimensionUnit' => 'cm',
            'reference' => 'ORDER-1001',
            'description' => 'Cotton T-shirts',
        ]));

        $shipment->getPackagesForCarrier(new AmazonShipping());

        return $shipment;
    }

    private function rate(AmazonShipping $carrier, string $serviceCode): Rate
    {
        return new Rate([
            'carrier' => $carrier,
            'serviceCode' => $serviceCode,
            'serviceName' => $serviceCode,
            'rate' => '5.20',
        ]);
    }
}
