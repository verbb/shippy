<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\DPDGermany;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class DPDGermanyTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testCapabilities(): void
    {
        $carrier = $this->carrier();

        $this->assertTrue(DPDGermany::supportsPickupPoints());
        $this->assertSame(['Shop_Delivery'], DPDGermany::getPickupPointServiceCodes());
        $this->assertTrue($carrier->isPickupPointService('Shop_Delivery'));
        $this->assertFalse($carrier->isPickupPointService('Classic'));
        $this->assertSame(['pdf'], $carrier->getAvailableLabelFormats());
        $this->assertTrue($carrier->canCreateLabels());
        $this->assertTrue($carrier->canFetchTrackingStatus());
        $this->assertTrue($carrier->canFetchPickupPoints());

        // Rates need a price table
        $this->assertFalse($carrier->canFetchRates());
        $this->assertTrue($this->carrier(['priceTable' => ['rows' => [['service' => 'Classic', 'countries' => 'domestic', 'maxWeight' => 31.5, 'price' => 5]]]])->canFetchRates());

        // The other operations need every credential
        $carrier = $this->carrier(['userToken' => null]);
        $this->assertFalse($carrier->canCreateLabels());
        $this->assertFalse($carrier->canFetchTrackingStatus());
        $this->assertFalse($carrier->canFetchPickupPoints());
        $this->assertSame([], $carrier->getAvailableLabelFormats());

        $this->assertSame('https://tracking.dpd.de/status/en_US/parcel/09981122334455', DPDGermany::getTrackingUrl('09981122334455'));
    }

    public function testRatesWithoutAPriceTableAreAConfigurationFailure(): void
    {
        $response = $this->carrier()->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(['DPD Germany has no public prices, so it needs a price table for rates.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testRatesComeFromThePriceTableInEuros(): void
    {
        $carrier = $this->carrier(['priceTable' => ['rows' => [
            ['service' => 'Classic', 'countries' => 'domestic', 'maxWeight' => 31.5, 'price' => 5.95],
            ['service' => 'Shop_Delivery', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 4.50],
            ['service' => 'Classic_COD', 'countries' => 'domestic', 'maxWeight' => 31.5, 'price' => 9.00],
        ]]]);

        $rates = $carrier->getRates($this->shipment())->getRates();

        // Cash on delivery isn't a service Shippy books, so its row is ignored
        $this->assertSame(['Classic', 'Shop_Delivery'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertSame('EUR', $rates[0]->getCurrency());
        $this->assertSame(11.9, (float)$rates[0]->getRate());
        $this->assertSame('DPD Shop Delivery', $rates[1]->getServiceName());
    }

    public function testLabelRequestSendsCredentialsAsHeadersAndAnOrderForEachPackage(): void
    {
        $this->transport->queueFixture('dpd-germany/set-order-success.json');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Classic']), [
            'OrderSettings' => ['ShipDate' => '2026-12-14'],
        ]);

        $request = $this->transport->lastRequest();
        $payload = json_decode((string)$request->getBody(), true);

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://cloud-stage.dpd.com/api/v1/setOrder', (string)$request->getUri());
        $this->assertSame('100', $request->getHeaderLine('Version'));
        $this->assertSame('en_EN', $request->getHeaderLine('Language'));
        $this->assertSame('ShippyPartner', $request->getHeaderLine('PartnerCredentials-Name'));
        $this->assertSame('partner-token-123', $request->getHeaderLine('PartnerCredentials-Token'));
        $this->assertSame('123456', $request->getHeaderLine('UserCredentials-cloudUserID'));
        $this->assertSame('user-token-456', $request->getHeaderLine('UserCredentials-Token'));

        $this->assertSame('startOrder', $payload['OrderAction']);
        $this->assertSame(['ShipDate' => '2026-12-14', 'LabelSize' => 'PDF_A6', 'LabelStartPosition' => 'UpperLeft'], $payload['OrderSettings']);
        $this->assertCount(2, $payload['OrderDataList']);

        $this->assertSame([
            'Company' => 'Muster GmbH',
            'Street' => 'Pariser Platz',
            'HouseNo' => '1',
            'Country' => 'DE',
            'ZipCode' => '10117',
            'City' => 'Berlin',
            'Phone' => '030 1234567',
            'Mail' => 'erika@example.com',
            'FirstName' => 'Erika',
            'LastName' => 'Mustermann',
        ], $payload['OrderDataList'][0]['ShipAddress']);

        $this->assertSame(0, $payload['OrderDataList'][0]['ParcelShopID']);

        $this->assertSame([
            'ShipService' => 'Classic',
            'Weight' => 2.5,
            'Content' => 'Books',
            'YourInternalID' => 'ORDER-1001-1',
            'Reference1' => 'ORDER-1001-1',
        ], $payload['OrderDataList'][0]['ParcelData']);

        // Packages without a description or reference still send the fields DPD needs
        $this->assertSame(['ShipService' => 'Classic', 'Weight' => 0.75, 'Content' => 'Goods', 'YourInternalID' => '2', 'Reference1' => '2'], $payload['OrderDataList'][1]['ParcelData']);

        $labels = $response->getLabels();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $labels);
        $this->assertSame('09981122334455', $labels[0]->getTrackingNumber());
        $this->assertSame('09981122334455', $labels[0]->getLabelId());
        $this->assertSame(['09981122334455', '09981122334462'], $labels[0]->getResponse()['trackingNumbers']);
        $this->assertSame('JVBERi0xLjQKJcOkw7zDtsOfCg==', $labels[0]->getLabelData());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
    }

    public function testProductionUsesTheLiveHost(): void
    {
        $this->transport->queueFixture('dpd-germany/set-order-success.json');

        $carrier = $this->carrier(['isProduction' => true]);
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Classic']));

        $this->assertSame('https://cloud.dpd.com/api/v1/setOrder', (string)$this->transport->lastRequest()->getUri());
    }

    public function testLabelOptionsReplaceTheOrderFields(): void
    {
        $this->transport->queueFixture('dpd-germany/set-order-success.json');

        $carrier = $this->carrier(['language' => 'de_DE']);
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Classic_Predict']), [
            'format' => 'pdf',
            'size' => 'A4',
            'OrderSettings' => ['ShipDate' => new \DateTime('2026-12-15 09:00:00'), 'LabelStartPosition' => 'LowerRight'],
            'ParcelData' => ['Content' => 'Kleidung', 'Reference2' => 'Gift'],
            'ShipAddress' => ['Phone' => '+49 170 1234567'],
        ]);

        $request = $this->transport->lastRequest();
        $payload = json_decode((string)$request->getBody(), true);

        $this->assertSame('de_DE', $request->getHeaderLine('Language'));
        $this->assertSame(['ShipDate' => '2026-12-15', 'LabelSize' => 'PDF_A4', 'LabelStartPosition' => 'LowerRight'], $payload['OrderSettings']);

        foreach ($payload['OrderDataList'] as $orderData) {
            $this->assertSame('Classic_Predict', $orderData['ParcelData']['ShipService']);
            $this->assertSame('Kleidung', $orderData['ParcelData']['Content']);
            $this->assertSame('Gift', $orderData['ParcelData']['Reference2']);
            $this->assertSame('+49 170 1234567', $orderData['ShipAddress']['Phone']);
        }
    }

    public function testShopDeliverySendsTheChosenParcelShop(): void
    {
        $carrier = $this->carrier();

        foreach ([new PickupPoint(['id' => '1234567']), ['id' => 1234567, 'name' => 'Kiosk'], '1234567', 1234567] as $pickupPoint) {
            $this->transport->queueFixture('dpd-germany/set-order-success.json');

            $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Shop_Delivery']), [
                'pickupPoint' => $pickupPoint,
            ]);

            $payload = json_decode((string)$this->transport->lastRequest()->getBody(), true);

            $this->assertSame([], $response->getErrors());
            $this->assertSame(1234567, $payload['OrderDataList'][0]['ParcelShopID']);
            $this->assertSame('Shop_Delivery', $payload['OrderDataList'][0]['ParcelData']['ShipService']);
            $this->assertArrayNotHasKey('pickupPoint', $payload);
        }

        // A pickup point is only sent for Shop Delivery
        $this->transport->queueFixture('dpd-germany/set-order-success.json');
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Classic']), ['pickupPoint' => '1234567']);
        $payload = json_decode((string)$this->transport->lastRequest()->getBody(), true);

        $this->assertSame(0, $payload['OrderDataList'][0]['ParcelShopID']);
    }

    public function testShopDeliveryWithoutAPickupPointIsAConfigurationFailure(): void
    {
        $carrier = $this->carrier();

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Shop_Delivery']));

        $this->assertSame([], $response->getLabels());
        $this->assertStringContainsString('need the customer’s chosen DPD Pickup parcel shop', $response->getErrors()[0]);
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame(Failure::OPERATION_LABELS, $response->getFailures()[0]->getOperation());

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Shop_Delivery']), ['pickupPoint' => 'DE12345']);

        $this->assertSame(['DPD parcel shop IDs are numbers, but the `pickupPoint` label option is “DE12345”.'], $response->getErrors());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testMoreThanThirtyPackagesIsAConfigurationFailure(): void
    {
        $carrier = $this->carrier();
        $packages = array_fill(0, 31, new Package(['weight' => '1', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']));

        $response = $carrier->getLabels($this->shipment($packages), new Rate(['carrier' => $carrier, 'serviceCode' => 'Classic']));

        $this->assertSame(['DPD creates labels for at most 30 packages at a time.'], $response->getErrors());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testLabelErrorsAreReported(): void
    {
        $this->transport->queueFixture('dpd-germany/set-order-address-error.json');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Classic']));

        $this->assertSame([], $response->getLabels());
        $this->assertSame([
            'CLOUD_ADDRESS_STREETCODE: Street name not found. Did you mean: Pariser Platz?',
            'CLOUD_API_ORDER_PARCELSHOP: Invalid parcel shop number.',
        ], $response->getErrors());

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_CARRIER, $failure->getCategory());
        $this->assertSame('CLOUD_ADDRESS_STREETCODE', $failure->getCode());
        $this->assertCount(2, $response->getFailures());
    }

    public function testRejectedCredentialsAreAuthenticationFailures(): void
    {
        $this->transport->queueFixture('dpd-germany/credentials-error.json');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Classic']));

        $this->assertSame(["CLOUD_API_PARTNERCREDENTIALS: Invalid 'Partner Credentials'."], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
    }

    public function testHttpErrorsAreReported(): void
    {
        $this->transport->queueJson(['Message' => 'No HTTP resource was found that matches the request URI.'], 404);

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Classic']));

        $this->assertContains('No HTTP resource was found that matches the request URI.', $response->getErrors());
        $this->assertContains(404, array_map(fn(Failure $failure) => $failure->getStatusCode(), $response->getFailures()));
    }

    public function testMissingCredentialsThrow(): void
    {
        $carrier = $this->carrier(['partnerToken' => null]);

        $this->expectException(InvalidRequestException::class);
        $carrier->getTrackingStatus(['09981122334455']);
    }

    public function testStreetsAreSplitIntoStreetAndHouseNumber(): void
    {
        $carrier = $this->carrier();

        $streets = [
            ['Pariser Platz 1', '', 'Pariser Platz', '1'],
            ['Musterstr. 12a', '', 'Musterstr.', '12a'],
            ['Hauptstraße 5 b', '', 'Hauptstraße', '5b'],
            ['Straße des 17. Juni 135', '', 'Straße des 17. Juni', '135'],
            ['Am Markt 10-12', '', 'Am Markt', '10-12'],
            ['5 Rue de Lobau', '', 'Rue de Lobau', '5'],
            ['Musterweg', '7', 'Musterweg', '7'],
            ['Musterweg', 'Hinterhaus', 'Musterweg', ''],
        ];

        foreach ($streets as [$street1, $street2, $street, $houseNo]) {
            $this->transport->queueFixture('dpd-germany/set-order-success.json');

            $shipment = $this->shipment();
            $shipment->getTo()->setStreet1($street1)->setStreet2($street2);
            $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'Classic']));

            $address = json_decode((string)$this->transport->lastRequest()->getBody(), true)['OrderDataList'][0]['ShipAddress'];

            $this->assertSame($street, $address['Street'], $street1);
            $this->assertSame($houseNo, $address['HouseNo'] ?? '', $street1);
        }
    }

    public function testAddressesWithoutAPostcodeOrBothNamesAndStatesOutsideNorthAmerica(): void
    {
        $carrier = $this->carrier();

        $this->transport->queueFixture('dpd-germany/set-order-success.json');
        $carrier->getLabels($this->shipment([], ['firstName' => 'Erika', 'lastName' => '', 'postalCode' => '', 'stateProvince' => 'BE']), new Rate(['carrier' => $carrier, 'serviceCode' => 'Classic']));
        $address = json_decode((string)$this->transport->lastRequest()->getBody(), true)['OrderDataList'][0]['ShipAddress'];

        $this->assertSame('Erika', $address['Name']);
        $this->assertArrayNotHasKey('FirstName', $address);
        $this->assertSame('0', $address['ZipCode']);
        $this->assertArrayNotHasKey('State', $address);

        $this->transport->queueFixture('dpd-germany/set-order-success.json');
        $carrier->getLabels($this->shipment([], ['countryCode' => 'US', 'stateProvince' => 'NY', 'city' => 'New York', 'postalCode' => '10118', 'street1' => '350 5th Avenue']), new Rate(['carrier' => $carrier, 'serviceCode' => 'Express_International']));
        $address = json_decode((string)$this->transport->lastRequest()->getBody(), true)['OrderDataList'][0]['ShipAddress'];

        $this->assertSame('NY', $address['State']);
        $this->assertSame('5th Avenue', $address['Street']);
        $this->assertSame('350', $address['HouseNo']);
    }

    public function testTrackingIsReadFromTheOrderStatus(): void
    {
        $this->transport->queueFixture('dpd-germany/order-status-delivered.json');

        $response = $this->carrier()->getTrackingStatus(['0998 1122 3344 55'], ['postalCode' => '10117']);

        $this->assertSame('https://cloud-stage.dpd.com/api/v1/getOrderStatus/09981122334455/10117', (string)$this->transport->lastRequest()->getUri());
        $this->assertSame('GET', $this->transport->lastRequest()->getMethod());
        $this->assertSame([], $response->getErrors());

        $tracking = $response->getTracking()[0];

        $this->assertSame('09981122334455', $tracking->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking->getStatus());
        $this->assertSame('Your parcel has been delivered.', $tracking->getStatusDetail());
        $this->assertSame('2026-12-10', $tracking->getEstimatedDelivery()->format('Y-m-d'));
        $this->assertSame('2.50', $tracking->getWeight());
        $this->assertSame('kg', $tracking->getWeightUnit());

        // Newest first
        $details = $tracking->getDetails();
        $this->assertCount(5, $details);
        $this->assertSame(Tracking::STATUS_DELIVERED, $details[0]->getStatus());
        $this->assertSame('2026-12-10 13:42:18', $details[0]->getDate()->format('Y-m-d H:i:s'));
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $details[1]->getStatus());
        $this->assertSame('Berlin', $details[2]->getLocation());
        $this->assertSame('Your parcel is at the delivery depot.', $details[2]->getDescription());
        $this->assertSame('At the delivery depot', $details[2]->getStatusDetail());
        $this->assertSame('Aschaffenburg', $details[4]->getLocation());
        $this->assertSame('2026-12-09 17:05:44', $details[4]->getDate()->format('Y-m-d H:i:s'));
    }

    public function testTrackingAtAParcelShopWithoutAPostcode(): void
    {
        $this->transport->queueFixture('dpd-germany/order-status-parcel-shop.json');

        $response = $this->carrier()->getTrackingStatus(['09981122334462']);

        // An unknown postcode is sent as `null`, which gets DPD's anonymous view
        $this->assertSame('https://cloud-stage.dpd.com/api/v1/getOrderStatus/09981122334462/null', (string)$this->transport->lastRequest()->getUri());

        $tracking = $response->getTracking()[0];
        $details = $tracking->getDetails();

        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $tracking->getStatus());
        $this->assertNull($tracking->getEstimatedDelivery());
        $this->assertNull($tracking->getWeight());
        $this->assertCount(4, $details);
        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $details[0]->getStatus());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $details[1]->getStatus());
    }

    public function testTrackingAcceptsTheOlderTopLevelShapeAndPostcodesPerNumber(): void
    {
        $fixture = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/dpd-germany/order-status-delivered.json'), true);
        $this->transport->queueJson(array_replace($fixture, $fixture['OrderStatus'], ['OrderStatus' => null]));
        $this->transport->queueFixture('dpd-germany/order-status-no-data.json');

        $response = $this->carrier()->getTrackingStatus(['09981122334455', '09981122334499'], ['postalCode' => ['09981122334455' => '10117']]);
        $requests = $this->transport->requests();

        $this->assertStringEndsWith('/getOrderStatus/09981122334455/10117', (string)$requests[0]->getUri());
        $this->assertStringEndsWith('/getOrderStatus/09981122334499/null', (string)$requests[1]->getUri());

        $this->assertCount(1, $response->getTracking());
        $this->assertSame(Tracking::STATUS_DELIVERED, $response->getTracking()[0]->getStatus());
        $this->assertSame(['CLOUD_API_TRACKING_NODATA: No tracking data for the given parcel number.'], $response->getErrors());
        $this->assertSame('09981122334499', $response->getFailures()[0]->getReference());
    }

    public function testPickupPointsAreFoundByAddress(): void
    {
        $this->transport->queueFixture('dpd-germany/parcel-shop-finder.json');

        $response = $this->carrier()->getPickupPoints(new Address([
            'street1' => 'Unter den Linden 77',
            'city' => 'Berlin',
            'postalCode' => '10117',
            'countryCode' => 'DE',
        ]), ['limit' => 5]);

        $this->assertSame('https://cloud-stage.dpd.com/api/v1/ParcelShopFinder/5/Unter%20den%20Linden/77/10117/Berlin/DE/ConsigneePickup/null', (string)$this->transport->lastRequest()->getUri());
        $this->assertSame([], $response->getErrors());

        [$shop, $locker] = $response->getPickupPoints();

        $this->assertSame('1234567', $shop->getId());
        $this->assertSame('Kiosk am Brandenburger Tor', $shop->getName());
        $this->assertSame(PickupPoint::TYPE_SHOP, $shop->getType());
        $this->assertSame('Ebertstr. 24', $shop->getAddress()->getStreet1());
        $this->assertSame('10117', $shop->getAddress()->getPostalCode());
        $this->assertSame('DE', $shop->getAddress()->getCountryCode());
        $this->assertSame(52.51487, $shop->getLatitude());
        $this->assertSame(13.37761, $shop->getLongitude());
        $this->assertSame(420, $shop->getDistance());
        $this->assertSame([
            ['day' => 1, 'open' => '08:00', 'close' => '13:00'],
            ['day' => 1, 'open' => '14:00', 'close' => '19:00'],
            ['day' => 6, 'open' => '09:00', 'close' => '14:00'],
        ], $shop->getOpeningHours());

        $this->assertSame('7654321', $locker->getId());
        $this->assertSame(PickupPoint::TYPE_LOCKER, $locker->getType());
        $this->assertSame('DE', $locker->getAddress()->getCountryCode());
        $this->assertSame(1250, $locker->getDistance());
        $this->assertSame([['day' => 1, 'open' => '00:00', 'close' => '23:59']], $locker->getOpeningHours());
    }

    public function testPickupPointsAreFoundByCoordinates(): void
    {
        $this->transport->queueFixture('dpd-germany/parcel-shop-finder.json');

        $response = $this->carrier()->getPickupPoints(new Address(['countryCode' => 'DE']), [
            'latitude' => 52.5163,
            'longitude' => '13.3777',
            'limit' => 1,
            'service' => 'ReturnService',
            'hideOnClosedAt' => new \DateTime('2026-12-14 10:00:00', new \DateTimeZone('Europe/Berlin')),
        ]);

        $this->assertSame('https://cloud-stage.dpd.com/api/v1/ParcelShopFinder/1/13.3777/52.5163/ReturnService/2026-12-14T09%3A00%3A00', (string)$this->transport->lastRequest()->getUri());
        $this->assertCount(1, $response->getPickupPoints());
    }

    public function testPickupPointSearchesDropTrailingFullStops(): void
    {
        $this->transport->queueFixture('dpd-germany/parcel-shop-finder.json');

        $this->carrier()->getPickupPoints(new Address(['street1' => 'Luitpoldstr. 3', 'city' => 'Kitzingen', 'postalCode' => '97318', 'countryCode' => 'DE']));

        $this->assertSame('https://cloud-stage.dpd.com/api/v1/ParcelShopFinder/10/Luitpoldstr/3/97318/Kitzingen/DE/ConsigneePickup/null', (string)$this->transport->lastRequest()->getUri());
    }

    public function testPickupPointErrorsAreReported(): void
    {
        $this->transport->queueFixture('dpd-germany/parcel-shop-finder-error.json');

        $response = $this->carrier()->getPickupPoints(new Address(['countryCode' => 'DE']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame(['CLOUD_API_PARCELSHOPFINDER_ZIPCODEORCITY: Enter a postcode or city.'], $response->getErrors());
        $this->assertSame(Failure::OPERATION_PICKUP_POINTS, $response->getFailures()[0]->getOperation());
    }

    public function testPickupPointsWithoutCredentialsAreAConfigurationFailure(): void
    {
        $response = $this->carrier(['cloudUserId' => null])->getPickupPoints(new Address(['postalCode' => '10117', 'countryCode' => 'DE']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    private function carrier(array $config = []): DPDGermany
    {
        return new DPDGermany(array_replace([
            'partnerName' => 'ShippyPartner',
            'partnerToken' => 'partner-token-123',
            'cloudUserId' => 123456,
            'userToken' => 'user-token-456',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(array $packages = [], array $to = []): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'companyName' => 'Shippy Test GmbH',
                'street1' => 'Würzburger Str. 152',
                'city' => 'Aschaffenburg',
                'postalCode' => '63743',
                'countryCode' => 'DE',
            ]),
            'to' => new Address(array_replace([
                'firstName' => 'Erika',
                'lastName' => 'Mustermann',
                'companyName' => 'Muster GmbH',
                'email' => 'erika@example.com',
                'phone' => '030 1234567',
                'street1' => 'Pariser Platz 1',
                'city' => 'Berlin',
                'postalCode' => '10117',
                'countryCode' => 'DE',
            ], $to)),
            'packages' => $packages ?: [
                new Package(['weight' => '2500', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'g', 'dimensionUnit' => 'cm', 'reference' => 'ORDER-1001-1', 'description' => 'Books']),
                new Package(['weight' => '750', 'length' => '20', 'width' => '15', 'height' => '5', 'weightUnit' => 'g', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
