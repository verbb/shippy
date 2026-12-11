<?php
namespace verbb\shippy\tests\Unit;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\Econt;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Label;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class EcontTest extends TestCase
{
    private const DEMO = 'https://demo.econt.com/ee/services/';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testServicesAndCapabilities(): void
    {
        $carrier = $this->carrier();

        $this->assertSame(['door', 'office', 'aps'], array_keys(Econt::getServiceCodes()));
        $this->assertTrue($carrier->canFetchRates());
        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertTrue($carrier->isPickupPointService('office'));
        $this->assertTrue($carrier->isPickupPointService('aps'));
        $this->assertFalse($carrier->isPickupPointService('door'));
        $this->assertSame([Label::FORMAT_PDF], $carrier->getAvailableLabelFormats());
        $this->assertSame('https://www.econt.com/services/track-shipment/1051604562677', Econt::getTrackingUrl('1051604562677'));
    }

    public function testRatesCalculateEveryServiceInOneRequest(): void
    {
        $carrier = $this->carrier();
        $this->queuePointLookup();
        $this->transport->queueFixture('econt/calculate-labels.json');

        $response = $carrier->getRates($this->shipment());

        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);
        $this->assertSame(self::DEMO . 'Nomenclatures/AddressService.validateAddress.json', (string)$requests[0]->getUri());
        $this->assertSame(self::DEMO . 'Nomenclatures/NomenclaturesService.getOffices.json', (string)$requests[1]->getUri());
        $this->assertSame(['countryCode' => 'BG', 'cityID' => 35], json_decode((string)$requests[1]->getBody(), true));
        $this->assertSame(self::DEMO . 'Shipments/LabelService.createLabels.json', (string)$requests[2]->getUri());
        $this->assertSame('Basic ' . base64_encode('iasp-dev:1Asp-dev'), $requests[2]->getHeaderLine('Authorization'));

        $body = json_decode((string)$requests[2]->getBody(), true);
        $this->assertSame('calculate', $body['mode']);
        $this->assertCount(3, $body['labels']);

        $door = $body['labels'][0];
        $this->assertSame(['city' => ['country' => ['code2' => 'BG'], 'name' => 'София', 'postCode' => '1000'], 'fullAddress' => 'бул. Витоша 1'], $door['senderAddress']);
        $this->assertSame(['city' => ['country' => ['code2' => 'BG'], 'name' => 'Русе', 'postCode' => '7000'], 'fullAddress' => 'пл. Свобода 6, ет. 2'], $door['receiverAddress']);
        $this->assertSame('pack', $door['shipmentType']);
        $this->assertSame(1, $door['packCount']);
        $this->assertEquals(0.5, $door['weight']);
        $this->assertEquals([['weight' => 0.5, 'length' => 20, 'width' => 15, 'height' => 5]], $door['packs']);
        $this->assertArrayNotHasKey('senderClient', $door);

        // Office and Econtomat prices are calculated for the nearest of each
        $this->assertSame('7028', $body['labels'][1]['receiverOfficeCode']);
        $this->assertArrayNotHasKey('receiverAddress', $body['labels'][1]);
        $this->assertSame('1702', $body['labels'][2]['receiverOfficeCode']);

        $rates = $response->getRates();
        $this->assertSame([], $response->getErrors());
        $this->assertSame(['door', 'office', 'aps'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertSame(['5.62', '4.55', '4.1'], array_map(fn(Rate $rate) => $rate->getRate(), $rates));
        $this->assertSame('EUR', $rates[0]->getCurrency());
        $this->assertSame('Econt to Address', $rates[0]->getServiceName());
        $this->assertSame('2026-12-14', $rates[0]->getDeliveryDate()->format('Y-m-d'));
    }

    public function testEcontomatsAreOnlyQuotedForOneParcelThatFits(): void
    {
        $carrier = $this->carrier();
        $this->queuePointLookup();
        $this->transport->queueFixture('econt/calculate-labels.json');

        $carrier->getRates($this->shipment([], [$this->package(), $this->package()]));

        $body = json_decode((string)$this->transport->requests()[2]->getBody(), true);
        $this->assertCount(2, $body['labels']);
        $this->assertSame(2, $body['labels'][0]['packCount']);
        $this->assertEquals(1, $body['labels'][0]['weight']);

        $this->assertSame([], $this->carrier()->setAllowedServiceCodes(['aps'])->getRates($this->shipment([], [$this->package(700)]))->getRates());
    }

    public function testAllowedServicesSkipThePointLookup(): void
    {
        $carrier = $this->carrier()->setAllowedServiceCodes(['door']);
        $this->transport->queueFixture('econt/calculate-labels.json');

        $rates = $carrier->getRates($this->shipment())->getRates();

        $requests = $this->transport->requests();
        $this->assertCount(1, $requests);
        $this->assertCount(1, json_decode((string)$requests[0]->getBody(), true)['labels']);
        $this->assertSame('door', $rates[0]->getServiceCode());
    }

    public function testSenderOfficeIsSentInPlaceOfTheAddress(): void
    {
        $carrier = $this->carrier(['senderOfficeCode' => '1107'])->setAllowedServiceCodes(['door']);
        $this->transport->queueFixture('econt/calculate-labels.json');

        $carrier->getRates($this->shipment());

        $label = json_decode((string)$this->transport->lastRequest()->getBody(), true)['labels'][0];
        $this->assertSame('1107', $label['senderOfficeCode']);
        $this->assertArrayNotHasKey('senderAddress', $label);
    }

    public function testRateErrorsAreReportedForTheirService(): void
    {
        $carrier = $this->carrier();
        $this->queuePointLookup();
        $this->transport->queueFixture('econt/calculate-labels-error.json');

        $response = $carrier->getRates($this->shipment([], [$this->package(700)]));

        $this->assertSame(['door'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $response->getRates()));
        $this->assertSame(['получател: Невалиднo населено място.'], $response->getErrors());
        $this->assertSame('office', $response->getFailures()[0]->getReference());
    }

    public function testRateRequestErrorsAreFlattened(): void
    {
        $carrier = $this->carrier()->setAllowedServiceCodes(['door']);
        $this->transport->queueFixture('econt/error-invalid-city.json', 517, ['Content-Type' => 'application/json']);

        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame('получател: Невалиднo населено място.', $response->getErrors()[0]);
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
        $this->assertSame(517, $response->getFailures()[0]->getStatusCode());
    }

    public function testWrongLoginIsAnAuthenticationFailure(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('econt/error-login.json', 517, ['Content-Type' => 'application/json']);

        $response = $carrier->getTrackingStatus(['1051604562677']);

        $this->assertSame([], $response->getTracking());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
    }

    public function testProductionUsesTheLiveHost(): void
    {
        $carrier = $this->carrier()->setIsProduction(true);
        $this->transport->queueFixture('econt/shipment-statuses.json');

        $carrier->getTrackingStatus(['1051604562639']);

        $this->assertSame('https://ee.econt.com/services/Shipments/ShipmentService.getShipmentStatuses.json', (string)$this->transport->lastRequest()->getUri());
    }

    public function testTrackingReportsEachNumber(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('econt/shipment-statuses.json');

        $response = $carrier->getTrackingStatus(['1051604562639', '1051600000000']);

        $this->assertSame(['shipmentNumbers' => ['1051604562639', '1051600000000']], json_decode((string)$this->transport->lastRequest()->getBody(), true));

        $tracking = $response->getTracking();
        $this->assertSame([], $response->getErrors());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $tracking[0]->getStatus());
        $this->assertSame('Awaiting delivery to Econt', $tracking[0]->getStatusDetail());
        $this->assertSame('2.5', $tracking[0]->getWeight());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $tracking[0]->getDetails()[0]->getStatus());
        $this->assertSame('1051600000000', $tracking[1]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[1]->getStatus());
    }

    public function testTrackingEventsAreNewestFirstWithBulgarianTimes(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('econt/shipment-statuses-delivered.json');

        $tracking = $carrier->getTrackingStatus(['1051600000001', '1051600000002'])->getTracking();

        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
        $this->assertSame('Delivered', $tracking[0]->getStatusDetail());
        $this->assertSame('2026-12-12', $tracking[0]->getEstimatedDelivery()->format('Y-m-d'));

        $details = $tracking[0]->getDetails();
        $this->assertSame(['client', 'in_delivery_office', 'courier_direction', 'prepared'], array_map(fn($detail) => $detail->getStatusDetail(), $details));
        $this->assertSame([Tracking::STATUS_DELIVERED, Tracking::STATUS_AVAILABLE_FOR_PICKUP, Tracking::STATUS_IN_TRANSIT, Tracking::STATUS_PRE_TRANSIT], array_map(fn($detail) => $detail->getStatus(), $details));
        $this->assertSame('Received by the receiver', $details[0]->getDescription());
        $this->assertSame('Ruse Halite, Ruse, BGR', $details[0]->getLocation());
        $this->assertSame('2026-12-12 20:10 +02:00', $details[0]->getDate()->format('Y-m-d H:i P'));

        // An Econtomat delivery that has arrived is waiting for the customer
        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $tracking[1]->getStatus());
    }

    public function testAddressLabelCreatesOneShipmentForEveryPackage(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $response = $carrier->getLabels($this->shipment([], [$this->package(), $this->package(300, 200, 100, 1500, 'Shoes')]), $this->rate($carrier, 'door'));

        $requests = $this->transport->requests();
        $this->assertCount(2, $requests);
        $this->assertSame(self::DEMO . 'Shipments/LabelService.createLabel.json', (string)$requests[0]->getUri());

        $body = json_decode((string)$requests[0]->getBody(), true);
        $this->assertSame('create', $body['mode']);
        $this->assertArrayNotHasKey('requestCourierTimeFrom', $body);

        $label = $body['label'];
        $this->assertSame(['name' => 'Test Store', 'phones' => ['0888000000'], 'email' => 'store@example.com'], $label['senderClient']);
        $this->assertSame(['name' => 'Ivan Petrov', 'phones' => ['0888000000'], 'email' => 'store@example.com'], $label['senderAgent']);
        $this->assertSame(['name' => 'Maria Ivanova', 'phones' => ['0888000001'], 'email' => 'maria@example.com'], $label['receiverClient']);
        $this->assertArrayNotHasKey('receiverAgent', $label);
        $this->assertSame('пл. Свобода 6, ет. 2', $label['receiverAddress']['fullAddress']);
        $this->assertSame(2, $label['packCount']);
        $this->assertEquals(2, $label['weight']);
        $this->assertSame('Shoes', $label['shipmentDescription']);
        $this->assertSame('workday', $label['holidayDeliveryDay']);
        $this->assertArrayNotHasKey('pickupPoint', $label);

        // The label's own link is fetched over HTTPS, without the account's login
        $this->assertSame('GET', $requests[1]->getMethod());
        $this->assertSame('https://demo.econt.com/ee/api_export.php?exportMethod=printLoading&loading_num=1051604562677&_key=0000000000000000000000000000000000000000', (string)$requests[1]->getUri());
        $this->assertSame('', $requests[1]->getHeaderLine('Authorization'));

        $labels = $response->getLabels();
        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $labels);
        $this->assertSame('1051604562677', $labels[0]->getTrackingNumber());
        $this->assertSame('1051604562677', $labels[0]->getLabelId());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
        $this->assertStringStartsWith('%PDF', base64_decode($labels[0]->getLabelData()));
    }

    public function testPickupPointLabelNeedsAPoint(): void
    {
        $carrier = $this->carrier();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'office'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame([], $this->transport->requests());
    }

    public function testPickupPointLabelGoesToTheChosenPointWithOptions(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'aps'), [
            'pickupPoint' => new PickupPoint(['id' => '1702']),
            'requestCourierTimeFrom' => '10:00',
            'requestCourierTimeTo' => '17:00',
            'services' => ['cdAmount' => 25.5, 'cdType' => 'get', 'cdCurrency' => 'EUR'],
            'shipmentDescription' => 'Books',
        ]);

        $body = json_decode((string)$this->transport->requests()[0]->getBody(), true);
        $this->assertSame('10:00', $body['requestCourierTimeFrom']);
        $this->assertSame('17:00', $body['requestCourierTimeTo']);
        $this->assertSame('1702', $body['label']['receiverOfficeCode']);
        $this->assertArrayNotHasKey('receiverAddress', $body['label']);
        $this->assertSame(['cdAmount' => 25.5, 'cdType' => 'get', 'cdCurrency' => 'EUR'], $body['label']['services']);
        $this->assertSame('Books', $body['label']['shipmentDescription']);
        $this->assertArrayNotHasKey('requestCourierTimeFrom', $body['label']);
    }

    public function testCompleteLabelIsKeptWhenTheConnectionEndsUncleanly(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('econt/create-label.json', 200, ['Content-Type' => 'application/json']);
        $this->queueCutOffLabel((string)file_get_contents(dirname(__DIR__) . '/fixtures/econt/label.pdf'));

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'door'));

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $response->getLabels());
    }

    public function testCutOffLabelKeepsItsShipmentNumber(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('econt/create-label.json', 200, ['Content-Type' => 'application/json']);
        $this->queueCutOffLabel('%PDF-1.3 cut off');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'door'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame('1051604562677', $response->getFailures()[0]->getReference());
        $this->assertSame('1051604562677', $response->getResponse()['label']['shipmentNumber']);
    }

    public function testLabelErrorsAreReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('econt/error-invalid-city.json', 517, ['Content-Type' => 'application/json']);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'door'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame('получател: Невалиднo населено място.', $response->getErrors()[0]);
        $this->assertCount(1, $this->transport->requests());
    }

    public function testPickupPointsAreTheTownsPointsNearestFirst(): void
    {
        $carrier = $this->carrier();
        $this->queuePointLookup();

        $response = $carrier->getPickupPoints($this->address());

        $placed = json_decode((string)$this->transport->requests()[0]->getBody(), true);
        $this->assertSame('пл. Свобода 6, ет. 2', $placed['address']['fullAddress']);

        $points = $response->getPickupPoints();
        $this->assertSame([], $response->getErrors());
        $this->assertSame(['7028', '7047', '7020', '1702'], array_map(fn(PickupPoint $point) => $point->getId(), $points));
        $this->assertSame(PickupPoint::TYPE_POST_OFFICE, $points[0]->getType());
        $this->assertSame('Русе Хан Крум', $points[0]->getName());
        $this->assertSame('бул. Тутракан 47', $points[0]->getAddress()->getStreet1());
        $this->assertSame('Русе', $points[0]->getAddress()->getCity());
        $this->assertSame('7000', $points[0]->getAddress()->getPostalCode());
        $this->assertSame('BG', $points[0]->getAddress()->getCountryCode());
        $this->assertSame(43.846677096838974, $points[0]->getLatitude());
        $this->assertSame(149, $points[0]->getDistance());
        $this->assertSame([
            ['day' => 1, 'open' => '09:00', 'close' => '18:50'],
            ['day' => 2, 'open' => '09:00', 'close' => '18:50'],
            ['day' => 3, 'open' => '09:00', 'close' => '18:50'],
            ['day' => 4, 'open' => '09:00', 'close' => '18:50'],
            ['day' => 5, 'open' => '09:00', 'close' => '18:50'],
            ['day' => 6, 'open' => '09:00', 'close' => '13:00'],
        ], $points[0]->getOpeningHours());

        // An office without its street and number gives its full address
        $this->assertSame('Централна зона блок.1', $points[2]->getAddress()->getStreet1());

        // Econtomats have no coordinates in Econt's demo, so they come last, and they're open every day
        $this->assertSame(PickupPoint::TYPE_LOCKER, $points[3]->getType());
        $this->assertNull($points[3]->getDistance());
        $this->assertCount(7, $points[3]->getOpeningHours());
    }

    public function testPickupPointsCanBeFilteredAndLimited(): void
    {
        $carrier = $this->carrier();
        $this->queuePointLookup();

        $points = $carrier->getPickupPoints($this->address(), ['type' => 'aps', 'language' => 'en'])->getPickupPoints();

        $this->assertSame(['1702'], array_map(fn(PickupPoint $point) => $point->getId(), $points));
        $this->assertSame('Econtomat Ruse', $points[0]->getName());
        $this->assertSame('Ruse', $points[0]->getAddress()->getCity());

        $this->queuePointLookup();

        $points = $carrier->getPickupPoints($this->address(), ['type' => 'office', 'limit' => 2])->getPickupPoints();

        $this->assertSame(['7028', '7047'], array_map(fn(PickupPoint $point) => $point->getId(), $points));
    }

    public function testPointsThatDontTakeParcelsAreLeftOut(): void
    {
        $carrier = $this->carrier();
        $offices = json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/econt/offices.json'), true);
        $offices['offices'][0]['shipmentTypes'] = ['pallet'];
        $this->transport->queueFixture('econt/validate-address.json');
        $this->transport->queueJson($offices);

        $points = $carrier->getPickupPoints($this->address())->getPickupPoints();

        $this->assertNotContains('7047', array_map(fn(PickupPoint $point) => $point->getId(), $points));
    }

    public function testATownWithoutAStreetIsPlacedFromItsCentre(): void
    {
        $carrier = $this->carrier();
        $this->queuePointLookup();

        $carrier->getPickupPoints(new Address(['city' => 'Русе', 'postalCode' => '7000', 'countryCode' => 'BG']));

        $placed = json_decode((string)$this->transport->requests()[0]->getBody(), true)['address'];
        $this->assertSame('център', $placed['quarter']);
        $this->assertArrayNotHasKey('fullAddress', $placed);
    }

    public function testAnUnknownStreetFallsBackToTheTownCentre(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('econt/error-invalid-city.json', 517, ['Content-Type' => 'application/json']);
        $this->queuePointLookup();

        $points = $carrier->getPickupPoints($this->address())->getPickupPoints();

        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);
        $this->assertSame('център', json_decode((string)$requests[1]->getBody(), true)['address']['quarter']);
        $this->assertCount(4, $points);
    }

    public function testAnAddressEcontCantPlaceUsesItsNearestOffices(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('econt/error-invalid-city.json', 517, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('econt/error-invalid-city.json', 517, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('econt/nearest-offices.json');

        $response = $carrier->getPickupPoints($this->address());

        $requests = $this->transport->requests();
        $this->assertSame(self::DEMO . 'Nomenclatures/AddressService.getNearestOffices.json', (string)$requests[2]->getUri());
        $this->assertSame('pack', json_decode((string)$requests[2]->getBody(), true)['shipmentType']);
        $this->assertSame([], $response->getErrors());
        $this->assertSame(['7006', '7047'], array_map(fn(PickupPoint $point) => $point->getId(), $response->getPickupPoints()));
    }

    public function testACityIdListsItsPointsWithoutPlacingTheAddress(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('econt/offices.json');

        $points = $carrier->getPickupPoints(new Address(['countryCode' => 'BG']), ['cityId' => 35])->getPickupPoints();

        $requests = $this->transport->requests();
        $this->assertCount(1, $requests);
        $this->assertSame(['countryCode' => 'BG', 'cityID' => 35], json_decode((string)$requests[0]->getBody(), true));
        $this->assertCount(4, $points);
    }


    // Private Methods
    // =========================================================================

    private function carrier(array $settings = []): Econt
    {
        return new Econt(array_merge([
            'username' => 'iasp-dev',
            'password' => '1Asp-dev',
            'httpHandler' => $this->transport->handler(),
        ], $settings));
    }

    private function queuePointLookup(): void
    {
        $this->transport->queueFixture('econt/validate-address.json');
        $this->transport->queueFixture('econt/offices.json');
    }

    private function queueLabel(): void
    {
        $this->transport->queueFixture('econt/create-label.json', 200, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('econt/label.pdf', 200, ['Content-Type' => 'application/pdf']);
    }

    /**
     * The label host's response as cURL reports it with OpenSSL 3, an error after the file has arrived.
     */
    private function queueCutOffLabel(string $content): void
    {
        $url = 'https://demo.econt.com/ee/api_export.php';

        $this->transport->queueException(new RequestException(
            'cURL error 56: OpenSSL SSL_read: unexpected eof while reading',
            new PsrRequest('GET', $url),
            new PsrResponse(200, ['Content-Type' => 'application/pdf'], $content)
        ));
    }

    private function rate(Econt $carrier, string $serviceCode): Rate
    {
        return new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]);
    }

    private function package(int $length = 200, int $width = 150, int $height = 50, int $weight = 500, ?string $description = null): Package
    {
        return new Package(array_filter([
            'length' => (string)$length, 'width' => (string)$width, 'height' => (string)$height, 'weight' => (string)$weight,
            'price' => '25', 'dimensionUnit' => 'mm', 'weightUnit' => 'g', 'description' => $description,
        ]));
    }

    private function address(): Address
    {
        return new Address($this->addressData());
    }

    private function addressData(): array
    {
        return [
            'firstName' => 'Maria', 'lastName' => 'Ivanova', 'street1' => 'пл. Свобода 6', 'street2' => 'ет. 2',
            'city' => 'Русе', 'postalCode' => '7000', 'countryCode' => 'BG', 'phone' => '0888000001',
            'email' => 'maria@example.com',
        ];
    }

    private function shipment(array $to = [], ?array $packages = null): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'firstName' => 'Ivan', 'lastName' => 'Petrov', 'companyName' => 'Test Store', 'street1' => 'бул. Витоша 1',
                'city' => 'София', 'postalCode' => '1000', 'countryCode' => 'BG', 'phone' => '0888000000',
                'email' => 'store@example.com',
            ]),
            'to' => new Address(array_merge($this->addressData(), $to)),
            'packages' => $packages ?? [$this->package()],
        ]);
    }
}
