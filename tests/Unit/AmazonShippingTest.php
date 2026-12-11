<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\AmazonShipping;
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
 * Amazon Shipping fixtures are written in the shapes of Amazon's Shipping API v2 model and tutorials, with
 * illustrative values. `AmazonShippingSpecTest` checks them against the model.
 */
class AmazonShippingTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRequestsUseALoginWithAmazonTokenAndTheShippingBusiness(): void
    {
        $carrier = $this->carrier(['refreshToken' => 'Atzr|token-flow'], false);

        $this->transport->queueFixture('amazon-shipping/token.json');
        $this->transport->queueFixture('amazon-shipping/rates-us.json');
        $this->transport->queueFixture('amazon-shipping/rates-us.json');

        $carrier->getRates($this->shipment('US'));
        $carrier->getRates($this->shipment('US'));

        $requests = $this->transport->requests();

        // The token is requested once and reused
        $this->assertCount(3, $requests);
        $this->assertSame('https://api.amazon.com/auth/o2/token', (string)$requests[0]->getUri());
        parse_str((string)$requests[0]->getBody(), $form);
        $this->assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'Atzr|token-flow', 'client_id' => 'amzn1.application-oa2-client.test', 'client_secret' => 'test-secret'], $form);

        foreach ([$requests[1], $requests[2]] as $request) {
            $this->assertSame('https://sandbox.sellingpartnerapi-na.amazon.com/shipping/v2/shipments/rates', (string)$request->getUri());
            $this->assertSame('Atza|test-access-token', $request->getHeaderLine('x-amz-access-token'));
            $this->assertSame('AmazonShipping_US', $request->getHeaderLine('x-amzn-shipping-business-id'));
        }
    }

    public function testTheShippingBusinessChoosesTheRegion(): void
    {
        $this->assertSame('https://sandbox.sellingpartnerapi-na.amazon.com/', $this->carrier()->getApiUrl());
        $this->assertSame('https://sandbox.sellingpartnerapi-eu.amazon.com/', $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK])->getApiUrl());
        $this->assertSame('https://sandbox.sellingpartnerapi-eu.amazon.com/', $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_IT])->getApiUrl());
        $this->assertSame('https://sellingpartnerapi-na.amazon.com/', $this->carrier(['isProduction' => true])->getApiUrl());
        $this->assertSame('https://sellingpartnerapi-eu.amazon.com/', $this->carrier(['isProduction' => true, 'shippingBusinessId' => AmazonShipping::BUSINESS_ES])->getApiUrl());
    }

    public function testCredentialsAndShippingBusinessAreRequired(): void
    {
        $this->expectException(InvalidRequestException::class);

        $this->carrier(['shippingBusinessId' => null])->getRates($this->shipment('US'));
    }

    public function testRateRequestsDescribeTheShipmentInTheOriginsUnits(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('amazon-shipping/rates-us.json');

        $carrier->getRates($this->shipment('US'));
        $payload = $this->payload();

        $this->assertSame(['channelType' => 'EXTERNAL'], $payload['channelDetails']);
        $this->assertSame('Shippy Test', $payload['shipFrom']['name']);
        $this->assertSame('WA', $payload['shipFrom']['stateOrRegion']);
        $this->assertSame('350 5th Avenue', $payload['shipTo']['addressLine1']);
        $this->assertArrayNotHasKey('addressLine2', $payload['shipTo']);

        $package = $payload['packages'][0];
        $this->assertSame('INCH', $package['dimensions']['unit']);
        $this->assertSame(['unit' => 'POUND', 'value' => 2.2], $package['weight']);
        $this->assertEquals(['unit' => 'USD', 'value' => 25], $package['insuredValue']);
        $this->assertSame('package-1', $package['packageClientReferenceId']);
        $this->assertEquals([['quantity' => 1, 'description' => 'Cotton T-shirts', 'itemValue' => ['unit' => 'USD', 'value' => 25], 'weight' => ['unit' => 'POUND', 'value' => 2.2]]], $package['items']);

        // Outside the US, metric units and the shipping business's currency when the shipment has none
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/rates-uk.json');

        $carrier->getRates($this->shipment('GB', currency: null));
        $package = $this->payload()['packages'][0];

        $this->assertSame('CENTIMETER', $package['dimensions']['unit']);
        $this->assertEquals(['unit' => 'KILOGRAM', 'value' => 1], $package['weight']);
        $this->assertSame('GBP', $package['insuredValue']['unit']);

        // Amazon requires a state or region, and UK addresses often have none
        $this->assertSame('', $this->payload()['shipFrom']['stateOrRegion']);
    }

    public function testRatesAreReadFromThePayload(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/rates-uk.json');

        $response = $carrier->getRates($this->shipment('GB'));
        $rates = $response->getRates();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(2, $rates);
        $this->assertSame('SWA-UK-PREM', $rates[0]->getServiceCode());
        $this->assertSame('Amazon Shipping One Day', $rates[0]->getServiceName());
        $this->assertSame('5.20', $rates[0]->getRate());
        $this->assertSame('GBP', $rates[0]->getCurrency());
        $this->assertSame('2026-12-15T21:00:00+00:00', $rates[0]->getDeliveryDate()->format('c'));

        // Each rate keeps Amazon's offer, with the request token it was made under
        $this->assertSame('AMZN_UK', $rates[0]->getResponse()['carrierId']);
        $this->assertSame('amzn1.rate.0000000000000101', $rates[0]->getResponse()['packages'][0]['rateId']);
        $this->assertSame('amzn1.rq.123456789012345.200', $rates[0]->getResponse()['packages'][0]['requestToken']);
    }

    public function testShipmentsWithSeveralPackagesAreRatedOnePackageAtATime(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/rates-uk.json');
        $this->transport->queueFixture('amazon-shipping/rates-uk-second-package.json');

        $rates = $carrier->getRates($this->shipment('GB', packages: 2))->getRates();

        $this->assertCount(2, $this->requests());
        $this->assertSame('package-2', $this->payload()['packages'][0]['packageClientReferenceId']);

        // Only the service offered for both packages is rated, at the sum of their charges, arriving with the later one
        $this->assertCount(1, $rates);
        $this->assertSame('SWA-UK-PREM', $rates[0]->getServiceCode());
        $this->assertSame('11.55', $rates[0]->getRate());
        $this->assertSame('2026-12-15T22:00:00+00:00', $rates[0]->getDeliveryDate()->format('c'));
        $this->assertCount(2, $rates[0]->getResponse()['packages']);
    }

    public function testAFailedPackageStopsRatingAndIsReported(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/rates-invalid-request.json', 400);

        $response = $carrier->getRates($this->shipment('GB', packages: 2));

        $this->assertCount(1, $this->requests());
        $this->assertSame([], $response->getRates());
        $this->assertContains('InvalidRequest: Request is missing or has invalid parameters: ShipTo postal code is invalid', $response->getErrors());

        $failure = $this->failureWithCode($response->getFailures(), 'InvalidRequest');
        $this->assertSame(Failure::CATEGORY_CARRIER, $failure->getCategory());
        $this->assertSame(Failure::OPERATION_RATES, $failure->getOperation());
        $this->assertSame('AmazonShipping', $failure->getCarrier());
    }

    public function testTokenErrorsAreAuthenticationFailures(): void
    {
        $carrier = $this->carrier(['refreshToken' => 'Atzr|invalid-grant'], false);
        $this->transport->queueFixture('amazon-shipping/token-invalid-grant.json', 400);

        $response = $carrier->getRates($this->shipment('US'));

        // Only the token was requested
        $this->assertCount(1, $this->transport->requests());
        $this->assertSame([], $this->requests());
        $failure = $this->failureWithCode($response->getFailures(), 'invalid_grant');
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $failure->getCategory());
        $this->assertSame('invalid_grant: The request has an invalid grant parameter : refresh_token', $failure->getMessage());
    }

    public function testLabelsRateAgainAndBuyTheChosenService(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/rates-uk.json');
        $this->transport->queueFixture('amazon-shipping/purchase-shipment.json');

        // A stale offer from an earlier rate request isn't reused
        $rate = $this->rate($carrier, 'SWA-UK-PREM', ['packages' => [['rateId' => 'expired-rate', 'requestToken' => 'expired-token']]]);
        $response = $carrier->getLabels($this->shipment('GB'), $rate);

        $requests = $this->requests();
        $this->assertCount(2, $requests);
        $this->assertStringEndsWith('/shipping/v2/shipments/rates', $requests[0]->getUri()->getPath());
        $this->assertSame('https://sandbox.sellingpartnerapi-eu.amazon.com/shipping/v2/shipments', (string)$requests[1]->getUri());

        $this->assertSame([
            'requestToken' => 'amzn1.rq.123456789012345.200',
            'rateId' => 'amzn1.rate.0000000000000101',
            'requestedDocumentSpecification' => [
                'format' => 'PDF',
                'size' => ['length' => 6, 'unit' => 'INCH', 'width' => 4],
                'pageLayout' => 'DEFAULT',
                'needFileJoining' => false,
                'requestedDocumentTypes' => ['LABEL'],
                'dpi' => 300,
            ],
        ], $this->payload());

        $this->assertSame([], $response->getErrors());
        $labels = $response->getLabels();
        $this->assertCount(1, $labels);
        $this->assertSame('TBA000000000001', $labels[0]->getTrackingNumber());
        $this->assertSame('000000000000001', $labels[0]->getLabelId());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
        $this->assertStringStartsWith('%PDF', base64_decode($labels[0]->getLabelData()));
    }

    public function testLabelFormatsMustBeOfferedForTheRate(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/rates-uk.json');
        $this->transport->queueFixture('amazon-shipping/purchase-shipment.json');

        $carrier->getLabels($this->shipment('GB'), $this->rate($carrier, 'SWA-UK-PREM'), ['format' => 'zpl', 'resolution' => 203]);
        $specification = $this->payload()['requestedDocumentSpecification'];

        // The rate's own page layout is used
        $this->assertSame('ZPL', $specification['format']);
        $this->assertSame(203, $specification['dpi']);
        $this->assertSame('LEFT', $specification['pageLayout']);

        // Without a requested format, a service that doesn't offer PDF uses its first format
        $this->transport->queueFixture('amazon-shipping/rates-uk.json');
        $this->transport->queueFixture('amazon-shipping/purchase-shipment.json');

        $carrier->getLabels($this->shipment('GB'), $this->rate($carrier, 'SWA-UK-2D'));
        $this->assertSame('ZPL', $this->payload()['requestedDocumentSpecification']['format']);

        // A format the service doesn't offer isn't bought
        $this->transport->queueFixture('amazon-shipping/rates-uk.json');
        $count = count($this->requests());

        $response = $carrier->getLabels($this->shipment('GB'), $this->rate($carrier, 'SWA-UK-2D'), ['format' => 'pdf']);

        $this->assertCount($count + 1, $this->requests());
        $this->assertSame([], $response->getLabels());
        $this->assertSame(['Amazon Shipping doesn’t offer PDF labels for this service. Formats offered: ZPL, PNG.'], $response->getErrors());
    }

    public function testLabelsAreNotBoughtWhenTheServiceIsNoLongerOffered(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/rates-uk-ineligible.json');

        $response = $carrier->getLabels($this->shipment('GB'), $this->rate($carrier, 'SWA-UK-PREM', [], 'Amazon Shipping One Day'));

        $this->assertCount(1, $this->requests());
        $this->assertSame([], $response->getLabels());
        $this->assertSame(['Amazon Shipping no longer offers Amazon Shipping One Day for package 1. The package dimensions exceed the service limit.'], $response->getErrors());
        $this->assertSame(Failure::OPERATION_LABELS, $response->getFailures()[0]->getOperation());
    }

    public function testExpiredRequestTokensAreReported(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/rates-uk.json');
        $this->transport->queueFixture('amazon-shipping/purchase-shipment-token-expired.json', 400);

        $response = $carrier->getLabels($this->shipment('GB'), $this->rate($carrier, 'SWA-UK-PREM'));

        $this->assertSame([], $response->getLabels());
        $this->assertContains('TOKEN_EXPIRED: The request token has expired.: Get the rates for the shipment again.', $response->getErrors());
        $this->assertSame(Failure::OPERATION_LABELS, $this->failureWithCode($response->getFailures(), 'TOKEN_EXPIRED')->getOperation());
    }

    public function testEachPackageIsBoughtAsItsOwnShipment(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/rates-uk.json');
        $this->transport->queueFixture('amazon-shipping/purchase-shipment.json');
        $this->transport->queueFixture('amazon-shipping/rates-uk-second-package.json');
        $this->transport->queueFixture('amazon-shipping/purchase-shipment.json');

        $response = $carrier->getLabels($this->shipment('GB', packages: 2), $this->rate($carrier, 'SWA-UK-PREM'));

        $requests = $this->requests();
        $this->assertCount(4, $requests);
        $this->assertSame('amzn1.rate.0000000000000201', json_decode((string)$requests[3]->getBody(), true)['rateId']);
        $this->assertCount(2, $response->getLabels());
    }

    public function testLabelsCanBeDeliveredToACounter(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/rates-uk.json');
        $this->transport->queueFixture('amazon-shipping/purchase-shipment.json');

        $carrier->getLabels($this->shipment('GB'), $this->rate($carrier, 'SWA-UK-PREM'), [
            'pickupPoint' => new PickupPoint(['id' => '00000000-0000-4000-8000-000000000002']),
        ]);

        $rateRequest = json_decode((string)$this->requests()[0]->getBody(), true);
        $this->assertSame(['accessPointId' => '00000000-0000-4000-8000-000000000002'], $rateRequest['destinationAccessPointDetails']);

        // The point never reaches the purchase request
        $this->assertArrayNotHasKey('pickupPoint', $this->payload());
    }

    public function testTrackingSendsTheCarrierAndReadsTheEvents(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/tracking-in-transit.json');

        $response = $carrier->getTrackingStatus(['TBA 000000000001']);
        $request = $this->transport->lastRequest();

        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('/shipping/v2/tracking', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        $this->assertSame(['trackingId' => 'TBA000000000001', 'carrierId' => 'AMZN_UK'], $query);

        $tracking = $response->getTracking()[0];
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking->getStatus());
        $this->assertSame('In Transit', $tracking->getStatusDetail());
        $this->assertSame('2026-12-15', $tracking->getEstimatedDelivery()->format('Y-m-d'));

        // Newest event first
        $details = $tracking->getDetails();
        $this->assertSame('Arrived At Carrier Facility', $details[0]->getDescription());
        $this->assertSame('Dartford Kent DA2 6SQ GB', $details[0]->getLocation());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $details[2]->getStatus());
    }

    public function testTrackingCarrierIdsCanBeChosen(): void
    {
        $carrier = $this->carrier(['carrierId' => 'AMZN_TEST']);
        $this->transport->queueFixture('amazon-shipping/tracking-in-transit.json');
        $this->transport->queueFixture('amazon-shipping/tracking-in-transit.json');

        $carrier->getTrackingStatus(['TBA000000000001']);
        $this->assertStringContainsString('carrierId=AMZN_TEST', $this->transport->lastRequest()->getUri()->getQuery());

        $carrier->getTrackingStatus(['TBA000000000001'], ['carrierId' => 'AMZN_OTHER']);
        $this->assertStringContainsString('carrierId=AMZN_OTHER', $this->transport->lastRequest()->getUri()->getQuery());

        // A shipping business without a known carrier needs one set
        $response = $this->carrier(['shippingBusinessId' => 'AmazonShipping_JP'])->getTrackingStatus(['TBA000000000001']);
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(2, $this->requests());
    }

    public function testDeliveredReturnsAreReturnsToTheSender(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/tracking-returned.json');

        $tracking = $carrier->getTrackingStatus(['TBA000000000002'])->getTracking()[0];

        $this->assertSame(Tracking::STATUS_RETURN_TO_SENDER, $tracking->getStatus());
        $this->assertSame(Tracking::STATUS_FAILURE, $tracking->getDetails()[2]->getStatus());
    }

    public function testUnknownTrackingNumbersAreNotFound(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/tracking-not-found.json', 404);
        $this->transport->queueFixture('amazon-shipping/tracking-in-transit.json');

        $response = $carrier->getTrackingStatus(['TBA999999999999', 'TBA000000000001']);
        $tracking = $response->getTracking();

        $this->assertCount(2, $tracking);
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[0]->getStatus());
        $this->assertSame('NotFound: The requested resource is invalid or doesn’t exist', str_replace("'", '’', $tracking[0]->getStatusDetail()));
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking[1]->getStatus());

        $failure = $this->failureWithCode($response->getFailures(), 'NotFound');
        $this->assertSame('TBA999999999999', $failure->getReference());
        $this->assertSame(Failure::OPERATION_TRACKING, $failure->getOperation());
    }

    public function testCountersAreLookedUpNearAPostcode(): void
    {
        $carrier = $this->carrier(['shippingBusinessId' => AmazonShipping::BUSINESS_UK]);
        $this->transport->queueFixture('amazon-shipping/access-points.json');

        $this->assertTrue($carrier->canFetchPickupPoints());

        $response = $carrier->getPickupPoints(new Address(['postalCode' => 'WC2N 5DN', 'countryCode' => 'GB']));
        $request = $this->transport->lastRequest();

        $this->assertSame('/shipping/v2/accessPoints', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        $this->assertSame(['accessPointTypes' => 'HELIX', 'countryCode' => 'GB', 'postalCode' => 'WC2N5DN'], $query);

        // Amazon's recommended order is by score
        $points = $response->getPickupPoints();
        $this->assertCount(2, $points);
        $this->assertSame('00000000-0000-4000-8000-000000000002', $points[0]->getId());
        $this->assertSame('Amazon Hub Counter - Test Convenience Store', $points[0]->getName());
        $this->assertSame(PickupPoint::TYPE_SHOP, $points[0]->getType());
        $this->assertSame('2 Example Road', $points[0]->getAddress()->getStreet1());
        $this->assertSame('WC2N4HZ', $points[0]->getAddress()->getPostalCode());
        $this->assertSame(51.5075, $points[0]->getLatitude());
        $this->assertSame(188, $points[0]->getDistance());
        $this->assertSame([['day' => 1, 'open' => '07:00', 'close' => '22:00']], $points[0]->getOpeningHours());

        // A mid-day closure splits the day, and a day that opens and closes at midnight is closed
        $hours = $points[1]->getOpeningHours();
        $this->assertCount(7, $hours);
        $this->assertSame([['day' => 6, 'open' => '09:00', 'close' => '12:30'], ['day' => 6, 'open' => '13:30', 'close' => '17:30']], array_slice($hours, 5));

        // The limit and other types
        $this->transport->queueFixture('amazon-shipping/access-points.json');
        $response = $carrier->getPickupPoints(new Address(['postalCode' => 'WC2N 5DN', 'countryCode' => 'GB']), ['limit' => 1, 'accessPointTypes' => ['HELIX', 'CORE_LOCKER']]);

        $this->assertCount(1, $response->getPickupPoints());
        $this->assertStringContainsString('accessPointTypes=HELIX%2CCORE_LOCKER', $this->transport->lastRequest()->getUri()->getQuery());
    }

    public function testCapabilities(): void
    {
        $carrier = $this->carrier();

        $this->assertTrue($carrier->canFetchRates());
        $this->assertTrue($carrier->canFetchTrackingStatus());
        $this->assertTrue($carrier->canCreateLabels());
        $this->assertSame([Label::FORMAT_PDF, Label::FORMAT_PNG, Label::FORMAT_ZPL], $carrier->getAvailableLabelFormats());
        $this->assertFalse($carrier->isPickupPointService('SWA-UK-PREM'));
        $this->assertSame('https://track.amazon.com/tracking/TBA000000000001', AmazonShipping::getTrackingUrl('TBA000000000001'));
        $this->assertSame('Amazon Shipping', (string)$carrier);
    }


    /**
     * A carrier with its own refresh token, so access tokens cached by other tests aren't used. Its token response is
     * queued first, unless the test queues its own.
     */
    private function carrier(array $config = [], bool $queueToken = true): AmazonShipping
    {
        if ($queueToken) {
            $this->transport->queueFixture('amazon-shipping/token.json');
        }

        return new AmazonShipping(array_replace([
            'clientId' => 'amzn1.application-oa2-client.test',
            'clientSecret' => 'test-secret',
            'refreshToken' => 'Atzr|' . uniqid('', true),
            'shippingBusinessId' => AmazonShipping::BUSINESS_US,
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(string $country, int $packages = 1, ?string $currency = 'default'): Shipment
    {
        $addresses = [
            'US' => [
                ['firstName' => 'Shippy', 'lastName' => 'Test', 'street1' => '400 Broad Street', 'city' => 'Seattle', 'stateProvince' => 'WA', 'postalCode' => '98109', 'countryCode' => 'US', 'phone' => '2065550100'],
                ['firstName' => 'Test', 'lastName' => 'Customer', 'street1' => '350 5th Avenue', 'city' => 'New York', 'stateProvince' => 'NY', 'postalCode' => '10118', 'countryCode' => 'US', 'email' => 'customer@example.com'],
            ],
            'GB' => [
                ['firstName' => 'Shippy', 'lastName' => 'Test', 'companyName' => 'Shippy Live Test', 'street1' => 'Trafalgar Square', 'city' => 'London', 'postalCode' => 'WC2N 5DN', 'countryCode' => 'GB', 'phone' => '02070000000'],
                ['firstName' => 'Test', 'lastName' => 'Customer', 'street1' => '253 High Street', 'city' => 'Edinburgh', 'postalCode' => 'EH1 1YJ', 'countryCode' => 'GB', 'email' => 'customer@example.com'],
            ],
        ];

        $shipment = new Shipment([
            'from' => new Address($addresses[$country][0]),
            'to' => new Address($addresses[$country][1]),
            'currency' => $currency === 'default' ? ($country === 'US' ? 'USD' : 'GBP') : $currency,
        ]);

        for ($i = 0; $i < $packages; $i++) {
            $shipment->addPackage(new Package([
                'weight' => '1000',
                'length' => '30',
                'width' => '20',
                'height' => '10',
                'price' => '25',
                'weightUnit' => 'g',
                'dimensionUnit' => 'cm',
                'description' => 'Cotton T-shirts',
            ]));
        }

        // Carriers receive packages in their own units, as `Shipment::getRates()` converts them
        $shipment->getPackagesForCarrier(new AmazonShipping());

        return $shipment;
    }

    private function rate(AmazonShipping $carrier, string $serviceCode, array $response = [], ?string $serviceName = null): Rate
    {
        return new Rate([
            'carrier' => $carrier,
            'serviceCode' => $serviceCode,
            'serviceName' => $serviceName ?? $serviceCode,
            'rate' => '5.20',
            'response' => $response,
        ]);
    }

    /**
     * The requests sent to the Selling Partner API, without the token requests.
     */
    private function requests(): array
    {
        return array_values(array_filter($this->transport->requests(), fn($request) => $request->getUri()->getHost() !== 'api.amazon.com'));
    }

    private function payload(): array
    {
        return json_decode((string)$this->transport->lastRequest()->getBody(), true) ?? [];
    }

    private function failureWithCode(array $failures, string $code): Failure
    {
        foreach ($failures as $failure) {
            if ($failure->getCode() === $code) {
                return $failure;
            }
        }

        $this->fail("No failure with the code {$code}.");
    }
}
