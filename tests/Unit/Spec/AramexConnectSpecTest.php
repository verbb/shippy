<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\AramexAustralia;
use verbb\shippy\carriers\AramexNewZealand;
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
 * Aramex Australia and New Zealand requests and responses, checked against an OpenAPI document written from the
 * aramexConnect API wiki (`aramex-connect/aramex-connect.json`). Aramex publishes no OpenAPI document of its own.
 */
class AramexConnectSpecTest extends TestCase
{
    use SpecAssertions;

    private FakeTransport $transport;

    public static function carrierProvider(): array
    {
        return [
            'Australia' => [AramexAustralia::class],
            'New Zealand' => [AramexNewZealand::class],
        ];
    }

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    /**
     * @dataProvider carrierProvider
     */
    public function testQuoteRequestMatchesTheSpec(string $carrierClass): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier($carrierClass);

        $spec->queueExample($this->transport, 'post', '/api/consignments/quote', 200);
        $response = $carrier->getRates($this->shipment());

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
        $this->assertCount(1, $response->getRates());
        $this->assertSame(11.55, (float)$response->getRates()[0]->getRate());
    }

    /**
     * @dataProvider carrierProvider
     */
    public function testQuoteErrorExampleIsReadable(string $carrierClass): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier($carrierClass);

        $spec->queueExample($this->transport, 'post', '/api/consignments/quote', 400);
        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame('PSC_LOC_MIS: Locality Mismatch detected (suggested: SYDNEY, THE ROCKS)', $response->getErrors()[0]);
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
        $this->assertSame('PSC_LOC_MIS', $response->getFailures()[0]->getCode());
    }

    /**
     * @dataProvider carrierProvider
     */
    public function testConsignRequestMatchesTheSpecAndItsDocumentedResponseGivesALabel(string $carrierClass): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier($carrierClass);

        // The documented consign response has only the consignment's ID, so its label number is looked up
        $spec->queueExample($this->transport, 'post', '/api/consignments', 200);
        $this->transport->queue(200, '%PDF-1.4 label', ['Content-Type' => 'application/pdf']);
        $spec->queueExample($this->transport, 'get', '/api/consignments/{id}', 200);

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Postage']));
        $requests = $this->transport->requests();

        $this->assertCount(4, $requests);

        foreach (array_slice($requests, 1) as $request) {
            $this->assertRequestMatchesSpec($spec, $request);
        }

        $this->assertStringEndsWith('/api/consignments/4321/labels', $requests[2]->getUri()->getPath());
        $this->assertStringEndsWith('/api/consignments/4321', $requests[3]->getUri()->getPath());
        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $response->getLabels());
        $this->assertSame('MP0012345678', $response->getLabels()[0]->getTrackingNumber());
        $this->assertSame('4321', (string)$response->getLabels()[0]->getLabelId());
        $this->assertSame('%PDF-1.4 label', base64_decode($response->getLabels()[0]->getLabelData()));
    }

    /**
     * @dataProvider carrierProvider
     */
    public function testTrackRequestMatchesTheSpecAndTheLatestScanWins(string $carrierClass): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier($carrierClass);

        $spec->queueExample($this->transport, 'get', '/api/track/label/{label}', 200);
        $response = $carrier->getTrackingStatus(['MP0012345678']);

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());

        $tracking = $response->getTracking()[0];
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking->getStatus());
        $this->assertSame('Signature Obtained', $tracking->getStatusDetail());
        $this->assertCount(3, $tracking->getDetails());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking->getDetails()[2]->getStatus());
        $this->assertSame('Sydney', $tracking->getDetails()[2]->getLocation());
    }

    private function spec(): Spec
    {
        return Spec::load('aramex-connect/aramex-connect.json', 'https://github.com/mindfulsoftware/myFastway.ApiClient/wiki');
    }

    private function carrier(string $carrierClass): AramexAustralia|AramexNewZealand
    {
        // Access tokens are cached per client ID, so use a unique one to consume the queued token
        $carrier = new $carrierClass([
            'clientId' => uniqid('aramex-spec-', true),
            'clientSecret' => 'secret',
            'httpHandler' => $this->transport->handler(),
        ]);

        $this->transport->queueJson(['access_token' => 'token', 'expires_in' => 3600, 'token_type' => 'Bearer']);

        return $carrier;
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address(['street1' => '1 Main St', 'city' => 'Melbourne', 'stateProvince' => 'VIC', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'phone' => '0400000000', 'email' => 'jane@example.com', 'street1' => '1 High St', 'city' => 'Sydney', 'stateProvince' => 'NSW', 'postalCode' => '2000', 'countryCode' => 'AU']),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
