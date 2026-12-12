<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\Colissimo;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

/**
 * Colissimo labels (SLS), pickup points (Point Retrait) and tracking (La Poste Suivi). Rates are in `ColissimoTest`.
 */
class ColissimoApiTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testCapabilitiesDependOnTheSettings(): void
    {
        $this->assertTrue(Colissimo::supportsLabels());
        $this->assertTrue(Colissimo::supportsTrackingStatus());
        $this->assertTrue(Colissimo::supportsPickupPoints());
        $this->assertSame(['pickup-point'], Colissimo::getPickupPointServiceCodes());

        // Without settings, only rates are available, as before
        $carrier = new Colissimo();
        $this->assertTrue($carrier->canFetchRates());
        $this->assertFalse($carrier->canCreateLabels());
        $this->assertFalse($carrier->canFetchTrackingStatus());
        $this->assertFalse($carrier->canFetchPickupPoints());
        $this->assertSame([], $carrier->getAvailableLabelFormats());

        $carrier = new Colissimo(['apiKey' => 'key']);
        $this->assertTrue($carrier->canCreateLabels());
        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertFalse($carrier->canFetchTrackingStatus());
        $this->assertSame(['pdf', 'zpl'], $carrier->getAvailableLabelFormats());

        // A contract number needs its password
        $this->assertFalse((new Colissimo(['contractNumber' => '123456']))->canCreateLabels());
        $this->assertTrue((new Colissimo(['contractNumber' => '123456', 'password' => 'secret']))->canCreateLabels());

        $this->assertTrue((new Colissimo(['okapiKey' => 'okapi']))->canFetchTrackingStatus());
    }

    public function testListPricesDontQuoteThePickupPointService(): void
    {
        $rates = $this->carrier()->getRates($this->shipment('FR'))->getRates();
        $codes = array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates);

        $this->assertContains('france', $codes);
        $this->assertNotContains('pickup-point', $codes);
        $this->assertCount(0, $this->transport->requests());
    }

    public function testAPriceTableCanQuoteThePickupPointService(): void
    {
        $carrier = $this->carrier(['priceTable' => ['rows' => [
            ['service' => 'pickup-point', 'countries' => 'domestic', 'maxWeight' => 30, 'price' => 4.5],
        ]]]);

        $rates = $carrier->getRates($this->shipment('FR'))->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('pickup-point', $rates[0]->getServiceCode());
        $this->assertSame('EUR', $rates[0]->getCurrency());
    }

    public function testOperationsWithoutSettingsAreConfigurationFailures(): void
    {
        $carrier = new Colissimo(['httpHandler' => $this->transport->handler()]);
        $shipment = $this->shipment('FR');

        $labels = $carrier->getLabels($shipment, $this->rate($carrier, 'france'));
        $this->assertSame([], $labels->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $labels->getFailures()[0]->getCategory());

        $tracking = $carrier->getTrackingStatus(['6A12345678901']);
        $this->assertSame([], $tracking->getTracking());
        $this->assertSame(['Colissimo tracking needs a La Poste Suivi API key, as the `okapiKey` setting.'], $tracking->getErrors());

        $points = $carrier->getPickupPoints(new Address(['countryCode' => 'FR', 'postalCode' => '75004']));
        $this->assertSame([], $points->getPickupPoints());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $points->getFailures()[0]->getCategory());

        $this->assertCount(0, $this->transport->requests());
    }

    public function testLabelsAreCreatedWithTheApiKey(): void
    {
        $this->queueLabel('generate-label.txt');

        $carrier = $this->carrier();
        $rate = $this->rate($carrier, 'france');
        $response = $carrier->getLabels($this->shipment('FR'), $rate);

        $request = $this->transport->lastRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://ws.colissimo.fr/sls-ws/SlsServiceWSRest/2.0/generateLabel', (string)$request->getUri());
        $this->assertSame('test-api-key', $request->getHeaderLine('apiKey'));

        $payload = json_decode((string)$request->getBody(), true);
        $this->assertArrayNotHasKey('contractNumber', $payload);
        $this->assertArrayNotHasKey('password', $payload);
        $this->assertSame(['x' => 0, 'y' => 0, 'outputPrintingType' => 'PDF_10x15_300dpi'], $payload['outputFormat']);
        $this->assertSame('DOM', $payload['letter']['service']['productCode']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $payload['letter']['service']['depositDate']);
        $this->assertArrayNotHasKey('commercialName', $payload['letter']['service']);
        $this->assertSame(['weight' => 1.25], $payload['letter']['parcel']);
        $this->assertSame([
            'companyName' => 'Boutique Exemple',
            'line2' => '10 rue de Rivoli',
            'countryCode' => 'FR',
            'city' => 'Paris',
            'zipCode' => '75001',
            'email' => 'shop@example.com',
            'phoneNumber' => '0140000000',
        ], $payload['letter']['sender']['address']);
        $this->assertSame([
            'lastName' => 'Martin',
            'firstName' => 'Claire',
            'line1' => 'Bâtiment B',
            'line2' => '5 rue du Bellay',
            'countryCode' => 'FR',
            'city' => 'Paris',
            'zipCode' => '75004',
            'email' => 'claire@example.com',
            'mobileNumber' => '0612345678',
        ], $payload['letter']['addressee']['address']);

        $labels = $response->getLabels();
        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $labels);
        $this->assertSame('6A12345678901', $labels[0]->getTrackingNumber());
        $this->assertSame('6A12345678901', $labels[0]->getLabelId());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
        $this->assertStringStartsWith('%PDF-1.4', base64_decode($labels[0]->getLabelData()));
        $this->assertStringEndsWith("%%EOF\n", base64_decode($labels[0]->getLabelData()));
        $this->assertSame('0075015116A1234567890801250T', $labels[0]->getResponse()['labelV2Response']['parcelNumberPartner']);
    }

    public function testPhoneNumbersFitTheLimit(): void
    {
        foreach (['+33 (0)6 12 34 56 78' => '+33612345678', '06 12 34 56 78 / 01 40 00 00 00' => null] as $phone => $expected) {
            $this->queueLabel('generate-label.txt');

            $shipment = $this->shipment('FR');
            $shipment->getTo()->setPhone($phone);

            $carrier = $this->carrier();
            $carrier->getLabels($shipment, $this->rate($carrier, 'france'));

            $payload = json_decode((string)$this->transport->lastRequest()->getBody(), true);
            $this->assertSame($expected, $payload['letter']['addressee']['address']['mobileNumber'] ?? null);
        }
    }

    public function testLabelsCanUseTheContractNumberAndPassword(): void
    {
        $this->queueLabel('generate-label.txt');

        $carrier = $this->carrier(['apiKey' => null, 'contractNumber' => '123456', 'password' => 'secret']);
        $carrier->getLabels($this->shipment('FR'), $this->rate($carrier, 'france'));

        $request = $this->transport->lastRequest();
        $payload = json_decode((string)$request->getBody(), true);

        $this->assertFalse($request->hasHeader('apiKey'));
        $this->assertSame('123456', $payload['contractNumber']);
        $this->assertSame('secret', $payload['password']);
    }

    public function testEachPackageGetsItsOwnLabel(): void
    {
        $this->queueLabel('generate-label.txt');
        $this->queueLabel('generate-label.txt');

        $carrier = $this->carrier();
        $shipment = $this->shipment('FR');
        $shipment->addPackage(new Package(['length' => '200', 'width' => '200', 'height' => '200', 'weight' => '4', 'dimensionUnit' => 'mm', 'weightUnit' => 'g']));

        $response = $carrier->getLabels($shipment, $this->rate($carrier, 'france'));

        $this->assertCount(2, $response->getLabels());
        $this->assertCount(2, $this->transport->requests());

        // The lightest parcel Colissimo takes is 10 g
        $this->assertSame(0.01, json_decode((string)$this->transport->lastRequest()->getBody(), true)['letter']['parcel']['weight']);
    }

    public function testProductCodesFollowTheServiceAndSignatureSetting(): void
    {
        $cases = [
            ['france', false, 'DOM'],
            ['france', true, 'DOS'],
            ['europe', false, 'DOM'],
            ['international', true, 'DOS'],
            ['outremer', false, 'COM'],
            ['outremer', true, 'CDS'],
            ['economique-outremer', false, 'ECO'],
            ['economique-outremer', true, 'ECOS'],
        ];

        foreach ($cases as [$serviceCode, $requireSignature, $productCode]) {
            $this->queueLabel('generate-label.txt');

            $carrier = $this->carrier(['requireSignature' => $requireSignature]);
            $carrier->getLabels($this->shipment('FR'), $this->rate($carrier, $serviceCode));

            $payload = json_decode((string)$this->transport->lastRequest()->getBody(), true);
            $this->assertSame($productCode, $payload['letter']['service']['productCode'], $serviceCode);
        }
    }

    public function testOptionsAreMergedIntoTheRequest(): void
    {
        $this->queueLabel('generate-label-cn23.txt');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment('US'), $this->rate($carrier, 'international'), [
            'letter' => [
                'service' => ['productCode' => 'DOS', 'totalAmount' => 2500],
                'customsDeclarations' => [
                    'includeCustomsDeclarations' => true,
                    'contents' => [
                        'article' => [['description' => 'Book', 'quantity' => 1, 'weight' => 1.2, 'value' => 20, 'hsCode' => '490199', 'originCountry' => 'FR']],
                        'category' => ['value' => 3],
                    ],
                ],
            ],
        ]);

        $payload = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame('DOS', $payload['letter']['service']['productCode']);
        $this->assertSame(2500, $payload['letter']['service']['totalAmount']);
        $this->assertTrue($payload['letter']['customsDeclarations']['includeCustomsDeclarations']);
        $this->assertSame('PDF_10x15_300dpi', $payload['outputFormat']['outputPrintingType']);

        // The CN23 is kept, base64-encoded, in the label's response
        $labels = $response->getLabels();
        $this->assertSame('CB123456789FR', $labels[0]->getTrackingNumber());
        $this->assertArrayNotHasKey('__cn23', $labels[0]->getResponse());
        $this->assertArrayNotHasKey('__label', $labels[0]->getResponse());
        $this->assertStringContainsString('Sanitised CN23', base64_decode($labels[0]->getResponse()['cn23']));
        $this->assertStringNotContainsString('CN23', base64_decode($labels[0]->getLabelData()));
        $this->assertArrayNotHasKey('cn23', $response->getResponse()['labels'][0]);
    }

    public function testLabelFormats(): void
    {
        $cases = [
            [['format' => 'zpl'], 'ZPL_10x15_203dpi', 'application/octet-stream'],
            [['format' => 'zpl', 'resolution' => 300], 'ZPL_10x15_300dpi', 'application/octet-stream'],
            [['format' => 'pdf', 'size' => 'A4'], 'PDF_A4_300dpi', 'application/pdf'],
            [['format' => 'pdf'], 'PDF_10x15_300dpi', 'application/pdf'],
            // A Colissimo format given directly is used as it is
            [['format' => 'zpl', 'outputFormat' => ['outputPrintingType' => 'DPL_10x15_203dpi']], 'DPL_10x15_203dpi', 'application/octet-stream'],
        ];

        foreach ($cases as [$options, $outputPrintingType, $mime]) {
            $this->queueLabel('generate-label.txt');

            $carrier = $this->carrier();
            $response = $carrier->getLabels($this->shipment('FR'), $this->rate($carrier, 'france'), $options);

            $payload = json_decode((string)$this->transport->lastRequest()->getBody(), true);
            $this->assertSame($outputPrintingType, $payload['outputFormat']['outputPrintingType']);
            $this->assertSame($mime, $response->getLabels()[0]->getLabelMime());
        }
    }

    public function testThePickupPointServiceNeedsAPoint(): void
    {
        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment('FR'), $this->rate($carrier, 'pickup-point'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['Colissimo’s pickup point service needs the pickup point the customer chose, as the `pickupPoint` label option.'], $response->getErrors());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testPickupPointLabelsUseTheChosenPoint(): void
    {
        $this->queueLabel('generate-label.txt');

        $carrier = $this->carrier();
        $carrier->getLabels($this->shipment('FR'), $this->rate($carrier, 'pickup-point'), [
            'pickupPoint' => new PickupPoint(['id' => '001234', 'name' => 'Tabac Presse Rivoli']),
        ]);

        $payload = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame('HD', $payload['letter']['service']['productCode']);
        $this->assertSame('Boutique Exemple', $payload['letter']['service']['commercialName']);
        $this->assertSame('001234', $payload['letter']['parcel']['pickupLocationId']);
        $this->assertArrayNotHasKey('pickupPoint', $payload);

        // The commercial name setting replaces the sender's company name
        $this->queueLabel('generate-label.txt');

        $carrier = $this->carrier(['commercialName' => 'Exemple.fr']);
        $carrier->getLabels($this->shipment('FR'), $this->rate($carrier, 'pickup-point'), ['pickupPoint' => '001234']);

        $payload = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame('Exemple.fr', $payload['letter']['service']['commercialName']);
    }

    public function testLabelErrorsAreReported(): void
    {
        $this->transport->queueFixture('colissimo/generate-label-error.json', 400, ['Content-Type' => 'application/json']);

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment('FR'), $this->rate($carrier, 'france'));

        $this->assertSame([], $response->getLabels());
        $this->assertContains('30220: Le numéro de portable du destinataire n\'a pas été transmis', $response->getErrors());

        $categories = array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures());
        $this->assertContains(Failure::CATEGORY_CARRIER, $categories);
        $this->assertContains(Failure::CATEGORY_HTTP, $categories);
    }

    public function testErrorsInASuccessfulResponseAreReported(): void
    {
        $this->transport->queueFixture('colissimo/generate-label-auth-error.json', 200, ['Content-Type' => 'application/json']);

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment('FR'), $this->rate($carrier, 'france'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['30000: Identifiant ou mot de passe invalide'], $response->getErrors());
    }

    public function testTrackingUsesSuivi(): void
    {
        $this->transport->queueFixture('colissimo/suivi-in-transit.json', 200, ['Content-Type' => 'application/json']);

        $response = $this->carrier(['trackingLanguage' => 'en_GB'])->getTrackingStatus(['6A 1234 5678 901']);

        $request = $this->transport->lastRequest();
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://api.laposte.fr/suivi/v2/idships/6A12345678901?lang=en_GB', (string)$request->getUri());
        $this->assertSame('test-okapi-key', $request->getHeaderLine('X-Okapi-Key'));
        $this->assertSame('application/json', $request->getHeaderLine('Accept'));

        $tracking = $response->getTracking()[0];
        $this->assertSame([], $response->getErrors());
        $this->assertSame('6A12345678901', $tracking->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking->getStatus());
        $this->assertStringStartsWith('Votre colis est en transit', $tracking->getStatusDetail());
        $this->assertSame('2026-12-09', $tracking->getEstimatedDelivery()->format('Y-m-d'));

        $details = $tracking->getDetails();
        $this->assertCount(2, $details);
        $this->assertSame('ET1', $details[0]->getStatusDetail());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $details[1]->getStatus());
    }

    public function testTrackingEventsAreSortedNewestFirst(): void
    {
        $this->transport->queueFixture('colissimo/suivi-delivered.json', 200, ['Content-Type' => 'application/json']);

        $tracking = $this->carrier()->getTrackingStatus(['6A12345678902'])->getTracking()[0];

        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking->getStatus());
        $this->assertSame('Your parcel has been delivered to its recipient.', $tracking->getStatusDetail());
        $this->assertSame(['DI1', 'MD2', 'PC1', 'DR1'], array_map(fn($detail) => $detail->getStatusDetail(), $tracking->getDetails()));
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $tracking->getDetails()[1]->getStatus());
    }

    public function testEachNumberIsTrackedSeparately(): void
    {
        $this->transport->queueFixture('colissimo/suivi-delivered.json', 200, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('colissimo/suivi-not-found.json', 404, ['Content-Type' => 'application/json']);

        $response = $this->carrier()->getTrackingStatus(['6A12345678902', '6A99999999999']);
        $tracking = $response->getTracking();

        $this->assertCount(2, $this->transport->requests());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
        $this->assertSame('6A99999999999', $tracking[1]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[1]->getStatus());

        // The unknown number's error is kept, with the number as its reference
        $this->assertContains('404: Not Found', $response->getErrors());

        foreach ($response->getFailures() as $failure) {
            $this->assertSame('6A99999999999', $failure->getReference());
        }
    }

    public function testARefusedKeyIsAnAuthenticationFailure(): void
    {
        $this->transport->queueFixture('colissimo/suivi-unauthorized.json', 401, ['Content-Type' => 'application/json']);

        $response = $this->carrier()->getTrackingStatus(['6A12345678901']);

        $this->assertSame(Tracking::STATUS_ERROR, $response->getTracking()[0]->getStatus());
        $this->assertContains('401: Unauthorized', $response->getErrors());

        $categories = array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures());
        $this->assertContains(Failure::CATEGORY_AUTHENTICATION, $categories);
    }

    public function testPickupPoints(): void
    {
        $this->transport->queueFixture('colissimo/point-retrait.xml', 200, ['Content-Type' => 'text/xml;charset=UTF-8']);

        $address = new Address(['street1' => '5 rue du Bellay', 'city' => 'Paris', 'postalCode' => '75004', 'countryCode' => 'FR']);
        $response = $this->carrier()->getPickupPoints($address, ['shippingDate' => '15/12/2026']);

        $request = $this->transport->lastRequest();
        $body = (string)$request->getBody();
        $this->assertSame('https://ws.colissimo.fr/pointretrait-ws-cxf/PointRetraitServiceWS/2.0', (string)$request->getUri());
        $this->assertStringContainsString('text/xml', $request->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('<ns:findRDVPointRetraitAcheminement><apikey>test-api-key</apikey><address>5 rue du Bellay</address><zipCode>75004</zipCode><city>Paris</city><countryCode>FR</countryCode><weight>1000</weight><shippingDate>15/12/2026</shippingDate><filterRelay>1</filterRelay><lang>FR</lang><optionInter>0</optionInter></ns:findRDVPointRetraitAcheminement>', $body);
        $this->assertStringNotContainsString('accountNumber', $body);

        $this->assertSame([], $response->getErrors());
        $points = $response->getPickupPoints();
        $this->assertCount(3, $points);

        $this->assertSame('001234', $points[0]->getId());
        $this->assertSame('TABAC PRESSE RIVOLI', $points[0]->getName());
        $this->assertSame(PickupPoint::TYPE_SHOP, $points[0]->getType());
        $this->assertSame('12 RUE DE RIVOLI', $points[0]->getAddress()->getStreet1());
        $this->assertSame('75004', $points[0]->getAddress()->getPostalCode());
        $this->assertSame('PARIS', $points[0]->getAddress()->getCity());
        $this->assertSame('FR', $points[0]->getAddress()->getCountryCode());
        $this->assertSame(48.8558, $points[0]->getLatitude());
        $this->assertSame(2.3567, $points[0]->getLongitude());
        $this->assertSame(240, $points[0]->getDistance());

        // Closed periods and days are left out
        $hours = $points[0]->getOpeningHours();
        $this->assertSame(['day' => 1, 'open' => '09:00', 'close' => '12:30'], $hours[0]);
        $this->assertSame(['day' => 1, 'open' => '14:00', 'close' => '19:00'], $hours[1]);
        $this->assertSame([['day' => 6, 'open' => '09:00', 'close' => '13:00']], array_values(array_filter($hours, fn($range) => $range['day'] === 6)));
        $this->assertSame([], array_values(array_filter($hours, fn($range) => $range['day'] === 7)));

        $this->assertSame(PickupPoint::TYPE_POST_OFFICE, $points[1]->getType());
        $this->assertSame(PickupPoint::TYPE_LOCKER, $points[2]->getType());
        $this->assertCount(7, $points[2]->getOpeningHours());
    }

    public function testPickupPointOptions(): void
    {
        $this->transport->queueFixture('colissimo/point-retrait.xml', 200, ['Content-Type' => 'text/xml']);

        $carrier = $this->carrier(['apiKey' => null, 'contractNumber' => '123456', 'password' => 'p&ss']);
        $response = $carrier->getPickupPoints(new Address(['postalCode' => '1000', 'city' => 'Bruxelles', 'countryCode' => 'BE']), [
            'limit' => 2,
            'weight' => 2500,
            'filterRelay' => 0,
        ]);

        $body = (string)$this->transport->lastRequest()->getBody();
        $this->assertStringContainsString('<accountNumber>123456</accountNumber><password>p&amp;ss</password><address></address>', $body);
        $this->assertStringContainsString('<weight>2500</weight>', $body);
        $this->assertStringContainsString('<filterRelay>0</filterRelay>', $body);
        $this->assertStringContainsString('<optionInter>1</optionInter>', $body);
        $this->assertMatchesRegularExpression('#<shippingDate>\d{2}/\d{2}/\d{4}</shippingDate>#', $body);

        $this->assertCount(2, $response->getPickupPoints());
    }

    public function testPickupPointErrorsAreReported(): void
    {
        $this->transport->queueFixture('colissimo/point-retrait-error.xml', 200, ['Content-Type' => 'text/xml']);

        $response = $this->carrier()->getPickupPoints(new Address(['postalCode' => '75004', 'countryCode' => 'FR']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame(['101: Identifiant ou mot de passe invalide'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
    }

    public function testSoapFaultsAreReported(): void
    {
        $this->transport->queue(500, '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><soap:Fault><faultcode>soap:Client</faultcode><faultstring>Unmarshalling Error</faultstring></soap:Fault></soap:Body></soap:Envelope>', ['Content-Type' => 'text/xml']);

        $response = $this->carrier()->getPickupPoints(new Address(['postalCode' => '75004', 'countryCode' => 'FR']));

        $this->assertSame([], $response->getPickupPoints());
        $this->assertContains('Unmarshalling Error', $response->getErrors());
    }


    // Private Methods
    // =========================================================================

    private function carrier(array $config = []): Colissimo
    {
        return new Colissimo(array_merge([
            'apiKey' => 'test-api-key',
            'okapiKey' => 'test-okapi-key',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function queueLabel(string $fixture): void
    {
        $this->transport->queueFixture('colissimo/' . $fixture, 200, ['Content-Type' => 'multipart/mixed; boundary="uuid:7c3e9f1a-2b4d-4e6f-8a1b-3c5d7e9f0a2b"; start="<jsonInfos>"']);
    }

    private function rate(Colissimo $carrier, string $serviceCode): Rate
    {
        return new Rate([
            'carrier' => $carrier,
            'serviceCode' => $serviceCode,
            'serviceName' => Colissimo::getServiceCodes()[$serviceCode],
            'rate' => '10.09',
            'currency' => 'EUR',
        ]);
    }

    private function shipment(string $countryCode): Shipment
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
                'countryCode' => $countryCode,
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
            'reference' => '',
            'dimensionUnit' => 'mm',
            'weightUnit' => 'g',
        ]));

        return $shipment;
    }
}
