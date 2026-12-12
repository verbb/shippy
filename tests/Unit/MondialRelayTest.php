<?php
namespace verbb\shippy\tests\Unit;

use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use verbb\shippy\Shippy;
use verbb\shippy\carriers\MondialRelay;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

/**
 * Mondial Relay pickup points and tracking (API1), labels (API2) and price table rates.
 */
class MondialRelayTest extends TestCase
{
    private const API1_URL = 'https://api.mondialrelay.com/Web_Services.asmx';
    private const SANDBOX_URL = 'https://connect-api-sandbox.mondialrelay.com/api/shipment';
    private const PRODUCTION_URL = 'https://connect-api.mondialrelay.com/api/shipment';
    private const PRIVATE_KEY = 'Pr1vate&Key<test>';
    private const API_PASSWORD = 'api2-pa$$word';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    protected function tearDown(): void
    {
        Shippy::setLogger(new NullLogger());
    }

    public function testCapabilitiesDependOnTheSettings(): void
    {
        $this->assertSame('Mondial Relay', MondialRelay::getName());
        $this->assertTrue(MondialRelay::supportsPickupPoints());
        $this->assertSame(['point-relais', 'point-relais-xl'], MondialRelay::getPickupPointServiceCodes());
        $this->assertSame(array_keys(MondialRelay::DELIVERY_MODES), array_keys(MondialRelay::getServiceCodes()));
        $this->assertSame('https://www.mondialrelay.fr/suivi-de-colis/?numeroExpedition=96408887', MondialRelay::getTrackingUrl('96408887'));

        $carrier = new MondialRelay();
        $this->assertFalse($carrier->canFetchRates());
        $this->assertFalse($carrier->canFetchTrackingStatus());
        $this->assertFalse($carrier->canFetchPickupPoints());
        $this->assertFalse($carrier->canCreateLabels());
        $this->assertSame([], $carrier->getAvailableLabelFormats());

        // API1 covers pickup points and tracking, and API2 labels
        $carrier = new MondialRelay(['merchantId' => 'BDTEST13', 'privateKey' => 'TestAPI1key']);
        $this->assertTrue($carrier->canFetchTrackingStatus());
        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertFalse($carrier->canCreateLabels());

        $carrier = new MondialRelay(['apiLogin' => 'shop@business-api.mondialrelay.com', 'apiPassword' => 'secret', 'customerId' => 'BDTEST']);
        $this->assertTrue($carrier->canCreateLabels());
        $this->assertFalse($carrier->canFetchTrackingStatus());
        $this->assertSame(['pdf', 'zpl'], $carrier->getAvailableLabelFormats());

        // Labels need all three API2 settings
        $this->assertFalse((new MondialRelay(['apiLogin' => 'shop', 'apiPassword' => 'secret']))->canCreateLabels());

        $this->assertTrue((new MondialRelay(['priceTable' => ['rows' => []]]))->canFetchRates());
        $this->assertTrue($carrier->isPickupPointService('point-relais-xl'));
        $this->assertFalse($carrier->isPickupPointService('home-delivery'));
    }

    public function testOperationsWithoutCredentialsAreConfigurationFailures(): void
    {
        $carrier = new MondialRelay(['httpHandler' => $this->transport->handler()]);
        $shipment = $this->shipment();

        $rates = $carrier->getRates($shipment);
        $this->assertSame([], $rates->getRates());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $rates->getFailures()[0]->getCategory());

        $tracking = $carrier->getTrackingStatus(['96408887']);
        $this->assertSame([], $tracking->getTracking());
        $this->assertSame(['Mondial Relay tracking needs an API1 merchant code and private key.'], $tracking->getErrors());

        $labels = $carrier->getLabels($shipment, $this->rate($carrier, 'home-delivery'));
        $this->assertSame([], $labels->getLabels());
        $this->assertSame(['Mondial Relay labels need an API2 login, password and customer ID.'], $labels->getErrors());

        $points = $carrier->getPickupPoints(new Address(['countryCode' => 'FR', 'postalCode' => '75004']));
        $this->assertSame([], $points->getPickupPoints());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $points->getFailures()[0]->getCategory());

        $this->assertCount(0, $this->transport->requests());
    }

    public function testRatesComeFromThePriceTableInEuros(): void
    {
        $carrier = $this->carrier([
            'priceTable' => [
                'rows' => [
                    ['service' => 'point-relais', 'countries' => ['domestic'], 'maxWeight' => 5, 'price' => 4.4],
                    ['service' => 'home-delivery', 'countries' => ['FR', 'BE'], 'maxWeight' => 5, 'price' => 8.9],
                    ['service' => 'express', 'countries' => ['domestic'], 'maxWeight' => 5, 'price' => 1],
                ],
            ],
        ]);

        $rates = [];

        foreach ($carrier->getRates($this->shipment())->getRates() as $rate) {
            $rates[$rate->getServiceCode()] = [(float)$rate->getRate(), $rate->getCurrency()];
        }

        // Rows for services Mondial Relay doesn't have are ignored
        $this->assertSame(['point-relais' => [4.4, 'EUR'], 'home-delivery' => [8.9, 'EUR']], $rates);
        $this->assertCount(0, $this->transport->requests());
    }

    public function testPickupPointsAreFoundByPostcode(): void
    {
        $this->queue('point-search.xml');

        $response = $this->carrier()->getPickupPoints(new Address(['street1' => '5 rue du Bellay', 'city' => 'Paris', 'postalCode' => '75004', 'countryCode' => 'fr']));
        $points = $response->getPickupPoints();

        $request = $this->transport->lastRequest();
        $this->assertSame(self::API1_URL, (string)$request->getUri());
        $this->assertSame('"http://www.mondialrelay.fr/webservice/WSI4_PointRelais_Recherche"', $request->getHeaderLine('SOAPAction'));
        $this->assertStringContainsString('text/xml', $request->getHeaderLine('Content-Type'));

        $parameters = $this->parameters($request);
        $this->assertSame(['Enseigne', 'Pays', 'NumPointRelais', 'Ville', 'CP', 'Latitude', 'Longitude', 'Taille', 'Poids', 'Action', 'DelaiEnvoi', 'RayonRecherche', 'TypeActivite', 'NombreResultats', 'Security'], array_keys($parameters));
        $this->assertSame('BDTEST13', $parameters['Enseigne']);
        $this->assertSame('FR', $parameters['Pays']);
        $this->assertSame('75004', $parameters['CP']);
        $this->assertSame('', $parameters['Latitude']);
        $this->assertSame('10', $parameters['NombreResultats']);

        // The security code signs every value in order, followed by the private key, which is never sent
        $this->assertSame(strtoupper(md5('BDTEST13FR7500410' . self::PRIVATE_KEY)), $parameters['Security']);
        $this->assertStringNotContainsString('Pr1vate', (string)$request->getBody());

        $this->assertSame([], $response->getErrors());
        $this->assertCount(2, $points);

        $shop = $points[0];
        $this->assertSame('020034', $shop->getId());
        $this->assertSame('TABAC DU MARAIS', $shop->getName());
        $this->assertNull($shop->getType());
        $this->assertSame('12 RUE DE RIVOLI', $shop->getAddress()->getStreet1());
        $this->assertSame('PARIS', $shop->getAddress()->getCity());
        $this->assertSame('75004', $shop->getAddress()->getPostalCode());
        $this->assertSame('FR', $shop->getAddress()->getCountryCode());
        $this->assertSame(48.8551, $shop->getLatitude());
        $this->assertSame(2.358, $shop->getLongitude());
        $this->assertSame(350, $shop->getDistance());
        $this->assertSame($this->carrier()->getHandle(), $shop->getCarrier()->getHandle());

        // Two ranges on Monday, one on other days, and a closed Sunday left out
        $this->assertSame([
            ['day' => 1, 'open' => '09:00', 'close' => '12:30'],
            ['day' => 1, 'open' => '14:00', 'close' => '19:00'],
            ['day' => 2, 'open' => '09:00', 'close' => '19:00'],
            ['day' => 3, 'open' => '09:00', 'close' => '19:00'],
            ['day' => 4, 'open' => '09:00', 'close' => '19:00'],
            ['day' => 5, 'open' => '09:00', 'close' => '19:00'],
            ['day' => 6, 'open' => '10:00', 'close' => '13:00'],
        ], $shop->getOpeningHours());

        // Both name lines are joined, coordinates can use a decimal comma, and a locker opens around the clock
        $locker = $points[1];
        $this->assertSame('LOCKER HOTEL DE VILLE MONDIAL RELAY', $locker->getName());
        $this->assertSame('HALL B', $locker->getAddress()->getStreet2());
        $this->assertSame(48.8566, $locker->getLatitude());
        $this->assertSame(2.3522, $locker->getLongitude());
        $this->assertSame([
            ['day' => 1, 'open' => '00:00', 'close' => '23:59'],
            ['day' => 2, 'open' => '00:00', 'close' => '23:59'],
        ], $locker->getOpeningHours());
    }

    public function testPickupPointSearchOptions(): void
    {
        $this->queue('point-search.xml');

        $response = $this->carrier()->getPickupPoints(new Address(['postalCode' => '75004', 'countryCode' => 'FR']), [
            'latitude' => 48.8566,
            'longitude' => -2.3522,
            'weight' => 1.25,
            'service' => 'point-relais-xl',
            'maxDistance' => 20,
            'delay' => 2,
            'limit' => 50,
        ]);

        $parameters = $this->parameters($this->transport->lastRequest());

        // Coordinates replace the postcode, written as Mondial Relay's format asks
        $this->assertSame('', $parameters['CP']);
        $this->assertSame('48.8566000', $parameters['Latitude']);
        $this->assertSame('-02.3522000', $parameters['Longitude']);
        $this->assertSame('1250', $parameters['Poids']);
        $this->assertSame('24L', $parameters['Action']);
        $this->assertSame('2', $parameters['DelaiEnvoi']);
        $this->assertSame('20', $parameters['RayonRecherche']);
        $this->assertSame('30', $parameters['NombreResultats']);
        $this->assertSame(strtoupper(md5('BDTEST13FR48.8566000-02.3522000125024L22030' . self::PRIVATE_KEY)), $parameters['Security']);
        $this->assertCount(2, $response->getPickupPoints());

        // One point is looked up by its number, and Mondial Relay's own search type wins over the service
        $this->queue('point-search.xml');
        $this->carrier()->getPickupPoints(new Address(['postalCode' => '75004', 'countryCode' => 'FR']), ['id' => 'FR-20034', 'action' => 'apm', 'service' => 'point-relais-xl', 'limit' => 1]);

        $parameters = $this->parameters($this->transport->lastRequest());
        $this->assertSame('020034', $parameters['NumPointRelais']);
        $this->assertSame('APM', $parameters['Action']);
    }

    public function testPickupPointsAreLimited(): void
    {
        $this->queue('point-search.xml');

        $points = $this->carrier()->getPickupPoints(new Address(['postalCode' => '75004', 'countryCode' => 'FR']), ['limit' => 1])->getPickupPoints();

        $this->assertCount(1, $points);
        $this->assertSame('1', $this->parameters($this->transport->lastRequest())['NombreResultats']);
    }

    public function testNoPickupPointsIsNotAnError(): void
    {
        $this->queue('point-search-empty.xml');

        $response = $this->carrier()->getPickupPoints(new Address(['postalCode' => '75004', 'countryCode' => 'FR']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame([], $response->getErrors());
    }

    public function testAWrongSecurityCodeIsAnAuthenticationFailure(): void
    {
        $this->queue('point-search-error.xml');

        $response = $this->carrier()->getPickupPoints(new Address(['postalCode' => '75004', 'countryCode' => 'FR']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame(['Mondial Relay status 97: Incorrect security key'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
        $this->assertSame('97', $response->getFailures()[0]->getCode());
        $this->assertSame(Failure::OPERATION_PICKUP_POINTS, $response->getFailures()[0]->getOperation());
    }

    public function testSecurityCodeMatchesMondialRelaysWorkedExample(): void
    {
        $this->queue('tracing-in-transit.xml');

        // Mondial Relay's guide signs `BDTEST13`, `12345678` and `FR`, the tracking request's own parameters, with the
        // test key it published before September 2024
        $this->carrier(['privateKey' => 'PrivateK'])->getTrackingStatus(['12345678']);

        $parameters = $this->parameters($this->transport->lastRequest());
        $this->assertSame(['Enseigne' => 'BDTEST13', 'Expedition' => '12345678', 'Langue' => 'FR', 'Security' => '33DA5F122DAA40241087CC7845BEA4B1'], $parameters);
        $this->assertSame('"http://www.mondialrelay.fr/webservice/WSI2_TracingColisDetaille"', $this->transport->lastRequest()->getHeaderLine('SOAPAction'));
    }

    public function testTrackingInTransit(): void
    {
        $this->queue('tracing-in-transit.xml');

        $response = $this->carrier(['culture' => 'en-GB'])->getTrackingStatus(['9640 8887']);
        $tracking = $response->getTracking()[0];

        $this->assertSame('EN', $this->parameters($this->transport->lastRequest())['Langue']);
        $this->assertSame('96408887', $this->parameters($this->transport->lastRequest())['Expedition']);
        $this->assertSame([], $response->getErrors());
        $this->assertSame('96408887', $tracking->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking->getStatus());
        $this->assertSame("COLIS EN COURS D'ACHEMINEMENT", $tracking->getStatusDetail());

        // Empty rows are left out, and events are newest first
        $details = $tracking->getDetails();
        $this->assertCount(3, $details);
        $this->assertSame('COLIS EN COURS DE LIVRAISON', $details[0]->getDescription());
        $this->assertSame('PARIS', $details[0]->getLocation());
        $this->assertSame('2026-12-10 06:15', $details[0]->getDate()->format('Y-m-d H:i'));
        $this->assertSame('Europe/Paris', $details[0]->getDate()->getTimezone()->getName());
        $this->assertSame('RECEPTION DES DONNEES', $details[2]->getDescription());
        $this->assertNull($details[2]->getLocation());
    }

    public function testTrackingStatuses(): void
    {
        $this->queue('tracing-delivered.xml');
        $this->queue('tracing-recorded.xml');

        $response = $this->carrier()->getTrackingStatus(['96408887', '96408888']);
        [$delivered, $recorded] = $response->getTracking();

        $this->assertCount(2, $this->transport->requests());
        $this->assertSame(Tracking::STATUS_DELIVERED, $delivered->getStatus());
        $this->assertSame('COLIS LIVRE', $delivered->getStatusDetail());
        $this->assertCount(5, $delivered->getDetails());

        // A point's number is the location when the event has no place
        $this->assertSame('FR 020034', $delivered->getDetails()[0]->getLocation());
        $this->assertSame('2026-12-11 17:20', $delivered->getDetails()[0]->getDate()->setTimezone(new DateTimeZone('Europe/Paris'))->format('Y-m-d H:i'));

        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $recorded->getStatus());
        $this->assertCount(1, $recorded->getDetails());
    }

    public function testUnknownShipmentIsNotFound(): void
    {
        $this->queue('tracing-unknown.xml');

        $response = $this->carrier()->getTrackingStatus(['12345678']);

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $response->getTracking()[0]->getStatus());
        $this->assertSame([], $response->getErrors());
    }

    public function testTrackingErrorsAreReportedForTheNumber(): void
    {
        $this->transport->queueException(new ConnectException('Connection refused', new GuzzleRequest('POST', self::API1_URL)));
        $this->queue('tracing-security-error.xml');

        $response = $this->carrier()->getTrackingStatus(['12345678', '87654321']);
        [$first, $second] = $response->getTracking();

        $this->assertSame(Tracking::STATUS_ERROR, $first->getStatus());
        $this->assertSame(Tracking::STATUS_ERROR, $second->getStatus());

        // A failed connection is tried again for the next number
        $this->assertCount(2, $this->transport->requests());

        $failures = $response->getFailures();
        $this->assertSame(Failure::CATEGORY_TRANSPORT, $failures[0]->getCategory());
        $this->assertSame('12345678', $failures[0]->getReference());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $failures[1]->getCategory());
        $this->assertSame('87654321', $failures[1]->getReference());
    }

    public function testARefusedSecurityCodeIsNotSentAgain(): void
    {
        $this->queue('tracing-security-error.xml');

        $carrier = $this->carrier();
        $response = $carrier->getTrackingStatus(['11111111', '22222222', '33333333']);

        $this->assertCount(1, $this->transport->requests());
        $this->assertSame([Tracking::STATUS_ERROR, Tracking::STATUS_ERROR, Tracking::STATUS_ERROR], array_map(fn($tracking) => $tracking->getStatus(), $response->getTracking()));

        $failures = $response->getFailures();
        $this->assertCount(3, $failures);
        $this->assertSame(['11111111', '22222222', '33333333'], array_map(fn($failure) => $failure->getReference(), $failures));

        foreach ($failures as $failure) {
            $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $failure->getCategory());
            $this->assertSame(Failure::OPERATION_TRACKING, $failure->getOperation());
        }

        // The same merchant code and key aren't sent to API1 again for pickup points
        $points = $carrier->getPickupPoints(new Address(['postalCode' => '75004', 'countryCode' => 'FR']));

        $this->assertCount(1, $this->transport->requests());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $points->getFailures()[0]->getCategory());
        $this->assertSame(Failure::OPERATION_PICKUP_POINTS, $points->getFailures()[0]->getOperation());
        $this->assertNull($points->getFailures()[0]->getReference());

        // Another key is tried
        $this->queue('tracing-in-transit.xml');
        $carrier->setPrivateKey('another-key');

        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $carrier->getTrackingStatus(['96408887'])->getTracking()[0]->getStatus());
        $this->assertCount(2, $this->transport->requests());
    }

    public function testTrackingIsReadWhenTheResponseDeclaresUtf16(): void
    {
        $body = str_replace('encoding="utf-8"', 'encoding="utf-16"', (string)file_get_contents(dirname(__DIR__) . '/fixtures/mondial-relay/tracing-in-transit.xml'));
        $this->transport->queue(200, $body, ['Content-Type' => 'text/xml; charset=utf-8']);

        $response = $this->carrier()->getTrackingStatus(['96408887']);

        $this->assertStringContainsString('encoding="utf-16"', $body);
        $this->assertSame([], $response->getErrors());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $response->getTracking()[0]->getStatus());
    }

    public function testPointRelaisLabelNeedsAPoint(): void
    {
        $carrier = $this->carrier();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'point-relais'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testUnknownServiceNeedsADeliveryMode(): void
    {
        $carrier = $this->carrier();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'express'));

        $this->assertSame(['“express” isn’t a Mondial Relay service. Use one of its service codes, or set the `deliveryMode` label option.'], $response->getErrors());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testPointRelaisLabelIsCreatedAndDownloaded(): void
    {
        $this->queue('shipment.xml');
        $this->transport->queueFixture('mondial-relay/label.pdf', 200, ['Content-Type' => 'application/pdf']);

        $carrier = $this->carrier();
        $pickupPoint = new PickupPoint([
            'id' => '020034',
            'name' => 'TABAC DU MARAIS',
            'address' => ['street1' => '12 RUE DE RIVOLI', 'city' => 'PARIS', 'postalCode' => '75004', 'countryCode' => 'FR'],
        ]);

        $response = $carrier->getLabels($this->shipment('ORDER-1001'), $this->rate($carrier, 'point-relais'), ['pickupPoint' => $pickupPoint]);

        [$create, $download] = $this->transport->requests();

        $this->assertSame(self::SANDBOX_URL, (string)$create->getUri());
        $this->assertSame('POST', $create->getMethod());
        $this->assertSame('application/xml', $create->getHeaderLine('Accept'));
        $this->assertStringContainsString('text/xml', $create->getHeaderLine('Content-Type'));

        $xpath = $this->xpath($create);
        $this->assertSame('http://www.example.org/Request', $xpath->document->documentElement->namespaceURI);
        $this->assertSame('ShipmentCreationRequest', $xpath->document->documentElement->localName);
        $this->assertSame('shop@business-api.mondialrelay.com', $this->text($xpath, 'Context/Login'));
        $this->assertSame(self::API_PASSWORD, $this->text($xpath, 'Context/Password'));
        $this->assertSame('BDTEST', $this->text($xpath, 'Context/CustomerId'));
        $this->assertSame('fr-FR', $this->text($xpath, 'Context/Culture'));
        $this->assertSame('1.0', $this->text($xpath, 'Context/VersionAPI'));
        $this->assertSame('10x15', $this->text($xpath, 'OutputOptions/OutputFormat'));
        $this->assertSame('PdfUrl', $this->text($xpath, 'OutputOptions/OutputType'));

        $shipment = 'ShipmentsList/Shipment';
        $this->assertSame(['OrderNo', 'ParcelCount', 'ShipmentValue', 'DeliveryMode', 'CollectionMode', 'Parcels', 'Sender', 'Recipient'], $this->children($xpath, $shipment));
        $this->assertSame('ORDER-1001', $this->text($xpath, "{$shipment}/OrderNo"));
        $this->assertSame('1', $this->text($xpath, "{$shipment}/ParcelCount"));
        $this->assertSame(['Amount' => '49.90', 'Currency' => 'EUR'], $this->attributes($xpath, "{$shipment}/ShipmentValue"));
        $this->assertSame(['Mode' => '24R', 'Location' => 'FR-020034'], $this->attributes($xpath, "{$shipment}/DeliveryMode"));
        $this->assertSame(['Mode' => 'CCC', 'Location' => ''], $this->attributes($xpath, "{$shipment}/CollectionMode"));

        // Parcels are in whole centimetres and grams
        $this->assertSame(['Length', 'Width', 'Depth', 'Weight'], $this->children($xpath, "{$shipment}/Parcels/Parcel"));
        $this->assertSame(['Value' => '30', 'Unit' => 'cm'], $this->attributes($xpath, "{$shipment}/Parcels/Parcel/Length"));
        $this->assertSame(['Value' => '10', 'Unit' => 'cm'], $this->attributes($xpath, "{$shipment}/Parcels/Parcel/Depth"));
        $this->assertSame(['Value' => '1250', 'Unit' => 'gr'], $this->attributes($xpath, "{$shipment}/Parcels/Parcel/Weight"));

        // A business sender has its name in the first additional line, and phone numbers get their dialling code
        $sender = "{$shipment}/Sender/Address";
        $this->assertSame(['Streetname', 'CountryCode', 'PostCode', 'City', 'AddressAdd1', 'PhoneNo', 'Email'], $this->children($xpath, $sender));
        $this->assertSame('10 rue de Rivoli', $this->text($xpath, "{$sender}/Streetname"));
        $this->assertSame('Boutique Exemple', $this->text($xpath, "{$sender}/AddressAdd1"));
        $this->assertSame('+33140000000', $this->text($xpath, "{$sender}/PhoneNo"));

        // A person's name replaces the first additional line, so the company moves to the second, and accents go
        $recipient = "{$shipment}/Recipient/Address";
        $this->assertSame(['Firstname', 'Lastname', 'Streetname', 'CountryCode', 'PostCode', 'City', 'AddressAdd2', 'AddressAdd3', 'PhoneNo', 'MobileNo', 'Email'], $this->children($xpath, $recipient));
        $this->assertSame('Helene', $this->text($xpath, "{$recipient}/Firstname"));
        $this->assertSame("L'Hote-Durand", $this->text($xpath, "{$recipient}/Lastname"));
        $this->assertSame('5 rue du Bellay', $this->text($xpath, "{$recipient}/Streetname"));
        $this->assertSame('Atelier Eleonore', $this->text($xpath, "{$recipient}/AddressAdd2"));
        $this->assertSame('Batiment B', $this->text($xpath, "{$recipient}/AddressAdd3"));
        $this->assertSame('+33612345678', $this->text($xpath, "{$recipient}/PhoneNo"));
        $this->assertSame('+33612345678', $this->text($xpath, "{$recipient}/MobileNo"));
        $this->assertSame('helene@example.com', $this->text($xpath, "{$recipient}/Email"));

        // The PDF is downloaded from the URL in the response
        $this->assertSame('GET', $download->getMethod());
        $this->assertSame('https://connect-sandbox.mondialrelay.com//BDTEST/etiquette/GetStickersExpeditionsAnonyme2?ens=BDTEST&expedition=96408887&lg=fr-FR&format=10x15&crc=00000000000000000000000000000000', (string)$download->getUri());

        $this->assertSame([], $response->getErrors());
        $label = $response->getLabels()[0];
        $this->assertSame('96408887', $label->getTrackingNumber());
        $this->assertSame('96408887', $label->getLabelId());
        $this->assertSame('application/pdf', $label->getLabelMime());
        $this->assertStringStartsWith('%PDF-1.4', base64_decode($label->getLabelData()));

        // The response repeats the password, so its context isn't kept
        $this->assertArrayNotHasKey('Context', $label->getResponse());
        $this->assertStringNotContainsString('ECHOED-PASSWORD', json_encode($response->getResponse()));
        $this->assertSame('96408887', (string)$label->getResponse()['ShipmentsList']['Shipment']['@ShipmentNumber']);
    }

    public function testPickupPointCanBeAnIdOrLocation(): void
    {
        $carrier = $this->carrier();

        // A bare number takes the recipient's country
        $this->queue('shipment-zpl.xml');
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'point-relais-xl'), ['pickupPoint' => '066974', 'format' => 'zpl']);
        $this->assertSame(['Mode' => '24L', 'Location' => 'FR-066974'], $this->attributes($this->xpath($this->transport->lastRequest()), 'ShipmentsList/Shipment/DeliveryMode'));

        $this->queue('shipment-zpl.xml');
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'point-relais'), ['pickupPoint' => ['id' => 'be123456'], 'format' => 'zpl']);
        $this->assertSame(['Mode' => '24R', 'Location' => 'BE-123456'], $this->attributes($this->xpath($this->transport->lastRequest()), 'ShipmentsList/Shipment/DeliveryMode'));
    }

    public function testHomeDeliveryLabelInProduction(): void
    {
        $this->queue('shipment-zpl.xml');

        $carrier = $this->carrier(['isProduction' => true]);
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'), ['format' => 'zpl']);

        // A ZPL label comes back in the response, so there's no download
        $this->assertCount(1, $this->transport->requests());
        $request = $this->transport->lastRequest();
        $this->assertSame(self::PRODUCTION_URL, (string)$request->getUri());

        $xpath = $this->xpath($request);
        $this->assertSame(['Mode' => 'HOM', 'Location' => ''], $this->attributes($xpath, 'ShipmentsList/Shipment/DeliveryMode'));
        $this->assertSame('ZplCode', $this->text($xpath, 'OutputOptions/OutputType'));
        $this->assertSame('Generic_ZPL_10x15_200dpi', $this->text($xpath, 'OutputOptions/OutputFormat'));

        $label = $response->getLabels()[0];
        $this->assertSame('96408888', $label->getTrackingNumber());
        $this->assertSame('application/octet-stream', $label->getLabelMime());
        $this->assertStringStartsWith('^XA', base64_decode($label->getLabelData()));
    }

    public function testLabelOptions(): void
    {
        $this->queue('shipment.xml');
        $this->transport->queueFixture('mondial-relay/label.pdf');

        $carrier = $this->carrier(['culture' => 'nl-NL']);
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'), [
            'format' => 'pdf',
            'size' => 'A4',
            'collectionMode' => 'rel',
            'collectionLocation' => 'FR-020034',
            'content' => 'Livres & cadeaux',
            'deliveryInstruction' => 'Code porte 1234, 2e étage',
            'customerNo' => 'cus-1234',
            'options' => ['ASS' => '3', 'LNG' => 'NL'],
        ]);

        $xpath = $this->xpath($this->transport->requests()[0]);
        $shipment = 'ShipmentsList/Shipment';

        $this->assertSame('A4', $this->text($xpath, 'OutputOptions/OutputFormat'));
        $this->assertSame('PdfUrl', $this->text($xpath, 'OutputOptions/OutputType'));
        $this->assertSame('nl-NL', $this->text($xpath, 'Context/Culture'));
        $this->assertSame(['CustomerNo', 'ParcelCount', 'ShipmentValue', 'Options', 'DeliveryMode', 'CollectionMode', 'Parcels', 'DeliveryInstruction', 'Sender', 'Recipient'], $this->children($xpath, $shipment));
        $this->assertSame('CUS1234', $this->text($xpath, "{$shipment}/CustomerNo"));
        $this->assertSame(['Mode' => 'REL', 'Location' => 'FR-020034'], $this->attributes($xpath, "{$shipment}/CollectionMode"));
        $this->assertSame('Livres cadeaux', $this->text($xpath, "{$shipment}/Parcels/Parcel/Content"));
        $this->assertSame('Code porte 1234, 2e etage', $this->text($xpath, "{$shipment}/DeliveryInstruction"));

        $options = [];

        foreach ($xpath->query('//*[local-name()="Option"]') as $option) {
            $options[$option->getAttribute('Key')] = $option->getAttribute('Value');
        }

        $this->assertSame(['ASS' => '3', 'LNG' => 'NL'], $options);
    }

    public function testNativeOutputOptionsWinOverTheFormat(): void
    {
        $this->queue('shipment-zpl.xml');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'), ['format' => 'pdf', 'outputType' => 'IplCode']);

        $xpath = $this->xpath($this->transport->lastRequest());
        $this->assertSame('IplCode', $this->text($xpath, 'OutputOptions/OutputType'));
        $this->assertSame('Generic_IPL_10x15_204dpi', $this->text($xpath, 'OutputOptions/OutputFormat'));
        $this->assertSame('application/octet-stream', $response->getLabels()[0]->getLabelMime());
    }

    public function testDeliveryModeOptionSendsAnotherMode(): void
    {
        $this->queue('shipment-zpl.xml');

        $carrier = $this->carrier();
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'express'), ['format' => 'zpl', 'deliveryMode' => 'xoh', 'pickupPoint' => '020034']);

        // XOH isn't a Point Relais service, so the chosen point isn't sent
        $this->assertSame(['Mode' => 'XOH', 'Location' => ''], $this->attributes($this->xpath($this->transport->lastRequest()), 'ShipmentsList/Shipment/DeliveryMode'));
    }

    public function testValuesInAnotherCurrencyArentSentAsEuros(): void
    {
        $this->queue('shipment-zpl.xml');

        $carrier = $this->carrier();
        $carrier->getLabels($this->shipment()->setCurrency('GBP'), $this->rate($carrier, 'home-delivery'), ['format' => 'zpl']);

        $xpath = $this->xpath($this->transport->lastRequest());
        $this->assertSame(['Amount' => '0.00', 'Currency' => 'EUR'], $this->attributes($xpath, 'ShipmentsList/Shipment/ShipmentValue'));
    }

    public function testEachPackageIsItsOwnShipment(): void
    {
        $this->queue('shipment-zpl.xml');
        $this->queue('shipment-zpl.xml');

        $shipment = $this->shipment();
        $shipment->addPackage(new Package(['weight' => '5', 'weightUnit' => 'g', 'price' => '0']));

        $carrier = $this->carrier();
        $response = $carrier->getLabels($shipment, $this->rate($carrier, 'home-delivery'), ['format' => 'zpl']);

        $this->assertCount(2, $this->transport->requests());
        $this->assertCount(2, $response->getLabels());

        // A tiny parcel is sent at Mondial Relay's minimum of 10 grams
        $xpath = $this->xpath($this->transport->lastRequest());
        $this->assertSame(['Value' => '10', 'Unit' => 'gr'], $this->attributes($xpath, 'ShipmentsList/Shipment/Parcels/Parcel/Weight'));
        $this->assertSame(['Amount' => '0.00', 'Currency' => 'EUR'], $this->attributes($xpath, 'ShipmentsList/Shipment/ShipmentValue'));
    }

    public function testShipmentErrorsAreReportedWithoutWarnings(): void
    {
        $this->queue('shipment-error.xml');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['10085: A Mandatory phone number is missing'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
        $this->assertSame('10085', $response->getFailures()[0]->getCode());
        $this->assertCount(1, $this->transport->requests());
    }

    public function testRefusedLoginIsAnAuthenticationFailure(): void
    {
        $this->queue('shipment-login-error.xml');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'));

        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
        $this->assertStringNotContainsString('ECHOED-PASSWORD', json_encode($response->getResponse()));
    }

    public function testARefusedLoginIsNotSentAgainForEachPackage(): void
    {
        $this->queue('shipment-login-error.xml');

        $shipment = $this->shipment();
        $shipment->addPackage(new Package(['weight' => '1', 'weightUnit' => 'kg', 'price' => '10']));
        $shipment->addPackage(new Package(['weight' => '2', 'weightUnit' => 'kg', 'price' => '10']));

        $carrier = $this->carrier();
        $response = $carrier->getLabels($shipment, $this->rate($carrier, 'home-delivery'));

        $this->assertCount(1, $this->transport->requests());
        $this->assertSame([], $response->getLabels());

        $failures = $response->getFailures();
        $this->assertCount(3, $failures);
        $this->assertNotSame($failures[0], $failures[1]);

        foreach ($failures as $failure) {
            $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $failure->getCategory());
            $this->assertSame(Failure::OPERATION_LABELS, $failure->getOperation());
            $this->assertSame('10001', $failure->getCode());
        }

        // Production is another login
        $this->queue('shipment-zpl.xml');
        $production = $carrier->setIsProduction(true)->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'), ['format' => 'zpl']);

        $this->assertCount(2, $this->transport->requests());
        $this->assertCount(1, $production->getLabels());
    }

    public function testLabelIsReadWhenTheResponseDeclaresUtf16(): void
    {
        // Mondial Relay's guide shows a response declared as UTF-16, though it says responses are sent as UTF-8
        $this->queue('shipment-utf16-declaration.xml');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'), ['format' => 'zpl']);

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $response->getLabels());
        $this->assertSame('96408888', $response->getLabels()[0]->getTrackingNumber());
    }

    public function testFailedDownloadStillReportsTheShipmentNumber(): void
    {
        $this->queue('shipment.xml');
        $this->transport->queue(404, 'Not found');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'));

        $this->assertSame([], $response->getLabels());
        $this->assertNotEmpty($response->getErrors());
        $this->assertSame('96408887', $response->getFailures()[0]->getReference());
    }

    public function testPhoneNumbersThatCantBeWrittenInternationallyAreLeftOut(): void
    {
        $this->queue('shipment-zpl.xml');

        $shipment = $this->shipment();
        $shipment->getTo()->setPhone('0032 470 12 34 56');
        $shipment->getFrom()->setPhone('12')->setCountryCode('XX');

        $carrier = $this->carrier();
        $carrier->getLabels($shipment, $this->rate($carrier, 'home-delivery'), ['format' => 'zpl']);

        $xpath = $this->xpath($this->transport->lastRequest());
        $this->assertSame('+32470123456', $this->text($xpath, 'ShipmentsList/Shipment/Recipient/Address/PhoneNo'));
        $this->assertNull($this->text($xpath, 'ShipmentsList/Shipment/Sender/Address/PhoneNo'));
    }

    public function testANationalPrefixAfterTheCountryCodeIsLeftOut(): void
    {
        $this->queue('shipment-zpl.xml');

        $shipment = $this->shipment();
        $shipment->getTo()->setPhone('+33 (0)6 12 34 56 78');
        $shipment->getFrom()->setPhone('0044 (0) 20 7946 0000');

        $carrier = $this->carrier();
        $carrier->getLabels($shipment, $this->rate($carrier, 'home-delivery'), ['format' => 'zpl']);

        $xpath = $this->xpath($this->transport->lastRequest());
        $this->assertSame('+33612345678', $this->text($xpath, 'ShipmentsList/Shipment/Recipient/Address/PhoneNo'));
        $this->assertSame('+442079460000', $this->text($xpath, 'ShipmentsList/Shipment/Sender/Address/PhoneNo'));
    }

    public function testCredentialsNeverReachTheLogOrErrors(): void
    {
        $logger = $this->logger();

        $this->queue('point-search-error.xml');
        $this->transport->queueException(new ConnectException('Connection refused for ' . self::API_PASSWORD, new GuzzleRequest('POST', self::SANDBOX_URL)));
        $this->queue('shipment-login-error.xml');

        $carrier = $this->carrier();
        $points = $carrier->getPickupPoints(new Address(['postalCode' => '75004', 'countryCode' => 'FR']));
        $failed = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'));
        $refused = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'));

        $log = implode("\n", $logger->lines);
        $errors = json_encode(array_merge($points->getErrors(), $refused->getErrors(), $failed->getErrors()));

        $this->assertStringContainsString('[redacted]', $log);

        foreach ([self::PRIVATE_KEY, htmlspecialchars(self::PRIVATE_KEY, ENT_XML1), self::API_PASSWORD, 'ECHOED-PASSWORD'] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
            $this->assertStringNotContainsString($secret, $errors);
        }

        // The rest of the request is still logged
        $this->assertStringContainsString('BDTEST13', $log);
        $this->assertStringContainsString('ShipmentCreationRequest', $log);
    }

    public function testSecurityCodeNeverReachesTheLog(): void
    {
        // The other values hashed with the private key are logged, so the hash would let the key be guessed offline
        $logger = $this->logger();

        $this->queue('tracing-in-transit.xml');
        $this->queue('point-search.xml');

        $carrier = $this->carrier();
        $carrier->getTrackingStatus(['96408887']);
        $carrier->getPickupPoints(new Address(['postalCode' => '75004', 'countryCode' => 'FR']));

        $log = implode("\n", $logger->lines);
        [$tracking, $points] = $this->transport->requests();

        foreach ([$tracking, $points] as $request) {
            $hash = $this->parameters($request)['Security'];

            $this->assertMatchesRegularExpression('/^[0-9A-F]{32}$/', $hash);
            $this->assertStringNotContainsString($hash, $log);
        }

        $this->assertStringContainsString('<Expedition>96408887<', $log);
    }


    // Private Methods
    // =========================================================================

    private function carrier(array $config = []): MondialRelay
    {
        return new MondialRelay(array_merge([
            'merchantId' => 'BDTEST13',
            'privateKey' => self::PRIVATE_KEY,
            'apiLogin' => 'shop@business-api.mondialrelay.com',
            'apiPassword' => self::API_PASSWORD,
            'customerId' => 'BDTEST',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function logger(): AbstractLogger
    {
        $logger = new class () extends AbstractLogger {
            public array $lines = [];

            public function log($level, $message, array $context = []): void
            {
                $replace = [];

                foreach ($context as $key => $value) {
                    $replace['{' . $key . '}'] = is_scalar($value) ? (string)$value : json_encode($value);
                }

                $this->lines[] = strtr((string)$message, $replace);
            }
        };

        Shippy::setLogger($logger);

        return $logger;
    }

    private function queue(string $fixture): void
    {
        $this->transport->queueFixture('mondial-relay/' . $fixture, 200, ['Content-Type' => 'text/xml; charset=utf-8']);
    }

    private function rate(MondialRelay $carrier, string $serviceCode): Rate
    {
        return new Rate([
            'carrier' => $carrier,
            'serviceCode' => $serviceCode,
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
                'phone' => '01 40 00 00 00',
            ]),
            'to' => new Address([
                'firstName' => 'Hélène',
                'lastName' => 'L’Hôte-Durand',
                'companyName' => 'Atelier Éléonore',
                'street1' => '5 rue du Bellay',
                'street2' => 'Bâtiment B',
                'city' => 'Paris',
                'postalCode' => '75004',
                'countryCode' => 'FR',
                'email' => 'helene@example.com',
                'phone' => '06 12 34 56 78',
            ]),
        ]);

        $shipment->addPackage(new Package(['length' => '300', 'width' => '200', 'height' => '100', 'weight' => '1250', 'price' => '49.9', 'reference' => $reference, 'dimensionUnit' => 'mm', 'weightUnit' => 'g']));

        return $shipment;
    }

    /**
     * The parameters of an API1 request, in the order sent.
     */
    private function parameters(RequestInterface $request): array
    {
        $document = new DOMDocument();
        $document->loadXML((string)$request->getBody());
        $parameters = [];

        foreach ((new DOMXPath($document))->query('//*[local-name()="Body"]/*/*') as $node) {
            $parameters[$node->localName] = $node->textContent;
        }

        return $parameters;
    }

    private function xpath(RequestInterface $request): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadXML((string)$request->getBody());

        return new DOMXPath($document);
    }

    private function node(DOMXPath $xpath, string $path): ?DOMElement
    {
        $query = '/*';

        foreach (explode('/', $path) as $name) {
            $query .= '/*[local-name()="' . $name . '"]';
        }

        $node = $xpath->query($query)->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    private function text(DOMXPath $xpath, string $path): ?string
    {
        return $this->node($xpath, $path)?->textContent;
    }

    private function attributes(DOMXPath $xpath, string $path): array
    {
        $attributes = [];

        foreach ($this->node($xpath, $path)?->attributes ?? [] as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }

        return $attributes;
    }

    private function children(DOMXPath $xpath, string $path): array
    {
        $names = [];

        foreach ($this->node($xpath, $path)?->childNodes ?? [] as $child) {
            if ($child instanceof DOMElement) {
                $names[] = $child->localName;
            }
        }

        return $names;
    }
}
