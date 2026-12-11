<?php
namespace verbb\shippy\tests\Unit\Spec;

use DOMDocument;
use DOMElement;
use DOMXPath;
use LibXMLError;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use verbb\shippy\carriers\Packeta;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;

/**
 * Packeta requests and the Packeta fixtures, checked against Packeta's SOAP WSDL (`www.zasilkovna.cz/api/soap.wsdl`),
 * saved as `packeta/soap.wsdl`. Packeta's REST API takes the same methods and data types as XML, with the method as
 * the root element and its message parts as child elements, and answers with the result inside a `response`.
 *
 * The pick-up point feeds have no schema, so their requests and fixtures are checked against Packeta's branch export
 * page, saved as `packeta/raw/pick-up-point-selection_branch-export-v5.mdx`.
 */
class PacketaSpecTest extends TestCase
{
    private const SOURCE = 'https://www.zasilkovna.cz/api/soap.wsdl';
    private const DOCS_SOURCE = 'https://github.com/Packeta/api-documentation';
    private const NAMESPACE = 'http://www.zasilkovna.cz/api/soap.wsdl';
    private const XS = 'http://www.w3.org/2001/XMLSchema';
    private const WSDL = 'http://schemas.xmlsoap.org/wsdl/';

    /**
     * REST names the attributes part of `createPacket` after its type, as in all of Packeta's REST examples.
     */
    private const REST_PART_NAMES = [
        'createPacket' => ['packetAttributes' => 'attributes'],
    ];

    /**
     * Parts Packeta's method reference leaves out. `packetLabelZpl` documents only the packet ID and resolution.
     */
    private const OPTIONAL_PARTS = [
        'packetLabelZpl' => ['format'],
    ];

    private FakeTransport $transport;
    private static ?string $schemaFile = null;
    private static array $messages = [];

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$schemaFile !== null && is_file(self::$schemaFile)) {
            unlink(self::$schemaFile);
        }

        self::$schemaFile = null;
        self::$messages = [];
    }

    public function testLabelRequestsMatchTheWsdl(): void
    {
        $this->loadWsdl();
        $carrier = $this->carrier();

        $flows = [
            ['pickup-point', ['pickupPoint' => '4021'], ['create-packet.xml', 'label-pdf.xml']],
            ['pickup-point', ['pickupPoint' => '4021', 'format' => 'pdf', 'size' => 'A4'], ['create-packet.xml', 'label-pdf.xml']],
            ['pickup-point', ['pickupPoint' => '4021', 'format' => 'zpl', 'resolution' => 300], ['create-packet.xml', 'label-zpl.xml']],
            ['home-delivery', [], ['create-packet.xml', 'courier-number.xml', 'courier-label-pdf.xml']],
            ['home-delivery', ['format' => 'zpl'], ['create-packet.xml', 'courier-number.xml', 'label-zpl.xml']],
            ['home-delivery', [], ['create-packet.xml', 'not-supported-fault.xml', 'label-pdf.xml']],
            ['home-delivery', ['labelType' => 'packeta'], ['create-packet.xml', 'label-pdf.xml']],
        ];

        $shipments = [
            $this->shipment(),
            $this->shipment(['countryCode' => 'SK', 'city' => 'Bratislava', 'postalCode' => '811 06', 'street1' => 'Obchodná 2']),
            $this->shipment(['firstName' => 'Jana Marie Nováková', 'lastName' => '', 'companyName' => 'Kavárna Slávie & Co., Praha a.s.', 'email' => '']),
        ];

        foreach ($shipments as $shipment) {
            foreach ($flows as [$serviceCode, $options, $fixtures]) {
                foreach ($fixtures as $fixture) {
                    $this->transport->queueFixture('packeta/' . $fixture);
                }

                $before = count($this->transport->requests());
                $response = $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options);

                $this->assertSame([], $response->getErrors(), $serviceCode);
                $this->assertCount(count($fixtures), array_slice($this->transport->requests(), $before));

                foreach (array_slice($this->transport->requests(), $before) as $request) {
                    $this->assertRequestMatchesWsdl($request);
                }
            }
        }

        // Label options are packet attributes, so they must still match the WSDL
        $this->transport->queueFixture('packeta/create-packet.xml');
        $this->transport->queueFixture('packeta/label-pdf.xml');

        $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'pickup-point']), [
            'pickupPoint' => '4021',
            'number' => 'WEB-55',
            'cod' => '1250.00',
            'note' => 'Fragile & handle <with> care',
            'adultContent' => 1,
            'deliverOn' => '2026-12-18',
            'items' => [
                'item' => [
                    ['attributes' => ['attribute' => [['key' => 'productName', 'value' => 'Mug']]]],
                ],
            ],
        ]);

        $this->assertRequestMatchesWsdl($this->transport->requests()[count($this->transport->requests()) - 2]);
    }

    public function testTrackingRequestsMatchTheWsdl(): void
    {
        $this->loadWsdl();
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/tracking.xml');
        $this->transport->queueFixture('packeta/tracking.xml');

        $carrier->getTrackingStatus(['Z4154090000', 'Z 415 4090 000']);

        foreach ($this->transport->requests() as $request) {
            $this->assertRequestMatchesWsdl($request);
        }
    }

    public function testFixturesMatchTheWsdl(): void
    {
        $this->loadWsdl();

        $fixtures = [
            'create-packet.xml' => 'createPacket',
            'label-pdf.xml' => 'packetLabelPdf',
            'label-zpl.xml' => 'packetLabelZpl',
            'courier-number.xml' => 'packetCourierNumber',
            'courier-label-pdf.xml' => 'packetCourierLabelPdf',
            'tracking.xml' => 'packetTracking',
            'tracking-received.xml' => 'packetTracking',
        ];

        foreach ($fixtures as $fixture => $method) {
            $response = $this->loadXml(file_get_contents($this->fixturePath($fixture)));
            $this->assertSame('ok', $this->childText($response, 'status'), $fixture);

            $part = $this->parts($method . 'Response')[0];
            $this->assertSame([], $this->validate($method . 'Response', $part['name'], $this->child($response, 'result')), $fixture);
        }

        $faults = ['create-packet-attributes-fault.xml', 'incorrect-api-password.xml', 'packet-id-fault.xml', 'not-supported-fault.xml'];

        foreach ($faults as $fixture) {
            $response = $this->loadXml(file_get_contents($this->fixturePath($fixture)));
            $this->assertSame('fault', $this->childText($response, 'status'), $fixture);

            // A fault's detail is the WSDL's fault type of the same name
            $fault = $this->childText($response, 'fault');
            $this->assertSame([], $this->validateType($fault, $this->child($response, 'detail')), $fixture);
        }
    }

    public function testPickupPointRequestsMatchTheBranchExport(): void
    {
        $docs = $this->branchExportDocs();
        $carrier = $this->carrier();
        $this->transport->queueFixture('packeta/branches.json', 200, ['Content-Type' => 'application/json']);
        $this->transport->queueFixture('packeta/boxes.json', 200, ['Content-Type' => 'application/json']);

        $carrier->getPickupPoints(new Address(['postalCode' => '14000', 'countryCode' => 'CZ']), ['language' => 'cs']);

        $documented = [];

        foreach (['branch', 'box'] as $feed) {
            $this->assertStringContainsString("https://pickup-point.api.packeta.com/v5/__API_KEY__/{$feed}.json?lang=__LANGUAGE__", $docs);
            $documented[] = "https://pickup-point.api.packeta.com/v5/0123456789abcdef/{$feed}.json?lang=cs";
        }

        $this->assertSame($documented, array_map(fn(RequestInterface $request) => (string)$request->getUri(), $this->transport->requests()));
    }

    public function testPickupPointFixturesHaveTheDocumentedAttributes(): void
    {
        $docs = $this->branchExportDocs();
        $mandatory = $this->mandatoryAttributes($docs, 'Branch attributes');
        $boxMandatory = array_merge($mandatory, $this->mandatoryAttributes($docs, 'Box attributes'));

        $this->assertContains('openingHours', $mandatory);
        $this->assertContains('codAllowed', $boxMandatory);

        foreach (['branches.json' => $mandatory, 'boxes.json' => $boxMandatory] as $fixture => $attributes) {
            foreach (json_decode(file_get_contents($this->fixturePath($fixture)), true) as $point) {
                foreach ($attributes as $attribute) {
                    $this->assertArrayHasKey($attribute, $point, "{$fixture} point {$point['id']}");
                }
            }
        }
    }

    private function assertRequestMatchesWsdl(RequestInterface $request): void
    {
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://www.zasilkovna.cz/api/rest', (string)$request->getUri());

        $root = $this->loadXml((string)$request->getBody());
        $method = $root->localName;
        $parts = $this->parts($method);
        $this->assertNotSame([], $parts, "The WSDL has no {$method} method.");

        $sent = [];

        foreach ($this->elementChildren($root) as $element) {
            $partName = self::REST_PART_NAMES[$method][$element->localName] ?? $element->localName;
            $this->assertContains($partName, array_column($parts, 'name'), "{$method} has no {$partName} part.");
            $this->assertSame([], $this->validate($method, $partName, $element), "{$method} {$partName}");
            $sent[] = $partName;
        }

        // Parts are sent in the WSDL's order, and only Packeta's documented optional parts are left out
        $expected = array_values(array_diff(array_column($parts, 'name'), self::OPTIONAL_PARTS[$method] ?? []));
        $this->assertSame($expected, $sent, $method);
    }

    private function loadWsdl(): void
    {
        if (self::$schemaFile !== null) {
            return;
        }

        $path = Spec::locateFile('packeta/soap.wsdl');

        if ($path === null) {
            throw Spec::missing('packeta/soap.wsdl', self::SOURCE);
        }

        $wsdl = new DOMDocument();
        $wsdl->load($path);
        $xpath = new DOMXPath($wsdl);
        $xpath->registerNamespace('wsdl', self::WSDL);
        $xpath->registerNamespace('xs', self::XS);

        foreach ($xpath->query('/wsdl:definitions/wsdl:message') as $message) {
            // Fault messages name a global element in place of a type, and their faults are checked by type
            foreach ($xpath->query('wsdl:part[@type]', $message) as $part) {
                self::$messages[$message->getAttribute('name')][] = [
                    'name' => $part->getAttribute('name'),
                    'type' => $part->getAttribute('type'),
                ];
            }
        }

        // The inline schema, with an element for every message part and type, so each can be validated alone
        $schema = new DOMDocument();
        $root = $schema->importNode($xpath->query('/wsdl:definitions/wsdl:types/xs:schema')->item(0), true);
        $schema->appendChild($root);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:tns', self::NAMESPACE);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsd', self::XS);

        // The WSDL marks optional attributes as nillable rather than leaving them out, and Packeta's data structures
        // reference and REST examples leave them out, so a nillable element may be missing
        foreach ((new DOMXPath($schema))->query('//*[local-name()="element"][@nillable="true"]') as $element) {
            $element->setAttribute('minOccurs', '0');
        }

        foreach (self::$messages as $message => $parts) {
            foreach ($parts as $part) {
                $element = $schema->createElementNS(self::XS, 'xsd:element');
                $element->setAttribute('name', $this->partElementName($message, $part['name']));
                $element->setAttribute('type', $part['type']);
                $root->appendChild($element);
            }
        }

        foreach ($xpath->query('/wsdl:definitions/wsdl:types/xs:schema/xs:complexType[@name]') as $type) {
            $element = $schema->createElementNS(self::XS, 'xsd:element');
            $element->setAttribute('name', 'type__' . $type->getAttribute('name'));
            $element->setAttribute('type', 'tns:' . $type->getAttribute('name'));
            $root->appendChild($element);
        }

        self::$schemaFile = tempnam(sys_get_temp_dir(), 'packeta-xsd-');
        $schema->save(self::$schemaFile);
    }

    private function parts(string $message): array
    {
        return self::$messages[$message] ?? [];
    }

    private function partElementName(string $message, string $part): string
    {
        return $message . '__' . $part;
    }

    private function validate(string $message, string $part, ?DOMElement $element): array
    {
        return $this->validateElement($this->partElementName($message, $part), $element);
    }

    private function validateType(string $type, ?DOMElement $element): array
    {
        return $this->validateElement('type__' . $type, $element);
    }

    /**
     * Validates an unqualified REST element as the named schema element. The WSDL's elements are qualified, so the
     * element's children are moved into Packeta's namespace.
     */
    private function validateElement(string $name, ?DOMElement $element): array
    {
        if ($element === null) {
            return ["There's no element to validate as {$name}."];
        }

        $document = new DOMDocument();
        $root = $document->createElementNS(self::NAMESPACE, 'tns:' . $name);
        $document->appendChild($root);
        $this->copyChildren($document, $element, $root);

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $document->schemaValidate(self::$schemaFile);
        $errors = array_map(fn(LibXMLError $error) => trim($error->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $errors;
    }

    private function copyChildren(DOMDocument $document, DOMElement $from, DOMElement $to): void
    {
        foreach ($from->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $copy = $document->createElementNS(self::NAMESPACE, 'tns:' . $child->localName);
                $to->appendChild($copy);
                $this->copyChildren($document, $child, $copy);
            } elseif ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                // Whitespace between elements isn't content
                if (trim($child->nodeValue) !== '' || !$this->elementChildren($from)) {
                    $to->appendChild($document->createTextNode($child->nodeValue));
                }
            }
        }
    }

    private function loadXml(string $xml): DOMElement
    {
        $document = new DOMDocument();
        $this->assertTrue($document->loadXML($xml), 'The XML could not be parsed.');

        return $document->documentElement;
    }

    /**
     * @return DOMElement[]
     */
    private function elementChildren(DOMElement $element): array
    {
        return array_values(array_filter(iterator_to_array($element->childNodes), fn($node) => $node instanceof DOMElement));
    }

    private function child(DOMElement $element, string $name): ?DOMElement
    {
        foreach ($this->elementChildren($element) as $child) {
            if ($child->localName === $name) {
                return $child;
            }
        }

        return null;
    }

    private function childText(DOMElement $element, string $name): ?string
    {
        return $this->child($element, $name)?->textContent;
    }

    private function branchExportDocs(): string
    {
        $file = 'packeta/raw/pick-up-point-selection_branch-export-v5.mdx';
        $path = Spec::locateFile($file);

        if ($path === null) {
            throw Spec::missing($file, self::DOCS_SOURCE);
        }

        return (string)file_get_contents($path);
    }

    /**
     * The attributes marked mandatory in one of the branch export's attribute tables.
     */
    private function mandatoryAttributes(string $docs, string $heading): array
    {
        $section = explode('### `' . $heading . '`', $docs, 2)[1] ?? '';
        $section = preg_split('/^###? /m', $section, 2)[0];

        preg_match_all('/^\|\s*(\w+)\s*\|\s*\*\*Yes\*\*\s*\|/m', $section, $matches);

        return $matches[1];
    }

    private function fixturePath(string $fixture): string
    {
        return dirname(__DIR__, 2) . '/fixtures/packeta/' . $fixture;
    }

    private function carrier(): Packeta
    {
        return new Packeta([
            'apiPassword' => '0123456789abcdef0123456789abcdef',
            'senderLabel' => 'my-eshop',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function shipment(array $to = []): Shipment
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
            'packages' => [
                new Package([
                    'length' => '300', 'width' => '200', 'height' => '100', 'weight' => '1500',
                    'price' => '1250', 'dimensionUnit' => 'mm', 'weightUnit' => 'g', 'reference' => 'ORDER-1001',
                ]),
            ],
        ]);
    }
}
