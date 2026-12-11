<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use stdClass;
use verbb\shippy\carriers\Colissimo;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;
use verbb\shippy\tests\Support\XsdSchema;

/**
 * Colissimo requests and fixtures, checked against the OpenAPI document Colissimo's Shipping Web Service (SLS)
 * publishes at `ws.colissimo.fr/sls-ws/SlsServiceWSRest/2.0/openapi.json` (`colissimo/sls-openapi.json`), and the
 * schemas in the Point Retrait web service's WSDL (`colissimo/PointRetrait`).
 *
 * La Poste's Suivi API publishes no spec outside its developer portal's login, so its fixtures aren't checked here.
 */
class ColissimoSpecTest extends TestCase
{
    use SpecAssertions;

    private const SLS_SOURCE = 'https://ws.colissimo.fr/sls-ws/SlsServiceWSRest/2.0/openapi.json';
    private const POINT_RETRAIT_SOURCE = 'https://ws.colissimo.fr/pointretrait-ws-cxf/PointRetraitServiceWS/2.0?wsdl';
    private const BOUNDARY = 'uuid:7c3e9f1a-2b4d-4e6f-8a1b-3c5d7e9f0a2b';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testLabelRequestsMatchTheSpec(): void
    {
        $spec = $this->sls();

        $cases = [
            [[], 'france', []],
            [['requireSignature' => true], 'outremer', ['format' => 'zpl']],
            [['apiKey' => null, 'contractNumber' => '123456', 'password' => 'secret'], 'europe', ['format' => 'pdf', 'size' => 'A4']],
            [['commercialName' => 'Exemple.fr'], 'pickup-point', ['pickupPoint' => '001234']],
        ];

        foreach ($cases as [$config, $serviceCode, $options]) {
            $this->queueLabel();

            $carrier = $this->carrier($config);
            $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options);

            $request = $this->transport->lastRequest();
            $depositDate = $this->requestPayload($request)['letter']['service']['depositDate'] ?? '';

            // The document types `depositDate` as a date-time, but its own description, the PDF spec and every example
            // send a plain `Y-m-d` date
            $this->assertRequestMatchesSpec($spec, $request, [
                sprintf('$.letter.service.depositDate: "%s" is not an RFC 3339 date-time.', $depositDate),
            ], [], 'GenerateLabelRequest');
        }
    }

    public function testLabelFixturesMatchTheSpec(): void
    {
        $spec = $this->sls();
        $validator = $spec->validator(false);

        foreach (['generate-label.txt', 'generate-label-cn23.txt'] as $fixture) {
            $content = (string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/colissimo/' . $fixture);
            $json = $this->withoutNulls($this->jsonPart($content));

            $this->assertSame([], $validator->validate($json, $spec->schema('GenerateLabelV2Response')), $fixture);
        }

        foreach (['generate-label-error.json', 'generate-label-auth-error.json'] as $fixture) {
            $json = $this->withoutNulls(json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/colissimo/' . $fixture)));

            $this->assertSame([], $validator->validate($json, $spec->schema('GenerateLabelV2Response')), $fixture);
        }
    }

    public function testPickupPointRequestsMatchTheSchema(): void
    {
        $xsd = $this->pointRetrait();

        foreach ([[[], 'FR'], [['apiKey' => null, 'contractNumber' => '123456', 'password' => 'secret'], 'BE']] as [$config, $countryCode]) {
            $this->transport->queueFixture('colissimo/point-retrait.xml', 200, ['Content-Type' => 'text/xml']);
            $this->carrier($config)->getPickupPoints(new Address(['street1' => '5 rue du Bellay', 'city' => 'Paris', 'postalCode' => '75004', 'countryCode' => $countryCode]));

            $this->assertSame([], $xsd->validateXml((string)$this->transport->lastRequest()->getBody(), 'findRDVPointRetraitAcheminement'));
        }
    }

    public function testPickupPointFixturesMatchTheSchema(): void
    {
        $xsd = $this->pointRetrait();

        foreach (['point-retrait.xml', 'point-retrait-error.xml'] as $fixture) {
            $xml = (string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/colissimo/' . $fixture);

            $this->assertSame([], $xsd->validateXml($xml, 'findRDVPointRetraitAcheminementResponse'), $fixture);
        }
    }


    // Private Methods
    // =========================================================================

    private function sls(): Spec
    {
        return Spec::load('colissimo/sls-openapi.json', self::SLS_SOURCE);
    }

    private function pointRetrait(): XsdSchema
    {
        return XsdSchema::load('colissimo/PointRetrait', self::POINT_RETRAIT_SOURCE);
    }

    private function jsonPart(string $content): mixed
    {
        foreach (explode('--' . self::BOUNDARY, $content) as $section) {
            if (str_contains($section, 'Content-ID: <jsonInfos>')) {
                return json_decode(trim(substr($section, strpos($section, "\r\n\r\n") + 4)));
            }
        }

        $this->fail('The fixture has no jsonInfos part.');
    }

    /**
     * The service sends unset fields as `null`, which the generated document doesn't mark as nullable.
     */
    private function withoutNulls(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn($item) => $this->withoutNulls($item), $value);
        }

        if (is_object($value)) {
            $result = new stdClass();

            foreach (get_object_vars($value) as $key => $item) {
                if ($item !== null) {
                    $result->$key = $this->withoutNulls($item);
                }
            }

            return $result;
        }

        return $value;
    }

    private function queueLabel(): void
    {
        $this->transport->queueFixture('colissimo/generate-label.txt', 200, ['Content-Type' => 'multipart/mixed; boundary="' . self::BOUNDARY . '"']);
    }

    private function carrier(array $config = []): Colissimo
    {
        return new Colissimo(array_merge([
            'apiKey' => 'test-api-key',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function shipment(): Shipment
    {
        $shipment = new Shipment([
            'from' => new Address([
                'companyName' => 'Boutique Exemple',
                'street1' => '10 rue de Rivoli',
                'city' => 'Paris',
                'postalCode' => '75001',
                'countryCode' => 'FR',
                'phone' => '0140000000',
            ]),
            'to' => new Address([
                'firstName' => 'Claire',
                'lastName' => 'Martin',
                'street1' => '5 rue du Bellay',
                'street2' => 'Bâtiment B',
                'city' => 'Paris',
                'postalCode' => '75004',
                'countryCode' => 'FR',
                'email' => 'claire@example.com',
                'phone' => '0612345678',
            ]),
        ]);

        $shipment->addPackage(new Package(['length' => '300', 'width' => '200', 'height' => '100', 'weight' => '1250', 'dimensionUnit' => 'mm', 'weightUnit' => 'g']));

        return $shipment;
    }
}
