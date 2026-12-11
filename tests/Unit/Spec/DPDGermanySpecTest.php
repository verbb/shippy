<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\DPDGermany;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\XsdSchema;

/**
 * DPD Germany requests and the DPD Germany fixtures, checked against the data contracts in DPD's Cloud Service WSDL
 * (`cloud-stage.dpd.com/services/v1/DPDCloudService.asmx?wsdl`). Its two schemas are saved as `dpd-germany/xsd0.xsd`
 * and `dpd-germany/xsd1.xsd`. The REST API takes and returns the same contracts as JSON, with the credentials and
 * version in headers.
 *
 * DPD's documentation shows its examples only as images, so the fixtures in `tests/fixtures/dpd-germany/` are
 * written to the schema and checked against it here.
 */
class DPDGermanySpecTest extends TestCase
{
    private const SOURCE = 'https://cloud-stage.dpd.com/services/v1/DPDCloudService.asmx?wsdl';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testFixturesMatchTheSchema(): void
    {
        $xsd = $this->schema();

        $fixtures = [
            'set-order-success.json' => 'setOrderResponseType',
            'set-order-address-error.json' => 'setOrderResponseType',
            'credentials-error.json' => 'setOrderResponseType',
            'order-status-delivered.json' => 'getOrderStatusResponseType',
            'order-status-parcel-shop.json' => 'getOrderStatusResponseType',
            'order-status-no-data.json' => 'getOrderStatusResponseType',
            'parcel-shop-finder.json' => 'getParcelShopFinderResponseType',
            'parcel-shop-finder-error.json' => 'getParcelShopFinderResponseType',
        ];

        foreach ($fixtures as $fixture => $type) {
            // The validator reads JSON objects as objects
            $data = json_decode(file_get_contents(dirname(__DIR__, 2) . '/fixtures/dpd-germany/' . $fixture));
            $this->assertSame([], $xsd->validateJson($data, $type), $fixture);
        }
    }

    public function testLabelRequestsMatchTheSchema(): void
    {
        $xsd = $this->schema();
        $carrier = $this->carrier();

        $shipments = [
            $this->shipment(),
            $this->shipment(['countryCode' => 'AT', 'postalCode' => '1010', 'city' => 'Wien', 'street1' => 'Stephansplatz 1']),
            $this->shipment(['countryCode' => 'US', 'stateProvince' => 'NY', 'postalCode' => '10118', 'city' => 'New York', 'street1' => '350 5th Avenue']),
        ];

        foreach ($shipments as $shipment) {
            foreach (array_keys(DPDGermany::getServiceCodes()) as $serviceCode) {
                $this->transport->queueFixture('dpd-germany/set-order-success.json');
                $response = $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), [
                    'pickupPoint' => '1234567',
                    'format' => 'pdf',
                    'size' => 'A4',
                ]);

                $this->assertSame([], $response->getErrors(), $serviceCode);
                $this->assertRequestMatchesSchema($xsd);
            }
        }

        // Label options are Cloud Service fields, so they must still match the schema
        $this->transport->queueFixture('dpd-germany/set-order-success.json');
        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'Classic']), [
            'OrderSettings' => ['ShipDate' => '2026-12-14', 'LabelStartPosition' => 'LowerLeft'],
            'ParcelData' => ['Reference2' => 'Gift'],
            'ShipAddress' => ['Salutation' => 'Frau'],
        ]);

        $this->assertRequestMatchesSchema($xsd);
    }

    public function testServiceCodesAreShipServices(): void
    {
        $shipServices = $this->schema()->toOpenApi()['components']['schemas']['ShipServiceType']['enum'];

        foreach (array_keys(DPDGermany::getServiceCodes()) as $serviceCode) {
            $this->assertContains($serviceCode, $shipServices);
        }

        $this->assertContains('Shop_Delivery', $shipServices);
    }

    public function testDefaultSettingsAreSchemaValues(): void
    {
        $schemas = $this->schema()->toOpenApi()['components']['schemas'];
        $carrier = $this->carrier();

        $this->assertContains($carrier->getLabelSize(), $schemas['LabelSizeType']['enum']);
        $this->assertContains('PDF_A4', $schemas['LabelSizeType']['enum']);
        $this->assertContains($carrier->getLabelStartPosition(), $schemas['LabelStartPositionType']['enum']);

        // The pickup point search's default service, and the one used for returns
        $this->assertContains('ConsigneePickup', $schemas['dpdServiceType']['enum']);
        $this->assertContains('ReturnService', $schemas['dpdServiceType']['enum']);
    }

    public function testParcelShopStationTypesAreKnown(): void
    {
        // Shippy treats these as lockers and every other value as a shop
        $this->assertSame(['no_parcelstation', 'parcelstation', 'myflexbox'], $this->schema()->toOpenApi()['components']['schemas']['ParcelStationType']['enum']);
    }

    private function assertRequestMatchesSchema(XsdSchema $xsd): void
    {
        $request = $this->transport->lastRequest();
        $payload = json_decode((string)$request->getBody(), true);
        $schemas = $xsd->toOpenApi()['components']['schemas'];

        $this->assertContains($payload['OrderAction'], $schemas['OrderActionType']['enum']);
        // The validator reads JSON objects as objects
        $body = json_decode((string)$request->getBody());
        $this->assertSame([], $xsd->validateJson($body->OrderSettings, 'OrderSettingsType'));
        $this->assertSame([], $xsd->validateJson($body->OrderDataList, 'ArrayOfOrderDataType'));

        // The REST API reads the date as an `xs:dateTime`
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $payload['OrderSettings']['ShipDate']);

        // The body is the request type without the fields REST sends as headers
        $this->assertSame([], array_diff(array_keys($payload), array_keys($schemas['setOrderRequestType']['properties'])));

        foreach (['Version', 'Language', 'PartnerCredentials-Name', 'PartnerCredentials-Token', 'UserCredentials-cloudUserID', 'UserCredentials-Token'] as $header) {
            $this->assertNotSame('', $request->getHeaderLine($header), $header);
        }
    }

    private function schema(): XsdSchema
    {
        return XsdSchema::load('dpd-germany', self::SOURCE);
    }

    private function carrier(): DPDGermany
    {
        return new DPDGermany([
            'partnerName' => 'ShippyPartner',
            'partnerToken' => 'partner-token-123',
            'cloudUserId' => '123456',
            'userToken' => 'user-token-456',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function shipment(array $to = []): Shipment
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
                'email' => 'erika@example.com',
                'phone' => '+49 170 1234567',
                'street1' => 'Pariser Platz 1',
                'city' => 'Berlin',
                'postalCode' => '10117',
                'countryCode' => 'DE',
            ], $to)),
            'packages' => [
                new Package(['weight' => '2.5', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm', 'reference' => 'ORDER-1001-1', 'description' => 'Books']),
                new Package(['weight' => '31.5', 'length' => '60', 'width' => '40', 'height' => '40', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
