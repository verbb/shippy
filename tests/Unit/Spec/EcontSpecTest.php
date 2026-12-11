<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use stdClass;
use verbb\shippy\carriers\Econt;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * Econt requests and the Econt fixtures, checked against Econt's published e-Econt OpenAPI file (`econt/openapi.json`,
 * "EEcont" 1.0.0, converted from YAML). The fixtures are recordings from Econt's demo system, apart from
 * `shipment-statuses-delivered.json` and `error-login.json`, which are built from the schema and a demo response.
 */
class EcontSpecTest extends TestCase
{
    use SpecAssertions;

    /**
     * Econt sends times as milliseconds since the epoch, where the spec declares date and time strings.
     */
    private const TIME_FIELDS = ['createdTime', 'sendTime', 'deliveryTime', 'expectedDeliveryDate', 'cdCollectedTime', 'cdPaidTime', 'time', 'normalBusinessHoursFrom', 'normalBusinessHoursTo', 'halfDayBusinessHoursFrom', 'halfDayBusinessHoursTo'];

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testFixturesMatchTheSpec(): void
    {
        $spec = $this->spec();

        $fixtures = [
            ['/Shipments/LabelService.createLabels.json', 200, 'calculate-labels.json'],
            ['/Shipments/LabelService.createLabels.json', 200, 'calculate-labels-error.json'],
            ['/Shipments/LabelService.createLabel.json', 200, 'create-label.json'],
            ['/Shipments/LabelService.createLabel.json', 400, 'error-invalid-city.json'],
            ['/Shipments/LabelService.createLabel.json', 400, 'error-login.json'],
            ['/Shipments/ShipmentService.getShipmentStatuses.json', 200, 'shipment-statuses.json'],
            ['/Shipments/ShipmentService.getShipmentStatuses.json', 200, 'shipment-statuses-delivered.json'],
            ['/Nomenclatures/AddressService.validateAddress.json', 200, 'validate-address.json'],
            ['/Nomenclatures/NomenclaturesService.getOffices.json', 200, 'offices.json'],
            ['/Nomenclatures/AddressService.getNearestOffices.json', 200, 'nearest-offices.json'],
        ];

        foreach ($fixtures as [$path, $status, $fixture]) {
            $this->assertResponseMatchesSpec($spec, 'post', $path, $status, $this->fixture($fixture), $this->knownMismatches($spec, $path, $status, $fixture));
        }
    }

    public function testRateRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier();
        $this->transport->queueFixture('econt/validate-address.json');
        $this->transport->queueFixture('econt/offices.json');
        $this->transport->queueFixture('econt/calculate-labels.json');

        $carrier->getRates($this->shipment());

        foreach ($this->transport->requests() as $request) {
            $this->assertRequestMatchesSpec($spec, $request);
        }
    }

    public function testLabelAndTrackingRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier();
        $this->transport->queueFixture('econt/create-label.json');
        $this->transport->queueFixture('econt/label.pdf', 200, ['Content-Type' => 'application/pdf']);
        $this->transport->queueFixture('econt/shipment-statuses.json');
        $this->transport->queueFixture('econt/nearest-offices.json');

        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'office']), [
            'pickupPoint' => new PickupPoint(['id' => '7020']),
            'requestCourierTimeFrom' => '10:00',
            'requestCourierTimeTo' => '17:00',
            'services' => ['cdAmount' => 25.5, 'cdType' => 'get', 'cdCurrency' => 'EUR'],
        ]);
        $carrier->getTrackingStatus(['1051604562639']);
        $carrier->getPickupPoints(new Address(['countryCode' => 'BG']), ['cityId' => 35]);

        $requests = $this->transport->requests();
        $this->assertCount(4, $requests);
        $this->assertRequestMatchesSpec($spec, $requests[0]);
        $this->assertRequestMatchesSpec($spec, $requests[2]);
        $this->assertRequestMatchesSpec($spec, $requests[3]);
    }


    // Private Methods
    // =========================================================================

    private function spec(): Spec
    {
        return Spec::load('econt/openapi.json', 'https://ee.econt.com/services/openapi.yaml');
    }

    private function fixture(string $name): mixed
    {
        return $this->withoutNulls(json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/econt/' . $name)));
    }

    /**
     * Econt sends unset fields as `null`, which the spec doesn't mark as nullable.
     */
    private function withoutNulls(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn($item) => $this->withoutNulls($item), $value);
        }

        if (is_object($value)) {
            $result = new stdClass();

            foreach (get_object_vars($value) as $key => $item) {
                if ($item !== null) {
                    $result->$key = $this->withoutNulls($item);
                }
            }

            return $result;
        }

        return $value;
    }

    /**
     * The validator's messages for Econt's known differences from its spec, which are expected. Times are integers,
     * and offices list the kinds of shipment they handle as `post`, `courier`, `cargo` and `pallet`, which aren't in
     * the spec's `ShipmentType` list.
     */
    private function knownMismatches(Spec $spec, string $path, int $status, string $fixture): array
    {
        return array_values(array_filter($spec->validateResponse('post', $path, $status, $this->fixture($fixture)), function(string $error) {
            if (preg_match('/\.shipmentTypes\[\d+\]: "(post|courier)" is not one of/', $error)) {
                return true;
            }

            foreach (self::TIME_FIELDS as $field) {
                if (preg_match('/\.' . $field . ': expected string, got \d+\.$/', $error)) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function carrier(): Econt
    {
        return new Econt([
            'username' => 'iasp-dev',
            'password' => '1Asp-dev',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'firstName' => 'Ivan', 'lastName' => 'Petrov', 'companyName' => 'Test Store', 'street1' => 'бул. Витоша 1',
                'city' => 'София', 'postalCode' => '1000', 'countryCode' => 'BG', 'phone' => '0888000000',
                'email' => 'store@example.com',
            ]),
            'to' => new Address([
                'firstName' => 'Maria', 'lastName' => 'Ivanova', 'street1' => 'пл. Свобода 6', 'city' => 'Русе',
                'postalCode' => '7000', 'countryCode' => 'BG', 'phone' => '0888000001',
            ]),
            'packages' => [
                new Package(['length' => '20', 'width' => '15', 'height' => '5', 'weight' => '0.5', 'dimensionUnit' => 'cm', 'weightUnit' => 'kg']),
            ],
        ]);
    }
}
