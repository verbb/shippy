<?php
namespace verbb\shippy\tests\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use LibXMLError;
use RuntimeException;

/**
 * A carrier's published XSD files, such as those a WCF service serves at `?xsd=xsd0`.
 *
 * XML is validated with libxml after the remote `schemaLocation` imports are pointed at the local files. For WCF's
 * JSON endpoints, which take the same data contracts as JSON, the complex types are also converted to an OpenAPI
 * style document that `SchemaValidator` can check.
 */
class XsdSchema
{
    private const XS = 'http://www.w3.org/2001/XMLSchema';

    private static array $cache = [];

    private string $folder;
    private string $mainFile;
    private ?array $document = null;

    /**
     * @param string $folder A spec folder holding `xsd0.xsd` and the files it imports, such as `aramex/Tracking`
     */
    public static function load(string $folder, string $source): XsdSchema
    {
        $path = Spec::locateFile($folder . '/xsd0.xsd');

        if ($path === null) {
            throw Spec::missing($folder . '/xsd0.xsd', $source);
        }

        return self::$cache[$path] ??= new XsdSchema(dirname($path));
    }

    public function __construct(string $folder)
    {
        $this->folder = $folder;
        $this->mainFile = $this->localise();
    }

    /**
     * Validate the first element with the given local name, such as the request inside a SOAP envelope.
     *
     * @return string[]
     */
    public function validateXml(string $xml, string $elementName): array
    {
        $source = new DOMDocument();

        if (!@$source->loadXML($xml)) {
            return ['The XML could not be parsed.'];
        }

        $xpath = new DOMXPath($source);
        $element = $xpath->query("//*[local-name()='{$elementName}']")->item(0);

        if (!$element instanceof DOMElement) {
            return ["The XML has no {$elementName} element."];
        }

        $document = new DOMDocument();
        $document->appendChild($document->importNode($element, true));

        // Re-parse so namespace declarations inherited from the envelope are written onto the new root
        $document->loadXML($document->saveXML());

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $document->schemaValidate($this->mainFile);
        $errors = array_map(fn(LibXMLError $error) => trim($error->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $errors;
    }

    /**
     * Validate WCF JSON data against a complex type or top-level element.
     *
     * @return string[]
     */
    public function validateJson(mixed $data, string $typeName, bool $strict = true): array
    {
        $document = $this->toOpenApi();

        return (new SchemaValidator($document, $strict))->validate($data, ['$ref' => '#/components/schemas/' . $typeName]);
    }

    /**
     * The complex types as OpenAPI schemas. Elements without `minOccurs="0"` are required, and `nillable` allows null.
     */
    public function toOpenApi(): array
    {
        if ($this->document !== null) {
            return $this->document;
        }

        $schemas = [];

        foreach (glob($this->folder . '/xsd*.xsd') as $file) {
            $dom = new DOMDocument();
            $dom->load($file);
            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('xs', self::XS);

            foreach ($xpath->query('/xs:schema/xs:complexType[@name]') as $type) {
                $schemas[$type->getAttribute('name')] = $this->convertComplexType($xpath, $type);
            }

            foreach ($xpath->query('/xs:schema/xs:element[@name][xs:complexType]') as $element) {
                $schemas[$element->getAttribute('name')] ??= $this->convertComplexType($xpath, $xpath->query('xs:complexType', $element)->item(0));
            }

            foreach ($xpath->query('/xs:schema/xs:simpleType[@name]') as $type) {
                $values = [];

                foreach ($xpath->query('.//xs:enumeration', $type) as $enumeration) {
                    $values[] = $enumeration->getAttribute('value');
                }

                $schemas[$type->getAttribute('name')] = $values ? ['type' => 'string', 'enum' => $values] : ['type' => 'string'];
            }
        }

        return $this->document = [
            'openapi' => '3.0.0',
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ];
    }


    // Private Methods
    // =========================================================================

    private function convertComplexType(DOMXPath $xpath, DOMElement $type): array
    {
        $elements = iterator_to_array($xpath->query('xs:sequence/xs:element', $type));

        // WCF arrays are a sequence of one repeated element, sent as a JSON list
        if (count($elements) === 1 && $elements[0]->getAttribute('maxOccurs') === 'unbounded') {
            return ['type' => 'array', 'items' => $this->convertElement($xpath, $elements[0])];
        }

        $properties = [];
        $required = [];

        foreach ($elements as $element) {
            $name = $element->getAttribute('name');
            $properties[$name] = $this->convertElement($xpath, $element);

            if ($element->getAttribute('minOccurs') !== '0') {
                $required[] = $name;
            }
        }

        return array_filter([
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
        ]);
    }

    private function convertElement(DOMXPath $xpath, DOMElement $element): array
    {
        $nullable = $element->getAttribute('nillable') === 'true';

        if ($inline = $xpath->query('xs:complexType', $element)->item(0)) {
            $schema = $this->convertComplexType($xpath, $inline);
        } else {
            $type = $element->getAttribute('type');
            $local = str_contains($type, ':') ? substr($type, strpos($type, ':') + 1) : $type;
            $prefix = str_contains($type, ':') ? substr($type, 0, strpos($type, ':')) : '';
            $isBuiltIn = $prefix !== '' && $element->lookupNamespaceURI($prefix) === self::XS;

            $schema = $isBuiltIn ? match ($local) {
                'int', 'long', 'short', 'byte', 'unsignedInt', 'unsignedLong', 'unsignedShort', 'unsignedByte' => ['type' => 'integer'],
                'double', 'decimal', 'float' => ['type' => 'number'],
                'boolean' => ['type' => 'boolean'],
                default => ['type' => 'string'],
            } : ['$ref' => '#/components/schemas/' . $local];
        }

        if ($nullable) {
            $schema = isset($schema['$ref']) ? ['allOf' => [$schema], 'nullable' => true] : $schema + ['nullable' => true];
        }

        return $schema;
    }

    /**
     * Copy the XSD files to a temporary folder with their imports pointing at each other.
     */
    private function localise(): string
    {
        $target = sys_get_temp_dir() . '/shippy-xsd-' . md5($this->folder);

        if (!is_dir($target) && !mkdir($target, 0777, true) && !is_dir($target)) {
            throw new RuntimeException("Unable to create {$target}.");
        }

        // libxml resolves symlinks (such as macOS's /var), so circular imports must use the same real path
        $target = realpath($target) ?: $target;

        foreach (glob($this->folder . '/xsd*.xsd') as $file) {
            $xml = (string)file_get_contents($file);
            $xml = preg_replace_callback('/schemaLocation="[^"]*\?xsd=(xsd\d+)"/', fn($match) => 'schemaLocation="' . $target . '/' . $match[1] . '.xsd"', $xml);
            file_put_contents($target . '/' . basename($file), $xml);
        }

        return $target . '/xsd0.xsd';
    }
}
