<?php
namespace verbb\shippy\tests\Support;

use stdClass;

/**
 * Validates decoded JSON against an OpenAPI 3.0 schema object.
 *
 * Data should be decoded with `json_decode($json)` (objects as `stdClass`), so empty objects and empty lists stay
 * distinct. In strict mode, an object property the schema doesn't define is an error even when the schema leaves
 * `additionalProperties` unset, because a misspelt field name is the most common way a request drifts from a spec.
 */
class SchemaValidator
{
    private array $document;
    private bool $strict;
    private array $errors = [];
    private array $warnings = [];

    public function __construct(array $document, bool $strict = true)
    {
        $this->document = $document;
        $this->strict = $strict;
    }

    /**
     * @return string[] One message per problem, each starting with the JSON path it applies to
     */
    public function validate(mixed $data, array $schema, string $path = '$'): array
    {
        $this->errors = [];
        $this->warnings = [];
        $this->errors = $this->check($data, $schema, $path, $this->strict, []);

        return $this->errors;
    }

    /**
     * Spec constructs the validator couldn't apply, such as a pattern PCRE can't compile.
     */
    public function getWarnings(): array
    {
        return array_values(array_unique($this->warnings));
    }

    public function resolve(array $schema): array
    {
        $seen = [];

        while (isset($schema['$ref'])) {
            $ref = $schema['$ref'];

            if (isset($seen[$ref])) {
                break;
            }

            $seen[$ref] = true;
            $schema = $this->pointer($ref) + array_diff_key($schema, ['$ref' => true]);
        }

        return $schema;
    }

    public function pointer(string $ref): array
    {
        if (!str_starts_with($ref, '#/')) {
            $this->warnings[] = "External reference {$ref} isn't supported.";

            return [];
        }

        $node = $this->document;

        foreach (explode('/', substr($ref, 2)) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($segment));

            if (!is_array($node) || !array_key_exists($segment, $node)) {
                $this->warnings[] = "Reference {$ref} doesn't resolve.";

                return [];
            }

            $node = $node[$segment];
        }

        return is_array($node) ? $node : [];
    }


    // Private Methods
    // =========================================================================

    private function check(mixed $data, array $schema, string $path, bool $strict, array $inheritedProperties): array
    {
        $schema = $this->resolve($schema);
        $errors = [];

        if ($data === null) {
            if (($schema['nullable'] ?? false) || $this->allowsType($schema, 'null')) {
                return [];
            }

            // An untyped schema accepts anything
            if (!isset($schema['type']) && !$this->hasComposition($schema)) {
                return [];
            }
        }

        if (isset($schema['type']) && !$this->matchesType($data, $schema['type'])) {
            $expected = is_array($schema['type']) ? implode('|', $schema['type']) : $schema['type'];

            return ["{$path}: expected {$expected}, got " . $this->describe($data) . '.'];
        }

        if (isset($schema['enum']) && is_array($schema['enum'])) {
            if (!$this->inEnum($data, $schema['enum'])) {
                $errors[] = "{$path}: " . $this->describe($data) . ' is not one of ' . $this->summariseEnum($schema['enum']) . '.';
            }
        }

        if (is_string($data)) {
            $errors = array_merge($errors, $this->checkString($data, $schema, $path));
        }

        if (is_int($data) || is_float($data)) {
            $errors = array_merge($errors, $this->checkNumber($data, $schema, $path));
        }

        if (is_array($data)) {
            $errors = array_merge($errors, $this->checkArray($data, $schema, $path, $strict));
        }

        // Properties defined by `allOf` members count as known for the unknown property check
        $properties = array_merge($inheritedProperties, $this->collectProperties($schema));

        foreach ($schema['allOf'] ?? [] as $index => $member) {
            $errors = array_merge($errors, $this->check($data, $member, $path, false, []));
        }

        $delegated = false;

        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (!isset($schema[$keyword]) || !is_array($schema[$keyword])) {
                continue;
            }

            $delegated = true;
            $matches = 0;
            $branchErrors = [];

            foreach ($schema[$keyword] as $index => $branch) {
                $result = $this->check($data, $branch, $path, $strict, $properties);

                if (!$result) {
                    $matches++;
                } else {
                    $branchErrors[$index] = $result;
                }
            }

            if ($matches === 0) {
                // Report the branch that came closest, which is usually the one that was intended
                uasort($branchErrors, fn($a, $b) => count($a) <=> count($b));
                $closest = reset($branchErrors) ?: [];
                $errors[] = "{$path}: matches none of the {$keyword} schemas. Closest: " . implode(' ', array_slice($closest, 0, 5));
            } else if ($keyword === 'oneOf' && $matches > 1 && !isset($schema['discriminator'])) {
                // Loose oneOf branches are common in carrier specs, so overlapping matches are a warning only
                $this->warnings[] = "{$path}: matches {$matches} oneOf schemas.";
            }
        }

        if (isset($schema['not']) && !$this->check($data, $schema['not'], $path, false, [])) {
            $errors[] = "{$path}: matches a schema it must not match.";
        }

        if ($data instanceof stdClass) {
            $errors = array_merge($errors, $this->checkObject($data, $schema, $path, $strict && !$delegated, $properties));
        }

        return $errors;
    }

    private function checkObject(stdClass $data, array $schema, string $path, bool $strict, array $properties): array
    {
        $errors = [];
        $values = get_object_vars($data);

        foreach ($this->collectRequired($schema) as $name) {
            $propertySchema = isset($properties[$name]) ? $this->resolve($properties[$name]) : [];

            // Read-only properties are only ever sent by the carrier
            if (!array_key_exists($name, $values) && !($propertySchema['readOnly'] ?? false)) {
                $errors[] = "{$path}.{$name}: is required.";
            }
        }

        $ownProperties = $schema['properties'] ?? [];
        $additional = $schema['additionalProperties'] ?? null;

        foreach ($values as $name => $value) {
            $childPath = "{$path}.{$name}";

            if (isset($ownProperties[$name])) {
                $errors = array_merge($errors, $this->check($value, $ownProperties[$name], $childPath, $strict, []));
                continue;
            }

            if (isset($properties[$name])) {
                // Validated by the `allOf` member that defines it
                continue;
            }

            if (is_array($additional)) {
                $errors = array_merge($errors, $this->check($value, $additional, $childPath, $strict, []));
            } else if ($additional === false) {
                $errors[] = "{$childPath}: is not allowed.";
            } else if ($strict && $properties) {
                $errors[] = "{$childPath}: is not defined in the spec.";
            }
        }

        if (isset($schema['minProperties']) && count($values) < $schema['minProperties']) {
            $errors[] = "{$path}: must have at least {$schema['minProperties']} properties.";
        }

        if (isset($schema['maxProperties']) && count($values) > $schema['maxProperties']) {
            $errors[] = "{$path}: must have at most {$schema['maxProperties']} properties.";
        }

        return $errors;
    }

    private function checkArray(array $data, array $schema, string $path, bool $strict): array
    {
        $errors = [];

        if (isset($schema['minItems']) && count($data) < $schema['minItems']) {
            $errors[] = "{$path}: must have at least {$schema['minItems']} items, has " . count($data) . '.';
        }

        if (isset($schema['maxItems']) && count($data) > $schema['maxItems']) {
            $errors[] = "{$path}: must have at most {$schema['maxItems']} items, has " . count($data) . '.';
        }

        if (($schema['uniqueItems'] ?? false) && count(array_unique(array_map('serialize', $data))) !== count($data)) {
            $errors[] = "{$path}: items must be unique.";
        }

        if (isset($schema['items']) && is_array($schema['items'])) {
            foreach (array_values($data) as $index => $item) {
                $errors = array_merge($errors, $this->check($item, $schema['items'], "{$path}[{$index}]", $strict, []));
            }
        }

        return $errors;
    }

    private function checkString(string $data, array $schema, string $path): array
    {
        $errors = [];
        $length = mb_strlen($data);

        if (isset($schema['minLength']) && $length < $schema['minLength']) {
            $errors[] = "{$path}: " . $this->describe($data) . " is shorter than {$schema['minLength']} characters.";
        }

        if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
            $errors[] = "{$path}: " . $this->describe($data) . " is longer than {$schema['maxLength']} characters.";
        }

        if (isset($schema['pattern']) && is_string($schema['pattern'])) {
            $regex = '/' . str_replace('/', '\/', $schema['pattern']) . '/u';
            $result = @preg_match($regex, $data);

            if ($result === false) {
                $this->warnings[] = "{$path}: pattern {$schema['pattern']} can't be checked.";
            } else if ($result === 0) {
                $errors[] = "{$path}: " . $this->describe($data) . " doesn't match the pattern {$schema['pattern']}.";
            }
        }

        $format = $schema['format'] ?? null;

        if ($format === 'date' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
            $errors[] = "{$path}: " . $this->describe($data) . ' is not a date (YYYY-MM-DD).';
        }

        if ($format === 'date-time' && !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/i', $data)) {
            $errors[] = "{$path}: " . $this->describe($data) . ' is not an RFC 3339 date-time.';
        }

        return $errors;
    }

    private function checkNumber(int|float $data, array $schema, string $path): array
    {
        $errors = [];

        if (isset($schema['minimum'])) {
            $exclusive = ($schema['exclusiveMinimum'] ?? false) === true;

            if ($exclusive ? $data <= $schema['minimum'] : $data < $schema['minimum']) {
                $errors[] = "{$path}: {$data} is below the " . ($exclusive ? 'exclusive ' : '') . "minimum {$schema['minimum']}.";
            }
        }

        if (isset($schema['exclusiveMinimum']) && is_numeric($schema['exclusiveMinimum']) && !is_bool($schema['exclusiveMinimum']) && $data <= $schema['exclusiveMinimum']) {
            $errors[] = "{$path}: {$data} must be above {$schema['exclusiveMinimum']}.";
        }

        if (isset($schema['maximum'])) {
            $exclusive = ($schema['exclusiveMaximum'] ?? false) === true;

            if ($exclusive ? $data >= $schema['maximum'] : $data > $schema['maximum']) {
                $errors[] = "{$path}: {$data} is above the " . ($exclusive ? 'exclusive ' : '') . "maximum {$schema['maximum']}.";
            }
        }

        if (isset($schema['exclusiveMaximum']) && is_numeric($schema['exclusiveMaximum']) && !is_bool($schema['exclusiveMaximum']) && $data >= $schema['exclusiveMaximum']) {
            $errors[] = "{$path}: {$data} must be below {$schema['exclusiveMaximum']}.";
        }

        if (isset($schema['multipleOf']) && $schema['multipleOf'] > 0) {
            $quotient = $data / $schema['multipleOf'];

            if (abs($quotient - round($quotient)) > 1e-9) {
                $errors[] = "{$path}: {$data} is not a multiple of {$schema['multipleOf']}.";
            }
        }

        return $errors;
    }

    private function collectProperties(array $schema, int $depth = 0): array
    {
        $schema = $this->resolve($schema);
        $properties = $schema['properties'] ?? [];

        if ($depth < 20) {
            foreach ($schema['allOf'] ?? [] as $member) {
                $properties = array_merge($this->collectProperties($member, $depth + 1), $properties);
            }
        }

        return $properties;
    }

    private function collectRequired(array $schema): array
    {
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];

        return array_values(array_unique($required));
    }

    private function hasComposition(array $schema): bool
    {
        return isset($schema['allOf']) || isset($schema['oneOf']) || isset($schema['anyOf']);
    }

    private function allowsType(array $schema, string $type): bool
    {
        $types = (array)($schema['type'] ?? []);

        return in_array($type, $types, true);
    }

    private function matchesType(mixed $data, string|array $type): bool
    {
        foreach ((array)$type as $option) {
            $matches = match ($option) {
                'object' => $data instanceof stdClass,
                'array' => is_array($data),
                'string' => is_string($data),
                'integer' => is_int($data) || (is_float($data) && floor($data) == $data && abs($data) < PHP_INT_MAX),
                'number' => is_int($data) || is_float($data),
                'boolean' => is_bool($data),
                'null' => $data === null,
                default => true,
            };

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    private function inEnum(mixed $data, array $enum): bool
    {
        foreach ($enum as $option) {
            if ($option === $data || (is_numeric($option) && is_numeric($data) && !is_string($data) && $option == $data)) {
                return true;
            }
        }

        return false;
    }

    private function summariseEnum(array $enum): string
    {
        $values = array_map(fn($value) => json_encode($value), array_slice($enum, 0, 12));

        return '[' . implode(', ', $values) . (count($enum) > 12 ? ', …' : '') . ']';
    }

    private function describe(mixed $data): string
    {
        return match (true) {
            $data instanceof stdClass => 'an object',
            is_array($data) => 'an array',
            $data === null => 'null',
            is_string($data) => json_encode(mb_strimwidth($data, 0, 60, '…'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => json_encode($data),
        };
    }
}
