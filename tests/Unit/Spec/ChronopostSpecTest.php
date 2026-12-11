<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\Chronopost;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\XsdSchema;

/**
 * Chronopost requests and fixtures, checked against the schemas in the WSDLs Chronopost publishes for its QuickCost,
 * Shipping, Tracking and relay point web services (`chronopost/QuickCost`, `chronopost/Shipping`,
 * `chronopost/Tracking` and `chronopost/PointRelais`).
 */
class ChronopostSpecTest extends TestCase
{
    private const QUICKCOST_SOURCE = 'https://ws.chronopost.fr/quickcost-cxf/QuickcostServiceWS?wsdl';
    private const SHIPPING_SOURCE = 'https://ws.chronopost.fr/shipping-cxf/ShippingServiceWS?wsdl';
    private const TRACKING_SOURCE = 'https://ws.chronopost.fr/tracking-cxf/TrackingServiceWS?wsdl';
    private const POINT_RELAIS_SOURCE = 'https://ws.chronopost.fr/recherchebt-ws-cxf/PointRelaisServiceWS?wsdl';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRateRequestsAndFixturesMatchTheSchema(): void
    {
        $xsd = XsdSchema::load('chronopost/QuickCost', self::QUICKCOST_SOURCE);

        $this->queue('calculate-products.xml');
        $this->carrier()->getRates($this->shipment());

        $this->assertSame([], $xsd->validateXml((string)$this->transport->lastRequest()->getBody(), 'calculateProducts'));

        foreach (['calculate-products.xml', 'calculate-products-second.xml', 'calculate-products-error.xml'] as $fixture) {
            $this->assertSame([], $xsd->validateXml($this->fixture($fixture), 'calculateProductsResponse'), $fixture);
        }
    }

    public function testLabelRequestsAndFixturesMatchTheSchema(): void
    {
        $xsd = XsdSchema::load('chronopost/Shipping', self::SHIPPING_SOURCE);

        $cases = [
            [[], 'chrono-13', []],
            [['subAccount' => '12'], 'chrono-classic', ['format' => 'zpl', 'resolution' => 300]],
            [[], 'chrono-relais', ['pickupPoint' => new PickupPoint([
                'id' => '2953R',
                'name' => 'TABAC DU MARAIS',
                'address' => ['street1' => '12 RUE DE RIVOLI', 'city' => 'PARIS', 'postalCode' => '75004', 'countryCode' => 'FR'],
            ])]],
            [[], 'chrono-relais', ['pickupPoint' => '2953R']],
        ];

        foreach ($cases as [$config, $serviceCode, $options]) {
            $this->queue('shipping.xml');

            $carrier = $this->carrier($config);
            $carrier->getLabels($this->shipment('ORDER-1001'), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options);

            $this->assertSame([], $xsd->validateXml((string)$this->transport->lastRequest()->getBody(), 'shippingMultiParcelV5'), $serviceCode);
        }

        foreach (['shipping.xml', 'shipping-error.xml'] as $fixture) {
            $this->assertSame([], $xsd->validateXml($this->fixture($fixture), 'shippingMultiParcelV5Response'), $fixture);
        }
    }

    public function testTrackingRequestsAndFixturesMatchTheSchema(): void
    {
        $xsd = XsdSchema::load('chronopost/Tracking', self::TRACKING_SOURCE);

        $this->queue('track-delivered.xml');
        $this->carrier()->getTrackingStatus(['XS000000001FR']);

        $this->assertSame([], $xsd->validateXml((string)$this->transport->lastRequest()->getBody(), 'trackSkybillV2'));

        foreach (['track-delivered.xml', 'track-in-transit.xml', 'track-not-found.xml', 'track-error.xml'] as $fixture) {
            $this->assertSame([], $xsd->validateXml($this->fixture($fixture), 'trackSkybillV2Response'), $fixture);
        }
    }

    public function testPickupPointRequestsAndFixturesMatchTheSchema(): void
    {
        $xsd = XsdSchema::load('chronopost/PointRelais', self::POINT_RELAIS_SOURCE);

        foreach ([[], ['limit' => 3, 'weight' => 2000, 'maxDistance' => 5]] as $options) {
            $this->queue('relay-points.xml');
            $this->carrier()->getPickupPoints(new Address(['street1' => '5 rue du Bellay', 'city' => 'Paris', 'postalCode' => '75004', 'countryCode' => 'FR']), $options);

            $this->assertSame([], $xsd->validateXml((string)$this->transport->lastRequest()->getBody(), 'recherchePointChronopostInter'));
        }

        foreach (['relay-points.xml', 'relay-error.xml'] as $fixture) {
            $this->assertSame([], $xsd->validateXml($this->fixture($fixture), 'recherchePointChronopostInterResponse'), $fixture);
        }
    }


    // Private Methods
    // =========================================================================

    private function fixture(string $name): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/chronopost/' . $name);
    }

    private function queue(string $fixture): void
    {
        $this->transport->queueFixture('chronopost/' . $fixture, 200, ['Content-Type' => 'text/xml;charset=UTF-8']);
    }

    private function carrier(array $config = []): Chronopost
    {
        return new Chronopost(array_merge([
            'accountNumber' => '12345678',
            'password' => 'secret',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(string $reference = ''): Shipment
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

        $shipment->addPackage(new Package(['length' => '300', 'width' => '200', 'height' => '100', 'weight' => '1250', 'reference' => $reference, 'dimensionUnit' => 'mm', 'weightUnit' => 'g']));

        return $shipment;
    }
}
