<?php
namespace verbb\shippy\tests\Unit\Spec;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use ReflectionClassConstant;
use ReflectionProperty;
use verbb\shippy\carriers\DPDBenelux;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\XsdSchema;

/**
 * DPD Benelux requests and fixtures, checked against the schemas in DPD's Shipper Webservice WSDLs. DPD Netherlands
 * and DPD Belux serve their own copies, which differ slightly, so each business unit is checked against its own. The
 * schemas inside each WSDL are saved as `dpd-benelux/<unit>/<Service>/xsd0.xsd`, with the shared Authentication
 * schema as `xsd1.xsd`.
 *
 * DPD's documentation has only a few examples, so the fixtures in `tests/fixtures/dpd-benelux/` are written to the
 * schema and checked against it here.
 */
class DPDBeneluxSpecTest extends TestCase
{
    private const SOURCES = [
        'nl' => 'https://wsshippertest.dpd.nl/soap/WSDL/',
        'be' => 'https://shipperadmintest.dpd.be/PublicApi/soap/WSDL/',
    ];

    private const SERVICES = [
        'LoginService' => 'LoginServiceV21',
        'ShipmentService' => 'ShipmentServiceV35',
        'ParcelShopFinderService' => 'ParcelShopFinderServiceV50',
        'ParcelLifeCycleService' => 'ParcelLifeCycleServiceV20',
    ];

    private FakeTransport $transport;
    private int $checked = 0;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();

        $cache = new ReflectionProperty(DPDBenelux::class, 'authTokenCache');

        // Private properties need this before PHP 8.1, and it's deprecated from PHP 8.5
        if (PHP_VERSION_ID < 80100) {
            $cache->setAccessible(true);
        }

        $cache->setValue(null, []);
    }

    public function testFixturesMatchTheSchema(): void
    {
        $fixtures = [
            'login-success.xml' => ['LoginServiceV21', 'getAuthResponse'],
            'login-error.xml' => ['LoginServiceV21', 'authenticationFault'],
            'expired-token.xml' => ['ShipmentServiceV35', 'authenticationFault'],
            'store-orders-success.xml' => ['ShipmentServiceV35', 'storeOrdersResponse'],
            'store-orders-fault.xml' => ['ShipmentServiceV35', 'storeOrdersResponse'],
            'tracking-delivered.xml' => ['ParcelLifeCycleServiceV20', 'getTrackingDataResponse'],
            'tracking-parcel-shop.xml' => ['ParcelLifeCycleServiceV20', 'getTrackingDataResponse'],
            'tracking-data-received.xml' => ['ParcelLifeCycleServiceV20', 'getTrackingDataResponse'],
            'tracking-error.xml' => ['ParcelLifeCycleServiceV20', 'faults'],
            'parcel-shops.xml' => ['ParcelShopFinderServiceV50', 'findParcelShopsResponse'],
            'parcel-shops-geo.xml' => ['ParcelShopFinderServiceV50', 'findParcelShopsByGeoDataResponse'],
            'parcel-shops-error.xml' => ['ParcelShopFinderServiceV50', 'faults'],
        ];

        foreach ($fixtures as $fixture => [$service, $element]) {
            $xml = (string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/dpd-benelux/' . $fixture);

            foreach (array_keys(self::SOURCES) as $unit) {
                $this->assertSame([], $this->schema($unit, $service)->validateXml($xml, $element), "{$fixture} ({$unit})");
            }
        }
    }

    public function testLabelRequestsMatchTheSchema(): void
    {
        foreach (array_keys(self::SOURCES) as $unit) {
            $carrier = $this->carrier(['businessUnit' => $unit]);
            $this->transport->queueFixture('dpd-benelux/login-success.xml');

            $shipments = [
                $this->shipment(),
                $this->shipment(['countryCode' => 'BE', 'postalCode' => '1000', 'city' => 'Brussel', 'street1' => 'Grote Markt 1']),
                $this->shipment(['countryCode' => 'US', 'stateProvince' => 'NY', 'postalCode' => '10118', 'city' => 'New York', 'street1' => '350 5th Avenue', 'companyName' => 'Test Inc.']),
            ];

            foreach ($shipments as $shipment) {
                foreach (array_keys($this->offeredServices($unit)) as $serviceCode) {
                    $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');

                    $response = $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), [
                        'pickupPoint' => '78765049525549',
                        'format' => 'pdf',
                        'size' => 'A4',
                    ]);

                    $this->assertSame([], $response->getErrors(), "{$serviceCode} ({$unit})");
                }
            }

            // Label options are Shipper Webservice fields, so they must still match the schema
            $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');
            $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Home']), [
                'format' => 'zpl',
                'printOptions' => ['startPosition' => 'LOWER_RIGHT'],
                'generalShipmentData' => [
                    'mpsCustomerReferenceNumber1' => 'ORDER-1001',
                    'recipient' => ['comment' => 'Ring twice', 'name2' => 'Reception'],
                ],
                'parcels' => ['customerReferenceNumber2' => 'Gift'],
                'productAndServiceData' => ['ageCheck' => true, 'saturdayDelivery' => true],
            ]);

            $this->assertRequestsMatchTheSchema();
        }
    }

    public function testTrackingAndPickupPointRequestsMatchTheSchema(): void
    {
        foreach (array_keys(self::SOURCES) as $unit) {
            $carrier = $this->carrier(['businessUnit' => $unit, 'authToken' => 'saved-token', 'depot' => '0522']);

            $this->transport->queueFixture('dpd-benelux/tracking-delivered.xml');
            $carrier->getTrackingStatus(['05220000000001']);

            $this->transport->queueFixture('dpd-benelux/parcel-shops.xml');
            $carrier->getPickupPoints(new Address(['street1' => 'Teststraat 10', 'postalCode' => '5688 HB', 'city' => 'Oirschot', 'countryCode' => 'NL']), ['limit' => 5, 'hideClosed' => true]);

            $this->transport->queueFixture('dpd-benelux/parcel-shops-geo.xml');
            $carrier->getPickupPoints(new Address(['countryCode' => 'BE']), ['latitude' => 50.85, 'longitude' => 4.35]);

            $this->assertCount($this->checked + 3, $this->transport->requests());
            $this->assertRequestsMatchTheSchema();
        }
    }

    public function testLabelSettingsAreSchemaValues(): void
    {
        foreach (array_keys(self::SOURCES) as $unit) {
            $enum = $this->schema($unit, 'ShipmentServiceV35')->toOpenApi()['components']['schemas']['StartPositionEnum']['enum'];

            $this->assertSame(['UPPER_LEFT', 'UPPER_RIGHT', 'LOWER_LEFT', 'LOWER_RIGHT'], $enum, $unit);
        }
    }

    public function testPickupPointTypesAreInVersionFiveOne(): void
    {
        // Version 5.0 has no pickup point type, so Shippy reads it only when DPD sends it
        foreach (array_keys(self::SOURCES) as $unit) {
            $this->assertArrayNotHasKey('pudoType', $this->schema($unit, 'ParcelShopFinderServiceV50')->toOpenApi()['components']['schemas']['parcelShop']['properties']);
            $this->assertArrayHasKey('pudoType', $this->schema($unit, 'ParcelShopFinderServiceV51')->toOpenApi()['components']['schemas']['parcelShop']['properties']);
        }
    }

    private function assertRequestsMatchTheSchema(): void
    {
        foreach (array_slice($this->transport->requests(), $this->checked) as $request) {
            [$unit, $service] = $this->locate($request);
            $operation = substr($request->getHeaderLine('SOAPAction'), strrpos($request->getHeaderLine('SOAPAction'), '/') + 1);
            $xml = (string)$request->getBody();
            $schema = $this->schema($unit, $service);

            $this->assertSame([], $schema->validateXml($xml, $operation), "{$operation} ({$unit})");

            if ($service !== 'LoginServiceV21') {
                $this->assertSame([], $schema->validateXml($xml, 'authentication'), "{$operation} authentication ({$unit})");
            }

            // The request element is in the service's namespace, and the SOAP action names it
            $document = new DOMDocument();
            $document->loadXML($xml);
            $element = (new DOMXPath($document))->query("//*[local-name()='{$operation}']")->item(0);
            $this->assertSame(substr($request->getHeaderLine('SOAPAction'), 0, -strlen($operation) - 1), $element->namespaceURI);
        }

        $this->checked = count($this->transport->requests());
    }

    /**
     * The services a business unit offers, with their DPD products.
     */
    private function offeredServices(string $unit): array
    {
        return (new ReflectionClassConstant(DPDBenelux::class, 'PRODUCTS'))->getValue()[$unit];
    }

    /**
     * The business unit and service a request was sent to.
     */
    private function locate(RequestInterface $request): array
    {
        $unit = str_ends_with($request->getUri()->getHost(), '.dpd.be') ? 'be' : 'nl';

        foreach (self::SERVICES as $path => $service) {
            if (str_contains($request->getUri()->getPath(), '/' . $path . '/')) {
                return [$unit, $service];
            }
        }

        $this->fail('Unknown service ' . $request->getUri());
    }

    private function schema(string $unit, string $service): XsdSchema
    {
        return XsdSchema::load("dpd-benelux/{$unit}/{$service}", self::SOURCES[$unit] . $service . '.wsdl');
    }

    private function carrier(array $config = []): DPDBenelux
    {
        return new DPDBenelux(array_replace([
            'delisId' => 'KD000000',
            'password' => 'secret-password',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(array $to = []): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'companyName' => 'Shippy Test B.V.',
                'street1' => 'Pakket Onderweg 1',
                'city' => 'Oirschot',
                'postalCode' => '5688 HB',
                'countryCode' => 'NL',
                'phone' => '+31612345678',
                'email' => 'sender@example.com',
            ]),
            'to' => new Address(array_replace([
                'firstName' => 'Test',
                'lastName' => 'Recipient',
                'email' => 'recipient@example.com',
                'phone' => '+31600000000',
                'street1' => 'Teststraat 12',
                'city' => 'Eindhoven',
                'postalCode' => '5656 AE',
                'countryCode' => 'NL',
            ], $to)),
            'packages' => [
                new Package(['weight' => '2.5', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm', 'reference' => 'ORDER-1001-1']),
                new Package(['weight' => '31.5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
