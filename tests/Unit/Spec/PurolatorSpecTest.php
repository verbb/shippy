<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use verbb\shippy\carriers\Purolator;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * Purolator requests and fixtures, checked against the OpenAPI 3.0 documents in Purolator's API portal at
 * `ship.purolator.com/developer`: `purolator/authentication.json`, `estimate.json`, `shipping.json`,
 * `documents.json` and `tracking.json`.
 *
 * Purolator's sandbox differs from the documents in a few places, and Shippy follows the sandbox. Each difference is
 * named below, so the test still fails on a new one and passes once Purolator's documents catch up.
 */
class PurolatorSpecTest extends TestCase
{
    use SpecAssertions;

    private const SOURCE = 'https://ship.purolator.com/developer (sign in, then export each API\'s OpenAPI document)';

    /**
     * The token request takes only the grant type. The document also requires `scope`.
     */
    private const TOKEN_WITHOUT_SCOPE = '$.scope: is required.';

    /**
     * The estimate API takes the street lines as strings and the unit of measurement in capitals, as the shipping
     * API documents them. The estimate document shows `[{"Address": "..."}]` and `Imperial`.
     */
    private const ESTIMATE_STREET_AND_UNIT = '$: matches none of the oneOf schemas. Closest: $.outboundShipment.senderInformation.streetAddress[0]: expected object, got "100 King Street West". $.outboundShipment.receiverInformation.streetAddress[0]: expected object, got "%s". $.outboundShipment.shipmentInformation.unitOfMeasurement: "IMPERIAL" is not one of ["Metric", "Imperial"].';

    /**
     * Estimates come back as a list, where the document shows one object.
     */
    private const ESTIMATES_AS_A_LIST = '$: matches none of the oneOf schemas. Closest: $.outboundShipmentEstimates: expected object, got an array.';

    /**
     * Service IDs the shipping document names differently from the estimate document. The estimate document's names
     * are those estimates return, and those Purolator's older SOAP services use, so Shippy books labels with them.
     * Which names the shipping API takes is unverified.
     */
    private const RENAMED_IN_SHIPPING = [
        'PurolatorExpressU.S.12:00',
        'PurolatorExpressU.S.Envelope9AM',
        'PurolatorExpressU.S.Envelope10:30AM',
        'PurolatorExpressU.S.Envelope12:00',
        'PurolatorExpressU.S.Pack9AM',
        'PurolatorExpressU.S.Pack10:30AM',
        'PurolatorExpressU.S.Pack12:00',
        'PurolatorExpressU.S.Box9AM',
        'PurolatorExpressU.S.Box10:30AM',
        'PurolatorExpressU.S.Box12:00',
        'PurolatorExpressInternational12:00',
        'PurolatorExpressInternationalEnvelope9AM',
        'PurolatorExpressInternationalEnvelope10:30AM',
        'PurolatorExpressInternationalEnvelope12:00',
        'PurolatorExpressInternationalPack9AM',
        'PurolatorExpressInternationalPack10:30AM',
        'PurolatorExpressInternationalPack12:00',
        'PurolatorExpressInternationalBox9AM',
        'PurolatorExpressInternationalBox10:30AM',
        'PurolatorExpressInternationalBox12:00',
    ];

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testFixturesMatchTheSpec(): void
    {
        $estimate = $this->spec('estimate.json');
        $shipping = $this->spec('shipping.json');
        $documents = $this->spec('documents.json');
        $tracking = $this->spec('tracking.json');

        $this->assertResponseMatchesSpec($this->spec('authentication.json'), 'post', '/auth/v1/token', 200, $this->fixture('token.json'));
        $this->assertResponseMatchesSpec($estimate, 'post', '/rate/v1/shipment', 200, $this->fixture('estimate.json'), [self::ESTIMATES_AS_A_LIST]);
        $this->assertResponseMatchesSpec($estimate, 'post', '/rate/v1/shipment', 400, $this->fixture('estimate-error.json'));
        $this->assertResponseMatchesSpec($shipping, 'post', '/ship/v1/shipment', 200, $this->fixture('shipment-with-label.json'));
        $this->assertResponseMatchesSpec($shipping, 'post', '/ship/v1/shipment', 400, $this->fixture('shipment-error.json'));
        $this->assertResponseMatchesSpec($documents, 'post', '/ship/v1/documents', 200, $this->fixture('documents.json'));
        $this->assertResponseMatchesSpec($documents, 'post', '/ship/v1/documents', 200, $this->fixture('documents-pending.json'));

        // The sandbox sends tracking numbers as `{"value": 520000123456}` objects
        $this->assertResponseMatchesSpec($shipping, 'post', '/ship/v1/shipment', 200, $this->fixture('shipment-created.json'), [
            '$.shipmentDetails.shipmentPIN: expected string, got an object.',
            '$.shipmentDetails.packagePINs[0]: expected string, got an object.',
            '$.shipmentDetails.packagePINs[1]: expected string, got an object.',
        ]);

        // The sandbox lists each search result without its `pin`, with the shipments beside the results
        foreach (['tracking-out-for-delivery.json' => 1, 'tracking-delivered.json' => 2, 'tracking-not-found.json' => 1] as $fixture => $results) {
            $known = array_map(fn($index) => "\$.searchResult[{$index}].pin: is required.", range(0, $results - 1));
            $this->assertResponseMatchesSpec($tracking, 'post', '/track/v1/shipment', 200, $this->fixture($fixture), $known);
        }
    }

    public function testTheShippingExampleIsParsed(): void
    {
        $spec = $this->spec('shipping.json');

        $this->transport->queueFixture('purolator/token.json');
        $spec->queueExample($this->transport, 'post', '/ship/v1/shipment');
        $this->transport->queue(200, "%PDF-1.4\n", ['Content-Type' => 'application/pdf']);

        $response = $this->carrier()->getLabels($this->shipment(), new Rate(['serviceCode' => 'PurolatorExpress']));

        // The example's document is a URL, which is downloaded
        $this->assertSame([], $response->getErrors());
        $this->assertSame('329016612345', $response->getLabels()[0]->getTrackingNumber());
        $this->assertSame('https://example.com/documents/domestic-bol.pdf', (string)$this->transport->lastRequest()->getUri());
    }

    public function testTokenRequestsMatchTheSpec(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/estimate.json');

        $this->carrier()->getRates($this->shipment());

        $this->assertRequestMatchesSpec($this->spec('authentication.json'), $this->transport->requests()[0], [self::TOKEN_WITHOUT_SCOPE]);
    }

    public function testEstimateRequestsMatchTheSpec(): void
    {
        $spec = $this->spec('estimate.json');

        $shipments = [
            [$this->shipment(), '111 Wellington Street'],
            [$this->shipment(['street1' => '350 5th Avenue', 'city' => 'New York', 'stateProvince' => 'NY', 'postalCode' => '10118', 'countryCode' => 'US']), '350 5th Avenue'],
            [$this->shipment(['street1' => '10 Downing Street', 'city' => 'London', 'stateProvince' => '', 'postalCode' => 'SW1A 2AA', 'countryCode' => 'GB']), '10 Downing Street'],
            [$this->shipment([], [new Package(['weight' => '0.2', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm'])]), '111 Wellington Street'],
        ];

        foreach ($shipments as [$shipment, $street]) {
            $this->transport->queueFixture('purolator/token.json');
            $this->transport->queueFixture('purolator/estimate.json');

            $this->carrier()->getRates($shipment);

            $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest(), [sprintf(self::ESTIMATE_STREET_AND_UNIT, $street)]);
        }
    }

    public function testShippingRequestsMatchTheSpec(): void
    {
        $shipping = $this->spec('shipping.json');
        $documents = $this->spec('documents.json');

        $labelOptions = [
            [],
            ['format' => 'pdf', 'size' => '4x6'],
            ['shipmentOptions' => ['SaturdayDelivery' => 'true', 'ResidentialSignatureDomestic' => true], 'shipmentDate' => '2026-12-14'],
            ['outboundShipment' => ['customerReferenceInformation' => ['shipmentReference1' => 'ORDER-1001'], 'pickupType' => 'PRESCHEDULED']],
        ];

        $shippingServices = $this->findEnum($shipping->getDocument(), 'serviceId', 'PurolatorExpress');

        foreach (array_keys(Purolator::getServiceCodes()) as $serviceCode) {
            foreach ($labelOptions as $options) {
                $this->transport->queueFixture('purolator/token.json');
                $this->transport->queueFixture('purolator/shipment-created.json');
                $this->transport->queueFixture('purolator/documents.json');

                $this->carrier()->getLabels($this->shipment(), new Rate(['serviceCode' => $serviceCode]), $options);

                [, $create, $documentRequest] = $this->transport->requests();
                $known = [];

                // Labels are booked with the estimate's service ID, which the shipping document names differently
                if (!in_array($serviceCode, $shippingServices, true)) {
                    $this->assertContains($serviceCode, self::RENAMED_IN_SHIPPING);
                    $known[] = '$.outboundShipment.shipmentInformation.serviceId: "' . $serviceCode . '" is not one of [' . implode(', ', array_map('json_encode', array_slice($shippingServices, 0, 12))) . ', …].';
                }

                $this->assertRequestMatchesSpec($shipping, $create, $known);
                $this->assertRequestMatchesSpec($documents, $documentRequest);

                $this->transport = new FakeTransport();
            }
        }
    }

    public function testTrackingRequestsMatchTheSpec(): void
    {
        $this->transport->queueFixture('purolator/token.json');
        $this->transport->queueFixture('purolator/tracking-delivered.json');

        $this->carrier()->getTrackingStatus(['520000223451', '5200 0022 3469']);

        $this->assertRequestMatchesSpec($this->spec('tracking.json'), $this->transport->lastRequest());
    }

    public function testServiceCodesAreTheSpecsCourierServices(): void
    {
        $shipping = $this->spec('shipping.json')->getDocument();
        $estimate = $this->spec('estimate.json')->getDocument();

        $shippingServices = $this->findEnum($shipping, 'serviceId', 'PurolatorExpress');
        $estimateServices = $this->findEnum($estimate, 'serviceId', 'PurolatorExpress');

        $serviceCodes = array_keys(Purolator::getServiceCodes());
        sort($serviceCodes);
        sort($estimateServices);

        // Rates return the estimate document's service IDs, so Shippy lists those
        $this->assertSame($estimateServices, $serviceCodes);

        // The shipping document renames the time-definite U.S. and international services, and adds Purolator Standard
        $this->assertSame(self::RENAMED_IN_SHIPPING, array_values(array_diff(array_keys(Purolator::getServiceCodes()), $shippingServices)));
        $this->assertSame(['PurolatorStandard'], array_values(array_diff($shippingServices, $serviceCodes, $this->renamedServiceCodes())));
    }

    /**
     * The shipping document's names for the services in `RENAMED_IN_SHIPPING`, such as `PurolatorExpressBoxU.S.9AM`
     * for `PurolatorExpressU.S.Box9AM`.
     */
    private function renamedServiceCodes(): array
    {
        return array_map(function(string $serviceCode) {
            $serviceCode = str_replace('12:00', '12PM', $serviceCode);

            return preg_replace('/^PurolatorExpress(U\\.S\\.|International)(Envelope|Pack|Box)/', 'PurolatorExpress$2$1', $serviceCode);
        }, self::RENAMED_IN_SHIPPING);
    }

    public function testDocumentTypesAndOptionsAreSpecValues(): void
    {
        $shipping = $this->spec('shipping.json')->getDocument();

        $documentTypes = $this->findEnum($shipping, 'documentType', 'DomesticBillOfLading');
        $this->assertContains('DomesticBillOfLading', $documentTypes);
        $this->assertContains('DomesticBillOfLadingThermal', $documentTypes);

        $optionIds = $this->findEnum($shipping, 'optionId', 'SaturdayDelivery');
        $this->assertContains('SaturdayDelivery', $optionIds);
        $this->assertContains('HoldForPickup', $optionIds);
    }

    /**
     * The values of the first enum found for a property, where the enum contains a given value.
     */
    private function findEnum(array $node, string $property, string $contains): array
    {
        foreach ($node as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            if ($key === $property && in_array($contains, $value['enum'] ?? $value['items']['enum'] ?? [], true)) {
                return $value['enum'] ?? $value['items']['enum'];
            }

            if ($found = $this->findEnum($value, $property, $contains)) {
                return $found;
            }
        }

        return [];
    }

    private function spec(string $file): Spec
    {
        return Spec::load('purolator/' . $file, self::SOURCE);
    }

    private function fixture(string $file): mixed
    {
        // The validator reads JSON objects as objects
        return json_decode(file_get_contents(dirname(__DIR__, 2) . '/fixtures/purolator/' . $file));
    }

    private function carrier(): Purolator
    {
        return new Purolator([
            // Tokens are cached for each client, so every carrier gets its own
            'clientId' => uniqid('spec-client-', true),
            'clientSecret' => 'client-secret',
            'apiKey' => 'api-key-123',
            'accountNumber' => '9999999999',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function shipment(array $to = [], ?array $packages = null): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'firstName' => 'Sam',
                'lastName' => 'Sender',
                'companyName' => 'Shippy Test Inc.',
                'street1' => '100 King Street West',
                'city' => 'Toronto',
                'stateProvince' => 'ON',
                'postalCode' => 'M5X 1A9',
                'countryCode' => 'CA',
                'phone' => '416-555-0100',
            ]),
            'to' => new Address(array_replace([
                'firstName' => 'Jane',
                'lastName' => 'Doe',
                'street1' => '111 Wellington Street',
                'city' => 'Ottawa',
                'stateProvince' => 'ON',
                'postalCode' => 'K1A 0A9',
                'countryCode' => 'CA',
                'phone' => '613-555-0199',
            ], $to)),
            'packages' => $packages ?? [
                new Package(['weight' => '2.2', 'length' => '11.5', 'width' => '8.5', 'height' => '6', 'weightUnit' => 'lb', 'dimensionUnit' => 'in', 'reference' => 'ORDER-1001-1', 'description' => 'Books']),
                new Package(['weight' => '31.5', 'length' => '24', 'width' => '18', 'height' => '18', 'weightUnit' => 'lb', 'dimensionUnit' => 'in']),
            ],
        ]);
    }
}
