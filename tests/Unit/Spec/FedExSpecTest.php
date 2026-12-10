<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\FedEx;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * FedEx requests and FedEx's documented error examples, checked against the OpenAPI specs from developer.fedex.com:
 * Rates and Transit Times, Ship and Basic Integrated Visibility (tracking), each version 1.0.0 (`fedex/*.json`).
 *
 * FedEx's specs have no full success examples, so only requests and error responses are checked. Request bodies are
 * checked against each spec's full schema, as the bodies are also a `oneOf` of sample payloads that accept anything.
 */
class FedExSpecTest extends TestCase
{
    use SpecAssertions;

    private const SOURCE = 'https://developer.fedex.com/api/en-us/catalog.html';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRateRequestsMatchTheSpec(): void
    {
        $spec = $this->spec('RateQuotes-Resource.json');

        foreach ($this->shipments() as $name => $shipment) {
            $carrier = $this->carrier();
            $this->transport->queueJson(['output' => ['rateReplyDetails' => []]]);
            $carrier->getRates($shipment);

            $this->assertRequestMatchesSpec($spec, $this->lastRequestTo('rate/v1/rates/quotes'), $this->knownMismatches('rates', $name), [], 'Full_Schema_Quote_Rate');
        }
    }

    public function testShipRequestsMatchTheSpec(): void
    {
        $spec = $this->spec('Shipment-Resource.json');

        foreach ($this->shipments() as $name => $shipment) {
            $carrier = $this->carrier();
            $this->transport->queueJson(['errors' => [['code' => 'STOP', 'message' => 'Stop after the request']]], 400);
            $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => $name === 'international' ? 'INTERNATIONAL_PRIORITY' : 'FEDEX_GROUND', 'rate' => '10.00']));

            $this->assertRequestMatchesSpec($spec, $this->lastRequestTo('ship/v1/shipments'), $this->knownMismatches('ship', $name), [], 'Full_Schema_Ship');
        }
    }

    public function testTrackRequestMatchesTheSpec(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueJson(['output' => ['completeTrackResults' => []]]);
        $carrier->getTrackingStatus(['794843185271', '794843185272']);

        $this->assertRequestMatchesSpec($this->spec('TrackingNumbers-Resource.json'), $this->lastRequestTo('track/v1/trackingnumbers'), $this->knownMismatches('tracking', ''), [], 'Full_Schema_Tracking_Numbers');
    }

    public function testDocumentedErrorExamplesAreReported(): void
    {
        $operations = [
            ['RateQuotes-Resource.json', '/rate/v1/rates/quotes', fn(FedEx $carrier) => $carrier->getRates(current($this->shipments()))],
            ['TrackingNumbers-Resource.json', '/track/v1/trackingnumbers', fn(FedEx $carrier) => $carrier->getTrackingStatus(['794843185271'])],
        ];

        foreach ($operations as [$file, $path, $call]) {
            foreach ([400, 401, 404] as $status) {
                $carrier = $this->carrier();
                $example = $this->spec($file)->queueExample($this->transport, 'post', $path, $status);
                $response = $call($carrier);

                // Every documented error message reaches the response
                foreach ($example->errors as $error) {
                    $this->assertNotEmpty(array_filter($response->getErrors(), fn($message) => str_contains($message, $error->message)), "{$file} {$status}: {$error->message}");
                }
            }
        }
    }

    /**
     * Requests Shippy sends today that the spec doesn't allow, listed so new mismatches fail and fixed ones can be
     * removed. These are reported, not fixed, in this test.
     */
    private function knownMismatches(string $operation, string $shipment): array
    {
        $known = [];

        if ($operation === 'rates') {
            $known[] = '$.requestedShipment.shippingChargesPayment: is not defined in the spec.';
        }

        if ($operation === 'ship') {
            $known[] = '$.requestedShipment.labelSpecification.returnedDispositionDetail: expected string, got true.';
        }

        // International commodities send their weight and values as strings, and labels have no commercial invoice
        if ($shipment === 'international') {
            $known[] = '$.requestedShipment.customsClearanceDetail.commodities[0].weight.value: expected number, got "2.00".';
            $known[] = '$.requestedShipment.customsClearanceDetail.commodities[0].unitPrice.amount: expected number, got "50".';
            $known[] = '$.requestedShipment.customsClearanceDetail.commodities[0].customsValue.amount: expected number, got "50".';

            if ($operation === 'ship') {
                $known[] = '$.requestedShipment.customsClearanceDetail.commercialInvoice: is required.';
            }
        }

        // Weights and dimensions are sent as strings
        foreach ([0, 1] as $index) {
            $known[] = "\$.requestedShipment.requestedPackageLineItems[{$index}].weight.value: expected number, got \"2.00\".";

            foreach (['length' => 20, 'width' => 10, 'height' => 5] as $dimension => $value) {
                $known[] = "\$.requestedShipment.requestedPackageLineItems[{$index}].dimensions.{$dimension}: expected integer, got \"{$value}\".";
            }
        }

        return $known;
    }

    private function spec(string $file): Spec
    {
        return Spec::load('fedex/' . $file, self::SOURCE);
    }

    private function carrier(): FedEx
    {
        // Access tokens are cached per client ID, so each carrier needs its own to use its queued token
        $this->transport->queueJson(['access_token' => 'token', 'token_type' => 'bearer', 'expires_in' => 3599]);

        return new FedEx([
            'clientId' => uniqid('fedex-spec-', true),
            'clientSecret' => 'secret',
            'accountNumber' => '123456789',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function lastRequestTo(string $endpoint)
    {
        $requests = array_filter($this->transport->requests(), fn($request) => str_ends_with($request->getUri()->getPath(), '/' . $endpoint));

        return $requests ? end($requests) : null;
    }

    /**
     * @return Shipment[]
     */
    private function shipments(): array
    {
        $package = fn() => new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'price' => '50', 'weightUnit' => 'lb', 'dimensionUnit' => 'in']);
        $store = new Address(['firstName' => 'Store', 'companyName' => 'Acme', 'phone' => '9015550100', 'email' => 'store@example.com', 'street1' => '1 Main St', 'city' => 'Memphis', 'stateProvince' => 'TN', 'postalCode' => '38118', 'countryCode' => 'US']);

        return [
            'domestic' => new Shipment([
                'currency' => 'USD',
                'from' => $store,
                'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'phone' => '7045550100', 'street1' => '1 High St', 'street2' => 'Unit 2', 'city' => 'Charlotte', 'stateProvince' => 'NC', 'postalCode' => '28202', 'countryCode' => 'US']),
                'packages' => [$package(), $package()],
            ]),
            'international' => new Shipment([
                'currency' => 'USD',
                'from' => $store,
                'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'phone' => '4165550100', 'street1' => '1 King St W', 'city' => 'Toronto', 'stateProvince' => 'ON', 'postalCode' => 'M5V 2T6', 'countryCode' => 'CA']),
                'packages' => [$package()],
            ]),
        ];
    }
}
