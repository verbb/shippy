<?php
namespace verbb\shippy\tests\Unit;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use verbb\shippy\carriers\Chronopost;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

/**
 * Chronopost rates (QuickCost), labels (Shipping), tracking (Tracking) and pickup points (relay point search).
 */
class ChronopostTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testCapabilitiesDependOnTheSettings(): void
    {
        $this->assertSame('Chronopost', Chronopost::getName());
        $this->assertTrue(Chronopost::supportsPickupPoints());
        $this->assertSame(['chrono-relais'], Chronopost::getPickupPointServiceCodes());
        $this->assertSame(array_keys(Chronopost::PRODUCT_CODES), array_keys(Chronopost::getServiceCodes()));
        $this->assertSame('https://www.chronopost.fr/tracking-no-cms/suivi-page?listeNumerosLT=XS000000001FR', Chronopost::getTrackingUrl('XS000000001FR'));

        // Tracking needs no credentials
        $carrier = new Chronopost();
        $this->assertFalse($carrier->canFetchRates());
        $this->assertFalse($carrier->canCreateLabels());
        $this->assertFalse($carrier->canFetchPickupPoints());
        $this->assertTrue($carrier->canFetchTrackingStatus());

        $carrier = new Chronopost(['accountNumber' => '12345678', 'password' => 'secret']);
        $this->assertTrue($carrier->canFetchRates());
        $this->assertTrue($carrier->canCreateLabels());
        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertSame(['pdf', 'zpl'], $carrier->getAvailableLabelFormats());

        // An account number needs its password
        $this->assertFalse((new Chronopost(['accountNumber' => '12345678']))->canCreateLabels());

        // A price table is enough for rates
        $this->assertTrue((new Chronopost(['priceTable' => ['rows' => []]]))->canFetchRates());
    }

    public function testOperationsWithoutCredentialsAreConfigurationFailures(): void
    {
        $carrier = new Chronopost(['httpHandler' => $this->transport->handler()]);
        $shipment = $this->shipment();

        $rates = $carrier->getRates($shipment);
        $this->assertSame([], $rates->getRates());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $rates->getFailures()[0]->getCategory());

        $labels = $carrier->getLabels($shipment, $this->rate($carrier, 'chrono-13'));
        $this->assertSame([], $labels->getLabels());
        $this->assertSame(['Chronopost labels need a Chronopost account number and password.'], $labels->getErrors());

        $points = $carrier->getPickupPoints(new Address(['countryCode' => 'FR', 'postalCode' => '75004']));
        $this->assertSame([], $points->getPickupPoints());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $points->getFailures()[0]->getCategory());

        $this->assertCount(0, $this->transport->requests());
    }

    public function testRatesComeFromQuickCost(): void
    {
        $this->queue('calculate-products.xml');

        $response = $this->carrier()->getRates($this->shipment());
        $rates = [];

        foreach ($response->getRates() as $rate) {
            $rates[$rate->getServiceCode()] = [$rate->getRate(), $rate->getCurrency(), $rate->getServiceName()];
        }

        // Chrono 13 BAL has no price on the route, and products Shippy doesn't list are left out
        $this->assertSame([
            'chrono-10' => ['25.20', 'EUR', 'Chrono 10'],
            'chrono-13' => ['17.40', 'EUR', 'Chrono 13'],
            'chrono-18' => ['14.70', 'EUR', 'Chrono 18'],
            'chrono-relais' => ['8.28', 'EUR', 'Chrono Relais'],
        ], $rates);

        $request = $this->transport->lastRequest();
        $this->assertSame('https://ws.chronopost.fr/quickcost-cxf/QuickcostServiceWS', (string)$request->getUri());
        $this->assertSame('', $request->getHeaderLine('SOAPAction'));
        $this->assertSame('12345678', $this->value($request, 'accountNumber'));
        $this->assertSame('secret', $this->value($request, 'password'));
        $this->assertSame('FR', $this->value($request, 'depCountryCode'));
        $this->assertSame('75001', $this->value($request, 'depZipCode'));
        $this->assertSame('75004', $this->value($request, 'arrZipCode'));
        $this->assertSame('Paris', $this->value($request, 'arrCity'));
        $this->assertSame('M', $this->value($request, 'type'));
        $this->assertSame('1.25', $this->value($request, 'weight'));
        $this->assertSame('30', $this->value($request, 'length'));
        $this->assertSame('20', $this->value($request, 'width'));
        $this->assertSame('10', $this->value($request, 'height'));
        $this->assertMatchesRegularExpression('#^\d{2}/\d{2}/\d{4}$#', $this->value($request, 'shippingDate'));
    }

    public function testRatesCanExcludeTax(): void
    {
        $this->queue('calculate-products.xml');

        $rates = $this->carrier(['includeTax' => false])->getRates($this->shipment())->getRates();

        $this->assertSame('14.50', $rates[1]->getRate());
        $this->assertSame('chrono-13', $rates[1]->getServiceCode());
    }

    public function testEachPackageIsQuotedAndTheTotalsAdded(): void
    {
        $this->queue('calculate-products.xml');
        $this->queue('calculate-products-second.xml');

        $shipment = $this->shipment();
        $shipment->addPackage(new Package(['length' => '20', 'width' => '20', 'height' => '20', 'weight' => '2', 'dimensionUnit' => 'cm', 'weightUnit' => 'kg']));

        $rates = $this->carrier()->getRates($shipment)->getRates();

        // Only the products quoted for both packages are offered, and `01` matches `1`
        $this->assertSame(['chrono-13', 'chrono-relais'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertSame('29.40', $rates[0]->getRate());
        $this->assertSame('14.28', $rates[1]->getRate());
        $this->assertCount(2, $this->transport->requests());
        $this->assertSame('2', $this->value($this->transport->lastRequest(), 'weight'));
    }

    public function testAPriceTableIsUsedInPlaceOfQuickCost(): void
    {
        $carrier = $this->carrier(['priceTable' => ['rows' => [
            ['service' => 'chrono-relais', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 6.5],
        ]]]);

        $rates = $carrier->getRates($this->shipment())->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('chrono-relais', $rates[0]->getServiceCode());
        $this->assertSame('EUR', $rates[0]->getCurrency());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testRateErrorsAreReported(): void
    {
        $this->queue('calculate-products-error.xml');

        $response = $this->carrier()->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(['3: Identifiant ou mot de passe incorrect'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
    }

    public function testLabelsAreCreated(): void
    {
        $this->queue('shipping.xml');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment('ORDER-1001'), $this->rate($carrier, 'chrono-13'));
        $labels = $response->getLabels();

        $this->assertCount(1, $labels);
        $this->assertSame('XS000000001FR', $labels[0]->getTrackingNumber());
        $this->assertSame('XS000000001FR', $labels[0]->getLabelId());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
        $this->assertStringStartsWith('%PDF', base64_decode($labels[0]->getLabelData()));
        $this->assertSame('CHRONO 13', $labels[0]->getResponse()['parcel']['serviceName']);
        $this->assertArrayNotHasKey('pdfEtiquette', $labels[0]->getResponse()['parcel']);
        $this->assertArrayNotHasKey('resultMultiParcelValue', $response->getResponse()['labels'][0]);

        $request = $this->transport->lastRequest();
        $this->assertSame('https://ws.chronopost.fr/shipping-cxf/ShippingServiceWS', (string)$request->getUri());
        $this->assertSame('12345678', $this->value($request, 'headerValue/accountNumber'));
        $this->assertSame('CHRFR', $this->value($request, 'headerValue/idEmit'));
        $this->assertSame('0', $this->value($request, 'headerValue/subAccount'));
        $this->assertSame('Boutique Exemple', $this->value($request, 'shipperValue/shipperName'));
        $this->assertSame('10 rue de Rivoli', $this->value($request, 'shipperValue/shipperAdress1'));
        $this->assertSame('Boutique Exemple', $this->value($request, 'customerValue/customerName'));
        $this->assertSame('N', $this->value($request, 'customerValue/printAsSender'));
        $this->assertSame('Claire Martin', $this->value($request, 'recipientValue/recipientName'));
        $this->assertNull($this->value($request, 'recipientValue/recipientName2'));
        $this->assertSame('5 rue du Bellay', $this->value($request, 'recipientValue/recipientAdress1'));
        $this->assertSame('Bâtiment B', $this->value($request, 'recipientValue/recipientAdress2'));
        $this->assertSame('0612345678', $this->value($request, 'recipientValue/recipientMobilePhone'));
        $this->assertSame('claire@example.com', $this->value($request, 'recipientValue/recipientEmail'));
        $this->assertSame('ORDER-1001', $this->value($request, 'refValue/shipperRef'));
        $this->assertNull($this->value($request, 'refValue/idRelais'));
        $this->assertSame('01', $this->value($request, 'skybillValue/productCode'));
        $this->assertSame('1.25', $this->value($request, 'skybillValue/weight'));
        $this->assertSame('KGM', $this->value($request, 'skybillValue/weightUnit'));
        $this->assertSame('30', $this->value($request, 'skybillValue/length'));
        $this->assertSame('THE', $this->value($request, 'skybillParamsValue/mode'));
        $this->assertSame('secret', $this->value($request, 'password'));
        $this->assertSame('1', $this->value($request, 'numberOfParcel'));
        $this->assertSame('N', $this->value($request, 'multiParcel'));
    }

    public function testEachPackageGetsItsOwnLabel(): void
    {
        $this->queue('shipping.xml');
        $this->queue('shipping.xml');

        $shipment = $this->shipment();
        $shipment->addPackage(new Package(['length' => '20', 'width' => '20', 'height' => '20', 'weight' => '2', 'dimensionUnit' => 'cm', 'weightUnit' => 'kg']));

        $carrier = $this->carrier(['subAccount' => '12']);
        $labels = $carrier->getLabels($shipment, $this->rate($carrier, 'chrono-18'))->getLabels();

        $this->assertCount(2, $labels);
        $this->assertCount(2, $this->transport->requests());
        $this->assertSame('16', $this->value($this->transport->lastRequest(), 'skybillValue/productCode'));
        $this->assertSame('12', $this->value($this->transport->lastRequest(), 'headerValue/subAccount'));
    }

    public function testLabelFormats(): void
    {
        $cases = [
            [['format' => 'pdf'], 'THE', 'application/pdf'],
            [['format' => 'pdf', 'size' => 'A4'], 'PDF', 'application/pdf'],
            [['format' => 'zpl'], 'Z2D', 'application/octet-stream'],
            [['format' => 'zpl', 'resolution' => 300], 'ZPL300', 'application/octet-stream'],
        ];

        foreach ($cases as [$options, $mode, $mime]) {
            $this->queue('shipping.xml');

            $carrier = $this->carrier();
            $labels = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'chrono-13'), $options)->getLabels();

            $this->assertSame($mode, $this->value($this->transport->lastRequest(), 'skybillParamsValue/mode'));
            $this->assertSame($mime, $labels[0]->getLabelMime());
        }
    }

    public function testOptionsAreMergedIntoTheRequest(): void
    {
        $this->queue('shipping.xml');

        $carrier = $this->carrier();
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'chrono-13'), [
            'skybillValue' => ['service' => '6', 'insuredValue' => '150'],
        ]);

        $request = $this->transport->lastRequest();
        $this->assertSame('6', $this->value($request, 'skybillValue/service'));
        $this->assertSame('150', $this->value($request, 'skybillValue/insuredValue'));
        $this->assertSame('01', $this->value($request, 'skybillValue/productCode'));
    }

    public function testChronoRelaisNeedsAPoint(): void
    {
        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'chrono-relais'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testChronoRelaisLabelsAreAddressedToThePoint(): void
    {
        $this->queue('shipping.xml');

        $carrier = $this->carrier();
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'chrono-relais'), [
            'pickupPoint' => new PickupPoint([
                'id' => '2953R',
                'name' => 'TABAC DU MARAIS',
                'address' => ['street1' => '12 RUE DE RIVOLI', 'city' => 'PARIS', 'postalCode' => '75004', 'countryCode' => 'FR'],
            ]),
        ]);

        $request = $this->transport->lastRequest();
        $this->assertSame('86', $this->value($request, 'skybillValue/productCode'));
        $this->assertSame('2953R', $this->value($request, 'refValue/idRelais'));
        $this->assertSame('2953R', $this->value($request, 'refValue/recipientRef'));
        $this->assertSame('TABAC DU MARAIS', $this->value($request, 'recipientValue/recipientName'));
        $this->assertSame('Claire Martin', $this->value($request, 'recipientValue/recipientName2'));
        $this->assertSame('Claire Martin', $this->value($request, 'recipientValue/recipientContactName'));
        $this->assertSame('12 RUE DE RIVOLI', $this->value($request, 'recipientValue/recipientAdress1'));
        $this->assertNull($this->value($request, 'recipientValue/recipientAdress2'));
        $this->assertSame('0612345678', $this->value($request, 'recipientValue/recipientMobilePhone'));

        // A point given by its ID keeps the customer's address
        $this->queue('shipping.xml');
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'chrono-relais'), ['pickupPoint' => '2953R']);

        $request = $this->transport->lastRequest();
        $this->assertSame('2953R', $this->value($request, 'refValue/idRelais'));
        $this->assertSame('Claire Martin', $this->value($request, 'recipientValue/recipientName'));
        $this->assertSame('5 rue du Bellay', $this->value($request, 'recipientValue/recipientAdress1'));
    }

    public function testLabelErrorsAreReported(): void
    {
        $this->queue('shipping-error.xml');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'chrono-13'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['33: Code postal destinataire invalide'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
    }

    public function testTracking(): void
    {
        $this->queue('track-delivered.xml');

        $response = (new Chronopost(['httpHandler' => $this->transport->handler()]))->getTrackingStatus(['XS000000001FR']);
        $tracking = $response->getTracking()[0];

        $this->assertSame('XS000000001FR', $tracking->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking->getStatus());
        $this->assertSame('Livraison effectuée', $tracking->getStatusDetail());

        // Events are sorted newest first
        $details = $tracking->getDetails();
        $this->assertSame(['D', 'TA', 'DC'], array_map(fn($detail) => $detail->getStatusDetail(), $details));
        $this->assertSame('Agence Paris 4 75004', $details[0]->getLocation());
        $this->assertSame('2026-12-09 11:15', $details[0]->getDate()->format('Y-m-d H:i'));
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $details[1]->getStatus());

        $request = $this->transport->lastRequest();
        $this->assertSame('https://ws.chronopost.fr/tracking-cxf/TrackingServiceWS', (string)$request->getUri());
        $this->assertSame('fr_FR', $this->value($request, 'language'));
        $this->assertSame('XS000000001FR', $this->value($request, 'skybillNumber'));
        $this->assertNull($this->value($request, 'password'));
    }

    public function testEachNumberIsTrackedSeparately(): void
    {
        $this->queue('track-in-transit.xml');
        $this->queue('track-not-found.xml');
        $this->queue('track-error.xml');

        $response = $this->carrier(['trackingLanguage' => 'en_GB'])->getTrackingStatus(['XS000000002FR', 'XS999999999FR', 'XS 000 000 003FR']);
        $tracking = $response->getTracking();

        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking[0]->getStatus());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[1]->getStatus());
        $this->assertSame(Tracking::STATUS_ERROR, $tracking[2]->getStatus());
        $this->assertSame('XS000000003FR', $tracking[2]->getTrackingNumber());
        $this->assertSame(['1: Erreur système'], $response->getErrors());
        $this->assertSame('XS000000003FR', $response->getFailures()[0]->getReference());
        $this->assertSame('en_GB', $this->value($this->transport->lastRequest(), 'language'));
    }

    public function testPickupPoints(): void
    {
        $this->queue('relay-points.xml');

        $response = $this->carrier()->getPickupPoints(new Address([
            'street1' => '5 rue du Bellay',
            'city' => 'Paris',
            'postalCode' => '75004',
            'countryCode' => 'fr',
        ]));

        // The inactive point is left out
        $points = $response->getPickupPoints();
        $this->assertCount(2, $points);

        $this->assertSame('2953R', $points[0]->getId());
        $this->assertSame('TABAC DU MARAIS', $points[0]->getName());
        $this->assertSame(PickupPoint::TYPE_SHOP, $points[0]->getType());
        $this->assertSame('12 RUE DE RIVOLI', $points[0]->getAddress()->getStreet1());
        $this->assertSame('75004', $points[0]->getAddress()->getPostalCode());
        $this->assertSame('FR', $points[0]->getAddress()->getCountryCode());
        $this->assertSame(48.855, $points[0]->getLatitude());
        $this->assertSame(350, $points[0]->getDistance());
        $this->assertSame(['day' => 1, 'open' => '09:00', 'close' => '12:30'], $points[0]->getOpeningHours()[0]);
        $this->assertSame(['day' => 6, 'open' => '10:00', 'close' => '13:00'], $points[0]->getOpeningHours()[6]);

        // Sunday is closed, so it has no hours
        $this->assertCount(7, $points[0]->getOpeningHours());

        // Coordinates can use a decimal comma
        $this->assertSame(2.3522, $points[1]->getLongitude());

        $request = $this->transport->lastRequest();
        $this->assertSame('https://ws.chronopost.fr/recherchebt-ws-cxf/PointRelaisServiceWS', (string)$request->getUri());
        $this->assertSame('12345678', $this->value($request, 'accountNumber'));
        $this->assertSame('5 rue du Bellay', $this->value($request, 'address'));
        $this->assertSame('FR', $this->value($request, 'countryCode'));
        $this->assertSame('T', $this->value($request, 'type'));
        $this->assertSame('86', $this->value($request, 'productCode'));
        $this->assertSame('10', $this->value($request, 'maxPointChronopost'));
        $this->assertSame('10', $this->value($request, 'maxDistanceSearch'));
        $this->assertSame('2.0', $this->value($request, 'version'));
        $this->assertNull($this->value($request, 'weight'));
        $this->assertMatchesRegularExpression('#^\d{2}/\d{2}/\d{4}$#', $this->value($request, 'shippingDate'));
    }

    public function testPickupPointOptions(): void
    {
        $this->queue('relay-points.xml');

        $response = $this->carrier(['password' => 'p&ss'])->getPickupPoints(new Address(['postalCode' => '1000', 'city' => 'Bruxelles', 'countryCode' => 'BE']), [
            'limit' => 1,
            'maxDistance' => 5,
            'weight' => 2000,
            'shippingDate' => '15/12/2026',
            'language' => 'EN',
        ]);

        $this->assertCount(1, $response->getPickupPoints());

        $request = $this->transport->lastRequest();
        $this->assertSame('1', $this->value($request, 'maxPointChronopost'));
        $this->assertSame('5', $this->value($request, 'maxDistanceSearch'));
        $this->assertSame('2000', $this->value($request, 'weight'));
        $this->assertSame('15/12/2026', $this->value($request, 'shippingDate'));
        $this->assertSame('EN', $this->value($request, 'language'));
        $this->assertSame('p&ss', $this->value($request, 'password'));
        $this->assertStringContainsString('<password>p&amp;ss</password>', (string)$request->getBody());
    }

    public function testPickupPointErrorsAreReported(): void
    {
        $this->queue('relay-error.xml');

        $response = $this->carrier()->getPickupPoints(new Address(['postalCode' => '75004', 'countryCode' => 'FR']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame(['2: Compte ou mot de passe invalide'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
    }

    public function testSoapFaultsAreReported(): void
    {
        $this->transport->queueFixture('chronopost/soap-fault.xml', 500, ['Content-Type' => 'text/xml']);

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'chrono-13'));

        $this->assertSame([], $response->getLabels());
        $this->assertContains('Unmarshalling Error: unexpected element', $response->getErrors());
    }


    // Private Methods
    // =========================================================================

    private function carrier(array $config = []): Chronopost
    {
        return new Chronopost(array_merge([
            'accountNumber' => '12345678',
            'password' => 'secret',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function queue(string $fixture): void
    {
        $this->transport->queueFixture('chronopost/' . $fixture, 200, ['Content-Type' => 'text/xml;charset=UTF-8']);
    }

    /**
     * The text of an element in a SOAP request, by its path under the operation, or `null` when it isn't sent.
     */
    private function value(RequestInterface $request, string $path): ?string
    {
        $document = new DOMDocument();
        $document->loadXML((string)$request->getBody());

        $query = '//*[local-name()="Body"]/*';

        foreach (explode('/', $path) as $name) {
            $query .= '/*[local-name()="' . $name . '"]';
        }

        $node = (new DOMXPath($document))->query($query)->item(0);

        return $node?->textContent;
    }

    private function rate(Chronopost $carrier, string $serviceCode): Rate
    {
        return new Rate([
            'carrier' => $carrier,
            'serviceCode' => $serviceCode,
            'serviceName' => Chronopost::getServiceCodes()[$serviceCode],
            'rate' => '17.40',
            'currency' => 'EUR',
        ]);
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

        $shipment->addPackage(new Package([
            'length' => '300',
            'width' => '200',
            'height' => '100',
            'weight' => '1250',
            'price' => '20',
            'reference' => $reference,
            'dimensionUnit' => 'mm',
            'weightUnit' => 'g',
        ]));

        return $shipment;
    }
}
