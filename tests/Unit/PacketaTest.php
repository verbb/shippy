<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use SimpleXMLElement;
use verbb\shippy\carriers\Packeta;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Label;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;

class PacketaTest extends TestCase
{
    private const API_PASSWORD = '0123456789abcdef0123456789abcdef';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRatesNeedAPriceTable(): void
    {
        $carrier = $this->carrier();

        $this->assertFalse($carrier->canFetchRates());

        $response = $carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame([], $this->transport->requests());
    }

    public function testRatesComeFromThePriceTableInTheSendersCurrency(): void
    {
        $carrier = $this->carrier([
            'priceTable' => [
                'rows' => [
                    ['service' => 'pickup-point', 'countries' => ['domestic'], 'maxWeight' => 5, 'price' => 79],
                    ['service' => 'home-delivery', 'countries' => ['domestic'], 'maxWeight' => 5, 'price' => 109],
                    ['service' => 'pickup-point', 'countries' => ['SK'], 'maxWeight' => 5, 'price' => 129],
                    ['service' => 'unknown-service', 'countries' => ['domestic'], 'maxWeight' => 5, 'price' => 1],
                ],
            ],
        ]);

        $this->assertTrue($carrier->canFetchRates());

        $rates = $carrier->getRates($this->shipment())->getRates();

        $this->assertSame(['pickup-point', 'home-delivery'], array_map(fn(Rate $rate) => $rate->getServiceCode(), $rates));
        $this->assertSame('CZK', $rates[0]->getCurrency());
        $this->assertSame([], $this->transport->requests());
    }

    public function testCapabilities(): void
    {
        $carrier = $this->carrier();

        $this->assertTrue($carrier->canFetchPickupPoints());
        $this->assertTrue($carrier->isPickupPointService('pickup-point'));
        $this->assertFalse($carrier->isPickupPointService('home-delivery'));
        $this->assertSame([Label::FORMAT_PDF, Label::FORMAT_ZPL], $carrier->getAvailableLabelFormats());
        $this->assertSame('https://tracking.packeta.com/en/?id=4154090000', Packeta::getTrackingUrl('Z 415 4090 000'));
    }

    public function testApiKeyIsTheStartOfTheApiPassword(): void
    {
        $this->assertSame('0123456789abcdef', $this->carrier()->getApiKey());
        $this->assertSame('fedcba9876543210', $this->carrier(['apiKey' => 'fedcba9876543210'])->getApiKey());
    }

    public function testPickupPointLabelNeedsAPoint(): void
    {
        $carrier = $this->carrier();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame([], $this->transport->requests());
    }

    public function testPickupPointLabelIsSentToThePoint(): void
    {
        $carrier = $this->carrier(['senderLabel' => 'my-eshop']);
        $this->transport->queueFixture('packeta/create-packet.xml');
        $this->transport->queueFixture('packeta/label-pdf.xml');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'), [
            'pickupPoint' => new PickupPoint(['id' => '8292']),
        ]);

        $this->assertSame([], $response->getErrors());
        $this->assertCount(1, $response->getLabels());

        $requests = $this->transport->requests();
        $this->assertCount(2, $requests);
        $this->assertSame('POST', $requests[0]->getMethod());
        $this->assertSame('https://www.zasilkovna.cz/api/rest', (string)$requests[0]->getUri());

        $packet = $this->body($requests[0]);
        $this->assertSame('createPacket', $packet->getName());
        $this->assertSame(self::API_PASSWORD, (string)$packet->apiPassword);

        $attributes = $packet->packetAttributes;
        $this->assertSame('8292', (string)$attributes->addressId);
        $this->assertSame('Jana', (string)$attributes->name);
        $this->assertSame('Nováková', (string)$attributes->surname);
        $this->assertSame('jana@example.com', (string)$attributes->email);
        $this->assertSame('+420777123456', (string)$attributes->phone);
        $this->assertSame('CZK', (string)$attributes->currency);
        $this->assertSame('1250.00', (string)$attributes->value);
        $this->assertSame('1.500', (string)$attributes->weight);
        $this->assertSame('my-eshop', (string)$attributes->eshop);
        $this->assertSame('ORDER-1001', (string)$attributes->number);
        $this->assertSame(['300', '200', '100'], [(string)$attributes->size->length, (string)$attributes->size->width, (string)$attributes->size->height]);
        $this->assertCount(0, $attributes->street);
        $this->assertCount(0, $attributes->zip);

        $label = $this->body($requests[1]);
        $this->assertSame('packetLabelPdf', $label->getName());
        $this->assertSame('4154090000', (string)$label->packetId);
        $this->assertSame('A6 on A6', (string)$label->format);
        $this->assertSame('0', (string)$label->offset);

        $result = $response->getLabels()[0];
        $this->assertSame('Z4154090000', $result->getTrackingNumber());
        $this->assertSame('4154090000', $result->getLabelId());
        $this->assertSame('application/pdf', $result->getLabelMime());
        $this->assertStringStartsWith('%PDF-1.7', base64_decode($result->getLabelData()));
    }

    public function testPickupPointCanBeAnArrayOrId(): void
    {
        $carrier = $this->carrier();

        foreach ([['id' => 4021, 'name' => 'Praha 4'], 4021, '4021'] as $pickupPoint) {
            $this->queueLabel();
            $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'), ['pickupPoint' => $pickupPoint]);
            $requests = $this->transport->requests();

            $this->assertSame('4021', (string)$this->body($requests[count($requests) - 2])->packetAttributes->addressId);
        }
    }

    public function testHomeDeliveryUsesTheCarrierLabel(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/create-packet.xml');
        $this->transport->queueFixture('packeta/courier-number.xml');
        $this->transport->queueFixture('packeta/courier-label-pdf.xml');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'), [
            'pickupPoint' => '8292',
        ]);

        $this->assertSame([], $response->getErrors());

        $requests = $this->transport->requests();
        $attributes = $this->body($requests[0])->packetAttributes;

        // Home delivery goes to Packeta's carrier for the country, and ignores a pickup point
        $this->assertSame('106', (string)$attributes->addressId);
        $this->assertSame('Na Pankráci', (string)$attributes->street);
        $this->assertSame('969/97', (string)$attributes->houseNumber);
        $this->assertSame('Praha', (string)$attributes->city);
        $this->assertSame('14000', (string)$attributes->zip);

        $this->assertSame('packetCourierNumber', $this->body($requests[1])->getName());
        $this->assertSame('4154090000', (string)$this->body($requests[1])->packetId);

        $label = $this->body($requests[2]);
        $this->assertSame('packetCourierLabelPdf', $label->getName());
        $this->assertSame('DR4362230958U', (string)$label->courierNumber);
        $this->assertStringContainsString('carrier label', base64_decode($response->getLabels()[0]->getLabelData()));
    }

    public function testHomeDeliveryFallsBackToPacketasLabel(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/create-packet.xml');
        $this->transport->queueFixture('packeta/not-supported-fault.xml');
        $this->transport->queueFixture('packeta/label-pdf.xml');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'));

        $this->assertSame([], $response->getErrors());
        $this->assertSame([], $response->getFailures());
        $this->assertSame(['createPacket', 'packetCourierNumber', 'packetLabelPdf'], $this->methods());
        $this->assertCount(1, $response->getLabels());
    }

    public function testHomeDeliveryFallsBackWhenTheCarrierHasNoZplLabel(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/create-packet.xml');
        $this->transport->queueFixture('packeta/courier-number.xml');
        $this->transport->queueFixture('packeta/not-supported-fault.xml');
        $this->transport->queueFixture('packeta/label-zpl.xml');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'), ['format' => 'zpl']);

        $this->assertSame([], $response->getErrors());
        $this->assertSame(['createPacket', 'packetCourierNumber', 'packetCourierLabelZpl', 'packetLabelZpl'], $this->methods());
        $this->assertSame('203', (string)$this->body($this->transport->requests()[2])->dpi);
    }

    public function testPacketaLabelCanBeChosenForHomeDelivery(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'home-delivery'), ['labelType' => 'packeta']);

        $this->assertSame([], $response->getErrors());
        $this->assertSame(['createPacket', 'packetLabelPdf'], $this->methods());
        $this->assertCount(0, $this->body($this->transport->requests()[0])->packetAttributes->labelType);
    }

    public function testHomeDeliveryNeedsACarrierIdForTheCountry(): void
    {
        $carrier = $this->carrier();
        $shipment = $this->shipment(['countryCode' => 'HU', 'city' => 'Budapest', 'postalCode' => '1051', 'street1' => 'Október 6. utca 7']);

        $response = $carrier->getLabels($shipment, $this->rate($carrier, 'home-delivery'));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertStringContainsString('HU', $response->getErrors()[0]);
        $this->assertSame([], $this->transport->requests());

        $carrier = $this->carrier(['homeDeliveryCarrierIds' => ['hu' => 4159, 'CZ' => '999']]);
        $this->assertSame(['CZ' => '999', 'SK' => '131', 'HU' => '4159'], $carrier->getHomeDeliveryCarrierIds());

        $this->transport->queueFixture('packeta/create-packet.xml');
        $this->transport->queueFixture('packeta/not-supported-fault.xml');
        $this->transport->queueFixture('packeta/label-pdf.xml');

        $response = $carrier->getLabels($shipment, $this->rate($carrier, 'home-delivery'));

        $this->assertSame([], $response->getErrors());
        $attributes = $this->body($this->transport->requests()[0])->packetAttributes;
        $this->assertSame('4159', (string)$attributes->addressId);
        $this->assertSame('Október 6. utca', (string)$attributes->street);
        $this->assertSame('7', (string)$attributes->houseNumber);
    }

    public function testAnAddressIdOptionReplacesTheDestination(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        // A partner carrier's own pick-up point, such as a locker of another network
        $response = $carrier->getLabels($this->shipment(['countryCode' => 'HU']), $this->rate($carrier, 'home-delivery'), [
            'addressId' => '32970',
            'carrierPickupPoint' => 'HU-1234',
            'labelType' => 'packeta',
        ]);

        $this->assertSame([], $response->getErrors());
        $attributes = $this->body($this->transport->requests()[0])->packetAttributes;
        $this->assertSame('32970', (string)$attributes->addressId);
        $this->assertSame('HU-1234', (string)$attributes->carrierPickupPoint);
    }

    public function testLabelOptionsAreMergedIntoThePacket(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'), [
            'pickupPoint' => '4021',
            'number' => 'WEB-55',
            'cod' => '1250',
            'note' => 'Fragile & handle <with> care',
            'adultContent' => 1,
            'items' => [
                'item' => [
                    ['attributes' => ['attribute' => [['key' => 'productName', 'value' => 'Mug']]]],
                    ['attributes' => ['attribute' => [['key' => 'productName', 'value' => 'Plate']]]],
                ],
            ],
        ]);

        $attributes = $this->body($this->transport->requests()[0])->packetAttributes;
        $this->assertSame('WEB-55', (string)$attributes->number);
        $this->assertSame('1250', (string)$attributes->cod);
        $this->assertSame('Fragile & handle <with> care', (string)$attributes->note);
        $this->assertSame('1', (string)$attributes->adultContent);
        $this->assertCount(2, $attributes->items->item);
        $this->assertSame('Plate', (string)$attributes->items->item[1]->attributes->attribute->value);
    }

    public function testOrderNumberIsMadeWhenThePackageHasNone(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();
        $this->queueLabel();

        $shipment = $this->shipment([], [$this->package(''), $this->package('A-very-long-order-reference-1234567890')]);
        $carrier->getLabels($shipment, $this->rate($carrier, 'pickup-point'), ['pickupPoint' => '4021']);

        $requests = $this->transport->requests();
        $this->assertMatchesRegularExpression('/^\d{6}-[0-9a-f]{8}-1$/', (string)$this->body($requests[0])->packetAttributes->number);
        $this->assertSame('A-very-long-order-refere', (string)$this->body($requests[2])->packetAttributes->number);
    }

    public function testEachPackageIsItsOwnPacket(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();
        $this->queueLabel();

        $response = $carrier->getLabels($this->shipment([], [$this->package(), $this->package()]), $this->rate($carrier, 'pickup-point'), ['pickupPoint' => '4021']);

        $this->assertCount(2, $response->getLabels());
        $this->assertSame(['createPacket', 'packetLabelPdf', 'createPacket', 'packetLabelPdf'], $this->methods());
    }

    public function testNamesAreSplitWhenNeeded(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();
        $this->queueLabel();

        $carrier->getLabels($this->shipment(['firstName' => 'Jana Marie Nováková', 'lastName' => '']), $this->rate($carrier, 'pickup-point'), ['pickupPoint' => '4021']);
        $carrier->getLabels($this->shipment(['firstName' => '', 'lastName' => '', 'companyName' => 'Kavárna Slávie']), $this->rate($carrier, 'pickup-point'), ['pickupPoint' => '4021']);

        $requests = $this->transport->requests();
        $first = $this->body($requests[0])->packetAttributes;
        $this->assertSame(['Jana Marie', 'Nováková'], [(string)$first->name, (string)$first->surname]);

        $second = $this->body($requests[2])->packetAttributes;
        $this->assertSame(['Kavárna', 'Slávie', 'Kavárna Slávie'], [(string)$second->name, (string)$second->surname, (string)$second->company]);
    }

    public function testZplLabels(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/create-packet.xml');
        $this->transport->queueFixture('packeta/label-zpl.xml');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'), [
            'pickupPoint' => '4021',
            'format' => 'zpl',
            'resolution' => 300,
        ]);

        $this->assertSame([], $response->getErrors());

        $request = $this->body($this->transport->requests()[1]);
        $this->assertSame('packetLabelZpl', $request->getName());
        $this->assertSame('300', (string)$request->dpi);

        $label = $response->getLabels()[0];
        $zpl = base64_decode($label->getLabelData());
        $this->assertStringStartsWith('^XA', $zpl);
        $this->assertStringContainsString('^FDJan Nov&k\&^FS', $zpl);
        $this->assertSame('application/octet-stream', $label->getLabelMime());
    }

    public function testPdfOnA4AndPacketaFormats(): void
    {
        $carrier = $this->carrier();
        $this->queueLabel();
        $this->queueLabel();

        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'), ['pickupPoint' => '4021', 'format' => 'pdf', 'size' => 'A4']);
        $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'), ['pickupPoint' => '4021', 'format' => 'pdf', 'labelFormat' => '105x35mm on A4']);

        $requests = $this->transport->requests();
        $this->assertSame('A6 on A4', (string)$this->body($requests[1])->format);
        $this->assertSame('105x35mm on A4', (string)$this->body($requests[3])->format);
    }

    public function testRejectedAttributesAreReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/create-packet-attributes-fault.xml');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'), ['pickupPoint' => '1']);

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['addressId: Unknown addressId.', 'phone: Invalid phone number.'], $response->getErrors());
        $this->assertCount(2, $response->getFailures());
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[0]->getCategory());
        $this->assertSame('PacketAttributesFault', $response->getFailures()[0]->getCode());
        $this->assertCount(1, $this->transport->requests());
    }

    public function testIncorrectPasswordIsAnAuthenticationFailure(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/incorrect-api-password.xml');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'), ['pickupPoint' => '4021']);

        $this->assertSame(['IncorrectApiPasswordFault: Incorrect API password.'], $response->getErrors());
        $this->assertCount(1, $response->getFailures());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
    }

    public function testFailedLabelStillReportsTheTrackingNumber(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/create-packet.xml');
        $this->transport->queueFixture('packeta/packet-id-fault.xml');

        $response = $carrier->getLabels($this->shipment(), $this->rate($carrier, 'pickup-point'), ['pickupPoint' => '4021']);

        $this->assertSame([], $response->getLabels());
        $this->assertSame(['PacketIdFault: Packet ID is not valid.'], $response->getErrors());
        $this->assertSame('Z4154090000', $response->getFailures()[0]->getReference());
    }

    public function testTrackingIsNewestFirst(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/tracking.xml');

        $response = $carrier->getTrackingStatus(['Z 415 4090 000']);

        $this->assertSame([], $response->getErrors());

        $request = $this->body($this->transport->lastRequest());
        $this->assertSame('packetTracking', $request->getName());
        $this->assertSame('4154090000', (string)$request->packetId);

        $tracking = $response->getTracking()[0];
        $this->assertSame('Z 415 4090 000', $tracking->getTrackingNumber());
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking->getStatus());
        $this->assertSame('Delivered', $tracking->getStatusDetail());

        $details = $tracking->getDetails();
        $this->assertCount(5, $details);
        $this->assertSame('Zásilka byla vydána.', $details[0]->getDescription());
        $this->assertSame(Tracking::STATUS_DELIVERED, $details[0]->getStatus());
        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $details[1]->getStatus());
        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $details[4]->getStatus());
        $this->assertSame('2022-01-10T15:34:06+01:00', $details[0]->getDate()->format('c'));
    }

    public function testTrackingWithOneRecord(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/tracking-received.xml');

        $tracking = $carrier->getTrackingStatus(['Z4154090000'])->getTracking()[0];

        $this->assertSame(Tracking::STATUS_PRE_TRANSIT, $tracking->getStatus());
        $this->assertCount(1, $tracking->getDetails());
    }

    public function testUnknownStatusKeepsTheEarlierStatus(): void
    {
        $carrier = $this->carrier();
        $this->transport->queue(200, $this->trackingXml([
            ['2026-12-10T09:15:00', 5, 'ready for pickup'],
            ['2026-12-11T09:15:00', 999, 'unknown'],
        ]));
        $this->transport->queue(200, $this->trackingXml([
            ['2026-12-10T09:15:00', 2, 'arrived'],
            ['2026-12-11T10:00:00', 9, 'posted back'],
        ]));
        $this->transport->queue(200, $this->trackingXml([
            ['2026-12-10T09:15:00', 16, 'delivery attempt'],
        ]));

        $tracking = $carrier->getTrackingStatus(['Z1', 'Z2', 'Z3'])->getTracking();

        $this->assertSame(Tracking::STATUS_AVAILABLE_FOR_PICKUP, $tracking[0]->getStatus());
        $this->assertSame(Tracking::STATUS_RETURN_TO_SENDER, $tracking[1]->getStatus());
        $this->assertSame(Tracking::STATUS_FAILURE, $tracking[2]->getStatus());
    }

    public function testUnknownPacketIsNotFound(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/packet-id-fault.xml');
        $this->transport->queueFixture('packeta/tracking.xml');

        $response = $carrier->getTrackingStatus(['Z9999999999', 'Z4154090000']);

        $this->assertSame([], $response->getErrors());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $response->getTracking()[0]->getStatus());
        $this->assertSame(Tracking::STATUS_DELIVERED, $response->getTracking()[1]->getStatus());
    }

    public function testTrackingReportsAWrongPassword(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/incorrect-api-password.xml');

        $response = $carrier->getTrackingStatus(['Z4154090000']);

        $this->assertSame([], $response->getTracking());
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
        $this->assertSame('Z4154090000', $response->getFailures()[0]->getReference());
    }

    public function testPickupPointsAreOrderedByPostcode(): void
    {
        $carrier = $this->carrier();
        $this->queueFeeds();

        $response = $carrier->getPickupPoints(new Address(['postalCode' => '14000', 'city' => 'Praha', 'countryCode' => 'CZ']), [
            'language' => 'cs',
        ]);

        $this->assertSame([], $response->getErrors());

        $requests = $this->transport->requests();
        $this->assertSame('GET', $requests[0]->getMethod());
        $this->assertSame('https://pickup-point.api.packeta.com/v5/0123456789abcdef/branch.json?lang=cs', (string)$requests[0]->getUri());
        $this->assertSame('https://pickup-point.api.packeta.com/v5/0123456789abcdef/box.json?lang=cs', (string)$requests[1]->getUri());

        // Hidden points and points that aren't taking packets are left out, as are other countries
        $points = $response->getPickupPoints();
        $this->assertSame(['4021', '8292', '18579', '12'], array_map(fn(PickupPoint $point) => $point->getId(), $points));

        $this->assertSame(PickupPoint::TYPE_SHOP, $points[0]->getType());
        $this->assertSame('Praha 4, Na Pankráci 969/97 (Trafika)', $points[0]->getName());
        $this->assertSame('Na Pankráci 969/97', $points[0]->getAddress()->getStreet1());
        $this->assertSame('14000', $points[0]->getAddress()->getPostalCode());
        $this->assertSame('CZ', $points[0]->getAddress()->getCountryCode());
        $this->assertSame(50.05741, $points[0]->getLatitude());
        $this->assertNull($points[0]->getDistance());

        $this->assertSame(PickupPoint::TYPE_LOCKER, $points[1]->getType());
        $this->assertCount(7, $points[1]->getOpeningHours());
        $this->assertSame(['day' => 1, 'open' => '00:00', 'close' => '23:59'], $points[1]->getOpeningHours()[0]);

        $this->assertSame([
            ['day' => 1, 'open' => '08:30', 'close' => '18:30'],
            ['day' => 2, 'open' => '08:30', 'close' => '18:30'],
            ['day' => 3, 'open' => '08:00', 'close' => '12:00'],
            ['day' => 3, 'open' => '12:45', 'close' => '16:30'],
            ['day' => 4, 'open' => '08:30', 'close' => '18:30'],
            ['day' => 5, 'open' => '08:30', 'close' => '18:30'],
            ['day' => 6, 'open' => '08:30', 'close' => '14:00'],
        ], $points[3]->getOpeningHours());

        $this->assertCount(4, $response->getResponse()['points']);
    }

    public function testPickupPointsNearCoordinates(): void
    {
        $carrier = $this->carrier(['apiKey' => 'fedcba9876543210']);
        $this->queueFeeds();

        $points = $carrier->getPickupPoints(new Address(['countryCode' => 'CZ']), [
            'latitude' => 50.0240,
            'longitude' => 14.4270,
            'maxDistance' => 5000,
            'limit' => 2,
        ])->getPickupPoints();

        $this->assertStringContainsString('/fedcba9876543210/branch.json', (string)$this->transport->requests()[0]->getUri());
        $this->assertSame(['8292', '4021'], array_map(fn(PickupPoint $point) => $point->getId(), $points));
        $this->assertLessThan(100, $points[0]->getDistance());
        $this->assertGreaterThan(3000, $points[1]->getDistance());
    }

    public function testPickupPointsCanBeFiltered(): void
    {
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/boxes.json', 200, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('packeta/branches.json', 200, ['Content-Type' => 'application/json']);

        $boxes = $carrier->getPickupPoints(new Address(['postalCode' => '19000', 'countryCode' => 'CZ']), ['type' => 'box'])->getPickupPoints();
        $this->assertSame(['18579', '8292'], array_map(fn(PickupPoint $point) => $point->getId(), $boxes));
        $this->assertStringContainsString('/box.json', (string)$this->transport->requests()[0]->getUri());

        // The Prague branch takes up to 10 kg
        $heavy = $carrier->getPickupPoints(new Address(['postalCode' => '14000', 'countryCode' => 'CZ']), ['type' => 'branch', 'weight' => 12])->getPickupPoints();
        $this->assertSame(['12'], array_map(fn(PickupPoint $point) => $point->getId(), $heavy));
        $this->assertCount(2, $this->transport->requests());
    }

    public function testPickupPointFeedErrorsAreReported(): void
    {
        $carrier = $this->carrier();
        $this->transport->queue(401, 'Invalid API key.');
        $this->transport->queueFixture('packeta/boxes.json', 200, ['Content-Type' => 'application/json']);

        $response = $carrier->getPickupPoints(new Address(['postalCode' => '14000', 'countryCode' => 'CZ']));

        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $response->getFailures()[0]->getCategory());
        $this->assertCount(2, $response->getPickupPoints());
    }

    private function carrier(array $settings = []): Packeta
    {
        return new Packeta(array_merge([
            'apiPassword' => self::API_PASSWORD,
            'httpHandler' => $this->transport->handler(),
        ], $settings));
    }

    private function queueLabel(): void
    {
        $this->transport->queueFixture('packeta/create-packet.xml');
        $this->transport->queueFixture('packeta/label-pdf.xml');
    }

    private function queueFeeds(): void
    {
        $this->transport->queueFixture('packeta/branches.json', 200, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('packeta/boxes.json', 200, ['Content-Type' => 'application/json']);
    }

    private function trackingXml(array $records): string
    {
        $xml = '<response><status>ok</status><result>';

        foreach ($records as [$dateTime, $code, $text]) {
            $xml .= "<record><dateTime>{$dateTime}</dateTime><statusCode>{$code}</statusCode><codeText>{$text}</codeText><statusText>{$text}</statusText><branchId>0</branchId><destinationBranchId>0</destinationBranchId><externalTrackingCode></externalTrackingCode></record>";
        }

        return $xml . '</result></response>';
    }

    private function body(RequestInterface $request): SimpleXMLElement
    {
        return new SimpleXMLElement((string)$request->getBody());
    }

    private function methods(): array
    {
        return array_map(fn(RequestInterface $request) => $this->body($request)->getName(), $this->transport->requests());
    }

    private function rate(Packeta $carrier, string $serviceCode): Rate
    {
        return new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]);
    }

    private function package(string $reference = 'ORDER-1001'): Package
    {
        return new Package([
            'length' => '300', 'width' => '200', 'height' => '100', 'weight' => '1500',
            'price' => '1250', 'dimensionUnit' => 'mm', 'weightUnit' => 'g', 'reference' => $reference,
        ]);
    }

    private function shipment(array $to = [], ?array $packages = null): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'firstName' => 'Petr', 'lastName' => 'Svoboda', 'companyName' => 'Test Store', 'street1' => 'Vinohradská 12',
                'city' => 'Praha', 'postalCode' => '120 00', 'countryCode' => 'CZ', 'phone' => '+420777000111',
                'email' => 'store@example.com',
            ]),
            'to' => new Address(array_merge([
                'firstName' => 'Jana', 'lastName' => 'Nováková', 'street1' => 'Na Pankráci 969/97',
                'city' => 'Praha', 'postalCode' => '140 00', 'countryCode' => 'CZ', 'phone' => '+420777123456',
                'email' => 'jana@example.com',
            ], $to)),
            'packages' => $packages ?? [$this->package()],
        ]);
    }
}
