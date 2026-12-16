<?php
namespace verbb\shippy\tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use verbb\shippy\Shippy;
use verbb\shippy\carriers\Chilexpress;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Label;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

/**
 * Chilexpress has no recordings yet, so these fixtures are built from the examples in Chilexpress's OpenAPI files.
 */
class ChilexpressTest extends TestCase
{
    private const TEST_HOST = 'https://testservices.wschilexpress.com/';
    private const COVERAGE_KEY = 'coverage-subscription-key';
    private const RATES_KEY = 'rates-subscription-key';
    private const SHIPMENTS_KEY = 'shipments-subscription-key';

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

        $this->assertSame(['2', '3', '4', '5', '8', '41', '42'], array_map('strval', array_keys(Chilexpress::getServiceCodes())));
        $this->assertTrue($carrier->canFetchRates());
        $this->assertTrue($carrier->canFetchTrackingStatus());
        $this->assertTrue($carrier->canCreateLabels());
        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertFalse($carrier->isPickupPointService('3'));
        $this->assertSame([Label::FORMAT_JPG, Label::FORMAT_EPL2], $carrier->getAvailableLabelFormats());
        $this->assertNull(Chilexpress::getTrackingUrl('712100833404'));
        $this->assertSame('kg', Chilexpress::getWeightUnit($this->shipment()));
        $this->assertSame('cm', Chilexpress::getDimensionUnit($this->shipment()));
    }

    public function testRatesFindBothCommunesAndPriceThePackage(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/rates-courier.json');

        $response = $carrier->getRates($this->shipment());

        // Both communes are in the Metropolitan Region, whose coverage areas are fetched once
        $requests = $this->transport->requests();
        $this->assertCount(2, $requests);
        $this->assertSame('GET', $requests[0]->getMethod());
        $this->assertSame(self::TEST_HOST . 'georeference/api/v1.0/coverage-areas?RegionCode=RM&type=0', (string)$requests[0]->getUri());
        $this->assertSame(self::COVERAGE_KEY, $requests[0]->getHeaderLine('Ocp-Apim-Subscription-Key'));

        $this->assertSame(self::TEST_HOST . 'rating/api/v1.0/rates/courier', (string)$requests[1]->getUri());
        $this->assertSame(self::RATES_KEY, $requests[1]->getHeaderLine('Ocp-Apim-Subscription-Key'));
        $this->assertSame([
            'originCountyCode' => 'STGO',
            'destinationCountyCode' => 'PROV',
            'package' => ['weight' => '2.00', 'height' => '10', 'width' => '20', 'length' => '30'],
            'productType' => 3,
            'contentType' => 1,
            'declaredWorth' => '25000',
            'deliveryTime' => 0,
        ], json_decode((string)$requests[1]->getBody(), true));

        $rates = $response->getRates();
        $this->assertSame([], $response->getErrors());
        $this->assertSame(['2', '3', '4'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertSame(['9306', '6204', '5530'], array_map(fn(Rate $rate) => $rate->getRate(), $rates));
        $this->assertSame('CLP', $rates[0]->getCurrency());
        $this->assertSame('Chilexpress Prioritario', $rates[0]->getServiceName());
        $this->assertSame('PRIORITARIO', $rates[0]->getResponse()['serviceDescription']);
    }

    public function testEachPackageIsPricedAndOnlyServicesForEveryPackageAreKept(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/rates-courier.json');
        $this->transport->queueFixture('chilexpress/rates-courier-second.json');

        $response = $carrier->getRates($this->shipment([], [$this->package(), $this->package('1', true)]));

        // The origin's code is set, so only the destination is looked up
        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);
        $this->assertSame(3, json_decode((string)$requests[2]->getBody(), true)['productType']);

        $rates = $response->getRates();
        $this->assertSame(['2', '3'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertSame(['17406', '11604'], array_map(fn(Rate $rate) => $rate->getRate(), $rates));
        $this->assertCount(2, $response->getResponse()['packages']);
    }

    public function testDocumentsArePricedAsDocuments(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/rates-courier.json');

        $carrier->getRates($this->shipment([], [$this->package('0.3', true)]));

        $this->assertSame(1, json_decode((string)$this->transport->lastRequest()->getBody(), true)['productType']);
    }

    public function testReturnServicesArentRates(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/rates-courier-return-services.json');
        $this->transport->queueFixture('chilexpress/rates-courier-return-services-large.json');

        $small = $carrier->getRates($this->shipment());
        $large = $carrier->getRates($this->shipment([], [$this->package('18')]));

        // Chilexpress quotes its reverse-logistics services (LDEV, Log Dev, devolución) beside the deliveries they return
        $this->assertSame(['2', '3'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $small->getRates()));
        $this->assertSame(['41'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $large->getRates()));
    }

    public function testRegionsAreReadFromCodesAndNames(): void
    {
        foreach (['CL-RM', 'RM', 'Región Metropolitana de Santiago', '13', 'R13'] as $state) {
            $transport = new FakeTransport();
            $transport->queueFixture('chilexpress/coverage-areas-rm.json');
            $transport->queueFixture('chilexpress/rates-courier.json');

            $carrier = $this->carrier(['originCountyCode' => 'STGO', 'httpHandler' => $transport->handler()]);
            $rates = $carrier->getRates($this->shipment(['stateProvince' => $state]))->getRates();

            $this->assertStringContainsString('RegionCode=RM', (string)$transport->requests()[0]->getUri(), $state);
            $this->assertCount(3, $rates, $state);
        }

        foreach (['CL-AP' => 'R15', 'Arica y Parinacota' => 'R15', 'Ñuble' => 'R16', 'CL-VS' => 'R5', 'Región de Valparaíso' => 'R5', 'R12' => 'R12', 'Aysén' => 'R11'] as $state => $region) {
            $transport = new FakeTransport();
            $transport->queueFixture('chilexpress/coverage-areas-empty.json', 400);

            $carrier = $this->carrier(['originCountyCode' => 'STGO', 'httpHandler' => $transport->handler()]);
            $carrier->getRates($this->shipment(['stateProvince' => $state]));

            $this->assertStringContainsString("RegionCode={$region}&", (string)$transport->requests()[0]->getUri(), $state);
        }
    }

    public function testWithoutARegionEveryRegionIsSearchedUntilTheCommuneIsFound(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/coverage-areas-r15.json');
        $this->transport->queueFixture('chilexpress/rates-courier.json');

        $response = $carrier->getRates($this->shipment(['city' => 'Arica', 'stateProvince' => '']));

        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);
        $this->assertStringContainsString('RegionCode=R15', (string)$requests[1]->getUri());
        $this->assertSame('ARIC', json_decode((string)$requests[2]->getBody(), true)['destinationCountyCode']);
        $this->assertCount(3, $response->getRates());
    }

    public function testCommunesAreMatchedWithoutAccentsAndSantiagoIsItsCentre(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/rates-courier.json');

        $carrier->getRates($this->shipment(['city' => 'Ñuñoa'], [], ['city' => 'Santiago']));

        $body = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame('STGO', $body['originCountyCode']);
        $this->assertSame('NUNO', $body['destinationCountyCode']);
    }

    public function testACommuneItselfIsPreferredOverASector(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/rates-courier.json');

        $carrier->getRates($this->shipment(['city' => 'Pudahuel']));

        $this->assertSame('PUDA', json_decode((string)$this->transport->lastRequest()->getBody(), true)['destinationCountyCode']);
    }

    public function testAnUnknownCommuneIsReportedWithoutPricing(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');

        $response = $carrier->getRates($this->shipment(['city' => 'Gotham']));

        $this->assertCount(1, $this->transport->requests());
        $this->assertSame([], $response->getRates());
        $this->assertSame(['Chilexpress has no coverage area for “Gotham”.'], $response->getErrors());

        $response = $this->carrier(['originCountyCode' => 'STGO'])->getRates($this->shipment(['city' => '']));
        $this->assertSame(['Chilexpress needs the commune as the address’s city to find its coverage area.'], $response->getErrors());
    }

    public function testBusinessRatesUseTheCustomerCardAndItsPrice(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO', 'businessRates' => true]);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/rates-business.json');

        $rates = $carrier->getRates($this->shipment())->getRates();

        $request = $this->transport->lastRequest();
        $this->assertSame(self::TEST_HOST . 'rating/api/v1.0/rates/business', (string)$request->getUri());
        $this->assertSame('18578680', json_decode((string)$request->getBody(), true)['customerCardNumber']);
        $this->assertSame(['8569', '5713'], array_map(fn(Rate $rate) => $rate->getRate(), $rates));

        $this->expectException(InvalidRequestException::class);
        $this->carrier(['businessRates' => true, 'customerCardNumber' => null])->getRates($this->shipment());
    }

    public function testRateErrorsAreReported(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/error-invalid-json.json', 400);

        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame('El JSON de entrada no es válido', $response->getErrors()[0]);
        $this->assertSame('The CustomerCardNumber field is required.', $response->getErrors()[1]);
        $this->assertStringStartsWith('400 ', $response->getErrors()[2]);
    }

    public function testAWrongKeyIsAnAuthenticationFailureAndStaysOutOfTheLog(): void
    {
        $logger = $this->logger();
        $carrier = $this->carrier();

        // A second response is queued, so a repeated lookup is recorded rather than failing on an empty queue
        $this->transport->queueFixture('chilexpress/error-subscription-key.json', 401);
        $this->transport->queueFixture('chilexpress/error-subscription-key.json', 401);

        $response = $carrier->getRates($this->shipment());

        // A failed coverage lookup isn't repeated for the destination
        $this->assertCount(1, $this->transport->requests());
        $this->assertCount(2, $response->getErrors());
        $this->assertSame([], $response->getRates());
        $this->assertStringStartsWith('Access denied due to invalid subscription key.', $response->getErrors()[0]);

        $categories = array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures());
        $this->assertContains(Failure::CATEGORY_AUTHENTICATION, $categories);
        $this->assertSame(Failure::OPERATION_RATES, $response->getFailures()[0]->getOperation());

        $log = implode("\n", $logger->lines);
        $this->assertStringContainsString('[redacted]', $log);

        foreach ([self::COVERAGE_KEY, self::RATES_KEY, self::SHIPMENTS_KEY] as $key) {
            $this->assertStringNotContainsString($key, $log);
            $this->assertStringNotContainsString($key, implode(' ', $response->getErrors()));
        }
    }

    public function testARefusedCoverageKeyIsntSentAgain(): void
    {
        $carrier = $this->carrier();

        for ($i = 0; $i < 4; $i++) {
            $this->transport->queueFixture('chilexpress/error-subscription-key.json', 401);
        }

        $labels = $carrier->getLabels($this->shipment(), $this->rate());

        $this->assertCount(1, $this->transport->requests());
        $this->assertCount(2, $labels->getErrors());
        $this->assertSame(Failure::OPERATION_LABELS, $labels->getFailures()[0]->getOperation());

        // The same key is refused for the next request without sending it, under that request's own operation
        $points = $carrier->getPickupPoints($this->customer());

        $this->assertCount(1, $this->transport->requests());
        $this->assertSame($labels->getErrors(), $points->getErrors());
        $this->assertSame(Failure::OPERATION_PICKUP_POINTS, $points->getFailures()[0]->getOperation());
        $this->assertSame(Failure::OPERATION_LABELS, $labels->getFailures()[0]->getOperation());

        // A new key is tried
        $carrier->setCoverageApiKey('new-coverage-key');
        $carrier->getPickupPoints($this->customer());

        $this->assertCount(2, $this->transport->requests());
    }

    public function testATimeoutIsTriedAgain(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueException(new ConnectException('Connection timed out', new GuzzleRequest('GET', self::TEST_HOST)));
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/offices.json');

        $this->assertNotSame([], $carrier->getPickupPoints($this->customer(['street1' => 'Avenida Providencia']))->getErrors());
        $this->assertSame(['706'], array_map(fn(PickupPoint $point) => $point->getId(), $carrier->getPickupPoints($this->customer(['street1' => 'Avenida Providencia']), ['type' => 'office'])->getPickupPoints()));
        $this->assertCount(3, $this->transport->requests());
    }

    public function testARefusedRatesKeyIsSentOnceForEveryPackage(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');

        for ($i = 0; $i < 3; $i++) {
            $this->transport->queueFixture('chilexpress/error-subscription-key.json', 401);
        }

        $response = $carrier->getRates($this->shipment([], [$this->package(), $this->package(), $this->package()]));

        $this->assertCount(2, $this->transport->requests());
        $this->assertCount(2, $response->getErrors());
        $this->assertSame([], $response->getRates());
    }

    public function testTrackingStopsSendingARefusedKey(): void
    {
        $carrier = $this->carrier();

        for ($i = 0; $i < 3; $i++) {
            $this->transport->queueFixture('chilexpress/error-subscription-key.json', 401);
        }

        $response = $carrier->getTrackingStatus(['712100833404', '712100833405', '712100833406']);

        $this->assertCount(1, $this->transport->requests());
        $this->assertSame([], $response->getTracking());

        // Each number still reports the refusal, with its own reference
        $references = array_unique(array_map(fn(Failure $failure) => $failure->getReference(), $response->getFailures()));
        $this->assertSame(['712100833404', '712100833405', '712100833406'], array_values($references));
        $this->assertSame([Failure::OPERATION_TRACKING], array_values(array_unique(array_map(fn(Failure $failure) => $failure->getOperation(), $response->getFailures()))));
    }

    public function testAddressesOutsideChileAreRefusedWithoutARequest(): void
    {
        // Responses are queued, so any request is recorded
        for ($i = 0; $i < 20; $i++) {
            $this->transport->queueJson(['coverageAreas' => [], 'statusCode' => -1, 'statusDescription' => 'No se encontró información', 'errors' => null], 400);
        }

        $argentina = ['street1' => 'Avenida Corrientes 1234', 'city' => 'Buenos Aires', 'stateProvince' => 'Buenos Aires', 'countryCode' => 'AR'];
        $message = 'Chilexpress only ships within Chile.';

        $rates = $this->carrier(['originCountyCode' => 'STGO'])->getRates($this->shipment($argentina));
        $this->assertSame([$message], $rates->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $rates->getFailures()[0]->getCategory());
        $this->assertSame(Failure::OPERATION_RATES, $rates->getFailures()[0]->getOperation());

        $rates = $this->carrier()->getRates($this->shipment([], [], $argentina));
        $this->assertSame([$message], $rates->getErrors());

        $labels = $this->carrier()->getLabels($this->shipment($argentina), $this->rate());
        $this->assertSame([$message], $labels->getErrors());
        $this->assertSame(Failure::OPERATION_LABELS, $labels->getFailures()[0]->getOperation());

        $labels = $this->carrier(['originCountyCode' => 'STGO'])->getLabels($this->shipment([], [], $argentina), $this->rate());
        $this->assertSame([$message], $labels->getErrors());

        $points = $this->carrier()->getPickupPoints(new Address($argentina));
        $this->assertSame([$message], $points->getErrors());
        $this->assertSame(Failure::OPERATION_PICKUP_POINTS, $points->getFailures()[0]->getOperation());

        $this->assertCount(0, $this->transport->requests());
    }

    public function testShipmentKeyStaysOutOfTheLog(): void
    {
        $logger = $this->logger();
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/tracking.json');

        $carrier->getTrackingStatus(['712100833404']);

        $log = implode("\n", $logger->lines);
        $this->assertStringContainsString('transport-orders/api/v1.0/tracking', $log);
        $this->assertStringNotContainsString(self::SHIPMENTS_KEY, $log);
    }

    public function testProductionUsesTheLiveHost(): void
    {
        $carrier = $this->carrier(['isProduction' => true, 'originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/rates-courier.json');

        $carrier->getRates($this->shipment());

        $this->assertSame('https://services.wschilexpress.com/rating/api/v1.0/rates/courier', (string)$this->transport->lastRequest()->getUri());
    }

    public function testTrackingSendsTheReferenceAndCompanyRut(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/tracking.json');
        $this->transport->queueFixture('chilexpress/tracking-in-transit.json');
        $this->transport->queueFixture('chilexpress/tracking-not-found.json', 400);

        $response = $carrier->getTrackingStatus(['712100833404', '7121 0083 3415', '712100833999'], [
            'reference' => 'ORDER-1001',
            'references' => ['712100833999' => 'ORDER-9999'],
        ]);

        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);
        $this->assertSame(self::TEST_HOST . 'transport-orders/api/v1.0/tracking', (string)$requests[0]->getUri());
        $this->assertSame(self::SHIPMENTS_KEY, $requests[0]->getHeaderLine('Ocp-Apim-Subscription-Key'));
        $this->assertSame('{"reference":"ORDER-1001","transportOrderNumber":712100833404,"rut":96756430,"showTrackingEvents":1}', (string)$requests[0]->getBody());
        $this->assertSame(712100833415, json_decode((string)$requests[1]->getBody(), true)['transportOrderNumber']);
        $this->assertSame('ORDER-9999', json_decode((string)$requests[2]->getBody(), true)['reference']);

        $this->assertSame([], $response->getErrors());
        $tracking = $response->getTracking();
        $this->assertCount(3, $tracking);
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
        $this->assertSame('PIEZA ENTREGADA A DESTINATARIO', $tracking[0]->getStatusDetail());
        $this->assertSame('CAMILA ROJAS', $tracking[0]->getSignedBy());
        $this->assertSame('2.00', $tracking[0]->getWeight());
        $this->assertSame('kg', $tracking[0]->getWeightUnit());

        $this->assertSame('712100833415', $tracking[1]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking[1]->getStatus());
        $this->assertNull($tracking[1]->getSignedBy());

        $this->assertSame('712100833999', $tracking[2]->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[2]->getStatus());
    }

    public function testTrackingEventsAreNewestFirstInChileanTime(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/tracking.json');

        $tracking = $carrier->getTrackingStatus(['712100833404'])->getTracking()[0];

        // Without a reference, the tracking number is sent as one
        $this->assertSame('712100833404', json_decode((string)$this->transport->lastRequest()->getBody(), true)['reference']);

        $details = $tracking->getDetails();
        $this->assertCount(4, $details);
        $this->assertSame(['PIEZA ENTREGADA A DESTINATARIO', 'PIEZA EN RUTA', 'PIEZA EN TRANSITO AL DESTINO', 'RECEPCIONADO'], array_map(fn($detail) => $detail->getDescription(), $details));
        $this->assertSame([Tracking::STATUS_DELIVERED, Tracking::STATUS_OUT_FOR_DELIVERY, Tracking::STATUS_IN_TRANSIT, Tracking::STATUS_IN_TRANSIT], array_map(fn($detail) => $detail->getStatus(), $details));
        $this->assertSame('2026-12-14 16:06 -03:00', $details[0]->getDate()->format('Y-m-d H:i P'));
        $this->assertSame('ENTREGADO', $details[0]->getStatusDetail());
        $this->assertSame('SANTIAGO CENTRO', $details[3]->getLocation());
    }

    public function testANewOrderWithoutEventsIsPreTransit(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/tracking-created.json');

        $tracking = $carrier->getTrackingStatus(['712678946641'])->getTracking()[0];

        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $tracking->getStatus());
        $this->assertSame('EN PRE-RECEPCION', $tracking->getStatusDetail());
        $this->assertSame([], $tracking->getDetails());
    }

    /**
     * Every event in Chilexpress's list of tracking events.
     */
    public function testEventDescriptionsAreMappedToStatuses(): void
    {
        $descriptions = [
            'RETIRO DESDE PDT' => Tracking::STATUS_IN_TRANSIT,
            'RECEPCIONADA' => Tracking::STATUS_IN_TRANSIT,
            'RECEPCION TRANSFERENCIA PIEZA' => Tracking::STATUS_IN_TRANSIT,
            'TRANSFERENCIA LOCAL (OT)' => Tracking::STATUS_IN_TRANSIT,
            'TRANSFERENCIA LOCAL (OTBCS)' => Tracking::STATUS_IN_TRANSIT,
            'DEVOLUCION CLIENTE' => Tracking::STATUS_RETURN_TO_SENDER,
            'PIEZA EN RUTA AL DESTINATARIO' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'PIEZA EN RUTA AL REMITENTE' => Tracking::STATUS_RETURN_TO_SENDER,
            'PIEZA ENTREGADA A DESTINATARIO' => Tracking::STATUS_DELIVERED,
            'PIEZA ENTREGADA A REMITENTE' => Tracking::STATUS_RETURN_TO_SENDER,
            'PZA. EN RETENCION' => Tracking::STATUS_IN_TRANSIT,
            'PIEZA EN RETENCIÓN' => Tracking::STATUS_IN_TRANSIT,
            'PIEZA EN SOBRANCIA' => Tracking::STATUS_FAILURE,
            'DISPONIBLE EN OFICINA PARA RETIRO' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            'INCIDENCIA' => Tracking::STATUS_IN_TRANSIT,
        ];

        foreach ($descriptions as $description => $status) {
            $this->transport->queueJson(['data' => ['trackingEvents' => [['eventDate' => '2026-12-14', 'description' => $description]]], 'statusCode' => 0]);

            $this->assertSame($status, $this->carrier()->getTrackingStatus(['712100833404'])->getTracking()[0]->getStatus(), $description);
        }
    }

    public function testTrackingErrorsAreReportedForTheirNumber(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/error-subscription-key.json', 401);

        $response = $carrier->getTrackingStatus(['712100833404']);

        $this->assertSame([], $response->getTracking());
        $this->assertSame('712100833404', $response->getFailures()[0]->getReference());
        $this->assertContains(Failure::CATEGORY_AUTHENTICATION, array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures()));

        // A RUT written with dots and its check digit is sent as its number
        $this->transport->queueFixture('chilexpress/tracking.json');
        $this->carrier(['rut' => '96.756.430-3'])->getTrackingStatus(['712100833404']);
        $this->assertSame(96756430, json_decode((string)$this->transport->lastRequest()->getBody(), true)['rut']);

        $this->expectException(InvalidRequestException::class);
        $this->carrier(['rut' => null])->getTrackingStatus(['712100833404']);
    }

    public function testLabelCreatesATransportOrderForEachPackage(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/transport-order.json');

        $response = $carrier->getLabels($this->shipment([], [$this->package(), $this->package('1')]), $this->rate(), [
            'reference' => 'ORDER-1001',
            'receivableAmountInDelivery' => 15000,
        ]);

        $requests = $this->transport->requests();
        $this->assertCount(2, $requests);
        $this->assertSame(self::TEST_HOST . 'transport-orders/api/v1.0/transport-orders', (string)$requests[1]->getUri());
        $this->assertSame(self::SHIPMENTS_KEY, $requests[1]->getHeaderLine('Ocp-Apim-Subscription-Key'));

        $body = json_decode((string)$requests[1]->getBody(), true);
        $this->assertSame(['customerCardNumber' => '18578680', 'countyOfOriginCoverageCode' => 'STGO', 'labelType' => 2], $body['header']);

        $detail = $body['details'][0];
        $this->assertSame([
            [
                'countyCoverageCode' => 'PROV',
                'streetName' => 'Avenida Providencia',
                'streetNumber' => '1245',
                'supplement' => 'Depto 301',
                'addressType' => 'DEST',
                'deliveryOnCommercialOffice' => false,
            ],
            [
                'countyCoverageCode' => 'STGO',
                'streetName' => 'Huérfanos',
                'streetNumber' => '1160',
                'supplement' => 'Oficina 5',
                'addressType' => 'DEV',
                'deliveryOnCommercialOffice' => false,
            ],
        ], $detail['addresses']);
        $this->assertSame([
            ['name' => 'Tienda Ejemplo', 'phoneNumber' => '+56222223333', 'mail' => 'tienda@example.cl', 'contactType' => 'R'],
            ['name' => 'Camila Rojas', 'phoneNumber' => '+56912345678', 'mail' => 'camila@example.cl', 'contactType' => 'D'],
        ], $detail['contacts']);
        $this->assertSame([
            'weight' => '2.00',
            'height' => '10',
            'width' => '20',
            'length' => '30',
            'serviceDeliveryCode' => '3',
            'productCode' => '3',
            'deliveryReference' => 'ORDER-1001',
            'groupReference' => 'ORDER-1001',
            'declaredValue' => '25000',
            'declaredContent' => '5',
            'receivableAmountInDelivery' => 15000,
        ], $detail['packages'][0]);
        $this->assertSame('1.00', $detail['packages'][1]['weight']);

        $this->assertSame([], $response->getErrors());
        $labels = $response->getLabels();
        $this->assertCount(2, $labels);
        $this->assertSame(['712100833404', '712100833415'], array_map(fn(Label $label) => $label->getTrackingNumber(), $labels));
        $this->assertSame('712100833404', $labels[0]->getLabelId());
        $this->assertSame('image/jpeg', $labels[0]->getLabelMime());
        $this->assertStringStartsWith("\xFF\xD8", base64_decode($labels[0]->getLabelData()));
        $this->assertSame('61003033117121008334040', $labels[0]->getResponse()['barcode']);
    }

    public function testOnePackageHasNoGroupAndAReferenceFromThePackage(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/transport-order.json');

        $package = $this->package();
        $package->setReference('PKG-77');
        $carrier->getLabels($this->shipment([], [$package]), $this->rate(), [
            'package' => ['declaredContent' => '7'],
            'header' => ['marketplaceRut' => '96756430'],
        ]);

        $body = json_decode((string)$this->transport->lastRequest()->getBody(), true);
        $this->assertSame('96756430', $body['header']['marketplaceRut']);
        $this->assertSame(2, $body['header']['labelType']);
        $this->assertSame('PKG-77', $body['details'][0]['packages'][0]['deliveryReference']);
        $this->assertSame('', $body['details'][0]['packages'][0]['groupReference']);
        $this->assertSame('7', $body['details'][0]['packages'][0]['declaredContent']);
        $this->assertSame('3', $body['details'][0]['packages'][0]['serviceDeliveryCode']);
    }

    public function testEplLabelsAreRequestedAsTheFormat(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/transport-order-epl.json');

        $response = $carrier->getLabels($this->shipment(), $this->rate(), ['format' => 'epl', 'reference' => 'ORDER-1002']);

        $this->assertSame(1, json_decode((string)$this->transport->lastRequest()->getBody(), true)['header']['labelType']);
        $label = $response->getLabels()[0];
        $this->assertSame('text/plain', $label->getLabelMime());

        // Chilexpress wraps each command in XML, which a printer can't read
        $epl = base64_decode($label->getLabelData());
        $this->assertStringStartsWith("\nN\nq800\nQ400,24+0\n", $epl);
        $this->assertStringContainsString("\nA040,60,0,x,1,1,N,\"Shippy Test\"\n", $epl);
        $this->assertStringEndsWith("\nFE\nP1\n", $epl);
        $this->assertStringNotContainsString('<', $epl);
    }

    public function testEplLabelsKeepCharactersChilexpressDoesntEscape(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueJson(['data' => ['detail' => [[
            'transportOrderNumber' => 712100833426,
            'label' => ['labelData' => '<CXP_DATA><DATOS_OT><ETIQUETA_EPL>&lt;CXP_ETIQUETA&gt;&lt;LINEA_DEF_1 /&gt;&lt;LINEA_DEF_2&gt;N&lt;/LINEA_DEF_2&gt;&lt;LINEA_DAT_1&gt;A040,97,0,f,1,1,N,"REF:Ñ&amp;&lt;1&gt;"&lt;/LINEA_DAT_1&gt;&lt;LINEA_DAT_2&gt;P1&lt;/LINEA_DAT_2&gt;&lt;LINEA_DAT_3 /&gt;&lt;/CXP_ETIQUETA&gt;</ETIQUETA_EPL></DATOS_OT></CXP_DATA>'],
            'statusCode' => 0,
        ]]], 'statusCode' => 0]);

        $label = $carrier->getLabels($this->shipment(), $this->rate(), ['format' => 'epl'])->getLabels()[0];

        $this->assertSame("\nN\nA040,97,0,f,1,1,N,\"REF:Ñ&<1>\"\nP1\n", base64_decode($label->getLabelData()));
    }

    public function testEplLabelsSentAsPlainCommandsAreKept(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueJson(['data' => ['detail' => [['transportOrderNumber' => 712100833426, 'label' => ['labelData' => "N\nq812\nP1\n"], 'statusCode' => 0]]], 'statusCode' => 0]);

        $label = $carrier->getLabels($this->shipment(), $this->rate(), ['format' => 'epl'])->getLabels()[0];

        $this->assertSame("N\nq812\nP1", base64_decode($label->getLabelData()));
    }

    public function testOfficeDeliveryGoesToTheChosenOfficeInItsCommune(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-r12.json');
        $this->transport->queueFixture('chilexpress/transport-order-office.json');

        $pickupPoint = new PickupPoint([
            'id' => '653',
            'address' => ['street1' => 'AVENIDA ESPANA 1375', 'city' => 'PUNTA ARENAS', 'stateProvince' => 'R12', 'countryCode' => 'CL'],
        ]);

        $response = $carrier->getLabels($this->shipment(), $this->rate(), ['pickupPoint' => $pickupPoint, 'reference' => 'ORDER-1003', 'observation' => 'Llamar antes']);

        $this->assertStringContainsString('RegionCode=R12', (string)$this->transport->requests()[0]->getUri());

        $destination = json_decode((string)$this->transport->lastRequest()->getBody(), true)['details'][0]['addresses'][0];
        $this->assertSame([
            'countyCoverageCode' => 'PARE',
            'streetName' => 'AVENIDA ESPANA',
            'streetNumber' => '1375',
            'addressType' => 'DEST',
            'deliveryOnCommercialOffice' => true,
            'commercialOfficeId' => 653,
            'observation' => 'Llamar antes',
        ], $destination);
        $this->assertSame('712100833437', $response->getLabels()[0]->getTrackingNumber());
    }

    public function testAnOfficeWithoutAStreetHasTheCustomersStreet(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-r12.json');
        $this->transport->queueFixture('chilexpress/transport-order-office.json');

        $carrier->getLabels($this->shipment(), $this->rate(), ['pickupPoint' => ['id' => '653', 'address' => ['city' => 'Punta Arenas', 'stateProvince' => 'MA']]]);

        $destination = json_decode((string)$this->transport->lastRequest()->getBody(), true)['details'][0]['addresses'][0];
        $this->assertSame('PARE', $destination['countyCoverageCode']);
        $this->assertSame('Avenida Providencia', $destination['streetName']);
        $this->assertSame('1245', $destination['streetNumber']);
        $this->assertSame(653, $destination['commercialOfficeId']);
    }

    public function testAnOfficeGivenByIdUsesTheCustomersCommune(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/transport-order-office.json');

        $carrier->getLabels($this->shipment(), $this->rate(), ['pickupPoint' => '706']);

        $destination = json_decode((string)$this->transport->lastRequest()->getBody(), true)['details'][0]['addresses'][0];
        $this->assertSame('PROV', $destination['countyCoverageCode']);
        $this->assertSame(706, $destination['commercialOfficeId']);
        $this->assertTrue($destination['deliveryOnCommercialOffice']);
    }

    public function testStreetNamesWithApartmentWordsKeepTheirNumber(): void
    {
        $cases = [
            'Camino La Torre 1450' => ['Camino La Torre', '1450', null],
            'Pasaje Casa Blanca 220' => ['Pasaje Casa Blanca', '220', null],
            'Avenida El Local 99' => ['Avenida El Local', '99', null],
            'Camino La Torre 1450 Depto 12' => ['Camino La Torre', '1450', 'Depto 12'],
            'Avenida Providencia 1245 Depto 301' => ['Avenida Providencia', '1245', 'Depto 301'],
            'Avenida Providencia 1245, Depto 301' => ['Avenida Providencia', '1245', 'Depto 301'],
            'Huérfanos N° 1160 Oficina 5' => ['Huérfanos', '1160', 'Oficina 5'],
        ];

        foreach ($cases as $street => [$name, $number, $supplement]) {
            $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
            $this->transport->queueFixture('chilexpress/transport-order.json');

            $carrier = $this->carrier(['originCountyCode' => 'STGO']);
            $carrier->getLabels($this->shipment(['street1' => $street]), $this->rate(), ['reference' => 'X']);

            $destination = json_decode((string)$this->transport->lastRequest()->getBody(), true)['details'][0]['addresses'][0];
            $this->assertSame($name, $destination['streetName'], $street);
            $this->assertSame($number, $destination['streetNumber'] ?? null, $street);
            $this->assertSame($supplement, $destination['supplement'] ?? null, $street);
        }
    }

    public function testLabelErrorsAreReported(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/error-invalid-json.json', 400);

        $response = $carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['El JSON de entrada no es válido', 'The CustomerCardNumber field is required.'], array_slice($response->getErrors(), 0, 2));
        $this->assertSame(Failure::OPERATION_LABELS, $response->getFailures()[0]->getOperation());
    }

    public function testAnOrderWithoutALabelKeepsItsNumber(): void
    {
        $carrier = $this->carrier(['originCountyCode' => 'STGO']);
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');

        $data = json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/chilexpress/transport-order.json'), true);
        $data['data']['detail'] = [$data['data']['detail'][0]];
        $data['data']['detail'][0]['label']['labelData'] = '';
        $this->transport->queueJson($data);

        $response = $carrier->getLabels($this->shipment(), $this->rate());

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['Chilexpress created transport order 712100833404 without a label.'], $response->getErrors());
        $this->assertSame('712100833404', $response->getFailures()[0]->getReference());
    }

    public function testLabelsNeedTheCustomerCard(): void
    {
        $this->expectException(InvalidRequestException::class);

        $this->carrier(['customerCardNumber' => null])->getLabels($this->shipment(), $this->rate());
    }

    public function testPickupPointsNearAPlacedAddressAreNearestFirst(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/georeference.json');
        $this->transport->queueFixture('chilexpress/nearby-offices.json');

        $response = $carrier->getPickupPoints($this->customer(), ['radius' => 5]);

        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);
        $this->assertSame(self::TEST_HOST . 'georeference/api/v1.0/addresses/georeference', (string)$requests[1]->getUri());
        $this->assertSame(['countyName' => 'PROVIDENCIA', 'streetName' => 'Avenida Providencia', 'number' => '1245'], json_decode((string)$requests[1]->getBody(), true));
        $this->assertSame(self::TEST_HOST . 'georeference/api/v1.0/nearby-offices/53988441?radius=5', (string)$requests[2]->getUri());
        $this->assertSame(self::COVERAGE_KEY, $requests[2]->getHeaderLine('Ocp-Apim-Subscription-Key'));

        $this->assertSame([], $response->getErrors());
        $points = $response->getPickupPoints();
        $this->assertCount(2, $points);

        $office = $points[0];
        $this->assertSame('706', $office->getId());
        $this->assertSame('PROVIDENCIA MANUEL MONTT', $office->getName());
        $this->assertSame(PickupPoint::TYPE_POST_OFFICE, $office->getType());
        $this->assertSame('AVENIDA MANUEL MONTT 427', $office->getAddress()->getStreet1());
        $this->assertSame('PROVIDENCIA', $office->getAddress()->getCity());
        $this->assertSame('RM', $office->getAddress()->getStateProvince());
        $this->assertSame('CL', $office->getAddress()->getCountryCode());
        $this->assertSame(566, $office->getDistance());
        $this->assertEqualsWithDelta(-33.43001, $office->getLatitude(), 0.00001);

        // Morning and afternoon openings, and Saturday morning
        $this->assertSame(['day' => 1, 'open' => '09:00', 'close' => '13:30'], $office->getOpeningHours()[0]);
        $this->assertSame(['day' => 1, 'open' => '14:30', 'close' => '18:30'], $office->getOpeningHours()[1]);
        $openingHours = $office->getOpeningHours();
        $this->assertSame(['day' => 6, 'open' => '10:00', 'close' => '13:00'], end($openingHours));
        $this->assertCount(11, $openingHours);

        $shop = $points[1];
        $this->assertSame(PickupPoint::TYPE_SHOP, $shop->getType());
        $this->assertSame([['day' => 1, 'open' => '10:00', 'close' => '20:00']], array_slice($shop->getOpeningHours(), 0, 1));
        $this->assertSame('', $shop->getAddress()->getPhone());
        $this->assertSame('61 2233308', $office->getAddress()->getPhone());
    }

    public function testPickupPointsWithoutAStreetNumberAreTheCommunesOffices(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/offices.json');

        $response = $carrier->getPickupPoints(new Address(['city' => 'Providencia', 'stateProvince' => 'RM', 'countryCode' => 'CL']), ['type' => 'office', 'limit' => 5]);

        $requests = $this->transport->requests();
        $this->assertCount(2, $requests);
        $this->assertSame(self::TEST_HOST . 'georeference/api/v1.0/offices?Type=1&RegionCode=RM&CountyName=PROVIDENCIA', (string)$requests[1]->getUri());

        $points = $response->getPickupPoints();
        $this->assertSame(['706'], array_map(fn(PickupPoint $point) => $point->getId(), $points));
        $this->assertNull($points[0]->getDistance());
    }

    public function testAnAddressChilexpressCantPlaceListsTheCommunesOffices(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueJson(['data' => null, 'statusCode' => -1, 'statusDescription' => 'No se encontró información', 'errors' => null], 400);
        $this->transport->queueFixture('chilexpress/offices.json');

        $response = $carrier->getPickupPoints($this->customer(), ['limit' => 1]);

        $requests = $this->transport->requests();
        $this->assertCount(3, $requests);
        $this->assertStringContainsString('georeference/api/v1.0/offices?Type=0&', (string)$requests[2]->getUri());
        $this->assertSame([], $response->getErrors());
        $this->assertSame(['1402'], array_map(fn(PickupPoint $point) => $point->getId(), $response->getPickupPoints()));
    }

    public function testNoNearbyOfficesListsTheCommunesOffices(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/georeference.json');
        $this->transport->queueJson(['nearbyOffice' => [], 'statusCode' => -1, 'statusDescription' => 'No se encontró información', 'errors' => null], 400);
        $this->transport->queueFixture('chilexpress/offices.json');

        $response = $carrier->getPickupPoints($this->customer(), ['limit' => 1]);

        $requests = $this->transport->requests();
        $this->assertCount(4, $requests);
        $this->assertStringContainsString('georeference/api/v1.0/offices?Type=0&', (string)$requests[3]->getUri());
        $this->assertSame([], $response->getErrors());
        $this->assertSame(['1402'], array_map(fn(PickupPoint $point) => $point->getId(), $response->getPickupPoints()));
    }

    public function testOfficesInAnotherRegionAreReplacedByTheCommunesOffices(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/georeference.json');
        $this->transport->queueFixture('chilexpress/nearby-offices-wrong-region.json');
        $this->transport->queueFixture('chilexpress/offices.json');

        $response = $carrier->getPickupPoints($this->customer(), ['limit' => 1]);

        $this->assertCount(4, $this->transport->requests());
        $this->assertSame([], $response->getErrors());
        $this->assertSame(['1402'], array_map(fn(PickupPoint $point) => $point->getId(), $response->getPickupPoints()));
    }

    public function testACommuneWithoutOfficesIsAnEmptyList(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueJson(['offices' => [], 'statusCode' => -1, 'statusDescription' => 'No existe una oficina asociada a esta comuna', 'errors' => null], 400);

        $response = $carrier->getPickupPoints(new Address(['city' => 'Pudahuel', 'stateProvince' => 'RM', 'countryCode' => 'CL']), ['type' => 'shop']);

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame([], $response->getErrors());
    }


    // Private Methods
    // =========================================================================

    private function carrier(array $config = []): Chilexpress
    {
        return new Chilexpress(array_merge([
            'coverageApiKey' => self::COVERAGE_KEY,
            'ratesApiKey' => self::RATES_KEY,
            'shipmentsApiKey' => self::SHIPMENTS_KEY,
            'customerCardNumber' => '18578680',
            'rut' => '96756430',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function rate(string $serviceCode = '3'): Rate
    {
        return new Rate(['carrier' => $this->carrier(), 'serviceCode' => $serviceCode]);
    }

    private function customer(array $config = []): Address
    {
        return new Address(array_merge([
            'firstName' => 'Camila',
            'lastName' => 'Rojas',
            'street1' => 'Avenida Providencia 1245, Depto 301',
            'city' => 'Providencia',
            'stateProvince' => 'Región Metropolitana',
            'countryCode' => 'CL',
            'phone' => '+56 9 1234 5678',
            'email' => 'camila@example.cl',
        ], $config));
    }

    private function package(string $weight = '2', bool $isDocument = false): Package
    {
        return new Package([
            'length' => '30',
            'width' => '20',
            'height' => '10',
            'weight' => $weight,
            'price' => '25000',
            'dimensionUnit' => 'cm',
            'weightUnit' => 'kg',
            'isDocument' => $isDocument,
        ]);
    }

    public function testValuesInAnotherCurrencyArentSentAsPesos(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('chilexpress/coverage-areas-rm.json');
        $this->transport->queueFixture('chilexpress/rates-courier.json');

        $carrier->getRates($this->shipment()->setCurrency('USD'));

        $this->assertSame('0', json_decode((string)$this->transport->lastRequest()->getBody(), true)['declaredWorth']);
    }

    private function shipment(array $to = [], array $packages = [], array $from = []): Shipment
    {
        return new Shipment([
            'from' => new Address(array_merge([
                'companyName' => 'Tienda Ejemplo',
                'street1' => 'Huérfanos 1160 Oficina 5',
                'city' => 'Santiago',
                'stateProvince' => 'CL-RM',
                'countryCode' => 'CL',
                'phone' => '+56 2 2222 3333',
                'email' => 'tienda@example.cl',
            ], $from)),
            'to' => $this->customer($to),
            'packages' => $packages ?: [$this->package()],
        ]);
    }

    private function logger(): AbstractLogger
    {
        $logger = new class () extends AbstractLogger {
            public array $lines = [];

            public function log($level, $message, array $context = []): void
            {
                $this->lines[] = (string)$message;
            }
        };

        Shippy::setLogger($logger);

        return $logger;
    }
}
