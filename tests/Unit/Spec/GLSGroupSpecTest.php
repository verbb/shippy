<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\GLSGroup;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * GLS Group requests and fixtures, checked against the ShipIT-Farm API v1 and Authentication API v2 documents from
 * the GLS developer portal (`gls-group/shipit-farm.json` and `gls-group/authentication-v2.json`). GLS publishes them
 * as YAML with the media type `application/glsVersion1+json`, so they're converted to JSON with that renamed
 * `application/json`.
 *
 * The ShipIT-Farm document is generated from ShipIT's Java classes, and a few of its field names and types differ
 * from the JSON in GLS's ShipIT REST documentation and examples. Shippy follows the documentation, and the
 * differences are listed here as known mismatches.
 */
class GLSGroupSpecTest extends TestCase
{
    use SpecAssertions;

    /**
     * Addresses use the documented `ZIPCode` and `eMail`, which the document calls `Zipcode` and `Email`.
     */
    private const ADDRESS_FIELDS = ['ZIPCode', 'eMail'];

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testFixturesMatchTheSpec(): void
    {
        $spec = $this->spec();

        // A document's data is one base64 string in GLS's examples, and a list of them in the document. The routing
        // date is a date in the examples, and a date-time in the document.
        $this->assertResponseMatchesSpec($spec, 'post', '/rs/shipments', 200, $this->fixture('shipment-created.json'), [
            '$.CreatedShipment.ParcelData[0].RoutingInfo.LastRoutingDate: "2026-12-14" is not an RFC 3339 date-time.',
            '$.CreatedShipment.ParcelData[1].RoutingInfo.LastRoutingDate: "2026-12-14" is not an RFC 3339 date-time.',
            '$.CreatedShipment.PrintData[0].Data: expected array, got "JVBERi0xLjQgR0xTIGxhYmVsIDE=".',
            '$.CreatedShipment.PrintData[1].Data: expected array, got "JVBERi0xLjQgR0xTIGxhYmVsIDI=".',
        ]);

        $this->assertResponseMatchesSpec($spec, 'post', '/rs/shipments', 200, $this->fixture('shipment-created-zpl.json'), [
            '$.CreatedShipment.PrintData[0].Data: expected array, got "XlhBXkZER0xTXkZTXlha".',
        ]);

        $this->assertResponseMatchesSpec($spec, 'post', '/rs/tracking/parceldetails', 200, $this->fixture('parcel-details-delivered.json'));
        $this->assertResponseMatchesSpec($spec, 'post', '/rs/tracking/parceldetails', 200, $this->fixture('parcel-details-in-delivery.json'));

        // Opening hours are milliseconds in GLS's examples and date-time strings in the document, whose `Location`
        // has a country and postcode where the examples have coordinates
        $errors = $spec->validateResponse('post', '/rs/parcelshop/address', 200, $this->fixture('parcelshop-address.json'));

        $this->assertNotSame([], $errors);

        foreach ($errors as $error) {
            $this->assertMatchesRegularExpression('/^\$\.ParcelShop\[\d\]\.(Location\.CountryCode: is required\.|WorkingDay\[\d\]\.(OpeningHours|Breaks)\.OpeningHours\[\d\]\.(From|To): expected string, got -?\d+\.)$/', $error);
        }

        $this->assertResponseMatchesSpec($this->authSpec(), 'post', '/token', 200, $this->fixture('token.json'));
        $this->assertResponseMatchesSpec($this->authSpec(), 'post', '/token', 400, $this->fixture('token-invalid-client.json'));
    }

    public function testTokenRequestsMatchTheSpec(): void
    {
        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/parcel-details-delivered.json');

        $this->carrier()->getTrackingStatus(['ZX7KQ2M4']);

        $this->assertRequestMatchesSpec($this->authSpec(), $this->transport->requests()[0]);
    }

    public function testLabelRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();

        $labels = [
            [$this->shipment(), 'PARCEL', [], []],
            [$this->shipment(['companyName' => 'Muster GmbH', 'street2' => 'Hinterhaus', 'phone' => '030 1234567']), 'PARCEL', ['format' => 'zpl', 'resolution' => 300], []],
            [$this->shipment(['countryCode' => 'CH', 'postalCode' => '3963', 'city' => 'Crans-Montana', 'street1' => 'Route du Petit Signal 5']), 'PARCEL', [
                'Shipment' => ['IncotermCode' => '10', 'ShipmentReference' => ['ORDER-1001']],
                'format' => 'png',
            ], []],
            [$this->shipment([], [$this->package('2.5', 'ORDER-1001-1', 'Books'), $this->package('0.04')]), 'SHOP_DELIVERY', ['pickupPoint' => 'GLS_DE-2760000001'], []],
            [$this->shipment(), 'EXPRESS_1200', [
                'services' => ['service_flexdelivery', ['Deposit' => ['ServiceName' => 'service_deposit', 'PlaceOfDeposit' => 'Garage']]],
                'CustomContent' => ['HideShipperAddress' => true],
            ], []],
            [$this->shipment(), 'EXPRESS_SATURDAY_1000', [], ['sendShipperAddress' => true]],
        ];

        foreach ($labels as [$shipment, $serviceCode, $options, $config]) {
            $this->transport->queueFixture('gls-group/token.json');
            $this->transport->queueFixture('gls-group/shipment-created.json');

            $carrier = $this->carrier($config);
            $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options);

            $request = $this->transport->lastRequest();
            $payload = $this->requestPayload($request);
            $known = $this->addressMismatches('$.Shipment.Consignee.Address', $payload['Shipment']['Consignee']['Address']);

            if (isset($payload['Shipment']['Shipper']['Address'])) {
                $known = array_merge($known, $this->addressMismatches('$.Shipment.Shipper.Address', $payload['Shipment']['Shipper']['Address']));
            }

            $this->assertRequestMatchesSpec($spec, $request, $known);
        }
    }

    public function testTrackingRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/parcel-details-delivered.json');
        $this->transport->queueFixture('gls-group/parcel-details-in-delivery.json');

        $this->carrier()->getTrackingStatus(['ZX7KQ2M4', '500170625038']);

        [, $trackId, $parcelNumber] = $this->transport->requests();

        $this->assertRequestMatchesSpec($spec, $trackId);
        $this->assertRequestMatchesSpec($spec, $parcelNumber);
    }

    public function testPickupPointRequestsMatchTheSpec(): void
    {
        $spec = $this->spec();
        $carrier = $this->carrier();

        $this->transport->queueFixture('gls-group/token.json');
        $this->transport->queueFixture('gls-group/parcelshop-address.json');
        $this->transport->queueFixture('gls-group/parcelshop-address.json');
        $this->transport->queueFixture('gls-group/parcelshop-address.json');

        $carrier->getPickupPoints($this->recipient(), ['limit' => 5, 'radius' => 2500]);

        // The postcode is `ZIPCode` in GLS's docs and `Zipcode` in the document
        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest(), ['$.ZIPCode: is not defined in the spec.']);

        $carrier->getPickupPoints($this->recipient(), ['latitude' => 52.5163, 'longitude' => 13.3777]);
        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());

        // GLS's docs add `ParcelShopType` and `PartnerIDs`, which the document doesn't have
        $carrier->getPickupPoints($this->recipient(), ['latitude' => 52.5163, 'longitude' => 13.3777, 'type' => 'locker', 'partnerIds' => ['GLS_DE']]);
        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest(), ['$.ParcelShopType: is not defined in the spec.', '$.PartnerIDs: is not defined in the spec.']);
    }

    public function testServicesAndFormatsAreSpecValues(): void
    {
        $schemas = $this->spec()->getDocument()['components']['schemas'];

        foreach (GLSGroup::SERVICES as [$product]) {
            $this->assertContains($product, $schemas['Shipment']['properties']['Product']['enum']);
        }

        foreach (['NONE', 'ZPL_200', 'ZPL_300'] as $templateSet) {
            $this->assertContains($templateSet, $schemas['ReturnLabels']['properties']['TemplateSet']['enum']);
        }

        foreach (['PDF', 'PNG', 'ZEBRA'] as $labelFormat) {
            $this->assertContains($labelFormat, $schemas['ReturnLabels']['properties']['LabelFormat']['enum']);
        }

        $servers = array_column($this->spec()->getDocument()['servers'], 'url');

        $this->assertSame(['https://api.gls-group.net/shipit-farm/v1/backend', 'https://api-sandbox.gls-group.net/shipit-farm/v1/backend'], $servers);
    }


    // Private Methods
    // =========================================================================

    private function spec(): Spec
    {
        return Spec::load('gls-group/shipit-farm.json', 'the GLS developer portal (https://dev-portal.gls-group.net, ShipIT-Farm API v1, YAML with media types renamed application/json)');
    }

    private function authSpec(): Spec
    {
        return Spec::load('gls-group/authentication-v2.json', 'the GLS developer portal (https://dev-portal.gls-group.net, Authentication API v2, YAML with media types renamed application/json)');
    }

    private function addressMismatches(string $path, array $address): array
    {
        $known = [];

        foreach (self::ADDRESS_FIELDS as $field) {
            if (isset($address[$field])) {
                $known[] = "{$path}.{$field}: is not defined in the spec.";
            }
        }

        return $known;
    }

    private function fixture(string $name): mixed
    {
        return json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/gls-group/' . $name));
    }

    private function carrier(array $config = []): GLSGroup
    {
        static $count = 0;

        return new GLSGroup(array_merge([
            'clientId' => 'spec-client-' . ++$count,
            'clientSecret' => 'client-secret',
            'contactId' => '276a1b2c3d',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function recipient(array $to = []): Address
    {
        return new Address(array_merge([
            'firstName' => 'Erika',
            'lastName' => 'Mustermann',
            'email' => 'erika@example.com',
            'street1' => 'Pariser Platz 1',
            'city' => 'Berlin',
            'postalCode' => '10117',
            'countryCode' => 'DE',
        ], $to));
    }

    private function shipment(array $to = [], ?array $packages = null): Shipment
    {
        return new Shipment([
            'from' => new Address([
                'companyName' => 'Shippy Shop',
                'firstName' => 'Shippy',
                'lastName' => 'Test',
                'email' => 'shop@example.com',
                'street1' => 'Kölner Straße 3',
                'city' => 'Eschborn',
                'postalCode' => '65760',
                'countryCode' => 'DE',
            ]),
            'to' => $this->recipient($to),
            'packages' => $packages ?? [$this->package('1.25')],
        ]);
    }

    private function package(string $weight, string $reference = '', string $description = ''): Package
    {
        return new Package(['weight' => $weight, 'weightUnit' => 'kg', 'dimensionUnit' => 'cm', 'reference' => $reference, 'description' => $description]);
    }
}
