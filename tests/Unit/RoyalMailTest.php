<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\RoyalMail;
use verbb\shippy\carriers\RoyalMailRates;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class RoyalMailTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    protected function tearDown(): void
    {
        PinnedRoyalMailRates::reset();
    }

    public function testLabelsSendTheMappedClickAndDropServiceCode(): void
    {
        $carrier = $this->labelCarrier(['clickAndDropServiceCodes' => ['tracked-24' => 'TPN24']]);

        $this->createLabel($carrier, 'tracked-24');
        $this->assertSame(['serviceCode' => 'TPN24'], $this->order()['postageDetails']);

        // Without a mapping, no service is sent, as before
        $this->createLabel($carrier, 'tracked-48');
        $this->assertArrayNotHasKey('postageDetails', $this->order());
    }

    public function testClickAndDropKeyIsSentWithTheBearerScheme(): void
    {
        foreach (['test-key', 'Bearer test-key', 'bearer test-key', ' test-key '] as $key) {
            $this->createLabel($this->labelCarrier(['clickAndDropApiKey' => $key]));

            $this->assertMatchesRegularExpression('/^Bearer test-key$/i', $this->transport->lastRequest()->getHeaderLine('Authorization'), $key);
        }
    }

    public function testLabelOptionsAreMergedIntoTheOrder(): void
    {
        $carrier = $this->labelCarrier(['clickAndDropServiceCodes' => ['tracked-24' => 'TPN24']]);

        $this->createLabel($carrier, 'tracked-24', [
            'orderReference' => 'ORDER-1001',
            'postageDetails' => ['serviceCode' => 'TPS24', 'receiveEmailNotification' => true],
            'packages' => [['packageFormatIdentifier' => 'smallParcel']],
            'format' => 'pdf',
        ]);

        $order = $this->order();
        $this->assertSame('ORDER-1001', $order['orderReference']);
        $this->assertSame(['serviceCode' => 'TPS24', 'receiveEmailNotification' => true], $order['postageDetails']);
        $this->assertSame('smallParcel', $order['packages'][0]['packageFormatIdentifier']);
        $this->assertSame(500, $order['packages'][0]['weightInGrams']);
        $this->assertArrayNotHasKey('format', $order);
    }

    public function testPackagesAreBookedInTheirRoyalMailFormat(): void
    {
        $carrier = $this->labelCarrier();
        $packages = [
            $this->package(240, 165, 5, 100),
            $this->package(353, 250, 25, 750),
            $this->package(160, 450, 350, 2000),
            $this->package(610, 460, 460, 20000),
            $this->package(700, 460, 460, 20000),
            $this->package(300, 200, 100, 2001),
        ];

        $this->createLabel($carrier, 'tracked-24', [], $this->shipment([], $packages));
        $this->assertSame(['letter', 'largeLetter', 'smallParcel', 'mediumParcel', 'parcel', 'mediumParcel'], $this->formats());

        // Letters and large letters are the same everywhere, but parcels sent abroad are booked as parcels
        $this->createLabel($carrier, 'international-tracked', [], $this->shipment(['countryCode' => 'FR', 'postalCode' => '75001'], $packages));
        $this->assertSame(['letter', 'largeLetter', 'parcel', 'parcel', 'parcel', 'parcel'], $this->formats());

        $this->createLabel($carrier, 'parcelforce-express-24', [], $this->shipment([], $packages));
        $this->assertSame(array_fill(0, 6, 'parcel'), $this->formats());

        // A package can name its Click & Drop format
        $package = $this->package(240, 165, 5, 100);
        $package->setPackageType('largeLetter');
        $this->createLabel($carrier, 'tracked-24', [], $this->shipment([], [$package]));
        $this->assertSame(['largeLetter'], $this->formats());
    }

    public function testEveryPackagesTrackingNumberIsKept(): void
    {
        $carrier = $this->labelCarrier();
        $this->transport->queueJson([
            'createdOrders' => [
                [
                    'orderIdentifier' => 1001,
                    'createdOn' => '2026-12-10T09:30:00Z',
                    'packages' => [
                        ['packageNumber' => 1, 'trackingNumber' => 'TT123456785GB'],
                        ['packageNumber' => 2, 'trackingNumber' => 'TT123456799GB'],
                    ],
                    'label' => 'JVBERi0=',
                ],
            ],
        ]);

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'tracked-24']));
        $labels = $response->getLabels();

        // Without an order-level number, the first package's is the label's
        $this->assertCount(1, $labels);
        $this->assertSame('TT123456785GB', $labels[0]->getTrackingNumber());
        $this->assertSame(['TT123456785GB', 'TT123456799GB'], $labels[0]->getResponse()['trackingNumbers']);
        $this->assertSame('1001', $labels[0]->getLabelId());
    }

    public function testClickAndDropPhoneNumbersFitTheApi(): void
    {
        $carrier = $this->labelCarrier();

        $this->createLabel($carrier, 'tracked-24', [], $this->shipment(['phone' => ' 07700 900123 ']));
        $this->assertSame('07700 900123', $this->order()['recipient']['phoneNumber']);

        $this->createLabel($carrier, 'tracked-24', [], $this->shipment(['phone' => '07700 900123 or 020 7946 0000']));
        $this->assertSame('', $this->order()['recipient']['phoneNumber']);
    }

    public function testBillingIsOnlySentFromLabelOptions(): void
    {
        $carrier = $this->labelCarrier();

        $this->createLabel($carrier);
        $this->assertArrayNotHasKey('billing', $this->order());
        $this->assertSame(['tradingName' => 'Test Store', 'phoneNumber' => '02079460000', 'emailAddress' => 'store@example.com'], $this->order()['sender']);

        $billing = ['address' => ['fullName' => 'Sam Smith', 'addressLine1' => '2 Low Road', 'city' => 'Leeds', 'countryCode' => 'GB']];
        $this->createLabel($carrier, 'tracked-24', ['billing' => $billing]);
        $this->assertSame($billing, $this->order()['billing']);
    }

    public function testReturnsLabelFollowsTheSetting(): void
    {
        $this->createLabel($this->labelCarrier());
        $this->assertTrue($this->order()['label']['includeReturnsLabel']);

        $this->createLabel($this->labelCarrier(['includeReturnsLabel' => false]));
        $this->assertSame(['includeLabelInResponse' => true, 'includeCN' => true, 'includeReturnsLabel' => false], $this->order()['label']);

        $this->createLabel($this->labelCarrier(), 'tracked-24', ['label' => ['includeReturnsLabel' => false]]);
        $this->assertFalse($this->order()['label']['includeReturnsLabel']);
    }

    public function testRecipientPostcodesKeepTheirSpace(): void
    {
        $carrier = $this->labelCarrier();
        $postcodes = [
            ['GB', 'G1 1AA', 'G1 1AA'],
            ['GB', 'sw1a1aa', 'SW1A 1AA'],
            ['GB', 'NR21 0AA', 'NR21 0AA'],
            ['JE', 'JE24AB', 'JE2 4AB'],
            ['GB', 'BFPO 1', 'BFPO1'],
            ['FR', '75001', '75001'],
            ['CA', 'K1A 0B1', 'K1A0B1'],
        ];

        foreach ($postcodes as [$countryCode, $postcode, $expected]) {
            $this->createLabel($carrier, 'tracked-24', [], $this->shipment(['countryCode' => $countryCode, 'postalCode' => $postcode]));

            $this->assertSame($expected, $this->order()['recipient']['address']['postcode'], $postcode);
        }
    }

    public function testCrownDependenciesGetUkRoyalMailServices(): void
    {
        PinnedRoyalMailRates::pin('2026-12-10');

        foreach (['online', 'postOffice'] as $ratesType) {
            $gb = $this->rateValues($this->carrier(['ratesType' => $ratesType])->getRates($this->shipment())->getRates());

            foreach (['JE', 'GG', 'IM'] as $countryCode) {
                $rates = $this->rateValues($this->carrier(['ratesType' => $ratesType])->getRates($this->shipment(['countryCode' => $countryCode]))->getRates());
                $royalMail = array_values(array_filter($rates, fn($rate) => !str_starts_with($rate[0], 'parcelforce-')));
                $gbRoyalMail = array_values(array_filter($gb, fn($rate) => !str_starts_with($rate[0], 'parcelforce-')));

                $this->assertNotEmpty($royalMail);
                $this->assertSame($gbRoyalMail, $royalMail, "{$ratesType} {$countryCode}");
                $this->assertEmpty(array_filter($rates, fn($rate) => str_starts_with($rate[0], 'international-')));
            }
        }

        // Parcelforce prices the Crown Dependencies in its own zone, as before
        $jersey = $this->rateValues($this->carrier(['ratesType' => 'postOffice'])->getRates($this->shipment(['countryCode' => 'JE']))->getRates());
        $this->assertContains('parcelforce-europriority', array_column($jersey, 0));
        $this->assertNotContains('parcelforce-express-24', array_column($jersey, 0));
    }

    public function testOctober2026PricesAreQuoted(): void
    {
        PinnedRoyalMailRates::pin('2026-12-10');

        // A 200 x 150 x 100 mm, 500 g small parcel, from the October 2026 online and Post Office price guides
        $shipment = $this->shipment([], [$this->package(200, 150, 100, 500, '20')]);
        $online = array_column($this->rateValues($this->carrier()->getRates($shipment)->getRates()), 1, 0);
        $postOffice = array_column($this->rateValues($this->carrier(['ratesType' => 'postOffice'])->getRates($shipment)->getRates()), 1, 0);

        $this->assertSame([3.75, 4.4, 4.8, 5.7], [$online['tracked-48'], $online['second-class'], $online['tracked-24'], $online['first-class']]);
        $this->assertSame([4.7, 4.6, 6.05, 5.9], [$postOffice['tracked-48'], $postOffice['second-class'], $postOffice['tracked-24'], $postOffice['first-class']]);
    }

    public function testPriceBandsAreOnlyUsedOnceTheyStart(): void
    {
        PinnedRoyalMailRates::addRateYear('2027', '2027-04-06');

        PinnedRoyalMailRates::pin('2026-12-10');
        $this->assertSame('2026', PinnedRoyalMailRates::valueForYear(['2026' => '2026', '2027' => '2027']));
        $this->assertSame('2026-10', PinnedRoyalMailRates::valueForYear(['2026' => '2026', '2026-10' => '2026-10', '2027' => '2027']));

        // A fee of nothing is still a price
        $this->assertSame(0, PinnedRoyalMailRates::valueForYear(['2025' => 170, '2025-10' => 0]));

        PinnedRoyalMailRates::pin('2027-04-06');
        $this->assertSame('2027', PinnedRoyalMailRates::valueForYear(['2026' => '2026', '2027' => '2027']));
        $this->assertSame('2026', PinnedRoyalMailRates::valueForYear(['2025' => '2025', '2026' => '2026']));

        // Before any band has started, the earliest is used
        PinnedRoyalMailRates::pin('2023-01-01');
        $this->assertSame('2024', PinnedRoyalMailRates::valueForYear(['2024' => '2024', '2025' => '2025']));
    }

    public function testTrackingErrorsIncludeRoyalMailsDescription(): void
    {
        $carrier = $this->carrier(['clientId' => 'test-id', 'clientSecret' => 'test-secret']);
        $this->transport->queueJson([
            'httpCode' => '404',
            'httpMessage' => 'Not Found',
            'errors' => [
                ['errorCode' => 'E1142', 'errorDescription' => 'Barcode reference AB123456789GB isn\'t recognised'],
            ],
        ], 404);

        $response = $carrier->getTrackingStatus(['AB123456789GB']);

        $this->assertSame([], $response->getTracking());
        $this->assertContains('E1142: Barcode reference AB123456789GB isn\'t recognised', $response->getErrors());
        $this->assertSame('AB123456789GB', $response->getFailures()[0]->getReference());
    }

    public function testNullStatusCategoryIsTrackedAsUnknown(): void
    {
        $carrier = $this->carrier(['clientId' => 'test-id', 'clientSecret' => 'test-secret']);

        // Tracking API v2 `mailpieces/{id}/events` shape, with a present but null `statusCategory`
        $this->transport->queueJson([
            'mailPieces' => [
                'mailPieceId' => 'AB123456789GB',
                'carrierShortName' => 'RM',
                'summary' => [
                    'uniqueItemId' => 'AB123456789GB',
                    'lastEventCode' => 'EVNMI',
                    'lastEventName' => 'Forwarded Abroad',
                    'statusDescription' => 'It’s being forwarded',
                    'statusCategory' => null,
                ],
                'estimatedDelivery' => ['date' => '2026-12-12'],
                'events' => [
                    [
                        'eventCode' => 'EVNMI',
                        'eventName' => 'Forwarded Abroad',
                        'eventDateTime' => '2026-12-09T10:04:00+00:00',
                        'locationName' => 'Stafford DO',
                    ],
                ],
            ],
        ]);

        $response = $carrier->getTrackingStatus(['AB123456789GB']);

        $tracking = $response->getTracking();
        $this->assertCount(1, $tracking);
        $this->assertSame(Tracking::STATUS_UNKNOWN, $tracking[0]->getStatus());
        $this->assertSame([], $response->getErrors());
    }

    public function testTrackingKeepsTheErrorsOfEveryNumber(): void
    {
        $carrier = $this->carrier(['clientId' => 'test-id', 'clientSecret' => 'test-secret']);

        $this->transport->queueJson(['httpCode' => 500, 'message' => 'Internal Server Error'], 500);
        $this->transport->queueJson([
            'mailPieces' => [
                'mailPieceId' => 'CD987654321GB',
                'summary' => ['statusCategory' => 'DELIVERED'],
                'events' => [],
            ],
        ]);

        $response = $carrier->getTrackingStatus(['AB123456789GB', 'CD987654321GB']);

        $this->assertCount(1, $response->getTracking());
        $this->assertSame('CD987654321GB', $response->getTracking()[0]->getTrackingNumber());
        $this->assertCount(1, $response->getErrors());
        $this->assertStringStartsWith('500 ', $response->getErrors()[0]);
        $this->assertSame('AB123456789GB', $response->getFailures()[0]->getReference());
    }

    public function testEmptyClickAndDropKeyIsRejectedBeforeAnyRequest(): void
    {
        $carrier = $this->carrier(['useClickAndDropLabels' => true, 'clickAndDropApiKey' => '']);
        $this->transport->queue(401);

        $this->assertFalse($carrier->canCreateLabels());

        try {
            $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'tracked-24']));
            $this->fail('An empty Click & Drop key should be rejected.');
        } catch (InvalidRequestException $exception) {
            $this->assertSame('The clickAndDropApiKey parameter is required', $exception->getMessage());
        }

        $this->assertSame([], $this->transport->requests());
    }

    public function testTrackingIsOnlyAvailableWithApiCredentials(): void
    {
        $this->assertFalse($this->carrier(['clickAndDropApiKey' => 'test-key'])->canFetchTrackingStatus());
        $this->assertFalse($this->carrier(['clientId' => 'test-id'])->canFetchTrackingStatus());
        $this->assertFalse($this->carrier(['clientSecret' => 'test-secret'])->canFetchTrackingStatus());
        $this->assertTrue($this->carrier(['clientId' => 'test-id', 'clientSecret' => 'test-secret'])->canFetchTrackingStatus());
    }

    public function testNullRatesTypeUsesOnlineRates(): void
    {
        $online = $this->carrier(['ratesType' => 'online'])->getRates($this->shipment());
        $default = $this->carrier(['ratesType' => null])->getRates($this->shipment());

        $this->assertNotEmpty($online->getRates());
        $this->assertSame($this->rateValues($online->getRates()), $this->rateValues($default->getRates()));
    }

    public function testPostOfficeRatesTypeStillReturnsRates(): void
    {
        $response = $this->carrier(['ratesType' => 'postOffice'])->getRates($this->shipment());

        $this->assertNotEmpty($response->getRates());
    }

    public function testParcelforceServicesAreListed(): void
    {
        $parcelforce = RoyalMail::getParcelforceServiceCodes();

        $this->assertCount(12, $parcelforce);
        $this->assertSame('Parcelforce Worldwide Express 24', $parcelforce['parcelforce-express-24']);
        $this->assertSame(array_intersect_key(RoyalMail::getServiceCodes(), $parcelforce), $parcelforce);
        $this->assertArrayNotHasKey('tracked-24', $parcelforce);
        $this->assertArrayNotHasKey('special-delivery-1pm', $parcelforce);
    }

    public function testShippingAccountIsOnlySentWhenSet(): void
    {
        // Without a shipping account, orders are sent as before
        $this->createLabel($this->labelCarrier(), 'parcelforce-express-24');
        $this->assertArrayNotHasKey('postageDetails', $this->order());

        $this->createLabel($this->labelCarrier(['clickAndDropShippingAccountName' => ' ', 'parcelforceShippingAccountName' => '']), 'parcelforce-express-24');
        $this->assertArrayNotHasKey('postageDetails', $this->order());
    }

    public function testParcelforceServicesUseTheParcelforceShippingAccount(): void
    {
        $carrier = $this->labelCarrier([
            'clickAndDropServiceCodes' => ['tracked-24' => 'TPN24', 'parcelforce-express-24' => 'PFE24'],
            'clickAndDropShippingAccountName' => 'Royal Mail OBA',
            'parcelforceShippingAccountName' => 'Parcelforce Worldwide',
        ]);

        $this->createLabel($carrier, 'tracked-24');
        $this->assertSame(['serviceCode' => 'TPN24', 'shippingAccountName' => 'Royal Mail OBA'], $this->order()['postageDetails']);

        foreach (['parcelforce-express-24', 'parcelforce-globalpriority'] as $serviceCode) {
            $this->createLabel($carrier, $serviceCode);
            $this->assertSame('Parcelforce Worldwide', $this->order()['postageDetails']['shippingAccountName'], $serviceCode);
        }

        // Without a Parcelforce account, Parcelforce services use the main one
        $carrier->setParcelforceShippingAccountName(null);
        $this->createLabel($carrier, 'parcelforce-express-24');
        $this->assertSame(['serviceCode' => 'PFE24', 'shippingAccountName' => 'Royal Mail OBA'], $this->order()['postageDetails']);

        // Only Parcelforce services use a Parcelforce account
        $carrier = $this->labelCarrier(['parcelforceShippingAccountName' => 'Parcelforce Worldwide']);
        $this->createLabel($carrier, 'tracked-24');
        $this->assertArrayNotHasKey('postageDetails', $this->order());

        // A label option still replaces it
        $this->createLabel($carrier, 'parcelforce-express-24', ['postageDetails' => ['shippingAccountName' => 'Other Account']]);
        $this->assertSame(['shippingAccountName' => 'Other Account'], $this->order()['postageDetails']);
    }

    public function testUnknownRatesTypeIsRejected(): void
    {
        $this->expectException(InvalidRequestException::class);

        $this->carrier(['ratesType' => 'post-office'])->getRates($this->shipment());
    }

    private function carrier(array $config = []): RoyalMail
    {
        return new RoyalMail(array_merge(['httpHandler' => $this->transport->handler()], $config));
    }

    private function labelCarrier(array $config = []): RoyalMail
    {
        return $this->carrier(array_merge(['useClickAndDropLabels' => true, 'clickAndDropApiKey' => 'test-key'], $config));
    }

    private function createLabel(RoyalMail $carrier, string $serviceCode = 'tracked-24', array $options = [], ?Shipment $shipment = null): void
    {
        $this->transport->queueJson(['createdOrders' => []]);

        $carrier->getLabels($shipment ?? $this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options);
    }

    /**
     * The Click & Drop order in the last label request.
     */
    private function order(): array
    {
        return json_decode((string)$this->transport->lastRequest()->getBody(), true)['items'][0];
    }

    private function formats(): array
    {
        return array_column($this->order()['packages'], 'packageFormatIdentifier');
    }

    private function package(int $length, int $width, int $height, int $weight, string $price = '10'): Package
    {
        return new Package([
            'length' => (string)$length, 'width' => (string)$width, 'height' => (string)$height, 'weight' => (string)$weight,
            'price' => $price, 'dimensionUnit' => 'mm', 'weightUnit' => 'g',
        ]);
    }

    private function shipment(array $to = [], ?array $packages = null): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'companyName' => 'Test Store', 'street1' => '1 Shop Street', 'countryCode' => 'GB', 'postalCode' => 'SW1A 1AA',
                'city' => 'London', 'phone' => '02079460000', 'email' => 'store@example.com',
            ]),
            'to' => new Address(array_merge([
                'firstName' => 'Sam', 'lastName' => 'Smith', 'street1' => '1 High Street', 'countryCode' => 'GB',
                'postalCode' => 'G1 1AA', 'city' => 'Glasgow',
            ], $to)),
            'packages' => $packages ?? [$this->package(200, 150, 50, 500)],
        ]);
    }

    private function rateValues(array $rates): array
    {
        return array_map(fn(Rate $rate) => [$rate->getServiceCode(), (float)$rate->getRate()], $rates);
    }
}

/**
 * Pins the date Royal Mail prices are looked up for, and exposes the band lookup.
 */
class PinnedRoyalMailRates extends RoyalMailRates
{
    private static ?array $originalRateYears = null;

    public static function pin(?string $date): void
    {
        self::$currentDate = $date;
    }

    public static function addRateYear(string $year, string $start): void
    {
        self::$originalRateYears ??= self::$rateYears;
        self::$rateYears[$year] = $start;
    }

    public static function valueForYear(array $bands): mixed
    {
        return self::getValueForYear($bands);
    }

    public static function reset(): void
    {
        self::$currentDate = null;

        if (self::$originalRateYears !== null) {
            self::$rateYears = self::$originalRateYears;
            self::$originalRateYears = null;
        }
    }
}
