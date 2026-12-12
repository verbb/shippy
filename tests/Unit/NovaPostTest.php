<?php
namespace verbb\shippy\tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use verbb\shippy\Shippy;
use verbb\shippy\carriers\NovaPost;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Label;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class NovaPostTest extends TestCase
{
    private const STAGE = 'https://api-stage.novapost.pl/v.1.0/';
    private const PRODUCTION = 'https://api.novapost.com/v.1.0/';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    protected function tearDown(): void
    {
        Shippy::setLogger(new NullLogger());
    }

    public function testServicesAndCapabilities(): void
    {
        $carrier = $this->carrier();

        $this->assertSame(['division', 'address'], array_keys(NovaPost::getServiceCodes()));
        $this->assertTrue($carrier->canFetchRates());
        $this->assertTrue($carrier->canFetchTrackingStatus());
        $this->assertTrue($carrier->canCreateLabels());
        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertTrue($carrier->isPickupPointService('division'));
        $this->assertFalse($carrier->isPickupPointService('address'));
        $this->assertSame([Label::FORMAT_PDF], $carrier->getAvailableLabelFormats());
    }

    public function testTrackingUrlUsesTheShipmentNumbersCountry(): void
    {
        $this->assertSame('https://novapost.com/pl-pl/tracking/SHPL2326420334', NovaPost::getTrackingUrl('SHPL2326420334'));
        $this->assertSame('https://novapost.com/lt-lt/tracking/SHLT4009860665', NovaPost::getTrackingUrl('shlt 4009860665'));
        $this->assertSame('https://novapost.com/en-gb/tracking/51499647910100', NovaPost::getTrackingUrl('51499647910100'));
    }

    public function testTheKeyIsExchangedForATokenOnce(): void
    {
        $carrier = $this->carrier(['apiKey' => 'token-once-key']);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/tracking.json');
        $this->transport->queueFixture('nova-post/tracking.json');

        $carrier->getTrackingStatus(['SHPL2326420334']);
        $carrier->getTrackingStatus(['SHPL2326420334']);

        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);
        $this->assertSame('GET', $requests[0]->getMethod());
        $this->assertSame(self::STAGE . 'clients/authorization?apiKey=token-once-key', (string)$requests[0]->getUri());

        // The token is sent as it is, without a scheme
        $token = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/nova-post/authorization.json'), true)['jwt'];
        $this->assertSame($token, $requests[1]->getHeaderLine('Authorization'));
        $this->assertSame($token, $requests[2]->getHeaderLine('Authorization'));
        $this->assertSame('', $requests[0]->getHeaderLine('Authorization'));
    }

    public function testTokensAreKeptForEachHostAndKey(): void
    {
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/tracking.json');
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/tracking.json');
        $this->transport->queueFixture('nova-post/tracking.json');

        $this->carrier(['apiKey' => 'per-host-key'])->getTrackingStatus(['SHPL2326420334']);
        $this->carrier(['apiKey' => 'per-host-key', 'isProduction' => true])->getTrackingStatus(['SHPL2326420334']);
        $this->carrier(['apiKey' => 'per-host-key'])->getTrackingStatus(['SHPL2326420334']);

        $urls = array_map(fn(RequestInterface $request) => (string)$request->getUri(), $this->transport->requests());

        $this->assertSame([
            self::STAGE . 'clients/authorization?apiKey=per-host-key',
            self::STAGE . 'shipments/tracking?numbers%5B%5D=SHPL2326420334',
            self::PRODUCTION . 'clients/authorization?apiKey=per-host-key',
            self::PRODUCTION . 'shipments/tracking?numbers%5B%5D=SHPL2326420334',
            self::STAGE . 'shipments/tracking?numbers%5B%5D=SHPL2326420334',
        ], $urls);
    }

    public function testARefusedKeyIsReportedAndNotSentAgain(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization-error.json', 401, ['Content-Type' => 'application/json']);

        $tracking = $carrier->getTrackingStatus(['SHPL2326420334', 'SHPL1234567890']);
        $rates = $carrier->getRates($this->shipment());
        $labels = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'address'));

        // One login, refused, and nothing else is sent
        $this->assertCount(1, $this->transport->requests());

        $failures = array_values(array_filter($tracking->getFailures(), fn(Failure $failure) => $failure->getCategory() === Failure::CATEGORY_AUTHENTICATION));
        $this->assertCount(1, $failures);

        $failure = $failures[0];
        $this->assertSame(401, $failure->getStatusCode());
        $this->assertSame(Failure::OPERATION_TRACKING, $failure->getOperation());
        $this->assertContains('apiKey: Invalid API key', $tracking->getErrors());
        $this->assertSame([Tracking::STATUS_ERROR, Tracking::STATUS_ERROR], array_map(fn(Tracking $item) => $item->getStatus(), $tracking->getTracking()));

        // Later requests report the refusal as their own
        $rateFailures = array_filter($rates->getFailures(), fn(Failure $failure) => $failure->getCategory() === Failure::CATEGORY_AUTHENTICATION);
        $this->assertNotEmpty($rateFailures);

        foreach ($rateFailures as $rateFailure) {
            $this->assertSame(Failure::OPERATION_RATES, $rateFailure->getOperation());
            $this->assertNotSame($failure, $rateFailure);
        }

        $this->assertSame(['division', 'address'], array_values(array_unique(array_map(fn(Failure $failure) => $failure->getReference(), $rateFailures))));
        $this->assertSame([], $rates->getRates());
        $this->assertSame(Failure::OPERATION_LABELS, $labels->getFailures()[0]->getOperation());
        $this->assertSame([], $labels->getLabels());
    }

    public function testATokenRequestThatTimedOutIsTriedAgain(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueException(new ConnectException('cURL error 28: timed out', new PsrRequest('GET', self::STAGE . 'clients/authorization')));
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/tracking.json');

        $first = $carrier->getTrackingStatus(['SHPL2326420334']);
        $second = $carrier->getTrackingStatus(['SHPL2326420334']);

        $this->assertSame(Failure::CATEGORY_TRANSPORT, $first->getFailures()[0]->getCategory());
        $this->assertCount(3, $this->transport->requests());
        $this->assertSame(Tracking::STATUS_DELIVERED, $second->getTracking()[0]->getStatus());
    }

    public function testATokenNovaPostNoLongerAcceptsIsReplacedOnce(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/tracking.json');
        $carrier->getTrackingStatus(['SHPL2326420334']);

        // The kept token is refused later, so a new one is fetched and the request sent again
        $this->transport->queueJson(['errors' => ['errorMessage' => 'Invalid token']], 401);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/tracking.json');

        $response = $carrier->getTrackingStatus(['SHPL2326420334']);

        $this->assertCount(5, $this->transport->requests());
        $this->assertStringContainsString('clients/authorization', (string)$this->transport->requests()[3]->getUri());
        $this->assertSame(Tracking::STATUS_DELIVERED, $response->getTracking()[0]->getStatus());
    }

    public function testATokenRefusedAsSoonAsItsIssuedIsntReplaced(): void
    {
        $token = (string)file_get_contents(dirname(__DIR__) . '/fixtures/nova-post/authorization.json');
        $uris = [];
        $handler = function(RequestInterface $request) use (&$uris, $token) {
            $uris[] = (string)$request->getUri();

            if (str_contains((string)$request->getUri(), 'clients/authorization')) {
                return Create::promiseFor(new PsrResponse(200, ['Content-Type' => 'application/json'], $token));
            }

            return Create::promiseFor(new PsrResponse(401, ['Content-Type' => 'application/json'], '{"errors":{"errorMessage":"Unauthorized"}}'));
        };
        $logins = function() use (&$uris): int {
            return count(array_filter($uris, fn(string $uri) => str_contains($uri, 'clients/authorization')));
        };

        $carrier = new NovaPost(['apiKey' => uniqid('test-key-', true), 'httpHandler' => $handler]);

        // Three requests of tracking numbers, and one token
        $numbers = array_map(fn(int $number) => sprintf('SHPL%010d', $number), range(1, 25));
        $response = $carrier->getTrackingStatus($numbers);

        $this->assertSame(1, $logins());
        $this->assertSame(Tracking::STATUS_ERROR, $response->getTracking()[0]->getStatus());
        $categories = array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures());
        $this->assertContains(Failure::CATEGORY_AUTHENTICATION, $categories);

        // Later requests don't log in again either
        $carrier->getRates($this->shipment());
        $this->assertSame(1, $logins());

        // Another carrier with the same key replaces the kept token once
        $carrier = new NovaPost(['apiKey' => $carrier->getApiKey(), 'httpHandler' => $handler]);
        $carrier->getRates($this->shipment());
        $this->assertSame(2, $logins());
    }

    public function testRatesCalculateEachService(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/divisions.json');
        $this->transport->queueFixture('nova-post/calculations-division.json');
        $this->transport->queueFixture('nova-post/calculations-address.json');

        $response = $carrier->getRates($this->shipment());

        $requests = $this->transport->requests();
        $this->assertCount(4, $requests);

        $lookup = Query::parse($requests[1]->getUri()->getQuery());
        $this->assertSame(self::STAGE . 'divisions', (string)$requests[1]->getUri()->withQuery(''));
        $this->assertSame(['countryCodes[]' => 'PL', 'statuses[]' => 'Working', 'prohibitedIssuance' => '0', 'limit' => '10', 'textSearch' => 'Wrocław'], $lookup);

        $division = json_decode((string)$requests[2]->getBody(), true);
        $this->assertSame(self::STAGE . 'shipments/calculations', (string)$requests[2]->getUri());
        $this->assertSame('Sender', $division['payerType']);
        $this->assertSame([['cargoCategory' => 'parcel', 'insuranceCost' => 25, 'rowNumber' => 1, 'width' => 150, 'length' => 200, 'height' => 50, 'actualWeight' => 500]], $division['parcels']);
        $this->assertSame(['countryCode' => 'PL', 'addressParts' => ['city' => 'Warszawa', 'street' => 'Plac Zamkowy', 'building' => '4', 'postCode' => '00-277']], $division['sender']);

        // The locker listed first takes the parcel
        $this->assertSame(['countryCode' => 'PL', 'divisionId' => 2], $division['recipient']);

        $address = json_decode((string)$requests[3]->getBody(), true);
        $this->assertSame(['countryCode' => 'PL', 'addressParts' => ['city' => 'Wrocław', 'street' => 'Rynek', 'building' => '1', 'flat' => '5', 'postCode' => '50-106']], $address['recipient']);

        $this->assertSame([], $response->getErrors());

        $rates = $response->getRates();
        $this->assertSame(['division', 'address'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));

        // The delivery and cash on delivery are added up
        $this->assertSame('134.38', $rates[0]->getRate());
        $this->assertSame('PLN', $rates[0]->getCurrency());
        $this->assertSame('Nova Post Branch or Locker', $rates[0]->getServiceName());
        $this->assertSame('21.50', $rates[1]->getRate());
        $this->assertSame('PLN', $rates[1]->getCurrency());
    }

    public function testDivisionRatesSkipDivisionsTooSmallForTheParcels(): void
    {
        $carrier = $this->carrier(['allowedServiceCodes' => ['division']]);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/divisions.json');
        $this->transport->queueFixture('nova-post/calculations-division.json');

        // 30 kg is over the locker's 25 kg
        $carrier->getRates($this->shipment([$this->package(400, 300, 300, 30000)]));

        $this->assertSame(1, json_decode((string)$this->transport->lastRequest()->getBody(), true)['recipient']['divisionId']);

        // A long side over the locker's longest side, given in any order
        $this->transport->queueFixture('nova-post/divisions.json');
        $this->transport->queueFixture('nova-post/calculations-division.json');

        $carrier->getRates($this->shipment([$this->package(300, 700, 100, 1000)]));

        $this->assertSame(1, json_decode((string)$this->transport->lastRequest()->getBody(), true)['recipient']['divisionId']);
    }

    public function testNoDivisionMeansNoDivisionRate(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/divisions-empty.json');
        $this->transport->queueFixture('nova-post/divisions-empty.json');
        $this->transport->queueFixture('nova-post/calculations-address.json');

        $response = $carrier->getRates($this->shipment());

        // The city then the postcode are searched
        $requests = $this->transport->requests();
        $this->assertSame('Wrocław', Query::parse($requests[1]->getUri()->getQuery())['textSearch']);
        $this->assertSame('50-106', Query::parse($requests[2]->getUri()->getQuery())['textSearch']);
        $this->assertSame(['address'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $response->getRates()));
        $this->assertSame([], $response->getErrors());
    }

    public function testRatesForAllowedServicesOnly(): void
    {
        $carrier = $this->carrier(['allowedServiceCodes' => ['address']]);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/calculations-address.json');

        $response = $carrier->getRates($this->shipment());

        $this->assertCount(2, $this->transport->requests());
        $this->assertSame(['address'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $response->getRates()));
    }

    public function testRatesFromASenderDivisionAndContract(): void
    {
        $carrier = $this->carrier([
            'allowedServiceCodes' => ['address'],
            'senderDivision' => '32521/1',
            'payerType' => NovaPost::PAYER_THIRD_PERSON,
            'payerContractNumber' => 'CNPP-00001797',
        ]);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/calculations-address.json');

        $carrier->getRates($this->shipment());

        $body = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame(['countryCode' => 'PL', 'divisionNumber' => '32521/1'], $body['sender']);
        $this->assertSame('ThirdPerson', $body['payerType']);
        $this->assertSame('CNPP-00001797', $body['payerContractNumber']);

        $carrier->setSenderDivision(948360);
        $this->transport->queueFixture('nova-post/calculations-address.json');
        $carrier->getRates($this->shipment());

        $body = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame(['countryCode' => 'PL', 'divisionId' => 948360], $body['sender']);

        // A recipient paying isn't billed to the contract
        $carrier->setPayerType(NovaPost::PAYER_RECIPIENT);
        $this->transport->queueFixture('nova-post/calculations-address.json');
        $carrier->getRates($this->shipment());

        $body = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame('Recipient', $body['payerType']);
        $this->assertArrayNotHasKey('payerContractNumber', $body);
    }

    public function testRatesSendTheSendersCompanyForItsDiscount(): void
    {
        $carrier = $this->carrier(['allowedServiceCodes' => ['address'], 'companyTin' => '5260250274']);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/calculations-address.json');

        $carrier->getRates($this->shipment());

        $body = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame([
            'countryCode' => 'PL',
            'addressParts' => ['city' => 'Warszawa', 'street' => 'Plac Zamkowy', 'building' => '4', 'postCode' => '00-277'],
            'companyTin' => '5260250274',
            'companyName' => 'Sklep Testowy',
        ], $body['sender']);

        // From a division as well
        $carrier->setSenderDivision('948360');
        $this->transport->queueFixture('nova-post/calculations-address.json');
        $carrier->getRates($this->shipment());

        $body = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame(['countryCode' => 'PL', 'divisionId' => 948360, 'companyTin' => '5260250274', 'companyName' => 'Sklep Testowy'], $body['sender']);
    }

    public function testRateCurrencyFallsBackToTheSendersCountry(): void
    {
        $carrier = $this->carrier(['allowedServiceCodes' => ['address']]);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueJson(['services' => [['serviceCode' => 'DeliveryToAddress', 'cost' => 189]]]);

        $from = new Address(['street1' => 'Staroměstské náměstí 1', 'city' => 'Praha', 'postalCode' => '110 00', 'countryCode' => 'CZ']);
        $response = $carrier->getRates($this->shipment(null, $from));

        $this->assertSame('189.00', $response->getRates()[0]->getRate());
        $this->assertSame('CZK', $response->getRates()[0]->getCurrency());
    }

    public function testRateErrorsNameTheirFieldAndService(): void
    {
        $carrier = $this->carrier(['allowedServiceCodes' => ['address']]);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/calculations-error.json', 422, ['Content-Type' => 'application/json']);

        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertContains('recipient.addressParts.postCode: validation.required', $response->getErrors());
        $this->assertContains('parcels.0.actualWeight: validation.max.numeric', $response->getErrors());

        foreach ($response->getFailures() as $failure) {
            $this->assertSame('address', $failure->getReference());
            $this->assertSame(Failure::OPERATION_RATES, $failure->getOperation());
        }
    }

    public function testPickupPoints(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/divisions.json');

        $response = $carrier->getPickupPoints(new Address(['city' => 'Wrocław', 'postalCode' => '50-106', 'countryCode' => 'pl']), [
            'limit' => 5,
            'categories' => [NovaPost::DIVISION_LOCKER, NovaPost::DIVISION_POST_BRANCH],
            'language' => 'pl',
        ]);

        $request = $this->transport->lastRequest();
        $this->assertSame('pl', $request->getHeaderLine('Accept-language'));
        $this->assertSame('countryCodes%5B%5D=PL&statuses%5B%5D=Working&prohibitedIssuance=0&limit=5&divisionCategories%5B%5D=Postomat&divisionCategories%5B%5D=PostBranch&textSearch=Wroc%C5%82aw', $request->getUri()->getQuery());

        $this->assertSame([], $response->getErrors());

        [$locker, $branch] = $response->getPickupPoints();

        $this->assertSame('2', $locker->getId());
        $this->assertSame('WROCŁAW Paczkomat 2', $locker->getName());
        $this->assertSame(PickupPoint::TYPE_LOCKER, $locker->getType());
        $this->assertSame('Rynek 1', $locker->getAddress()->getStreet1());
        $this->assertSame('Wrocław', $locker->getAddress()->getCity());
        $this->assertSame('50-106', $locker->getAddress()->getPostalCode());
        $this->assertSame('PL', $locker->getAddress()->getCountryCode());
        $this->assertCount(7, $locker->getOpeningHours());
        $this->assertSame(['day' => 1, 'open' => '00:00', 'close' => '23:59'], $locker->getOpeningHours()[0]);
        $this->assertNull($locker->getDistance());

        $this->assertSame('1', $branch->getId());
        $this->assertSame(PickupPoint::TYPE_POST_OFFICE, $branch->getType());
        $this->assertSame('Trzebnicka 50/1A', $branch->getAddress()->getStreet1());
        $this->assertEqualsWithDelta(51.1271131131, $branch->getLatitude(), 0.0000001);

        // Monday has a lunch break, so two periods
        $monday = array_values(array_filter($branch->getOpeningHours(), fn($period) => $period['day'] === 1));
        $this->assertSame([['day' => 1, 'open' => '08:00', 'close' => '13:00'], ['day' => 1, 'open' => '13:30', 'close' => '20:00']], $monday);
        $openingHours = $branch->getOpeningHours();
        $this->assertSame(['day' => 7, 'open' => '09:00', 'close' => '18:00'], end($openingHours));
    }

    public function testPickupPointsNearCoordinates(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/divisions.json');

        $response = $carrier->getPickupPoints(new Address(['countryCode' => 'PL']), ['latitude' => 51.11, 'longitude' => 17.03]);

        $query = Query::parse($this->transport->lastRequest()->getUri()->getQuery());
        $this->assertSame('51.11', $query['latitude']);
        $this->assertSame('17.03', $query['longitude']);
        $this->assertArrayNotHasKey('textSearch', $query);

        $this->assertSame(0, $response->getPickupPoints()[0]->getDistance());
        $this->assertEqualsWithDelta(1950, $response->getPickupPoints()[1]->getDistance(), 50);
    }

    public function testPickupPointsNeedSomewhereToSearch(): void
    {
        $response = $this->carrier()->getPickupPoints(new Address(['countryCode' => 'PL']));

        $this->assertCount(0, $this->transport->requests());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
    }

    public function testLabelToADivision(): void
    {
        $carrier = $this->carrier(['companyTin' => '5260250274']);
        $this->queueLabel();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'division'), [
            'pickupPoint' => new PickupPoint(['id' => '2', 'name' => 'WROCŁAW Paczkomat 2']),
        ]);

        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);
        $this->assertSame(self::STAGE . 'shipments', (string)$requests[1]->getUri());

        $body = json_decode((string)$requests[1]->getBody(), true);
        $this->assertSame('ReadyToShip', $body['status']);
        $this->assertSame('Sender', $body['payerType']);
        $this->assertSame('ORDER-1001', $body['clientOrder']);
        $this->assertSame([[
            'cargoCategory' => 'parcel', 'insuranceCost' => 25, 'rowNumber' => 1, 'width' => 150, 'length' => 200, 'height' => 50,
            'actualWeight' => 500, 'parcelDescription' => 'Books',
        ]], $body['parcels']);
        $this->assertSame([
            'name' => 'Jan Kowalski', 'companyName' => 'Sklep Testowy', 'phone' => '48221234567', 'email' => 'shop@example.com', 'countryCode' => 'PL',
            'addressParts' => ['city' => 'Warszawa', 'street' => 'Plac Zamkowy', 'building' => '4', 'postCode' => '00-277'], 'companyTin' => '5260250274',
        ], $body['sender']);
        $this->assertSame(['name' => 'Anna Nowak', 'phone' => '48512345678', 'email' => 'anna@example.com', 'countryCode' => 'PL', 'divisionId' => 2], $body['recipient']);

        // The marking label is printed for the new shipment
        $this->assertSame(self::STAGE . 'shipments/print?numbers%5B%5D=SHPL4009860665&type=marking&printSizeType=size_100_100', (string)$requests[2]->getUri());
        $this->assertSame('application/pdf', $requests[2]->getHeaderLine('Accept'));

        $this->assertSame([], $response->getErrors());

        $label = $response->getLabels()[0];
        $this->assertSame('SHPL4009860665', $label->getTrackingNumber());
        $this->assertSame('SHPL4009860665', $label->getLabelId());
        $this->assertSame('application/pdf', $label->getLabelMime());
        $this->assertStringStartsWith('%PDF', base64_decode($label->getLabelData()));
        $this->assertSame(113677, $label->getResponse()['id']);
    }

    public function testLabelToADivisionNumber(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'division'), ['pickupPoint' => '50/2']);

        $recipient = json_decode((string)$this->transport->requests()[1]->getBody(), true)['recipient'];
        $this->assertSame('50/2', $recipient['divisionNumber']);
        $this->assertArrayNotHasKey('divisionId', $recipient);
        $this->assertArrayNotHasKey('addressParts', $recipient);
    }

    public function testLabelToAnAddress(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        // A chosen point is ignored for address delivery
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'address'), ['pickupPoint' => '2']);

        $recipient = json_decode((string)$this->transport->requests()[1]->getBody(), true)['recipient'];
        $this->assertSame(['city' => 'Wrocław', 'street' => 'Rynek', 'building' => '1', 'flat' => '5', 'postCode' => '50-106'], $recipient['addressParts']);
        $this->assertArrayNotHasKey('divisionId', $recipient);
    }

    public function testStreetsAreSplitIntoStreetBuildingAndFlat(): void
    {
        $streets = [
            'Marszałkowska 10/5' => ['Marszałkowska', '10', '5'],
            'ul. Piękna 24A' => ['ul. Piękna', '24A', null],
            '10 Downing Street' => ['Downing Street', '10', null],
            'Rynek' => ['Rynek', null, null],
        ];

        foreach ($streets as $street1 => [$street, $building, $flat]) {
            $carrier = $this->carrier();
            $this->queueLabel();

            $to = new Address(['firstName' => 'Anna', 'lastName' => 'Nowak', 'phone' => '+48 512 345 678', 'street1' => $street1, 'city' => 'Wrocław', 'postalCode' => '50-106', 'countryCode' => 'PL']);
            $carrier->getLabels($this->shipment(null, null, $to), $this->rate($carrier, 'address'));

            $parts = json_decode((string)$this->transport->requests()[count($this->transport->requests()) - 2]->getBody(), true)['recipient']['addressParts'];

            $this->assertSame($street, $parts['street'], $street1);
            $this->assertSame($building, $parts['building'] ?? null, $street1);
            $this->assertSame($flat, $parts['flat'] ?? null, $street1);
        }
    }

    public function testASecondAddressLineKeepsItsFlatNumber(): void
    {
        $lines = [
            'Apartment 12' => ['12', null],
            'Mieszkanie 12' => ['12', null],
            'm. 3' => ['3', null],
            'lok. 3' => ['3', null],
            'Wohnung 7' => ['7', null],
            'Apt #4B' => ['4B', null],
            'Flat 2' => ['2', null],
            '5' => ['5', null],
            'Klatka B, piętro 3, mieszkanie 12' => [null, 'Klatka B, piętro 3, mieszkanie 12'],
        ];

        $carrier = $this->carrier(['allowedServiceCodes' => ['address']]);
        $this->transport->queueFixture('nova-post/authorization.json');

        foreach ($lines as $street2 => [$flat, $note]) {
            $this->transport->queueFixture('nova-post/calculations-address.json');

            $to = new Address(['firstName' => 'Anna', 'lastName' => 'Nowak', 'phone' => '+48 512 345 678', 'street1' => 'Rynek 1', 'street2' => $street2, 'city' => 'Wrocław', 'postalCode' => '50-106', 'countryCode' => 'PL']);
            $carrier->getRates($this->shipment(null, null, $to));

            $parts = json_decode((string)$this->transport->lastRequest()->getBody(), true)['recipient']['addressParts'];

            $this->assertSame($flat, $parts['flat'] ?? null, $street2);
            $this->assertSame($note, $parts['note'] ?? null, $street2);
        }

        // A flat from the first line keeps the second line as a note
        $this->transport->queueFixture('nova-post/calculations-address.json');

        $to = new Address(['firstName' => 'Anna', 'lastName' => 'Nowak', 'phone' => '+48 512 345 678', 'street1' => 'Marszałkowska 10/5', 'street2' => 'Klatka B', 'city' => 'Warszawa', 'postalCode' => '00-001', 'countryCode' => 'PL']);
        $carrier->getRates($this->shipment(null, null, $to));

        $parts = json_decode((string)$this->transport->lastRequest()->getBody(), true)['recipient']['addressParts'];
        $this->assertSame('5', $parts['flat']);
        $this->assertSame('Klatka B', $parts['note']);
    }

    public function testACompanyWithoutAContactNameSendsItsCompanyName(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $from = new Address(['companyName' => 'Sklep Testowy', 'phone' => '+48 22 123 45 67', 'street1' => 'Plac Zamkowy 4', 'city' => 'Warszawa', 'postalCode' => '00-277', 'countryCode' => 'PL']);
        $carrier->getLabels($this->shipment(null, $from), $this->rate($carrier, 'address'));

        $sender = json_decode((string)$this->transport->requests()[1]->getBody(), true)['sender'];
        $this->assertSame('Sklep Testowy', $sender['name']);
        $this->assertSame('Sklep Testowy', $sender['companyName']);
    }

    public function testWeightsAreRoundedUpToTenGrams(): void
    {
        $packages = [
            $this->package(200, 150, 50, 500),
            $this->package(200, 150, 50, 501),
            $this->package(200, 150, 50, 0),
            new Package(['length' => '20', 'width' => '15', 'height' => '5', 'weight' => '1.005', 'price' => '0', 'dimensionUnit' => 'cm', 'weightUnit' => 'kg']),
        ];

        $carrier = $this->carrier(['allowedServiceCodes' => ['address']]);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/calculations-address.json');

        $carrier->getRates($this->shipment($packages));

        $parcels = json_decode((string)$this->transport->lastRequest()->getBody(), true)['parcels'];
        $this->assertSame([500, 510, 10, 1010], array_column($parcels, 'actualWeight'));

        // A parcel with no price is still insured for more than 1, which shipments need
        $this->assertGreaterThan(1, $parcels[3]['insuranceCost']);
        $this->assertSame(25, $parcels[0]['insuranceCost']);
    }

    public function testParcelsAreOnlyInsuredForAPriceInTheSendersCurrency(): void
    {
        foreach (['PLN' => true, 'EUR' => false] as $currency => $isInsured) {
            $carrier = $this->carrier(['allowedServiceCodes' => ['address']]);
            $this->transport->queueFixture('nova-post/authorization.json');
            $this->transport->queueFixture('nova-post/calculations-address.json');

            $carrier->getRates($this->shipment()->setCurrency($currency));

            $cost = json_decode((string)$this->transport->lastRequest()->getBody(), true)['parcels'][0]['insuranceCost'];
            $this->assertSame($isInsured, (float)$cost === 25.0, $currency);
        }
    }

    public function testADivisionLabelNeedsTheChosenPoint(): void
    {
        $carrier = $this->carrier();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'division'));

        $this->assertCount(0, $this->transport->requests());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame([], $response->getLabels());
    }

    public function testLabelOptionsAreAddedToTheShipment(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'address'), [
            'clientOrder' => 'WEB-55',
            'note' => 'Fragile',
            'services' => [
                ['serviceCode' => 'COD', 'amount' => 25, 'payerType' => 'Recipient'],
            ],
            'parcels' => [
                ['parcelDescription' => 'Ceramics'],
            ],
            'format' => 'pdf',
        ]);

        $body = json_decode((string)$this->transport->requests()[1]->getBody(), true);
        $this->assertSame('WEB-55', $body['clientOrder']);
        $this->assertSame('Fragile', $body['note']);
        $this->assertSame([['serviceCode' => 'COD', 'amount' => 25, 'payerType' => 'Recipient']], $body['services']);

        // A parcel option changes the parcel without losing its size
        $this->assertSame('Ceramics', $body['parcels'][0]['parcelDescription']);
        $this->assertSame(500, $body['parcels'][0]['actualWeight']);
        $this->assertArrayNotHasKey('format', $body);
    }

    public function testEveryPackageIsAParcelInOneShipment(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $response = $carrier->getLabels($this->shipment([$this->package(), $this->package(300, 200, 100, 2000, 'Shoes')]), $this->rate($carrier, 'address'));

        $parcels = json_decode((string)$this->transport->requests()[1]->getBody(), true)['parcels'];
        $this->assertSame([1, 2], array_column($parcels, 'rowNumber'));
        $this->assertSame([500, 2000], array_column($parcels, 'actualWeight'));
        $this->assertSame(['Books', 'Shoes'], array_column($parcels, 'parcelDescription'));
        $this->assertCount(1, $response->getLabels());
    }

    public function testLabelErrorsAreReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/shipment-error.json', 422, ['Content-Type' => 'application/json']);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'address'));

        $this->assertCount(2, $this->transport->requests());
        $this->assertSame([], $response->getLabels());
        $this->assertContains('recipient.phone: validation.required', $response->getErrors());
        $this->assertSame(422, $response->getFailures()[0]->getStatusCode());
    }

    public function testAFailedPrintStillGivesTheShipmentNumber(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/shipment-created.json', 201, ['Content-Type' => 'application/json']);
        $this->transport->queueJson(['errors' => ['numbers' => 'validation.exists']], 404);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'address'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame('SHPL4009860665', $response->getResponse()['number']);
        $this->assertContains('numbers: validation.exists', $response->getErrors());

        foreach ($response->getFailures() as $failure) {
            $this->assertSame('SHPL4009860665', $failure->getReference());
        }
    }

    public function testAPrintThatIsntAPdfIsReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/shipment-created.json', 201, ['Content-Type' => 'application/json']);
        $this->transport->queue(200, '<html>Maintenance</html>', ['Content-Type' => 'text/html']);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'address'));

        $this->assertSame([], $response->getLabels());
        $this->assertContains('Nova Post returned a label that isn’t a PDF.', $response->getErrors());
    }

    public function testTracking(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/tracking.json');

        $response = $carrier->getTrackingStatus(['shpl 2326420334']);

        $this->assertSame(self::STAGE . 'shipments/tracking?numbers%5B%5D=SHPL2326420334', (string)$this->transport->lastRequest()->getUri());

        $tracking = $response->getTracking()[0];
        $this->assertSame('SHPL2326420334', $tracking->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking->getStatus());
        $this->assertSame('Delivered 01.07', $tracking->getStatusDetail());
        $this->assertSame('2025-07-01T15:00:00+00:00', $tracking->getEstimatedDelivery()->format(DATE_ATOM));

        // The online history, newest first, with the redirect listed under its own number
        $details = $tracking->getDetails();
        $this->assertSame(['Delivered at branch 5', 'Delivery location has been changed', 'The courier picked up the parcel'], array_map(fn($detail) => $detail->getDescription(), $details));
        $this->assertSame('branch 5, Amsterdam, NL', $details[0]->getLocation());
        $this->assertSame(Tracking::STATUS_DELIVERED, $details[0]->getStatus());
        $this->assertSame('ReceivedWarehouse', $details[0]->getStatusDetail());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $details[2]->getStatus());
    }

    public function testTrackingReadsTheSchemasShape(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/tracking-schema-shape.json');

        $response = $carrier->getTrackingStatus(['SHPL2326420334', 'SHPL1234567890', 'SHPL0000000000']);

        [$delivered, $locker, $unknown] = $response->getTracking();

        $this->assertSame(Tracking::STATUS_DELIVERED, $delivered->getStatus());
        $this->assertCount(3, $delivered->getDetails());

        // Arrived at the locker, and the planned collection is left out
        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $locker->getStatus());
        $this->assertSame(['Arrived at the parcel locker', 'Shipment created'], array_map(fn($detail) => $detail->getDescription(), $locker->getDetails()));
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $locker->getDetails()[1]->getStatus());

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $unknown->getStatus());
    }

    public function testTrackingNumbersNovaPostCantFind(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/tracking-not-found.json', 404, ['Content-Type' => 'application/json']);

        $response = $carrier->getTrackingStatus(['SHPL0000000000']);

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $response->getTracking()[0]->getStatus());
    }

    public function testTrackingNumbersAreSentInGroups(): void
    {
        $carrier = $this->carrier();
        $numbers = array_map(fn($index) => sprintf('SHPL%010d', $index), range(1, 12));
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueJson(['items' => []]);
        $this->transport->queue(503, '');

        $response = $carrier->getTrackingStatus($numbers);

        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);
        $this->assertCount(10, Query::parse($requests[1]->getUri()->getQuery())['numbers[]']);
        $this->assertSame(['SHPL0000000011', 'SHPL0000000012'], Query::parse($requests[2]->getUri()->getQuery())['numbers[]']);

        // Numbers missing from a reply weren't found, and those in a failed request are unknown
        $statuses = array_map(fn(Tracking $tracking) => $tracking->getStatus(), $response->getTracking());
        $this->assertSame(array_fill(0, 10, Tracking::STATUS_NOT_FOUND), array_slice($statuses, 0, 10));
        $this->assertSame([Tracking::STATUS_ERROR, Tracking::STATUS_ERROR], array_slice($statuses, 10));
    }

    public function testTheKeyAndTokenStayOutOfTheLogAndErrors(): void
    {
        $logger = $this->logger();
        $key = 'np-secret-api-key-0001';
        $token = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/nova-post/authorization.json'), true)['jwt'];

        // The key is in the token request's URL, which a connection error repeats
        $carrier = $this->carrier(['apiKey' => $key]);
        $this->transport->queueException(new ConnectException('cURL error 6: Could not resolve host for ' . self::STAGE . 'clients/authorization?apiKey=' . $key, new PsrRequest('GET', self::STAGE . 'clients/authorization?apiKey=' . $key)));

        $failed = $carrier->getTrackingStatus(['SHPL2326420334']);

        $this->assertStringContainsString('apiKey=[redacted]', implode(' ', $failed->getErrors()));
        $this->assertStringNotContainsString($key, implode(' ', $failed->getErrors()));

        foreach ($failed->getFailures() as $failure) {
            $this->assertStringNotContainsString($key, $failure->getMessage());
        }

        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/tracking.json');
        $carrier->getTrackingStatus(['SHPL2326420334']);

        $log = implode("\n", $logger->lines);
        $this->assertStringContainsString('clients/authorization', $log);
        $this->assertStringNotContainsString($key, $log);
        $this->assertStringNotContainsString($token, $log);
        $this->assertStringContainsString('[redacted]', $log);
    }

    public function testProductionUsesTheLiveHost(): void
    {
        $carrier = $this->carrier(['isProduction' => true]);
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/tracking.json');

        $carrier->getTrackingStatus(['SHPL2326420334']);

        foreach ($this->transport->requests() as $request) {
            $this->assertStringStartsWith(self::PRODUCTION, (string)$request->getUri());
        }
    }


    // Private Methods
    // =========================================================================

    /**
     * Each carrier gets its own key unless one is given, as tokens are kept for the rest of the run.
     */
    private function carrier(array $settings = []): NovaPost
    {
        return new NovaPost(array_merge([
            'apiKey' => uniqid('test-key-', true),
            'httpHandler' => $this->transport->handler(),
        ], $settings));
    }

    private function queueLabel(): void
    {
        $this->transport->queueFixture('nova-post/authorization.json');
        $this->transport->queueFixture('nova-post/shipment-created.json', 201, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('nova-post/label.pdf', 200, ['Content-Type' => 'application/pdf']);
    }

    private function rate(NovaPost $carrier, string $serviceCode): Rate
    {
        return new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]);
    }

    private function package(int $length = 200, int $width = 150, int $height = 50, int $weight = 500, string $description = 'Books'): Package
    {
        return new Package([
            'length' => (string)$length, 'width' => (string)$width, 'height' => (string)$height, 'weight' => (string)$weight,
            'price' => '25', 'dimensionUnit' => 'mm', 'weightUnit' => 'g', 'description' => $description, 'reference' => 'ORDER-1001',
        ]);
    }

    private function shipment(?array $packages = null, ?Address $from = null, ?Address $to = null): Shipment
    {
        return new Shipment([
            'from' => $from ?? new Address([
                'firstName' => 'Jan', 'lastName' => 'Kowalski', 'companyName' => 'Sklep Testowy', 'phone' => '+48 22 123 45 67', 'email' => 'shop@example.com',
                'street1' => 'Plac Zamkowy 4', 'city' => 'Warszawa', 'postalCode' => '00-277', 'countryCode' => 'PL',
            ]),
            'to' => $to ?? new Address([
                'firstName' => 'Anna', 'lastName' => 'Nowak', 'phone' => '0048 512 345 678', 'email' => 'anna@example.com',
                'street1' => 'Rynek 1', 'street2' => '5', 'city' => 'Wrocław', 'postalCode' => '50-106', 'countryCode' => 'PL',
            ]),
            'packages' => $packages ?? [$this->package()],
            'currency' => 'PLN',
        ]);
    }

    private function logger(): AbstractLogger
    {
        $logger = new class () extends AbstractLogger {
            public array $lines = [];

            public function log($level, $message, array $context = []): void
            {
                $replace = [];

                foreach ($context as $key => $value) {
                    $replace['{' . $key . '}'] = is_scalar($value) ? (string)$value : '';
                }

                $this->lines[] = strtr((string)$message, $replace);
            }
        };

        Shippy::setLogger($logger);

        return $logger;
    }
}
