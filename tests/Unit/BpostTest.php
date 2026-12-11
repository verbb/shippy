<?php
namespace verbb\shippy\tests\Unit;

use DOMDocument;
use DOMXPath;
use GuzzleHttp\Psr7\Query;
use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\Bpost;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class BpostTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testCapabilities(): void
    {
        $carrier = $this->carrier();

        $this->assertSame('bpost', Bpost::getName());
        $this->assertTrue(Bpost::supportsPickupPoints());
        $this->assertSame(['BPACK_AT_BPOST', 'BPACK_247', 'BPACK_AT_BPOST_INTERNATIONAL'], Bpost::getPickupPointServiceCodes());
        $this->assertTrue($carrier->isPickupPointService('BPACK_247'));
        $this->assertFalse($carrier->isPickupPointService('BPACK_24H_PRO'));
        $this->assertSame(['pdf', 'png', 'zpl'], $carrier->getAvailableLabelFormats());
        $this->assertTrue($carrier->canCreateLabels());
        $this->assertTrue($carrier->canFetchTrackingStatus());
        $this->assertTrue($carrier->canFetchPickupPoints());

        // Rates need a price table
        $this->assertFalse($carrier->canFetchRates());
        $this->assertTrue($this->carrier(['priceTable' => ['rows' => [['service' => 'BPACK_24H_PRO', 'countries' => 'domestic', 'maxWeight' => 30, 'price' => 5]]]])->canFetchRates());

        // Each operation has its own credentials
        $carrier = $this->carrier(['passphrase' => null, 'trackingPassword' => null, 'geoLocatorApiKey' => null]);
        $this->assertFalse($carrier->canCreateLabels());
        $this->assertFalse($carrier->canFetchTrackingStatus());
        $this->assertFalse($carrier->canFetchPickupPoints());
        $this->assertSame([], $carrier->getAvailableLabelFormats());

        $this->assertSame('https://track.bpost.cloud/btr/web/#/search?itemCode=323299901059912037679030&lang=EN', Bpost::getTrackingUrl('323299901059912037679030'));
    }

    public function testRatesWithoutAPriceTableAreAConfigurationFailure(): void
    {
        $response = $this->carrier()->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(['bpost has no public prices, so it needs a price table for rates.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(0, $this->transport->requests());
    }

    public function testRatesComeFromThePriceTableInEuros(): void
    {
        $carrier = $this->carrier(['priceTable' => ['rows' => [
            ['service' => 'BPACK_24H_PRO', 'countries' => 'domestic', 'maxWeight' => 10, 'price' => 6.25],
            ['service' => 'BPACK_AT_BPOST', 'countries' => 'domestic', 'maxWeight' => 10, 'price' => 5.10],
            ['service' => 'BPACK_EASY_RETOUR', 'countries' => 'domestic', 'maxWeight' => 10, 'price' => 4.00],
        ]]]);

        $rates = $carrier->getRates($this->shipment())->getRates();

        // Returns aren't a service Shippy books, so their row is ignored
        $this->assertSame(['BPACK_24H_PRO', 'BPACK_AT_BPOST'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertSame('EUR', $rates[0]->getCurrency());
        $this->assertSame(12.5, (float)$rates[0]->getRate());
        $this->assertSame('bpost bpack@bpost', $rates[1]->getServiceName());
    }

    public function testLabelsCreateAnOrderThenFetchItsLabels(): void
    {
        $this->transport->queue(201, '', ['Location' => 'https://shm-rest.bpost.cloud/services/shm/123456/orders/ORDER-1001']);
        $this->transport->queueFixture('bpost/label-pdf.xml');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_24H_PRO'), [
            'reference' => 'ORDER-1001',
        ]);

        [$orderRequest, $labelRequest] = $this->transport->requests();

        $this->assertSame('POST', $orderRequest->getMethod());
        $this->assertSame('https://shm-rest.bpost.cloud/services/shm/123456/orders/', (string)$orderRequest->getUri());
        $this->assertSame('Basic ' . base64_encode('123456:shm-passphrase'), $orderRequest->getHeaderLine('Authorization'));
        $this->assertSame('application/vnd.bpost.shm-order-v5+XML', $orderRequest->getHeaderLine('Content-Type'));

        $xpath = $this->xpath((string)$orderRequest->getBody());

        $this->assertSame('123456', $this->value($xpath, '/tns:order/tns:accountId'));
        $this->assertSame('ORDER-1001', $this->value($xpath, '/tns:order/tns:reference'));
        $this->assertSame(0, $xpath->query('/tns:order/tns:costCenter')->length);
        $this->assertSame(2, $xpath->query('/tns:order/tns:box')->length);

        $box = '/tns:order/tns:box[1]';
        $this->assertSame('Shippy Test BV', $this->value($xpath, "{$box}/tns:sender/common:name"));
        $this->assertSame('Kerkstraat', $this->value($xpath, "{$box}/tns:sender/common:address/common:streetName"));
        $this->assertSame('12', $this->value($xpath, "{$box}/tns:sender/common:address/common:number"));
        $this->assertSame('2000', $this->value($xpath, "{$box}/tns:sender/common:address/common:postalCode"));

        $atHome = "{$box}/tns:nationalBox/national:atHome";
        $this->assertSame('bpack 24h Pro', $this->value($xpath, "{$atHome}/national:product"));
        $this->assertSame('1250', $this->value($xpath, "{$atHome}/national:weight"));
        $this->assertSame(0, $xpath->query("{$atHome}/national:options")->length);
        $this->assertSame(0, $xpath->query("{$atHome}/national:height")->length);
        $this->assertSame('Jan Peeters', $this->value($xpath, "{$atHome}/national:receiver/common:name"));
        $this->assertSame('Rue de la Loi', $this->value($xpath, "{$atHome}/national:receiver/common:address/common:streetName"));
        $this->assertSame('16', $this->value($xpath, "{$atHome}/national:receiver/common:address/common:number"));
        $this->assertSame('3', $this->value($xpath, "{$atHome}/national:receiver/common:address/common:box"));
        $this->assertSame('Bruxelles', $this->value($xpath, "{$atHome}/national:receiver/common:address/common:locality"));
        $this->assertSame('jan@example.com', $this->value($xpath, "{$atHome}/national:receiver/common:emailAddress"));
        $this->assertSame('+32 470 12 34 56', $this->value($xpath, "{$atHome}/national:receiver/common:phoneNumber"));

        // Each package's reference is the box's remark, which bpost prints on the label
        $this->assertSame('ORDER-1001-1', $this->value($xpath, "{$box}/tns:remark"));
        $this->assertSame('750', $this->value($xpath, '/tns:order/tns:box[2]/tns:nationalBox/national:atHome/national:weight'));
        $this->assertSame(0, $xpath->query('/tns:order/tns:box[2]/tns:remark')->length);

        $this->assertSame('GET', $labelRequest->getMethod());
        $this->assertSame('https://shm-rest.bpost.cloud/services/shm/123456/orders/ORDER-1001/labels/A6', (string)$labelRequest->getUri());
        $this->assertSame('application/vnd.bpost.shm-label-pdf-v3.4+XML', $labelRequest->getHeaderLine('Accept'));
        $this->assertSame('application/vnd.bpost.shm-labelRequest-v5+XML', $labelRequest->getHeaderLine('Content-Type'));

        $labels = $response->getLabels();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $labels);
        $this->assertSame('323299901059912037679030', $labels[0]->getTrackingNumber());
        $this->assertSame('323299901059912037679030', $labels[0]->getLabelId());
        $this->assertSame(['323299901059912037679030', '323299901059912037680030'], $labels[0]->getResponse()['trackingNumbers']);
        $this->assertSame('ORDER-1001', $labels[0]->getResponse()['reference']);
        $this->assertSame('JVBERi0xLjQKJcOkw7zDtsOfCg==', $labels[0]->getLabelData());
        $this->assertSame('application/pdf', $labels[0]->getLabelMime());
        $this->assertSame('ORDER-1001', $response->getResponse()['reference']);
    }

    public function testOrderReferencesAreUniqueWithoutAReferenceOption(): void
    {
        $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');

        $carrier = $this->carrier();
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_24H_PRO'));

        $reference = $this->value($this->xpath((string)$this->transport->requests()[0]->getBody()), '/tns:order/tns:reference');

        // bpost adds boxes to an existing order with the same reference, so the first package's reference is made unique
        $this->assertMatchesRegularExpression('/^ORDER-1001-1-\d{14}-[0-9a-f]{6}$/', $reference);
        $this->assertStringEndsWith('/orders/' . $reference . '/labels/A6', (string)$this->transport->requests()[1]->getUri());
    }

    /**
     * @dataProvider streetProvider
     */
    public function testStreetsAreSplitIntoNameNumberAndBox(string $street1, string $street2, array $expected): void
    {
        $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');

        $carrier = $this->carrier();
        $carrier->getLabels($this->shipment(['street1' => $street1, 'street2' => $street2]), $this->rate($carrier, 'BPACK_24H_PRO'));

        $xpath = $this->xpath((string)$this->transport->requests()[0]->getBody());
        $address = '/tns:order/tns:box[1]/tns:nationalBox/national:atHome/national:receiver/common:address';

        $this->assertSame($expected, [
            $this->value($xpath, "{$address}/common:streetName"),
            $this->value($xpath, "{$address}/common:addressLineTwo"),
            $this->value($xpath, "{$address}/common:number"),
            $this->value($xpath, "{$address}/common:box"),
        ]);
    }

    public static function streetProvider(): array
    {
        return [
            'number' => ['Kerkstraat 12', '', ['Kerkstraat', '', '12', '']],
            'number with a letter' => ['Kerkstraat 12A', '', ['Kerkstraat', '', '12A', '']],
            'bus' => ['Kerkstraat 12 bus 3', '', ['Kerkstraat', '', '12', '3']],
            'boîte' => ['Rue de la Loi 16 boîte 4', '', ['Rue de la Loi', '', '16', '4']],
            'slash' => ['Kerkstraat 12/3', '', ['Kerkstraat', '', '12', '3']],
            'range' => ['Wetstraat 20-22', '', ['Wetstraat', '', '20-22', '']],
            'leading number' => ['5 Rue de Lobau', '', ['Rue de Lobau', '', '5', '']],
            'number on the second line' => ['Kerkstraat', '12', ['Kerkstraat', '', '12', '']],
            'second line' => ['Kerkstraat 12', 'Appartement Zuid', ['Kerkstraat', 'Appartement Zuid', '12', '']],
            'no number' => ['Grote Markt', '', ['Grote Markt', '', '', '']],
        ];
    }

    public function testPickupPointServicesNeedTheChosenPoint(): void
    {
        $carrier = $this->carrier();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_AT_BPOST'));
        $this->assertSame(['bpost bpack@bpost labels need the customer’s chosen pickup point as the `pickupPoint` label option.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());

        // bpost prints the point's name and address, so an ID alone isn't enough
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_AT_BPOST'), ['pickupPoint' => '100003']);
        $this->assertSame(['bpost bpack@bpost labels need the pickup point’s name and address, so pass the point from `getPickupPoints()` as the `pickupPoint` label option.'], $response->getErrors());

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_AT_BPOST'), ['pickupPoint' => 'point 7']);
        $this->assertSame(['bpost pickup point IDs are up to 20 digits, capital letters or underscores, but the `pickupPoint` label option is “point 7”.'], $response->getErrors());

        // A parcel locker needs the customer's email address for the code that opens it
        $response = $carrier->getLabels($this->shipment(['email' => '']), $this->rate($carrier, 'BPACK_247'), ['pickupPoint' => $this->pickupPoint()]);
        $this->assertSame(['bpost bpack 24/7 labels need the customer’s email address, where bpost sends the code for the parcel locker.'], $response->getErrors());

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_POST_OFFICE'));
        $this->assertSame(['“BPACK_POST_OFFICE” isn’t a bpost service code.'], $response->getErrors());

        $this->assertCount(0, $this->transport->requests());
    }

    public function testPickupPointLabelsSendThePoint(): void
    {
        $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_AT_BPOST'), [
            'pickupPoint' => $this->pickupPoint(),
        ]);

        $this->assertSame([], $response->getErrors());

        $xpath = $this->xpath((string)$this->transport->requests()[0]->getBody());
        $atBpost = '/tns:order/tns:box[1]/tns:nationalBox/national:atBpost';

        $this->assertSame('bpack@bpost', $this->value($xpath, "{$atBpost}/national:product"));
        $this->assertSame('100003', $this->value($xpath, "{$atBpost}/national:pugoId"));
        $this->assertSame('DAGBLADHANDEL HET PARK', $this->value($xpath, "{$atBpost}/national:pugoName"));
        $this->assertSame('KONINGSSTRAAT', $this->value($xpath, "{$atBpost}/national:pugoAddress/common:streetName"));
        $this->assertSame('101', $this->value($xpath, "{$atBpost}/national:pugoAddress/common:number"));
        $this->assertSame('2', $this->value($xpath, "{$atBpost}/national:pugoAddress/common:box"));
        $this->assertSame('1000', $this->value($xpath, "{$atBpost}/national:pugoAddress/common:postalCode"));
        $this->assertSame('Jan Peeters', $this->value($xpath, "{$atBpost}/national:receiverName"));

        // The customer is told when the parcel is ready to collect
        $this->assertSame('EN', $xpath->query("{$atBpost}/national:options/common:keepMeInformed/@language")->item(0)->nodeValue);
        $this->assertSame('jan@example.com', $this->value($xpath, "{$atBpost}/national:options/common:keepMeInformed/common:emailAddress"));

        // A point given as its config, such as one saved with an order, is read from its address
        $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_AT_BPOST'), [
            'pickupPoint' => [
                'id' => '100003',
                'name' => 'Dagbladhandel Het Park',
                'address' => ['street1' => 'Koningsstraat 101 bus 2', 'postalCode' => '1000', 'city' => 'Brussel', 'countryCode' => 'BE'],
            ],
            'keepMeInformed' => ['mobilePhone' => '0470123456'],
        ]);

        $xpath = $this->xpath((string)$this->transport->requests()[2]->getBody());

        $this->assertSame('Koningsstraat', $this->value($xpath, "{$atBpost}/national:pugoAddress/common:streetName"));
        $this->assertSame('101', $this->value($xpath, "{$atBpost}/national:pugoAddress/common:number"));
        $this->assertSame('2', $this->value($xpath, "{$atBpost}/national:pugoAddress/common:box"));
        $this->assertSame('0470123456', $this->value($xpath, "{$atBpost}/national:options/common:keepMeInformed/common:mobilePhone"));
    }

    public function testParcelLockerLabelsSendTheCustomerAsUnregistered(): void
    {
        $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');

        $carrier = $this->carrier(['language' => 'nl']);
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_247'), [
            'pickupPoint' => $this->pickupPoint(0),
        ]);

        $xpath = $this->xpath((string)$this->transport->requests()[0]->getBody());
        $at247 = '/tns:order/tns:box[1]/tns:nationalBox/national:at24-7';

        $this->assertSame('bpack 24/7', $this->value($xpath, "{$at247}/national:product"));
        $this->assertSame('042599', $this->value($xpath, "{$at247}/national:parcelsDepotId"));
        $this->assertSame('PAKJESAUTOMAAT WETSTRAAT', $this->value($xpath, "{$at247}/national:parcelsDepotName"));
        $this->assertSame('20-22', $this->value($xpath, "{$at247}/national:parcelsDepotAddress/common:number"));
        $this->assertSame('NL', $this->value($xpath, "{$at247}/national:unregistered/national:language"));
        $this->assertSame('jan@example.com', $this->value($xpath, "{$at247}/national:unregistered/national:emailAddress"));
        $this->assertSame('+32 470 12 34 56', $this->value($xpath, "{$at247}/national:unregistered/national:mobilePhone"));
        $this->assertSame('Jan Peeters', $this->value($xpath, "{$at247}/national:receiverName"));
        $this->assertSame(0, $xpath->query("{$at247}/national:options")->length);
    }

    public function testInternationalLabelsSendCustomsInfo(): void
    {
        $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');

        $carrier = $this->carrier();
        $shipment = $this->shipment(['countryCode' => 'US', 'street1' => '350 5th Avenue', 'city' => 'New York', 'postalCode' => '10118', 'stateProvince' => 'NY'], 'USD');
        $carrier->getLabels($shipment, $this->rate($carrier, 'BPACK_WORLD_BUSINESS'), [
            'parcelContents' => [
                ['numberOfItemType' => 2, 'valueOfItem' => 18000, 'itemDescription' => 'Jeans, cotton, size S, two pairs', 'nettoWeight' => 800, 'hsTariffCode' => '6203.42', 'originOfGoods' => 'it'],
                ['numberOfItemType' => 3, 'valueOfItem' => 14900, 'itemDescription' => 'Shirts', 'nettoWeight' => 621, 'hsTariffCode' => '61051000', 'originOfGoods' => 'CN'],
            ],
            'customsInfo' => ['shipmentType' => 'GIFT', 'parcelReturnInstructions' => 'ABANDONED'],
        ]);

        $xpath = $this->xpath((string)$this->transport->requests()[0]->getBody());
        $international = '/tns:order/tns:box[1]/tns:internationalBox/international:international';

        $this->assertSame('bpack World Business', $this->value($xpath, "{$international}/international:product"));
        $this->assertSame('US', $this->value($xpath, "{$international}/international:receiver/common:address/common:countryCode"));
        $this->assertSame('5th Avenue', $this->value($xpath, "{$international}/international:receiver/common:address/common:streetName"));
        $this->assertSame('350', $this->value($xpath, "{$international}/international:receiver/common:address/common:number"));

        // Outside Europe, the weight and value are the contents' totals
        $this->assertSame('1421', $this->value($xpath, "{$international}/international:parcelWeight"));
        $this->assertSame('32900', $this->value($xpath, "{$international}/international:customsInfo/international:parcelValue"));
        $this->assertSame('Books', $this->value($xpath, "{$international}/international:customsInfo/international:contentDescription"));
        $this->assertSame('GIFT', $this->value($xpath, "{$international}/international:customsInfo/international:shipmentType"));
        $this->assertSame('ABANDONED', $this->value($xpath, "{$international}/international:customsInfo/international:parcelReturnInstructions"));
        $this->assertSame('true', $this->value($xpath, "{$international}/international:customsInfo/international:privateAddress"));
        $this->assertSame('USD', $this->value($xpath, "{$international}/international:customsInfo/international:currency"));
        $this->assertSame(2, $xpath->query("{$international}/international:parcelContents/international:parcelContent")->length);

        $item = "{$international}/international:parcelContents/international:parcelContent[1]";
        $this->assertSame('Jeans, cotton, size S, two pai', $this->value($xpath, "{$item}/international:itemDescription"));
        $this->assertSame('620342', $this->value($xpath, "{$item}/international:hsTariffCode"));
        $this->assertSame('IT', $this->value($xpath, "{$item}/international:originOfGoods"));

        // bpack Europe Business doesn't need a customs declaration
        $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');

        $carrier->getLabels($this->shipment(['countryCode' => 'FR', 'street1' => '5 Rue de Lobau', 'city' => 'Paris', 'postalCode' => '75004']), $this->rate($carrier, 'BPACK_EUROPE_BUSINESS'));

        $xpath = $this->xpath((string)$this->transport->requests()[2]->getBody());
        $international = '/tns:order/tns:box[1]/tns:internationalBox/international:international';

        $this->assertSame('bpack Europe Business', $this->value($xpath, "{$international}/international:product"));
        $this->assertSame('1250', $this->value($xpath, "{$international}/international:parcelWeight"));
        $this->assertSame(0, $xpath->query("{$international}/international:customsInfo")->length);
    }

    public function testInternationalPickupPointLabelsSendThePointAsTheReceiversAddress(): void
    {
        $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');

        $carrier = $this->carrier();
        $carrier->getLabels($this->shipment(['countryCode' => 'FR', 'street1' => '5 Rue de Lobau', 'city' => 'Paris', 'postalCode' => '75004']), $this->rate($carrier, 'BPACK_AT_BPOST_INTERNATIONAL'), [
            'pickupPoint' => [
                'id' => '34439',
                'name' => 'Ars Informatique',
                'address' => ['street1' => 'Rue Mauconseil 38', 'postalCode' => '75001', 'city' => 'Paris', 'countryCode' => 'FR'],
            ],
        ]);

        $xpath = $this->xpath((string)$this->transport->requests()[0]->getBody());
        $atIntlPugo = '/tns:order/tns:box[1]/tns:internationalBox/international:atIntlPugo';

        $this->assertSame('bpack@bpost international', $this->value($xpath, "{$atIntlPugo}/international:product"));
        $this->assertSame('jan@example.com', $this->value($xpath, "{$atIntlPugo}/international:options/common:keepMeInformed/common:emailAddress"));
        $this->assertSame('Jan Peeters', $this->value($xpath, "{$atIntlPugo}/international:receiver/common:name"));
        $this->assertSame('Ars Informatique', $this->value($xpath, "{$atIntlPugo}/international:receiver/common:company"));
        $this->assertSame('Rue Mauconseil', $this->value($xpath, "{$atIntlPugo}/international:receiver/common:address/common:streetName"));
        $this->assertSame('OTHER', $this->value($xpath, "{$atIntlPugo}/international:customsInfo/international:shipmentType"));
        $this->assertSame('34439', $this->value($xpath, "{$atIntlPugo}/international:pugoId"));
        $this->assertSame('75001', $this->value($xpath, "{$atIntlPugo}/international:pugoAddress/common:postalCode"));
        $this->assertSame('FR', $this->value($xpath, "{$atIntlPugo}/international:pugoAddress/common:countryCode"));
    }

    public function testLabelOptionsAreBpostOptions(): void
    {
        $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');

        $carrier = $this->carrier(['costCenter' => 'Webshop', 'language' => 'FR']);
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_24H_PRO'), [
            'infoNextDay' => true,
            'infoDistributed' => ['mobilePhone' => '0470123456'],
            'signed' => true,
            'saturdayDelivery' => true,
            'automaticSecondPresentation' => false,
            'insured' => true,
            'cod' => ['amount' => 12.51, 'iban' => 'BE68 5390 0754 7034', 'bic' => 'gebabebb'],
            'requestedDeliveryDate' => new \DateTime('2026-12-14'),
            'remark' => 'Fragile, handle with care',
            'additionalCustomerReference' => 'Shop 2',
            'costCenter' => 'Warehouse',
        ]);

        $xpath = $this->xpath((string)$this->transport->requests()[0]->getBody());
        $atHome = '/tns:order/tns:box[1]/tns:nationalBox/national:atHome';
        $options = "{$atHome}/national:options";

        $this->assertSame('Warehouse', $this->value($xpath, '/tns:order/tns:costCenter'));
        $this->assertSame('FR', $xpath->query("{$options}/common:infoNextDay/@language")->item(0)->nodeValue);
        $this->assertSame('jan@example.com', $this->value($xpath, "{$options}/common:infoNextDay/common:emailAddress"));
        $this->assertSame('0470123456', $this->value($xpath, "{$options}/common:infoDistributed/common:mobilePhone"));
        $this->assertSame(1, $xpath->query("{$options}/common:signed")->length);
        $this->assertSame(1, $xpath->query("{$options}/common:saturdayDelivery")->length);
        $this->assertSame(0, $xpath->query("{$options}/common:automaticSecondPresentation")->length);
        $this->assertSame(1, $xpath->query("{$options}/common:insured/common:basicInsurance")->length);
        $this->assertSame('1251', $this->value($xpath, "{$options}/common:cod/common:codAmount"));
        $this->assertSame('BE68539007547034', $this->value($xpath, "{$options}/common:cod/common:iban"));
        $this->assertSame('GEBABEBB', $this->value($xpath, "{$options}/common:cod/common:bic"));
        $this->assertSame('2026-12-14', $this->value($xpath, "{$atHome}/national:requestedDeliveryDate"));
        $this->assertSame('Fragile, handle with care', $this->value($xpath, '/tns:order/tns:box[1]/tns:remark'));
        $this->assertSame('Shop 2', $this->value($xpath, '/tns:order/tns:box[1]/tns:additionalCustomerReference'));

        // The cost centre setting is used without the option, and additional insurance is a level
        $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_XL'), ['insured' => 3, 'fragile' => true]);

        $xpath = $this->xpath((string)$this->transport->requests()[2]->getBody());

        $this->assertSame('Webshop', $this->value($xpath, '/tns:order/tns:costCenter'));
        $this->assertSame('3', $xpath->query("{$options}/common:insured/common:additionalInsurance/@value")->item(0)->nodeValue);
        $this->assertSame(1, $xpath->query("{$options}/common:fragile")->length);

        // bpack XL sends the parcel's size in millimetres
        $this->assertSame('bpack XL', $this->value($xpath, "{$atHome}/national:product"));
        $this->assertSame('100', $this->value($xpath, "{$atHome}/national:height"));
        $this->assertSame('300', $this->value($xpath, "{$atHome}/national:length"));
        $this->assertSame('200', $this->value($xpath, "{$atHome}/national:width"));
    }

    public function testZplAndPngLabels(): void
    {
        $this->transport->queue(201)->queueFixture('bpost/label-zpl.xml');

        $carrier = $this->carrier(['labelSize' => 'A4']);
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_24H_PRO'), ['format' => 'zpl', 'reference' => 'ORDER-1003']);

        // ZPL labels are always A6
        $request = $this->transport->requests()[1];
        $this->assertSame('https://shm-rest.bpost.cloud/services/shm/123456/orders/ORDER-1003/labels/A6', (string)$request->getUri());
        $this->assertSame('application/vnd.bpost.shm-label-zpl-v5+XML', $request->getHeaderLine('Accept'));

        $label = $response->getLabels()[0];
        $this->assertSame('323299999959999826568127', $label->getTrackingNumber());
        $this->assertSame('^XA^FO50,50^A0N,40,40^FDbpost test label^FS^XZ', base64_decode($label->getLabelData()));
        $this->assertSame('application/octet-stream', $label->getLabelMime());

        // PNG labels come as one file for each box
        $this->transport->queue(201)->queueFixture('bpost/label-png-boxes.xml');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_24H_PRO'), ['format' => 'png', 'reference' => 'ORDER-1002']);

        $request = $this->transport->requests()[3];
        $this->assertSame('https://shm-rest.bpost.cloud/services/shm/123456/orders/ORDER-1002/labels/A4', (string)$request->getUri());
        $this->assertSame('application/vnd.bpost.shm-label-image-v3.4+XML', $request->getHeaderLine('Accept'));

        $labels = $response->getLabels();
        $this->assertCount(2, $labels);
        $this->assertSame(['323299901059912038326030', '323299901059912038327030'], [$labels[0]->getTrackingNumber(), $labels[1]->getTrackingNumber()]);
        $this->assertSame('image/png', $labels[1]->getLabelMime());

        // An unsupported format is refused before anything is sent
        $this->expectException(\verbb\shippy\exceptions\UnsupportedLabelFormatException::class);
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_24H_PRO'), ['format' => 'gif']);
    }

    public function testReturnLabels(): void
    {
        $this->transport->queue(201)->queueFixture('bpost/label-with-return.xml');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_24H_PRO'), ['reference' => 'ORDER-1004', 'withReturnLabels' => true, 'size' => 'A4', 'format' => 'pdf']);

        $this->assertSame('https://shm-rest.bpost.cloud/services/shm/123456/orders/ORDER-1004/labels/A4/withReturnLabels', (string)$this->transport->requests()[1]->getUri());

        $label = $response->getLabels()[0];
        $this->assertSame('323299901059912015292030', $label->getTrackingNumber());
        $this->assertSame(['323299901059912015292030'], $label->getResponse()['trackingNumbers']);
        $this->assertSame(['323299901059912015293050'], $label->getResponse()['returnTrackingNumbers']);
    }

    public function testOrderErrorsStopBeforeTheLabels(): void
    {
        $this->transport->queueFixture('bpost/invalid-selection.xml', 400, ['Content-Type' => 'application/vnd.bpost.shmFunctionalException-v1+XML']);

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_WORLD_EXPRESS_PRO'));

        $this->assertCount(1, $this->transport->requests());
        $this->assertSame([], $response->getLabels());
        $this->assertContains('Product bpack World Express Pro is not available for this account.', $response->getErrors());
        $this->assertContains('Option saturdayDelivery is not allowed for the selected product.', $response->getErrors());

        $categories = array_map(fn(Failure $failure) => $failure->getCategory(), $response->getFailures());
        $this->assertContains(Failure::CATEGORY_CARRIER, $categories);
        $this->assertContains(Failure::CATEGORY_HTTP, $categories);
    }

    public function testBusinessAndSystemExceptions(): void
    {
        $this->transport->queueFixture('bpost/business-exception.xml', 409);

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_24H_PRO'));

        $this->assertContains('The order is in CANCELLED state and cannot be modified anymore.', $response->getErrors());
        $carrierFailure = array_values(array_filter($response->getFailures(), fn(Failure $failure) => $failure->getCategory() === Failure::CATEGORY_CARRIER))[0];
        $this->assertSame('409', $carrierFailure->getCode());
        $this->assertSame(409, $carrierFailure->getStatusCode());

        // A failed label fetch keeps the order's reference, so its labels can be fetched again
        $this->transport->queue(201)->queueFixture('bpost/system-exception.xml', 500);

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_24H_PRO'), ['reference' => 'ORDER-1005']);

        $this->assertSame([], $response->getLabels());
        $this->assertSame('ORDER-1005', $response->getResponse()['reference']);
        $this->assertStringStartsWith('An unexpected error occurred while executing the request!', $response->getErrors()[0]);
    }

    public function testRejectedCredentialsAreAuthenticationFailures(): void
    {
        $this->transport->queue(401, '');

        $carrier = $this->carrier();
        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_24H_PRO'));

        $this->assertCount(1, $this->transport->requests());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
    }

    public function testLabelsNeedTheShippingManagerCredentials(): void
    {
        $this->expectException(InvalidRequestException::class);

        $carrier = $this->carrier(['passphrase' => null]);
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'BPACK_24H_PRO'));
    }

    public function testTracking(): void
    {
        $this->transport->queueFixture('bpost/tracking-delivered.xml');

        $response = $this->carrier()->getTrackingStatus(['3232 9990 1059 9120 3767 9030']);
        $request = $this->transport->lastRequest();

        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://api.parcel.bpost.cloud/services/trackedmail/item/323299901059912037679030/trackingInfo', (string)$request->getUri());
        $this->assertSame('Basic ' . base64_encode('123456:tracking-password'), $request->getHeaderLine('Authorization'));

        $tracking = $response->getTracking()[0];

        $this->assertSame([], $response->getErrors());
        $this->assertSame('323299901059912037679030', $tracking->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking->getStatus());
        $this->assertSame('DistributedNormally - regular', $tracking->getStatusDetail());
        $this->assertSame('1250', $tracking->getWeight());
        $this->assertSame('g', $tracking->getWeightUnit());

        $details = $tracking->getDetails();
        $this->assertCount(3, $details);
        $this->assertSame(Tracking::STATUS_DELIVERED, $details[0]->getStatus());
        $this->assertSame('U01', $details[0]->getStatusDetail());
        $this->assertSame('2026-12-10 10:42:13', $details[0]->getDate()->format('Y-m-d H:i:s'));
        $this->assertSame(Tracking::STATUS_OUT_FOR_DELIVERY, $details[1]->getStatus());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $details[2]->getStatus());
    }

    public function testTrackingSortsEventsByTime(): void
    {
        $this->transport->queueFixture('bpost/tracking-pickup-point.xml');

        $tracking = $this->carrier()->getTrackingStatus(['323299901059912038326030'])->getTracking()[0];

        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $tracking->getStatus());
        $this->assertSame(['T03', 'N07', 'L00', 'T00'], array_map(fn($detail) => $detail->getStatusDetail(), $tracking->getDetails()));
    }

    public function testTrackingErrorsAreKeyedByNumber(): void
    {
        $this->transport->queue(404, 'Item 323299901059912000000030 not found');
        $this->transport->queueFixture('bpost/tracking-delivered.xml');

        $response = $this->carrier()->getTrackingStatus(['323299901059912000000030', '323299901059912037679030']);

        $this->assertCount(1, $response->getTracking());
        $this->assertContains('Item 323299901059912000000030 not found', $response->getErrors());

        foreach ($response->getFailures() as $failure) {
            $this->assertSame('323299901059912000000030', $failure->getReference());
        }
    }

    /**
     * @dataProvider trackingStatusProvider
     */
    public function testTrackingStatuses(string $code, string $description, string $status): void
    {
        $xml = '<itemTracking xmlns="http://schema.post.be/tracking/v1/"><itemCode>323299901059912037679030</itemCode><stateInfo><time>2026-12-10T10:00:00+01:00</time><stateCode>' . $code . '</stateCode><stateDescription>' . $description . '</stateDescription></stateInfo></itemTracking>';
        $this->transport->queue(200, $xml);

        $this->assertSame($status, $this->carrier()->getTrackingStatus(['323299901059912037679030'])->getTracking()[0]->getStatus());
    }

    public static function trackingStatusProvider(): array
    {
        return [
            ['Z01', 'Announcement received', Tracking::STATUS_PRE_TRANSIT],
            ['A04', 'HandedIn - drop_off_customer', Tracking::STATUS_IN_TRANSIT],
            ['T00', 'Sorted - sorted_out', Tracking::STATUS_IN_TRANSIT],
            ['L00', 'BoundToRound - out_for_distribution', Tracking::STATUS_OUT_FOR_DELIVERY],
            ['T03', 'DistributedToShopNormally - regular', Tracking::STATUS_AVAILABLE_FOR_PICKUP],
            ['T03', 'DeliveredToReceiverInShop - control', Tracking::STATUS_DELIVERED],
            ['T03', 'NotPickedUpByReceiverInShop - regular', Tracking::STATUS_FAILURE],
            ['N07', 'RoutedToPickupPoint - addressee_absent', Tracking::STATUS_AVAILABLE_FOR_PICKUP],
            ['N16', 'AwaitingRepresentationNextDay - unknown_reason', Tracking::STATUS_FAILURE],
            ['N14', 'InTransfer - unspecified', Tracking::STATUS_IN_TRANSIT],
            ['B13', 'Undelivered - delivery-not-possible addressee_absent', Tracking::STATUS_FAILURE],
            ['B11', 'ItemUnclaimed - item_unclaimed', Tracking::STATUS_RETURN_TO_SENDER],
            ['S00', 'DistributedAfterBTS - regular', Tracking::STATUS_RETURN_TO_SENDER],
            ['U06', 'DistributedNormally - at_safeplace', Tracking::STATUS_DELIVERED],
            ['I58', 'DistributedNormally - forced_nb_sp', Tracking::STATUS_DELIVERED],
            ['I68', 'InExceptionHandling - item_temporarily_blocked', Tracking::STATUS_IN_TRANSIT],
            ['X99', 'Something new', Tracking::STATUS_UNKNOWN],
        ];
    }

    public function testTrackingNeedsTheTrackingPassword(): void
    {
        $this->expectException(InvalidRequestException::class);

        $this->carrier(['trackingPassword' => null])->getTrackingStatus(['323299901059912037679030']);
    }

    public function testPickupPoints(): void
    {
        $this->transport->queueFixture('bpost/geolocator-search.xml');

        $response = $this->carrier()->getPickupPoints($this->customerAddress(), [
            'deliveryDate' => new \DateTime('2026-12-14'),
        ]);

        $request = $this->transport->lastRequest();
        $query = Query::parse($request->getUri()->getQuery());

        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://pudo.bpost.cloud/Locator/', (string)$request->getUri()->withQuery(''));
        $this->assertSame('geo-api-key', $request->getHeaderLine('x-api-key'));
        $this->assertSame([
            'Function' => 'search',
            'Partner' => '123456',
            'Language' => 'NL',
            'Street' => 'Rue de la Loi',
            'Number' => '16',
            'Zone' => '1000',
            'Country' => 'BE',
            'Type' => '23',
            'Limit' => '10',
            'CheckDate' => '1',
            'CheckOpen' => '1',
            'Info' => '1',
            'IncludeBoxNumber' => '1',
            'DD' => '14-12-2026',
        ], $query);

        $points = $response->getPickupPoints();

        $this->assertSame([], $response->getErrors());
        $this->assertCount(3, $points);

        $this->assertSame('042599', $points[0]->getId());
        $this->assertSame(PickupPoint::TYPE_LOCKER, $points[0]->getType());
        $this->assertSame('PAKJESAUTOMAAT WETSTRAAT', $points[0]->getName());
        $this->assertSame('WETSTRAAT 20-22', $points[0]->getAddress()->getStreet1());
        $this->assertSame('1000', $points[0]->getAddress()->getPostalCode());
        $this->assertSame('BRUSSEL', $points[0]->getAddress()->getCity());
        $this->assertSame('BE', $points[0]->getAddress()->getCountryCode());
        $this->assertSame(50.84612, $points[0]->getLatitude());
        $this->assertSame(4.37211, $points[0]->getLongitude());
        $this->assertSame(182, $points[0]->getDistance());
        $this->assertCount(7, $points[0]->getOpeningHours());

        // Post offices close for lunch, and closed days are left out
        $this->assertSame(PickupPoint::TYPE_POST_OFFICE, $points[1]->getType());
        $this->assertSame([
            ['day' => 1, 'open' => '09:00', 'close' => '12:30'],
            ['day' => 1, 'open' => '13:30', 'close' => '17:00'],
        ], array_slice($points[1]->getOpeningHours(), 0, 2));
        $this->assertSame(['day' => 6, 'open' => '09:30', 'close' => '12:00'], array_slice($points[1]->getOpeningHours(), -1)[0]);

        $this->assertSame(PickupPoint::TYPE_SHOP, $points[2]->getType());
        $this->assertSame('2', $points[2]->getAddress()->getStreet2());
    }

    public function testPickupPointSearchOptions(): void
    {
        $carrier = $this->carrier(['language' => 'FR']);

        $this->transport->queueFixture('bpost/geolocator-search.xml');
        $carrier->getPickupPoints($this->customerAddress(), ['service' => 'BPACK_247', 'limit' => 50]);
        $query = Query::parse($this->transport->lastRequest()->getUri()->getQuery());
        $this->assertSame(['4', '20', 'FR'], [$query['Type'], $query['Limit'], $query['Language']]);

        $this->transport->queueFixture('bpost/geolocator-search.xml');
        $carrier->getPickupPoints($this->customerAddress(), ['service' => 'BPACK_AT_BPOST', 'limit' => 2]);
        $query = Query::parse($this->transport->lastRequest()->getUri()->getQuery());
        $this->assertSame('19', $query['Type']);

        $this->transport->queueFixture('bpost/geolocator-search.xml');
        $response = $carrier->getPickupPoints(new Address(['city' => 'Lille', 'countryCode' => 'FR']), ['limit' => 2]);
        $query = Query::parse($this->transport->lastRequest()->getUri()->getQuery());
        $this->assertSame(['2', 'Lille', 'FR'], [$query['Type'], $query['Zone'], $query['Country']]);
        $this->assertCount(2, $response->getPickupPoints());

        $this->transport->queueFixture('bpost/geolocator-search.xml');
        $carrier->getPickupPoints($this->customerAddress(), ['type' => 1, 'language' => 'nl']);
        $query = Query::parse($this->transport->lastRequest()->getUri()->getQuery());
        $this->assertSame(['1', 'NL'], [$query['Type'], $query['Language']]);
    }

    public function testPickupPointErrors(): void
    {
        $this->transport->queueFixture('bpost/geolocator-error.xml');

        $response = $this->carrier()->getPickupPoints($this->customerAddress());

        $this->assertSame([], $response->getPickupPoints());
        $this->assertSame(['Zone not found'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
        $this->assertSame('5', $response->getFailures()[0]->getCode());

        // Without the API key nothing is sent
        $response = $this->carrier(['geoLocatorApiKey' => null])->getPickupPoints($this->customerAddress());

        $this->assertSame(['bpost pickup points need the account ID and the GeoLocator API key.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(1, $this->transport->requests());
    }

    private function carrier(array $config = []): Bpost
    {
        return new Bpost(array_replace([
            'accountId' => '123456',
            'passphrase' => 'shm-passphrase',
            'trackingPassword' => 'tracking-password',
            'geoLocatorApiKey' => 'geo-api-key',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function rate(Bpost $carrier, string $serviceCode): Rate
    {
        return new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]);
    }

    private function customerAddress(): Address
    {
        return new Address([
            'street1' => 'Rue de la Loi 16',
            'city' => 'Bruxelles',
            'postalCode' => '1000',
            'countryCode' => 'BE',
        ]);
    }

    /**
     * A pickup point from the GeoLocator fixture, as `getPickupPoints()` returns it.
     */
    private function pickupPoint(int $index = 2): PickupPoint
    {
        $transport = new FakeTransport();
        $transport->queueFixture('bpost/geolocator-search.xml');

        return $this->carrier(['httpHandler' => $transport->handler()])->getPickupPoints($this->customerAddress())->getPickupPoints()[$index];
    }

    private function shipment(array $to = [], ?string $currency = null): Shipment
    {
        return new Shipment([
            'currency' => $currency,
            'from' => new Address([
                'companyName' => 'Shippy Test BV',
                'email' => 'shop@example.com',
                'street1' => 'Kerkstraat 12',
                'city' => 'Antwerpen',
                'postalCode' => '2000',
                'countryCode' => 'BE',
            ]),
            'to' => new Address(array_replace([
                'firstName' => 'Jan',
                'lastName' => 'Peeters',
                'email' => 'jan@example.com',
                'phone' => '+32 470 12 34 56',
                'street1' => 'Rue de la Loi 16 bte 3',
                'city' => 'Bruxelles',
                'postalCode' => '1000',
                'countryCode' => 'BE',
            ], $to)),
            'packages' => [
                new Package(['weight' => '1.25', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm', 'reference' => 'ORDER-1001-1', 'description' => 'Books']),
                new Package(['weight' => '750', 'length' => '200', 'width' => '150', 'height' => '100', 'weightUnit' => 'g', 'dimensionUnit' => 'mm']),
            ],
        ]);
    }

    private function xpath(string $xml): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadXML($xml);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('tns', 'http://schema.post.be/shm/deepintegration/v5/');
        $xpath->registerNamespace('common', 'http://schema.post.be/shm/deepintegration/v5/common');
        $xpath->registerNamespace('national', 'http://schema.post.be/shm/deepintegration/v5/national');
        $xpath->registerNamespace('international', 'http://schema.post.be/shm/deepintegration/v5/international');

        return $xpath;
    }

    private function value(DOMXPath $xpath, string $path): string
    {
        $node = $xpath->query($path)->item(0);

        return $node ? $node->nodeValue : '';
    }
}
