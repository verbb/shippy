<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\PostNL;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

/**
 * PostNL's labels, tracking and pickup points, which need an API key. Static rates are covered by `PostNLTest`.
 */
class PostNLApiTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testWithoutAnAccountOnlyRatesAreAvailable(): void
    {
        $carrier = new PostNL();

        $this->assertTrue($carrier->canFetchRates());
        $this->assertFalse($carrier->canFetchTrackingStatus());
        $this->assertFalse($carrier->canCreateLabels());
        $this->assertFalse($carrier->canFetchPickupPoints());
        $this->assertSame([], $carrier->getAvailableLabelFormats());

        $carrier = new PostNL(['apiKey' => 'key']);

        $this->assertTrue($carrier->canFetchTrackingStatus());
        $this->assertFalse($carrier->canCreateLabels());

        $carrier = $this->carrier();

        $this->assertTrue($carrier->canCreateLabels());
        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertSame(['pdf', 'zpl', 'gif', 'jpg', 'png'], $carrier->getAvailableLabelFormats());
    }

    public function testLabelsNeedTheCustomerDetails(): void
    {
        $this->expectException(InvalidRequestException::class);

        $carrier = new PostNL(['apiKey' => 'key', 'httpHandler' => $this->transport->handler()]);
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pakket'));
    }

    public function testTheListPricesHaveNoPickupPointRate(): void
    {
        $shipment = $this->shipment();
        $shipment->addCarrier(new PostNL());

        $serviceCodes = array_map(fn(Rate $rate) => $rate->getServiceCode(), $shipment->getRates()->getRates());

        $this->assertContains('pakket', $serviceCodes);
        $this->assertNotContains('pakket-pickup-point', $serviceCodes);
    }

    public function testThePickupPointServiceCanBePricedFromAPriceTable(): void
    {
        $carrier = new PostNL([
            'priceTable' => [
                'rows' => [
                    ['service' => 'pakket-pickup-point', 'countries' => ['domestic'], 'maxWeight' => 10, 'price' => 6.25],
                ],
            ],
        ]);

        $rates = $carrier->getRates($this->shipment())->getRates();

        $this->assertSame(['pakket-pickup-point'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertTrue($carrier->isPickupPointService('pakket-pickup-point'));
        $this->assertFalse($carrier->isPickupPointService('pakket'));
    }

    public function testDomesticParcelLabel(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('postnl/shipment-created.json');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pakket'));
        $request = $this->transport->lastRequest();

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://api-sandbox.postnl.nl/shipment/delivery/v4/labelconfirm', (string)$request->getUri());
        $this->assertSame('test-key', $request->getHeaderLine('apikey'));

        $body = json_decode((string)$request->getBody(), true);

        $this->assertSame([
            'customerNumber' => '11223344',
            'customerCode' => 'DEVC',
            'address' => [
                'companyName' => 'Test Store',
                'street' => 'Damstraat',
                'houseNumber' => '1',
                'postalCode' => '1012AB',
                'city' => 'Amsterdam',
                'countryIso' => 'NL',
            ],
            'contact' => [
                'firstName' => 'Anna',
                'lastName' => 'Jansen',
                'email' => 'store@example.com',
            ],
        ], $body['sender']);

        $this->assertSame([
            'street' => 'Waldorpstraat',
            'houseNumber' => '3',
            'houseNumberAddition' => 'bis',
            'postalCode' => '2521CA',
            'city' => 'Den Haag',
            'countryIso' => 'NL',
        ], $body['receiver']['address']);
        $this->assertSame(['firstName' => 'Jan', 'lastName' => 'de Vries', 'email' => 'jan@example.com', 'mobileNumber' => '0612345678'], $body['receiver']['contact']);
        $this->assertSame('parcel', $body['shipmentType']);
        $this->assertSame([['dimensions' => ['weight' => 1500, 'length' => 300, 'width' => 200, 'height' => 100]]], $body['items']);
        $this->assertArrayNotHasKey('internationalShipmentData', $body);
        $this->assertArrayNotHasKey('services', $body);
        $this->assertArrayNotHasKey('deliveryLocation', $body);
        $this->assertArrayNotHasKey('pickupPoint', $body);

        $labels = $response->getLabels();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $labels);
        $this->assertSame('3SDEVC2001234', $labels[0]->getTrackingNumber());
        $this->assertSame('3SDEVC2001234', $labels[0]->getLabelId());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
        $this->assertStringStartsWith('%PDF', base64_decode($labels[0]->getLabelData()));
    }

    public function testLongNamesAreTrimmed(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('postnl/shipment-created.json');

        $carrier->getLabels($this->shipment([
            'firstName' => 'Vereniging van Eigenaren Appartementen',
            'lastName' => str_repeat('é', 40),
            'companyName' => 'Coöperatieve Vereniging van Eigenaren Utrecht',
        ]), $this->rate($carrier, 'pakket'));

        $receiver = json_decode((string)$this->transport->lastRequest()->getBody(), true)['receiver'];

        $this->assertSame('Vereniging van Eigenaren Appartemen', $receiver['contact']['firstName']);
        $this->assertSame(str_repeat('é', 35), $receiver['contact']['lastName']);
        $this->assertSame('Coöperatieve Vereniging van Eigenar', $receiver['address']['companyName']);
    }

    public function testEachPackageIsItsOwnShipment(): void
    {
        $carrier = $this->carrier();
        $shipment = $this->shipment();
        $shipment->addPackage(new Package(['length' => '200', 'width' => '200', 'height' => '200', 'weight' => '800', 'dimensionUnit' => 'mm', 'weightUnit' => 'g', 'reference' => 'BOX-2']));

        $this->transport->queueFixture('postnl/shipment-created.json');
        $this->transport->queueFixture('postnl/shipment-created.json');

        $response = $carrier->getLabels($shipment, $this->rate($carrier, 'pakket'));

        $this->assertCount(2, $this->transport->requests());
        $this->assertCount(2, $response->getLabels());

        $body = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame(['shipmentReference' => 'BOX-2'], $body['items'][0]['customerReferences']);
    }

    public function testServicesMapToShipmentTypesAndServices(): void
    {
        $cases = [
            ['brievenbuspakje', 'NL', 'letterbox', null, null],
            ['aangetekend', 'NL', 'parcel', ['registered' => true], null],
            ['verzekerservice', 'NL', 'parcel', ['insuredValue' => 120], null],
            ['pakket', 'BE', 'parcel', null, null],
            ['pakket', 'DE', 'parcel', null, ['bundle' => 'track_trace']],
            ['brievenbuspakje', 'DE', 'letterbox', null, ['bundle' => 'track_trace']],
            ['pakket-no-track-and-trace', 'US', 'packet', null, ['bundle' => 'untracked']],
            ['aangetekend', 'GB', 'parcel', null, ['bundle' => 'insured']],
            ['verzekerservice', 'FR', 'parcel', null, ['bundle' => 'insured_plus']],
        ];

        foreach ($cases as [$serviceCode, $countryCode, $shipmentType, $services, $international]) {
            $carrier = $this->carrier();
            $this->transport->queueFixture('postnl/shipment-created.json');

            $response = $carrier->getLabels($this->shipment(['countryCode' => $countryCode]), $this->rate($carrier, $serviceCode));
            $body = json_decode((string)$this->transport->lastRequest()->getBody(), true);

            $this->assertSame([], $response->getErrors(), $serviceCode);
            $this->assertSame($shipmentType, $body['shipmentType'], "{$serviceCode} to {$countryCode}");
            $this->assertSame($services, $body['services'] ?? null, "{$serviceCode} to {$countryCode}");
            $this->assertSame($international, $body['internationalShipmentData'] ?? null, "{$serviceCode} to {$countryCode}");
        }
    }

    public function testParcelsArentInsuredForAValueInAnotherCurrency(): void
    {
        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(['countryCode' => 'NL'])->setCurrency('USD'), $this->rate($carrier, 'verzekerservice'));

        $this->assertCount(0, $this->transport->requests());
        $this->assertStringContainsString('in euros', json_encode($response->getErrors(), JSON_UNESCAPED_UNICODE));
    }

    public function testInternationalParcelsSayWhoReceivesThem(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('postnl/shipment-created.json');
        $this->transport->queueFixture('postnl/shipment-created.json');

        $carrier->getLabels($this->shipment(['countryCode' => 'DE']), $this->rate($carrier, 'pakket'));
        $this->assertSame('consumer', json_decode((string)$this->transport->lastRequest()->getBody(), true)['receiver']['type']);

        $carrier->getLabels($this->shipment(['countryCode' => 'DE', 'companyName' => 'Beispiel GmbH']), $this->rate($carrier, 'pakket'));
        $this->assertSame('business', json_decode((string)$this->transport->lastRequest()->getBody(), true)['receiver']['type']);
    }

    public function testVerzekerserviceNeedsAValue(): void
    {
        $carrier = $this->carrier();
        $shipment = $this->shipment([], ['price' => '0']);

        $response = $carrier->getLabels($shipment, $this->rate($carrier, 'verzekerservice'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame([], $this->transport->requests());

        // The value can come from the label options
        $this->transport->queueFixture('postnl/shipment-created.json');

        $response = $carrier->getLabels($shipment, $this->rate($carrier, 'verzekerservice'), ['services' => ['insuredValue' => 250]]);

        $this->assertCount(1, $response->getLabels());
        $this->assertSame(['insuredValue' => 250], json_decode((string)$this->transport->lastRequest()->getBody(), true)['services']);
    }

    public function testLettersAndCashOnDeliveryHaveNoLabels(): void
    {
        $carrier = $this->carrier();

        foreach (['brief', 'betaalservice'] as $serviceCode) {
            $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, $serviceCode));

            $this->assertSame([], $response->getLabels());
            $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        }

        $this->assertSame([], $this->transport->requests());
    }

    public function testPickupPointLabelNeedsAPoint(): void
    {
        $carrier = $this->carrier();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pakket-pickup-point'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame([], $this->transport->requests());
    }

    public function testPickupPointLabelIsSentToThePoint(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('postnl/shipment-created.json');
        $this->transport->queueFixture('postnl/shipment-created.json');
        $this->transport->queueFixture('postnl/shipment-created.json');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pakket-pickup-point'), [
            'pickupPoint' => new PickupPoint(['id' => '204732']),
        ]);

        $body = json_decode((string)$this->transport->lastRequest()->getBody(), true);

        $this->assertCount(1, $response->getLabels());
        $this->assertSame(['pickupLocationId' => '204732'], $body['deliveryLocation']);
        $this->assertSame('parcel', $body['shipmentType']);
        $this->assertArrayNotHasKey('pickupPoint', $body);

        // Abroad, a point is a pickup (PUDO) shipment
        $carrier->getLabels($this->shipment(['countryCode' => 'BE']), $this->rate($carrier, 'pakket'), ['pickupPoint' => '204732']);
        $carrier->getLabels($this->shipment(['countryCode' => 'DE']), $this->rate($carrier, 'pakket-pickup-point'), ['pickupPoint' => '9010']);

        $requests = $this->transport->requests();
        $belgium = json_decode((string)$requests[1]->getBody(), true);
        $germany = json_decode((string)$requests[2]->getBody(), true);

        $this->assertSame(['pickupLocationId' => '204732'], $belgium['deliveryLocation']);
        $this->assertArrayNotHasKey('internationalShipmentData', $belgium);
        $this->assertSame(['pickupLocationId' => '9010'], $germany['deliveryLocation']);
        $this->assertSame(['bundle' => 'track_trace', 'pudo' => true], $germany['internationalShipmentData']);
    }

    public function testLabelFormatsAndOptions(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('postnl/shipment-created.json');
        $this->transport->queueFixture('postnl/shipment-created.json');

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pakket'), [
            'format' => 'zpl',
            'resolution' => 300,
            'handoverDate' => '2026-12-14',
            'services' => ['deliveryConfirmation' => 'signature'],
        ]);

        $body = json_decode((string)$this->transport->lastRequest()->getBody(), true);

        $this->assertSame(['outputType' => 'zpl', 'resolution' => '300'], $body['labelSettings']);
        $this->assertSame('2026-12-14', $body['handoverDate']);
        $this->assertSame(['deliveryConfirmation' => 'signature'], $body['services']);

        // A native label setting wins over the generic format
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pakket'), [
            'format' => 'zpl',
            'labelSettings' => ['outputType' => 'gif', 'pageOrientation' => 'landscape'],
        ]);

        $body = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame(['outputType' => 'gif', 'pageOrientation' => 'landscape'], $body['labelSettings']);
    }

    public function testTheShippingLabelIsPickedOverAReturnLabel(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('postnl/shipment-created-with-return.json');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pakket'));
        $labels = $response->getLabels();

        $this->assertCount(1, $labels);
        $this->assertSame('3SDEVC2001235', $labels[0]->getTrackingNumber());
        $this->assertStringStartsWith('%PDF', base64_decode($labels[0]->getLabelData()));
    }

    public function testLabelErrorsNameTheField(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('postnl/shipment-bad-request.json', 400);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pakket'));

        $this->assertSame([], $response->getLabels());
        $this->assertContains('One or more business errors occurred: receiver.address.postalCode: The postal code is not valid for the country.', $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
        $this->assertSame(400, $response->getFailures()[0]->getStatusCode());
    }

    public function testAnInvalidApiKeyIsAnAuthenticationFailure(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('postnl/unauthorized.json', 401);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pakket'));
        $categories = array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures());

        $this->assertContains("Failed to resolve API Key variable 'request.header.apikey'", $response->getErrors());
        $this->assertContains(Failure::CATEGORY_AUTHENTICATION, $categories);
    }

    public function testProductionUsesTheProductionHost(): void
    {
        $carrier = $this->carrier(['isProduction' => true]);
        $this->transport->queueFixture('postnl/status-not-found.json');

        $carrier->getTrackingStatus(['3SDEVC2001234']);

        $this->assertSame('https://api.postnl.nl/shipment/v2/status/barcode/3SDEVC2001234?detail=true&language=EN', (string)$this->transport->lastRequest()->getUri());
    }

    public function testTracking(): void
    {
        $carrier = new PostNL(['apiKey' => 'test-key', 'httpHandler' => $this->transport->handler()]);
        $this->transport->queueFixture('postnl/status-complete.json');

        $response = $carrier->getTrackingStatus(['3SDEVC 2001234'], ['language' => 'nl', 'maxDays' => 30]);
        $request = $this->transport->lastRequest();

        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://api-sandbox.postnl.nl/shipment/v2/status/barcode/3SDEVC2001234?detail=true&language=NL&maxDays=30', (string)$request->getUri());
        $this->assertSame('test-key', $request->getHeaderLine('apikey'));

        $tracking = $response->getTracking()[0];

        $this->assertSame([], $response->getErrors());
        $this->assertSame('3SDEVC2001234', $tracking->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking->getStatus());
        $this->assertSame('Shipment out for delivery', $tracking->getStatusDetail());
        $this->assertSame('2026-12-15 16:50', $tracking->getEstimatedDelivery()->format('Y-m-d H:i'));
        $this->assertSame('1500', $tracking->getWeight());
        $this->assertSame('g', $tracking->getWeightUnit());

        // "Not applicable" statuses are left out
        $details = $tracking->getDetails();

        $this->assertSame(['7', '5', '2', '1'], array_map(fn($detail) => $detail->getStatusDetail(), $details));
        $this->assertSame([Tracking::STATUS_OUT_FOR_DELIVERY, Tracking::STATUS_IN_TRANSIT, Tracking::STATUS_IN_TRANSIT, Tracking::STATUS_PRE_TRANSIT], array_map(fn($detail) => $detail->getStatus(), $details));
        $this->assertSame('Shipment sorted', $details[1]->getDescription());
        $this->assertSame('2026-12-15 09:58:11', $details[1]->getDate()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-14 19:19:31', $details[3]->getDate()->format('Y-m-d H:i:s'));
    }

    public function testTrackingAMultiColloParcel(): void
    {
        $carrier = new PostNL(['apiKey' => 'test-key', 'httpHandler' => $this->transport->handler()]);
        $this->transport->queueFixture('postnl/status-delivered-multicollo.json');
        $this->transport->queueFixture('postnl/status-delivered-multicollo.json');

        $tracking = $carrier->getTrackingStatus(['3SDEVC7755088', '3SDEVC5672025'])->getTracking();

        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $tracking[0]->getStatus());
        $this->assertCount(2, $tracking[0]->getDetails());

        // A history of one status is given as the status itself
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[1]->getStatus());
        $this->assertCount(1, $tracking[1]->getDetails());
    }

    public function testTrackingAnUnknownBarcode(): void
    {
        $carrier = new PostNL(['apiKey' => 'test-key', 'httpHandler' => $this->transport->handler()]);
        $this->transport->queueFixture('postnl/status-not-found.json');
        $this->transport->queueFixture('postnl/status-fault.json', 400);

        $response = $carrier->getTrackingStatus(['3SDEVC0000000', 'BAD']);
        $tracking = $response->getTracking();

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[0]->getStatus());
        $this->assertSame(Tracking::STATUS_ERROR, $tracking[1]->getStatus());
        $this->assertContains('Invalid barcode supplied', $response->getErrors());
        $this->assertSame('BAD', $response->getFailures()[0]->getReference());
    }

    public function testTrackingNeedsAnApiKey(): void
    {
        $this->expectException(InvalidRequestException::class);

        (new PostNL())->getTrackingStatus(['3SDEVC2001234']);
    }

    public function testPickupPoints(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('postnl/locations-near-address.json');

        $response = $carrier->getPickupPoints(new Address([
            'street1' => 'Damstraat 1',
            'city' => 'Amsterdam',
            'postalCode' => '1012 AB',
            'countryCode' => 'NL',
        ]), ['limit' => 25, 'pickupDate' => '2026-12-16']);

        $request = $this->transport->lastRequest();

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://api-sandbox.postnl.nl/shipment/delivery/v4/locations/near-address', (string)$request->getUri());
        $this->assertSame([
            'numberOfLocations' => 10,
            'locationTypes' => ['retail', 'parcel_locker'],
            'pickupDate' => '2026-12-16',
            'customerCode' => 'DEVC',
            'customerNumber' => '11223344',
            'receiverAddress' => [
                'countryIso' => 'NL',
                'postalCode' => '1012AB',
                'street' => 'Damstraat',
                'houseNumber' => '1',
                'city' => 'Amsterdam',
            ],
        ], json_decode((string)$request->getBody(), true));

        $points = $response->getPickupPoints();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(2, $points);
        $this->assertSame('204732', $points[0]->getId());
        $this->assertSame('Primera Centrum', $points[0]->getName());
        $this->assertSame(PickupPoint::TYPE_SHOP, $points[0]->getType());
        $this->assertSame('Damstraat 12', $points[0]->getAddress()->getStreet1());
        $this->assertSame('1012AB', $points[0]->getAddress()->getPostalCode());
        $this->assertSame(52.3727, $points[0]->getLatitude());
        $this->assertSame(350, $points[0]->getDistance());
        $this->assertSame([
            ['day' => 1, 'open' => '09:00', 'close' => '12:30'],
            ['day' => 1, 'open' => '13:00', 'close' => '18:00'],
            ['day' => 6, 'open' => '10:00', 'close' => '17:00'],
        ], $points[0]->getOpeningHours());
        $this->assertSame(PickupPoint::TYPE_LOCKER, $points[1]->getType());
        $this->assertSame('Stationsplein 1 A', $points[1]->getAddress()->getStreet1());
    }

    public function testPickupPointsNearCoordinates(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('postnl/locations-near-address.json');

        $carrier->getPickupPoints(new Address(['countryCode' => 'BE']), ['latitude' => 51.2093, 'longitude' => 3.2247, 'type' => 'parcel_locker', 'limit' => 3]);
        $request = $this->transport->lastRequest();
        $body = json_decode((string)$request->getBody(), true);

        $this->assertSame('https://api-sandbox.postnl.nl/shipment/delivery/v4/locations/near-coordinates', (string)$request->getUri());
        $this->assertSame(['latitude' => 51.2093, 'longitude' => 3.2247], $body['coordinates']);
        $this->assertSame('BE', $body['receiverCountryIso']);
        $this->assertSame(['parcel_locker'], $body['locationTypes']);
        $this->assertSame(3, $body['numberOfLocations']);
        $this->assertSame((new \DateTime('tomorrow'))->format('Y-m-d'), $body['pickupDate']);
        $this->assertArrayNotHasKey('receiverAddress', $body);
    }

    public function testPickupPointErrors(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('postnl/locations-not-found.json', 404);
        $this->transport->queueFixture('postnl/locations-validation-error.json', 400);

        $response = $carrier->getPickupPoints(new Address(['postalCode' => '9999ZZ', 'countryCode' => 'NL']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertContains('Business error occurred.: request: No locations found for payload', $response->getErrors());

        $response = $carrier->getPickupPoints(new Address(['postalCode' => '1', 'countryCode' => 'NL']));

        $this->assertContains('One or more validation errors occurred.: receiverAddress.postalCode: The field postalCode must be a string with a minimum length of 4.', $response->getErrors());
    }

    private function carrier(array $config = []): PostNL
    {
        return new PostNL(array_merge([
            'apiKey' => 'test-key',
            'customerNumber' => '11223344',
            'customerCode' => 'DEVC',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function rate(PostNL $carrier, string $serviceCode): Rate
    {
        return new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]);
    }

    private function shipment(array $to = [], array $package = []): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'firstName' => 'Anna', 'lastName' => 'Jansen', 'companyName' => 'Test Store', 'street1' => 'Damstraat 1',
                'city' => 'Amsterdam', 'postalCode' => '1012 AB', 'countryCode' => 'NL', 'email' => 'store@example.com',
            ]),
            'to' => new Address(array_merge([
                'firstName' => 'Jan', 'lastName' => 'de Vries', 'street1' => 'Waldorpstraat 3 bis', 'city' => 'Den Haag',
                'postalCode' => '2521 CA', 'countryCode' => 'NL', 'phone' => '06 1234 5678', 'email' => 'jan@example.com',
            ], $to)),
            'packages' => [
                new Package(array_merge([
                    'length' => '300', 'width' => '200', 'height' => '100', 'weight' => '1500', 'price' => '120',
                    'dimensionUnit' => 'mm', 'weightUnit' => 'g',
                ], $package)),
            ],
        ]);
    }
}
