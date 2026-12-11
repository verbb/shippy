<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\MondialRelay;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\XsdSchema;

/**
 * Mondial Relay requests and fixtures, checked against the schema in API1's WSDL (`mondial-relay/api1`) and the
 * request XSD Mondial Relay publishes for API2's shipment creation (`mondial-relay/api2`).
 */
class MondialRelaySpecTest extends TestCase
{
    private const API1_SOURCE = 'https://api.mondialrelay.com/Web_Services.asmx?WSDL';
    private const API2_SOURCE = 'https://www.mondialrelay.com/media/51911/Mondial-Relay-Shipment-API-.Request.1.0.xsd';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testPickupPointRequestsAndFixturesMatchTheSchema(): void
    {
        $xsd = XsdSchema::load('mondial-relay/api1', self::API1_SOURCE);

        $cases = [
            [],
            ['latitude' => 48.8566, 'longitude' => 2.3522, 'weight' => 1.25, 'service' => 'point-relais-xl', 'maxDistance' => 20, 'delay' => 2, 'limit' => 30],
            ['id' => '20034'],
        ];

        foreach ($cases as $options) {
            $this->queue('point-search.xml');
            $this->carrier()->getPickupPoints(new Address(['postalCode' => '75004', 'countryCode' => 'FR']), $options);

            $this->assertSame([], $xsd->validateXml((string)$this->transport->lastRequest()->getBody(), 'WSI4_PointRelais_Recherche'));
        }

        foreach (['point-search.xml', 'point-search-empty.xml', 'point-search-error.xml'] as $fixture) {
            $this->assertSame([], $xsd->validateXml($this->fixture($fixture), 'WSI4_PointRelais_RechercheResponse'), $fixture);
        }
    }

    public function testTrackingRequestsAndFixturesMatchTheSchema(): void
    {
        $xsd = XsdSchema::load('mondial-relay/api1', self::API1_SOURCE);

        $this->queue('tracing-in-transit.xml');
        $this->carrier()->getTrackingStatus(['96408887']);

        $this->assertSame([], $xsd->validateXml((string)$this->transport->lastRequest()->getBody(), 'WSI2_TracingColisDetaille'));

        foreach (['tracing-in-transit.xml', 'tracing-delivered.xml', 'tracing-recorded.xml', 'tracing-unknown.xml', 'tracing-security-error.xml'] as $fixture) {
            $this->assertSame([], $xsd->validateXml($this->fixture($fixture), 'WSI2_TracingColisDetailleResponse'), $fixture);
        }
    }

    public function testLabelRequestsMatchTheSchema(): void
    {
        $xsd = XsdSchema::load('mondial-relay/api2', self::API2_SOURCE);

        $pickupPoint = new PickupPoint([
            'id' => '020034',
            'address' => ['street1' => '12 RUE DE RIVOLI', 'city' => 'PARIS', 'postalCode' => '75004', 'countryCode' => 'FR'],
        ]);

        $cases = [
            ['point-relais', ['pickupPoint' => $pickupPoint, 'format' => 'zpl']],
            ['point-relais-xl', ['pickupPoint' => '066974', 'format' => 'zpl']],
            ['home-delivery', ['format' => 'zpl', 'size' => 'A4']],
            ['home-delivery', [
                'format' => 'zpl',
                'collectionMode' => 'REL',
                'collectionLocation' => 'FR-020034',
                'content' => 'Livres',
                'deliveryInstruction' => 'Code porte 1234',
                'customerNo' => 'CUS1234',
                'options' => ['ASS' => '3'],
            ]],
        ];

        foreach ($cases as [$serviceCode, $options]) {
            $this->queue('shipment-zpl.xml');

            $carrier = $this->carrier();
            $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options);

            $this->assertSame([], $xsd->validateXml((string)$this->transport->lastRequest()->getBody(), 'ShipmentCreationRequest'), $serviceCode);
        }
    }


    // Private Methods
    // =========================================================================

    private function fixture(string $name): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/mondial-relay/' . $name);
    }

    private function queue(string $fixture): void
    {
        $this->transport->queueFixture('mondial-relay/' . $fixture, 200, ['Content-Type' => 'text/xml; charset=utf-8']);
    }

    private function carrier(): MondialRelay
    {
        return new MondialRelay([
            'merchantId' => 'BDTEST13',
            'privateKey' => 'TestAPI1key',
            'apiLogin' => 'shop@business-api.mondialrelay.com',
            'apiPassword' => 'secret',
            'customerId' => 'BDTEST',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function shipment(): Shipment
    {
        $shipment = new Shipment([
            'from' => new Address([
                'companyName' => 'Boutique Exemple',
                'street1' => '10 rue de Rivoli',
                'city' => 'Paris',
                'postalCode' => '75001',
                'countryCode' => 'FR',
                'email' => 'shop@example.com',
                'phone' => '0140000000',
            ]),
            'to' => new Address([
                'firstName' => 'Claire',
                'lastName' => 'Martin',
                'street1' => '5 rue du Bellay',
                'street2' => 'Bâtiment B',
                'city' => 'Paris',
                'postalCode' => '75004',
                'countryCode' => 'FR',
                'email' => 'claire@example.com',
                'phone' => '0612345678',
            ]),
        ]);

        $shipment->addPackage(new Package(['length' => '300', 'width' => '200', 'height' => '100', 'weight' => '1250', 'price' => '49.90', 'reference' => 'ORDER-1001', 'dimensionUnit' => 'mm', 'weightUnit' => 'g']));

        return $shipment;
    }
}
