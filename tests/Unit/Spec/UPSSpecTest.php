<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\UPS;
use verbb\shippy\models\Address;
use verbb\shippy\models\Label;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * UPS requests, and the UPS fixtures, checked against UPS's published OpenAPI specs (`tests/specs/ups/`, trimmed from
 * https://github.com/UPS-API/api-documentation at commit 08140093b5f2adb99fb574bc870b42aebe8aa524, MIT licence).
 *
 * UPS publishes request examples but no response examples, so responses are checked through the fixtures.
 */
class UPSSpecTest extends TestCase
{
    use SpecAssertions;

    private const SOURCE = 'https://github.com/UPS-API/api-documentation';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRateRequestsMatchTheSpec(): void
    {
        $spec = Spec::load('ups/Rating.json', self::SOURCE);

        $errors = [];

        foreach ($this->shipments() as $shipment) {
            $carrier = $this->carrier();
            $this->transport->queueJson(['RateResponse' => ['Response' => ['ResponseStatus' => ['Code' => '1']], 'RatedShipment' => []]]);
            $carrier->getRates($shipment);

            $errors = array_merge($errors, $spec->validateRequest($this->transport->lastRequest()));
            $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest(), $this->knownRateMismatches());
        }

        $this->assertKnownMismatchesStillOccur($this->knownRateMismatches(), $errors);
    }

    public function testShipRequestsMatchTheSpec(): void
    {
        $spec = Spec::load('ups/Shipping.json', self::SOURCE);

        $errors = [];

        foreach ($this->shipments() as $shipment) {
            $carrier = $this->carrier();
            $this->transport->queueFixture('ups/ship-two-packages.json');
            $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => '03', 'serviceName' => 'UPS Ground', 'rate' => '10.00']));

            $errors = array_merge($errors, $spec->validateRequest($this->transport->requests()[1]));
            $this->assertRequestMatchesSpec($spec, $this->transport->requests()[1], $this->knownShipMismatches());
        }

        $this->assertKnownMismatchesStillOccur($this->knownShipMismatches(), $errors);
    }

    public function testThermalLabelRequestsMatchTheSpec(): void
    {
        $spec = Spec::load('ups/Shipping.json', self::SOURCE);
        $carrier = $this->carrier();

        $this->transport->queueFixture('ups/ship-two-packages.json');
        $carrier->getLabels($this->shipments()['domestic'], new Rate(['carrier' => $carrier, 'serviceCode' => '03', 'serviceName' => 'UPS Ground', 'rate' => '10.00']), ['format' => Label::FORMAT_ZPL]);

        // ZPL labels send the `LabelStockSize` the spec requires
        $known = array_values(array_diff($this->knownShipMismatches(), ['$.ShipmentRequest.LabelSpecification.LabelStockSize: is required.']));

        $this->assertRequestMatchesSpec($spec, $this->transport->requests()[1], $known);
    }

    public function testTrackRequestMatchesTheSpec(): void
    {
        $spec = Spec::load('ups/Tracking.json', self::SOURCE);
        $carrier = $this->carrier();

        $this->transport->queueFixture('ups/track-statuses.json');
        $carrier->getTrackingStatus(['1Z023E2X0214323462']);

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
    }

    public function testFixturesMatchTheResponseSchemas(): void
    {
        $fixtures = [
            ['ups/Shipping.json', 'post', '/shipments/{version}/ship', 200, 'ship-two-packages.json'],
            ['ups/Tracking.json', 'get', '/track/v1/details/{inquiryNumber}', 200, 'track-statuses.json'],
            ['ups/Tracking.json', 'get', '/track/v1/details/{inquiryNumber}', 404, 'track-not-found.json'],
        ];

        // The spec gives `BillingWeight.Weight` a minimum length of 8, which UPS's own weights such as "6.0" don't meet
        $known = ['$.ShipmentResponse.ShipmentResults.BillingWeight.Weight: "6.0" is shorter than 8 characters.'];

        foreach ($fixtures as [$file, $method, $path, $status, $fixture]) {
            $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/ups/' . $fixture));

            $this->assertResponseMatchesSpec(Spec::load($file, self::SOURCE), $method, $path, $status, $data, $known);
        }
    }

    /**
     * Rules in UPS's Rating spec that UPS's own examples, field descriptions or real requests show it doesn't enforce.
     * Shippy leaves these requests as they are, so only a new mismatch fails.
     */
    private function knownRateMismatches(): array
    {
        return [
            // The spec requires `Request.RequestOption` but doesn't define it, because the option is the `{requestoption}`
            // path (`Shop`). UPS's examples send only an optional `TransactionReference`, and rate requests without
            // `Request` returned rates in production (verbb/postie#129).
            '$.RateRequest.Request: is required.',

            // UPS's own "Rate with Dry Ice" example leaves out the weight unit's description, and the verbb/postie#129
            // production request returned rates without either description.
            '$.RateRequest.Shipment.Package[0].Dimensions.UnitOfMeasurement.Description: is required.',
            '$.RateRequest.Shipment.Package[0].PackageWeight.UnitOfMeasurement.Description: is required.',
            '$.RateRequest.Shipment.Package[1].Dimensions.UnitOfMeasurement.Description: is required.',
            '$.RateRequest.Shipment.Package[1].PackageWeight.UnitOfMeasurement.Description: is required.',

            // The Rating spec says the shipper's state code length "is not validated", and the Shipping spec accepts up
            // to 5 characters for the same addresses.
            '$.RateRequest.Shipment.ShipTo.Address.StateProvinceCode: "NSW" is longer than 2 characters.',
        ];
    }

    /**
     * Rules in UPS's Shipping spec that UPS's own examples or field descriptions contradict.
     */
    private function knownShipMismatches(): array
    {
        return [
            // Most of UPS's Shipping examples, such as "Multi-Piece Shipping" and "Billing Third Party", send
            // `ShipFrom.EMailAddress`.
            '$.ShipmentRequest.Shipment.ShipFrom.EMailAddress: is not defined in the spec.',

            // Every one of UPS's Shipping examples sends `ShipmentCharge` as a single object.
            '$.ShipmentRequest.Shipment.PaymentInformation.ShipmentCharge: expected array, got an object.',

            // `LabelStockSize` is only for EPL2, ZPL and SPL labels, by its own description, and Shippy sends it for
            // those. These requests are for GIF labels, which most of UPS's examples send without it.
            '$.ShipmentRequest.LabelSpecification.LabelStockSize: is required.',
        ];
    }

    private function assertKnownMismatchesStillOccur(array $known, array $errors): void
    {
        $this->assertSame([], array_values(array_diff($known, $errors)), 'These known mismatches no longer occur, so remove them from the list.');
    }

    private function carrier(): UPS
    {
        // Access tokens are cached per client ID, so each carrier needs its own to use its queued token
        $this->transport->queueJson(['token_type' => 'Bearer', 'access_token' => 'test-token', 'expires_in' => '14399', 'status' => 'approved']);

        return new UPS([
            'clientId' => uniqid('ups-spec-', true),
            'clientSecret' => 'test-secret',
            'accountNumber' => 'A1B2C3',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    /**
     * @return Shipment[]
     */
    private function shipments(): array
    {
        $package = fn() => new Package(['weight' => '3', 'width' => '10', 'length' => '20', 'height' => '5', 'price' => '50', 'weightUnit' => 'lb', 'dimensionUnit' => 'in']);
        $store = new Address(['firstName' => 'Store', 'companyName' => 'Acme', 'phone' => '4045550100', 'email' => 'store@example.com', 'street1' => '1 Main St', 'city' => 'Atlanta', 'stateProvince' => 'GA', 'postalCode' => '30004', 'countryCode' => 'US', 'isResidential' => true]);

        return [
            'domestic' => new Shipment([
                'currency' => 'USD',
                'from' => $store,
                'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'phone' => '7045550100', 'street1' => '1 High St', 'street2' => 'Unit 2', 'city' => 'Charlotte', 'stateProvince' => 'NC', 'postalCode' => '28202', 'countryCode' => 'US', 'isResidential' => true]),
                'packages' => [$package()],
            ]),
            'two packages' => new Shipment([
                'currency' => 'USD',
                'from' => $store,
                'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'street1' => '1 High St', 'city' => 'Charlotte', 'stateProvince' => 'NC', 'postalCode' => '28202', 'countryCode' => 'US']),
                'packages' => [$package(), $package()],
            ]),
            'international' => new Shipment([
                'currency' => 'USD',
                'from' => $store,
                'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'phone' => '0400000000', 'street1' => '1 George St', 'city' => 'Sydney', 'stateProvince' => 'NSW', 'postalCode' => '2000', 'countryCode' => 'AU']),
                'packages' => [$package()],
            ]),
        ];
    }
}
