<?php
namespace verbb\shippy\tests\Unit;

use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use ReflectionProperty;
use verbb\shippy\carriers\DPDBenelux;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class DPDBeneluxTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();

        // Tokens are cached for the rest of a request, so each test starts without one
        $cache = new ReflectionProperty(DPDBenelux::class, 'authTokenCache');

        // Private properties need this before PHP 8.1, and it's deprecated from PHP 8.5
        if (PHP_VERSION_ID < 80100) {
            $cache->setAccessible(true);
        }

        $cache->setValue(null, []);
    }

    public function testCapabilities(): void
    {
        $carrier = $this->carrier();

        $this->assertTrue(DPDBenelux::supportsPickupPoints());
        $this->assertSame(['Shop'], DPDBenelux::getPickupPointServiceCodes());
        $this->assertTrue($carrier->isPickupPointService('Shop'));
        $this->assertFalse($carrier->isPickupPointService('Home'));
        $this->assertSame(['pdf', 'zpl'], $carrier->getAvailableLabelFormats());
        $this->assertTrue($carrier->canCreateLabels());
        $this->assertTrue($carrier->canFetchTrackingStatus());
        $this->assertTrue($carrier->canFetchPickupPoints());

        // Rates need a price table
        $this->assertFalse($carrier->canFetchRates());
        $this->assertTrue($this->carrier(['priceTable' => ['rows' => [['service' => 'Business', 'countries' => 'domestic', 'maxWeight' => 31.5, 'price' => 5]]]])->canFetchRates());

        // The other operations need a DelisID and a password or saved token
        $carrier = $this->carrier(['password' => null]);
        $this->assertFalse($carrier->canCreateLabels());
        $this->assertFalse($carrier->canFetchTrackingStatus());
        $this->assertFalse($carrier->canFetchPickupPoints());
        $this->assertSame([], $carrier->getAvailableLabelFormats());
        $this->assertTrue($this->carrier(['password' => null, 'authToken' => 'saved-token'])->canCreateLabels());

        $this->assertSame('https://www.dpdgroup.com/nl/mydpd/my-parcels/search?lang=en&parcelNumber=05220000000001', DPDBenelux::getTrackingUrl('0522 0000 0000 01'));
    }

    public function testSettings(): void
    {
        $carrier = $this->carrier();

        $this->assertSame('nl', $carrier->getBusinessUnit());
        $this->assertSame('en_US', $carrier->getLanguage());

        // DPD Belux serves Luxembourg too, and documents its English as `en_EN`
        $carrier = $this->carrier(['businessUnit' => 'LU', 'depot' => 548]);
        $this->assertSame('be', $carrier->getBusinessUnit());
        $this->assertSame('en_EN', $carrier->getLanguage());
        $this->assertSame('0548', $carrier->getDepot());

        $this->assertSame('nl_NL', $this->carrier(['businessUnit' => 'be', 'language' => 'nl_NL'])->getLanguage());

        // The callback isn't data, so it isn't serialised
        $carrier = $this->carrier(['authTokenCallback' => fn() => null]);
        $this->assertArrayNotHasKey('authTokenCallback', $carrier->toArray());
        $this->assertArrayNotHasKey('httpHandler', $carrier->toArray());
        $this->assertNotContains('authTokenCallback', $carrier->__sleep());
    }

    public function testRatesComeFromThePriceTableInEuros(): void
    {
        $response = $this->carrier()->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(['DPD Benelux has no public prices, so it needs a price table for rates.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());

        $carrier = $this->carrier(['priceTable' => ['rows' => [
            ['service' => 'Business', 'countries' => 'domestic', 'maxWeight' => 31.5, 'price' => 6.25],
            ['service' => 'Shop', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 4.75],
            ['service' => 'Shop_Return', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 4.75],
        ]]]);

        $rates = $carrier->getRates($this->shipment())->getRates();

        // Returns aren't an outbound service Shippy books, so their row is ignored
        $this->assertSame(['Business', 'Shop'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertSame('EUR', $rates[0]->getCurrency());
        $this->assertSame(12.5, (float)$rates[0]->getRate());
        $this->assertSame('DPD Shop', $rates[1]->getServiceName());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testLabelsLogInAndSendOneOrderWithEveryParcel(): void
    {
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']));

        [$login, $storeOrders] = $this->transport->requests();

        $this->assertSame('POST', $login->getMethod());
        $this->assertSame('https://wsshippertest.dpd.nl/soap/services/LoginService/V2_1', (string)$login->getUri());
        $this->assertSame('http://dpd.com/common/service/types/LoginService/2.1/getAuth', $login->getHeaderLine('SOAPAction'));
        $this->assertSame('text/xml; charset=utf-8', $login->getHeaderLine('Content-Type'));
        $this->assertSame(['delisId' => 'KD000000', 'password' => 'secret-password', 'messageLanguage' => 'en_US'], $this->element($login, 'getAuth'));

        // The login has no authentication header
        $this->assertNull($this->element($login, 'authentication'));

        $this->assertSame('https://wsshippertest.dpd.nl/soap/services/ShipmentService/V3_5/', (string)$storeOrders->getUri());
        $this->assertSame('http://dpd.com/common/service/types/ShipmentService/3.5/storeOrders', $storeOrders->getHeaderLine('SOAPAction'));
        $this->assertSame(['delisId' => 'KD000000', 'authToken' => 'c2hpcHB5LXRlc3QtdG9rZW4tMDAwMDAx', 'messageLanguage' => 'en_US'], $this->element($storeOrders, 'authentication'));

        $body = $this->element($storeOrders, 'storeOrders');

        $this->assertSame(['printerLanguage' => 'PDF', 'paperFormat' => 'A6'], $body['printOptions']);

        // One shipment with both parcels
        $order = $body['order'];
        $this->assertSame('0522', $order['generalShipmentData']['sendingDepot']);
        $this->assertSame('B2B', $order['generalShipmentData']['product']);

        $this->assertSame([
            'name1' => 'Shippy Test B.V.',
            'street' => 'Pakket Onderweg',
            'houseNo' => '1',
            'street2' => 'Hoofdgebouw',
            'country' => 'NL',
            'zipCode' => '5688HB',
            'city' => 'Oirschot',
            'type' => 'B',
            'phone' => '+31612345678',
            'email' => 'sender@example.com',
        ], $order['generalShipmentData']['sender']);

        $this->assertSame([
            'name1' => 'Test Recipient',
            'street' => 'Teststraat',
            'houseNo' => '12a',
            'country' => 'NL',
            'zipCode' => '5656AE',
            'city' => 'Eindhoven',
            'type' => 'P',
            'contact' => 'Test Recipient',
            'phone' => '+31600000000',
            'email' => 'recipient@example.com',
        ], $order['generalShipmentData']['recipient']);

        // Weights are in decagrams, and dimensions are `LLLWWWHHH` centimetres
        $this->assertSame([
            ['customerReferenceNumber1' => 'ORDER-1001-1', 'volume' => '030020010', 'weight' => '250'],
            ['weight' => '75'],
        ], $order['parcels']);

        $this->assertSame(['orderType' => 'consignment'], $order['productAndServiceData']);

        $labels = $response->getLabels();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $labels);
        $this->assertSame('05220000000001', $labels[0]->getTrackingNumber());
        $this->assertSame('MPS0522000000000120261211', $labels[0]->getLabelId());
        $this->assertSame(['05220000000001', '05220000000002'], $labels[0]->getResponse()['trackingNumbers']);
        $this->assertStringStartsWith('JVBERi0xLjQK', $labels[0]->getLabelData());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
    }

    public function testTheTokenIsReusedAndGivenToTheCallback(): void
    {
        $saved = [];

        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');

        $carrier = $this->carrier(['authTokenCallback' => function(array $authentication) use (&$saved) {
            $saved[] = $authentication;
        }]);

        $rate = new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']);
        $carrier->getLabels($this->shipment(), $rate);
        $response = $carrier->getLabels($this->shipment(), $rate);

        $this->assertSame([], $response->getErrors());
        $this->assertCount(3, $this->transport->requests());
        $this->assertSame([[
            'authToken' => 'c2hpcHB5LXRlc3QtdG9rZW4tMDAwMDAx',
            'authTokenExpires' => '2099-12-12T08:37:02.635086Z',
            'depot' => '0522',
        ]], $saved);

        $this->assertSame('c2hpcHB5LXRlc3QtdG9rZW4tMDAwMDAx', $carrier->getAuthToken());
        $this->assertSame('2099-12-12T08:37:02.635086Z', $carrier->getAuthTokenExpires());

        // Another carrier for the same account in the same request uses the cached token too
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');
        $other = $this->carrier();
        $other->getLabels($this->shipment(), new Rate(['carrier' => $other, 'serviceCode' => 'Business']));

        $this->assertCount(4, $this->transport->requests());
        $this->assertSame('c2hpcHB5LXRlc3QtdG9rZW4tMDAwMDAx', $this->element($this->transport->lastRequest(), 'authentication')['authToken']);
    }

    public function testASavedTokenSkipsTheLogin(): void
    {
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');

        $carrier = $this->carrier([
            'authToken' => 'saved-token',
            'authTokenExpires' => '2099-01-01T00:00:00Z',
            'depot' => '0530',
        ]);

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']));
        $request = $this->transport->lastRequest();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $this->transport->requests());
        $this->assertSame('saved-token', $this->element($request, 'authentication')['authToken']);
        $this->assertSame('0530', $this->element($request, 'storeOrders')['order']['generalShipmentData']['sendingDepot']);

        // An expired saved token isn't sent
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');

        $carrier = $this->carrier(['authToken' => 'old-token', 'authTokenExpires' => '2020-01-01T00:00:00Z']);
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']));

        $this->assertCount(3, $this->transport->requests());
        $this->assertSame('c2hpcHB5LXRlc3QtdG9rZW4tMDAwMDAx', $this->element($this->transport->lastRequest(), 'authentication')['authToken']);
    }

    public function testAnExpiredTokenLogsInAgainOnce(): void
    {
        $saved = [];

        $this->transport->queueFixture('dpd-benelux/expired-token.xml', 500);
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');

        $carrier = $this->carrier([
            'authToken' => 'expired-token',
            'depot' => '0522',
            'authTokenCallback' => function(array $authentication) use (&$saved) {
                $saved[] = $authentication['authToken'];
            },
        ]);

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']));
        $requests = $this->transport->requests();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $response->getLabels());
        $this->assertCount(3, $requests);
        $this->assertSame('expired-token', $this->element($requests[0], 'authentication')['authToken']);
        $this->assertNotNull($this->element($requests[1], 'getAuth'));
        $this->assertSame('c2hpcHB5LXRlc3QtdG9rZW4tMDAwMDAx', $this->element($requests[2], 'authentication')['authToken']);
        $this->assertSame(['c2hpcHB5LXRlc3QtdG9rZW4tMDAwMDAx'], $saved);

        // Without a password, an expired saved token can't be replaced
        $this->transport->queueFixture('dpd-benelux/expired-token.xml', 500);

        $carrier = $this->carrier(['password' => null, 'authToken' => 'expired-token', 'depot' => '0522']);
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']));

        $this->assertSame(['DPD’s saved token has expired, and a new one needs the password.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
    }

    public function testARejectedLoginIsAnAuthenticationFailure(): void
    {
        $this->transport->queueFixture('dpd-benelux/login-error.xml', 500);

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']));

        $this->assertSame([], $response->getLabels());
        $this->assertCount(1, $this->transport->requests());
        $this->assertSame('DELICOM_ERR_AUTHENTICATION: Authentication failure, check delisId and password.', $response->getErrors()[0]);

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $failure->getCategory());
        $this->assertSame('DELICOM_ERR_AUTHENTICATION', $failure->getCode());
        $this->assertSame(Failure::OPERATION_LABELS, $failure->getOperation());
        $this->assertSame(500, $failure->getStatusCode());
    }

    public function testARejectedLoginIsNotRepeatedForEachTrackingNumber(): void
    {
        // DPD can block an account that logs in more than 10 times a day
        $this->transport->queueFixture('dpd-benelux/login-error.xml', 500);

        $response = $this->carrier()->getTrackingStatus(['05222000000001', '05222000000002', '05222000000003']);

        $this->assertCount(1, $this->transport->requests());

        $failures = array_values(array_filter($response->getFailures(), fn(Failure $failure) => $failure->getCategory() === Failure::CATEGORY_AUTHENTICATION));

        // Each number gets its own failure, naming it
        $this->assertSame(['05222000000001', '05222000000002', '05222000000003'], array_values(array_unique(array_map(fn(Failure $failure) => $failure->getReference(), $failures))));
        $this->assertCount(count($failures), array_unique(array_map('spl_object_id', $failures)));
    }

    public function testALoginThatTimedOutIsTriedAgain(): void
    {
        $this->transport->queueException(new ConnectException('cURL error 28: timed out', new GuzzleRequest('POST', 'https://wsshippertest.dpd.nl/soap/services/LoginService/V2_1/')));
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/tracking-delivered.xml');

        $carrier = $this->carrier();
        $carrier->getTrackingStatus(['05222000000001']);
        $response = $carrier->getTrackingStatus(['05220000000001']);

        $this->assertCount(3, $this->transport->requests());
        $this->assertSame(Tracking::STATUS_DELIVERED, $response->getTracking()[0]->getStatus());
    }

    public function testBelgianBoxNumbersStayWithTheHouseNumber(): void
    {
        $streets = [
            'Kerkstraat 12 bus 4' => ['Kerkstraat', '12/4'],
            'Rue de la Loi 16 bte 3' => ['Rue de la Loi', '16/3'],
            'Avenue Louise 54 boîte 12' => ['Avenue Louise', '54/12'],
            'Avenue Louise 54/3' => ['Avenue Louise', '54/3'],
            'Teststraat 12a' => ['Teststraat', '12a'],
        ];

        foreach ($streets as $street1 => $expected) {
            $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');

            $carrier = $this->carrier(['authToken' => 'saved-token', 'depot' => '0522']);
            $carrier->getLabels($this->shipment([], ['countryCode' => 'BE', 'postalCode' => '1000', 'city' => 'Brussel', 'street1' => $street1]), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']));

            $recipient = $this->element($this->transport->lastRequest(), 'storeOrders')['order']['generalShipmentData']['recipient'];

            $this->assertSame($expected, [$recipient['street'], $recipient['houseNo']], $street1);
        }
    }

    public function testProductionUsesTheLiveHosts(): void
    {
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');

        foreach ([['nl', true], ['be', true], ['be', false]] as [$businessUnit, $isProduction]) {
            $carrier = $this->carrier(['businessUnit' => $businessUnit, 'isProduction' => $isProduction]);
            $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']));
        }

        $this->assertSame([
            'https://wsshipper.dpd.nl/soap/services/LoginService/V2_1',
            'https://wsshipper.dpd.nl/soap/services/ShipmentService/V3_5/',
            'https://wsshipper.dpd.be/soap/services/LoginService/V2_1',
            'https://wsshipper.dpd.be/soap/services/ShipmentService/V3_5/',
            'https://shipperadmintest.dpd.be/PublicApi/soap/services/LoginService/V2_1',
            'https://shipperadmintest.dpd.be/PublicApi/soap/services/ShipmentService/V3_5/',
        ], array_map(fn(RequestInterface $request) => (string)$request->getUri(), $this->transport->requests()));
    }

    public function testServicesUseEachBusinessUnitsProducts(): void
    {
        $expected = [
            'nl' => [
                'Business' => ['B2B', ['orderType' => 'consignment']],
                'Business_Saturday' => ['B2B', ['orderType' => 'consignment', 'saturdayDelivery' => 'true']],
                'Home' => ['B2C', ['orderType' => 'consignment', 'predict' => ['channel' => '1', 'value' => 'recipient@example.com', 'language' => 'EN']]],
                'Home_Saturday' => ['B2C', ['orderType' => 'consignment', 'saturdayDelivery' => 'true', 'predict' => ['channel' => '1', 'value' => 'recipient@example.com', 'language' => 'EN']]],
                'Express_830' => ['AM0', ['orderType' => 'consignment']],
                'Express_10' => ['AM1', ['orderType' => 'consignment']],
                'Express_12' => ['AM2', ['orderType' => 'consignment']],
                'Express_Guarantee' => ['PM2', ['orderType' => 'consignment']],
                'ParcelLetter' => ['PL', ['orderType' => 'consignment']],
            ],
            'be' => [
                'Business' => ['CL', ['orderType' => 'consignment']],
                'Business_Saturday' => ['CL', ['orderType' => 'consignment', 'saturdayDelivery' => 'true']],
                'Home' => ['CL', ['orderType' => 'consignment', 'predict' => ['channel' => '1', 'value' => 'recipient@example.com', 'language' => 'EN']]],
                'Home_Saturday' => ['CL', ['orderType' => 'consignment', 'saturdayDelivery' => 'true', 'predict' => ['channel' => '1', 'value' => 'recipient@example.com', 'language' => 'EN']]],
                'Express_10' => ['E10', ['orderType' => 'consignment']],
                'Express_12' => ['E12', ['orderType' => 'consignment']],
                'Express_Guarantee' => ['E18', ['orderType' => 'consignment']],
            ],
        ];

        foreach ($expected as $businessUnit => $services) {
            $carrier = $this->carrier(['businessUnit' => $businessUnit, 'authToken' => 'saved-token', 'depot' => '0522']);

            foreach ($services as $serviceCode => [$product, $productAndServiceData]) {
                $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');

                $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]));
                $order = $this->element($this->transport->lastRequest(), 'storeOrders')['order'];

                $this->assertSame([], $response->getErrors(), $serviceCode);
                $this->assertSame($product, $order['generalShipmentData']['product'], $serviceCode);
                $this->assertSame($productAndServiceData, $order['productAndServiceData'], $serviceCode);
            }
        }

        // DPD Home falls back to a text message without an email address
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');
        $carrier = $this->carrier(['authToken' => 'saved-token', 'depot' => '0522', 'language' => 'nl_NL']);
        $carrier->getLabels($this->shipment([], ['email' => '']), new Rate(['carrier' => $carrier, 'serviceCode' => 'Home']));

        $this->assertSame(['channel' => '3', 'value' => '+31600000000', 'language' => 'NL'], $this->element($this->transport->lastRequest(), 'storeOrders')['order']['productAndServiceData']['predict']);
    }

    public function testServicesABusinessUnitDoesntOfferAreConfigurationFailures(): void
    {
        $carrier = $this->carrier(['businessUnit' => 'be']);

        foreach (['Express_830' => 'DPD Express 8:30 isn’t offered by DPD Belux.', 'ParcelLetter' => 'DPD ParcelLetter isn’t offered by DPD Belux.', 'Shop_Return' => 'DPD Benelux has no “Shop_Return” service.'] as $serviceCode => $error) {
            $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]));

            $this->assertSame([$error], $response->getErrors());
            $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        }

        $this->assertCount(0, $this->transport->requests());
    }

    public function testShopSendsTheChosenParcelShop(): void
    {
        $carrier = $this->carrier(['authToken' => 'saved-token', 'depot' => '0522']);

        foreach ([new PickupPoint(['id' => '78765049525549']), ['id' => '78765049525549', 'name' => 'Kiosk'], '78765049525549'] as $pickupPoint) {
            $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');

            $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Shop']), [
                'pickupPoint' => $pickupPoint,
            ]);

            $order = $this->element($this->transport->lastRequest(), 'storeOrders')['order'];

            $this->assertSame([], $response->getErrors());
            $this->assertSame('PSD', $order['generalShipmentData']['product']);
            $this->assertSame([
                'orderType' => 'consignment',
                'parcelShopDelivery' => [
                    'parcelShopId' => '78765049525549',
                    'parcelShopNotification' => ['channel' => '1', 'value' => 'recipient@example.com', 'language' => 'EN'],
                ],
            ], $order['productAndServiceData']);
        }

        // A pickup point is only sent for DPD Shop
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']), ['pickupPoint' => '78765049525549']);
        $this->assertSame(['orderType' => 'consignment'], $this->element($this->transport->lastRequest(), 'storeOrders')['order']['productAndServiceData']);

        $requests = count($this->transport->requests());

        $errors = [
            'DPD Shop labels need the customer’s chosen DPD Pickup parcel shop as the `pickupPoint` label option.' => [$this->shipment(), []],
            'DPD parcel shop IDs are numbers, but the `pickupPoint` label option is “NL21471”.' => [$this->shipment(), ['pickupPoint' => 'NL21471']],
            'DPD Shop labels need the customer’s email address or phone number, which DPD uses to tell them their parcel has arrived.' => [$this->shipment([], ['email' => '', 'phone' => '']), ['pickupPoint' => '78765049525549']],
        ];

        foreach ($errors as $error => [$shipment, $options]) {
            $response = $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'Shop']), $options);

            $this->assertSame([$error], $response->getErrors());
            $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        }

        $this->assertCount($requests, $this->transport->requests());
    }

    public function testShipmentsToTheUnitedKingdomAreAnOrderForEachPackage(): void
    {
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');

        $carrier = $this->carrier(['authToken' => 'saved-token', 'depot' => '0522']);
        $carrier->getLabels($this->shipment([], ['countryCode' => 'GB', 'postalCode' => 'E3 3JG', 'city' => 'London', 'street1' => '13 Twelvetrees Crescent']), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']));

        $orders = $this->element($this->transport->lastRequest(), 'storeOrders')['order'];

        $this->assertCount(2, $orders);
        $this->assertSame('250', $orders[0]['parcels']['weight']);
        $this->assertSame('75', $orders[1]['parcels']['weight']);
        $this->assertSame(['Twelvetrees Crescent', '13', 'E33JG'], [$orders[0]['generalShipmentData']['recipient']['street'], $orders[0]['generalShipmentData']['recipient']['houseNo'], $orders[0]['generalShipmentData']['recipient']['zipCode']]);
    }

    public function testLabelOptionsAreShipperWebserviceFieldsInSchemaOrder(): void
    {
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');

        $carrier = $this->carrier(['authToken' => 'saved-token', 'depot' => '0522', 'labelStartPosition' => 'UPPER_LEFT']);
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']), [
            'format' => 'pdf',
            'size' => 'A4',
            'generalShipmentData' => [
                'mpsCustomerReferenceNumber1' => 'ORDER-1001',
                'recipient' => ['comment' => 'Ring twice', 'name2' => 'Reception'],
            ],
            'parcels' => ['customerReferenceNumber2' => 'Gift'],
            'productAndServiceData' => ['ageCheck' => true, 'saturdayDelivery' => true],
        ]);

        $request = $this->transport->lastRequest();
        $body = $this->element($request, 'storeOrders');
        $order = $body['order'];

        $this->assertSame([], $response->getErrors());
        $this->assertSame(['printerLanguage' => 'PDF', 'paperFormat' => 'A4', 'startPosition' => 'UPPER_LEFT'], $body['printOptions']);
        $this->assertSame(['mpsCustomerReferenceNumber1', 'sendingDepot', 'product', 'sender', 'recipient'], array_keys($order['generalShipmentData']));
        $this->assertSame(['name1', 'name2', 'street', 'houseNo', 'country', 'zipCode', 'city', 'type', 'contact', 'phone', 'email', 'comment'], array_keys($order['generalShipmentData']['recipient']));
        $this->assertSame(['customerReferenceNumber1', 'customerReferenceNumber2', 'volume', 'weight'], array_keys($order['parcels'][0]));
        $this->assertSame(['orderType' => 'consignment', 'saturdayDelivery' => 'true', 'ageCheck' => 'true'], $order['productAndServiceData']);

        // ZPL labels are A6
        $this->transport->queueFixture('dpd-benelux/store-orders-success.xml');
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']), ['format' => 'zpl', 'size' => 'A4']);

        $this->assertSame(['printerLanguage' => 'ZPL', 'paperFormat' => 'A6', 'startPosition' => 'UPPER_LEFT'], $this->element($this->transport->lastRequest(), 'storeOrders')['printOptions']);
        $this->assertSame('application/octet-stream', $response->getLabels()[0]->getLabelMime());
    }

    public function testShipmentFaultsAreCarrierErrors(): void
    {
        $this->transport->queueFixture('dpd-benelux/store-orders-fault.xml');

        $carrier = $this->carrier(['authToken' => 'saved-token', 'depot' => '0522']);
        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Business']));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['COMMON_7: The zip code is invalid. Check the postal code via the websites of national postal services and adjust it.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
        $this->assertSame('COMMON_7', $response->getFailures()[0]->getCode());
    }

    public function testTrackingADeliveredParcel(): void
    {
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/tracking-delivered.xml');

        $response = $this->carrier()->getTrackingStatus(['0522 0000 0000 01']);
        $request = $this->transport->lastRequest();

        $this->assertSame('https://wsshippertest.dpd.nl/soap/services/ParcelLifeCycleService/V2_0', (string)$request->getUri());
        $this->assertSame('http://dpd.com/common/service/types/ParcelLifeCycleService/2.0/getTrackingData', $request->getHeaderLine('SOAPAction'));
        $this->assertSame(['parcelLabelNumber' => '05220000000001'], $this->element($request, 'getTrackingData'));

        $tracking = $response->getTracking();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $tracking);
        $this->assertSame('05220000000001', $tracking[0]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
        $this->assertSame('Parcel delivered', $tracking[0]->getStatusDetail());

        $details = $tracking[0]->getDetails();

        $this->assertCount(5, $details);
        $this->assertSame('Your parcel has been delivered successfully.', $details[0]->getDescription());
        $this->assertSame('Goes (NL)', $details[0]->getLocation());
        $this->assertSame('2026-12-10 14:33:37', $details[0]->getDate()->format('Y-m-d H:i:s'));
        $this->assertSame(Tracking::STATUS_DELIVERED, $details[0]->getStatus());
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $details[1]->getStatus());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $details[4]->getStatus());
        $this->assertSame('Parcel picked up', $details[4]->getStatusDetail());
        $this->assertSame('2026-12-09 16:12:40', $details[4]->getDate()->format('Y-m-d H:i:s'));
    }

    public function testTrackingAParcelAtAParcelShopAndOneNotYetCollected(): void
    {
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/tracking-parcel-shop.xml');
        $this->transport->queueFixture('dpd-benelux/tracking-data-received.xml');

        $tracking = $this->carrier(['businessUnit' => 'be'])->getTrackingStatus(['05220000000001', '05220000000002'])->getTracking();

        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $tracking[0]->getStatus());
        $this->assertSame('Ready for collection', $tracking[0]->getStatusDetail());

        // Statuses the parcel hasn't reached aren't history
        $this->assertCount(2, $tracking[0]->getDetails());
        $this->assertSame('Brussel (BE)', $tracking[0]->getDetails()[0]->getLocation());

        // DPD has the shipment's data, but not the parcel
        $this->assertSame('05220000000002', $tracking[1]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $tracking[1]->getStatus());
        $this->assertSame([], $tracking[1]->getDetails());
    }

    public function testTrackingErrorsAreKeptForEachNumber(): void
    {
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/tracking-error.xml', 500);

        $response = $this->carrier()->getTrackingStatus(['05220000000009', 'ABC123']);

        $this->assertSame([], $response->getTracking());

        // Numbers that aren't 14 digits aren't sent
        $this->assertCount(2, $this->transport->requests());

        $failures = $response->getFailures();
        $carrierFailure = array_values(array_filter($failures, fn(Failure $failure) => $failure->getCategory() === Failure::CATEGORY_CARRIER))[0];
        $configurationFailure = array_values(array_filter($failures, fn(Failure $failure) => $failure->getCategory() === Failure::CATEGORY_CONFIGURATION))[0];

        $this->assertSame('PLC_1: No data found for the parcel label number.', $carrierFailure->getMessage());
        $this->assertSame('05220000000009', $carrierFailure->getReference());
        $this->assertSame('DPD parcel numbers have 14 digits, but “ABC123” doesn’t.', $configurationFailure->getMessage());
        $this->assertSame('ABC123', $configurationFailure->getReference());
    }

    public function testPickupPointsByAddress(): void
    {
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/parcel-shops.xml');

        $response = $this->carrier()->getPickupPoints(new Address([
            'street1' => 'Pakket Onderweg 1',
            'postalCode' => '5688 HB',
            'city' => 'Oirschot',
            'countryCode' => 'NL',
        ]), ['limit' => 5, 'type' => 'Parcelshop']);

        $request = $this->transport->lastRequest();

        $this->assertSame('https://wsshippertest.dpd.nl/soap/services/ParcelShopFinderService/V5_0', (string)$request->getUri());
        $this->assertSame('http://dpd.com/common/service/types/ParcelShopFinderService/5.0/findParcelShops', $request->getHeaderLine('SOAPAction'));
        $this->assertSame([
            'country' => 'NL',
            'zipCode' => '5688HB',
            'city' => 'Oirschot',
            'street' => 'Pakket Onderweg',
            'houseNo' => '1',
            'limit' => '5',
            'type' => 'Parcelshop',
        ], $this->element($request, 'findParcelShops'));

        $pickupPoints = $response->getPickupPoints();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(2, $pickupPoints);

        $shop = $pickupPoints[0];
        $this->assertSame('78765049525549', $shop->getId());
        $this->assertSame('Shippy Test Kiosk', $shop->getName());
        $this->assertNull($shop->getType());
        $this->assertSame('Teststraat 10', $shop->getAddress()->getStreet1());
        $this->assertSame('5688HB', $shop->getAddress()->getPostalCode());
        $this->assertSame('Oirschot', $shop->getAddress()->getCity());
        $this->assertSame('NL', $shop->getAddress()->getCountryCode());
        $this->assertSame(51.5034, $shop->getLatitude());
        $this->assertSame(5.3087, $shop->getLongitude());
        $this->assertSame(117, $shop->getDistance());

        // Closed days are left out
        $openingHours = $shop->getOpeningHours();
        $this->assertCount(6, $openingHours);
        $this->assertSame(['day' => 1, 'open' => '07:00', 'close' => '20:45'], $openingHours[0]);
        $this->assertSame(['day' => 6, 'open' => '09:00', 'close' => '17:00'], $openingHours[5]);

        // A morning that runs into the afternoon is one period
        $this->assertSame(['day' => 7, 'open' => '06:00', 'close' => '22:00'], $pickupPoints[1]->getOpeningHours()[6]);
    }

    public function testPickupPointsByCoordinates(): void
    {
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/parcel-shops-geo.xml');

        $response = $this->carrier(['businessUnit' => 'be', 'language' => 'nl_NL'])->getPickupPoints(new Address(['countryCode' => 'BE']), [
            'latitude' => 51.026,
            'longitude' => 4.478,
            'hideClosed' => true,
        ]);

        $request = $this->transport->lastRequest();

        $this->assertSame('https://shipperadmintest.dpd.be/PublicApi/soap/services/ParcelShopFinderService/V5_0', (string)$request->getUri());
        $this->assertSame(['longitude' => '4.478', 'latitude' => '51.026', 'limit' => '10', 'hideClosed' => 'true'], $this->element($request, 'findParcelShopsByGeoData'));

        $pickupPoints = $response->getPickupPoints();

        $this->assertCount(1, $pickupPoints);
        $this->assertSame('836920114', $pickupPoints[0]->getId());

        // Dutch weekday names, with a lunch break on weekdays
        $this->assertSame([
            ['day' => 1, 'open' => '08:00', 'close' => '12:00'],
            ['day' => 1, 'open' => '13:30', 'close' => '18:00'],
        ], array_slice($pickupPoints[0]->getOpeningHours(), 0, 2));

        $this->assertSame(['day' => 6, 'open' => '09:00', 'close' => '16:00'], $pickupPoints[0]->getOpeningHours()[10]);
        $this->assertCount(11, $pickupPoints[0]->getOpeningHours());
    }

    public function testPickupPointErrors(): void
    {
        $this->transport->queueFixture('dpd-benelux/login-success.xml');
        $this->transport->queueFixture('dpd-benelux/parcel-shops-error.xml', 500);

        $response = $this->carrier()->getPickupPoints(new Address(['postalCode' => '0000', 'countryCode' => 'NL']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame('PSF_2: No city found for the given zip code.', $response->getErrors()[0]);
        $this->assertSame(Failure::OPERATION_PICKUP_POINTS, $response->getFailures()[0]->getOperation());

        // Without credentials nothing is sent
        $response = $this->carrier(['password' => null])->getPickupPoints(new Address(['postalCode' => '5688HB', 'countryCode' => 'NL']));

        $this->assertSame(['DPD pickup points need the DelisID and password.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(2, $this->transport->requests());
    }

    private function carrier(array $config = []): DPDBenelux
    {
        return new DPDBenelux(array_replace([
            'delisId' => 'KD000000',
            'password' => 'secret-password',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(array $packages = [], array $to = []): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'companyName' => 'Shippy Test B.V.',
                'street1' => 'Pakket Onderweg 1',
                'street2' => 'Hoofdgebouw',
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
                'street1' => 'Teststraat 12 a',
                'city' => 'Eindhoven',
                'postalCode' => '5656 AE',
                'countryCode' => 'NL',
            ], $to)),
            'packages' => $packages ?: [
                new Package(['weight' => '2500', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'g', 'dimensionUnit' => 'cm', 'reference' => 'ORDER-1001-1']),
                new Package(['weight' => '750', 'weightUnit' => 'g', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }

    /**
     * The first element with a local name in a request's SOAP envelope, as an array. Repeated elements are lists.
     */
    private function element(RequestInterface $request, string $name): ?array
    {
        $document = new DOMDocument();
        $document->loadXML((string)$request->getBody());

        $element = (new DOMXPath($document))->query("//*[local-name()='{$name}']")->item(0);

        return $element instanceof DOMElement ? $this->toArray($element) : null;
    }

    private function toArray(DOMElement $element): array|string
    {
        $children = array_values(array_filter(iterator_to_array($element->childNodes), fn($node) => $node instanceof DOMElement));

        if (!$children) {
            return $element->textContent;
        }

        $data = [];
        $repeated = [];

        foreach ($children as $child) {
            $value = $this->toArray($child);
            $name = $child->localName;

            if (!array_key_exists($name, $data)) {
                $data[$name] = $value;
            } elseif (isset($repeated[$name])) {
                $data[$name][] = $value;
            } else {
                $data[$name] = [$data[$name], $value];
                $repeated[$name] = true;
            }
        }

        return $data;
    }
}
