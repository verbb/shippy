<?php
namespace verbb\shippy\tests\Support;

use GuzzleHttp\Psr7\Query;
use PHPUnit\Framework\SkippedTestError;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * A carrier's published OpenAPI 3.0 document, converted to JSON.
 *
 * Specs whose licence allows redistribution are committed under `tests/specs/`. Others are looked up in the folder
 * named by the `SHIPPY_SPECS` environment variable, and tests that need them are skipped when they're missing.
 */
class Spec
{
    private static array $cache = [];

    private array $document;
    private string $path;

    /**
     * @param string $file The spec's path relative to a spec folder, such as `ups/Rating.json`
     * @param string $source Where to download it, for the skip message
     */
    public static function load(string $file, string $source): Spec
    {
        foreach (self::folders() as $folder) {
            $path = $folder . '/' . $file;

            if (is_file($path)) {
                return self::$cache[$path] ??= new Spec($path);
            }
        }

        throw self::missing($file, $source);
    }

    public static function missing(string $file, string $source): SkippedTestError
    {
        return new SkippedTestError("The {$file} spec isn't available. Download it from {$source}, convert it to JSON, and set SHIPPY_SPECS to the folder that holds it.");
    }

    /**
     * Folders searched for spec files, committed specs first.
     */
    public static function folders(): array
    {
        $folders = [dirname(__DIR__) . '/specs'];

        if ($private = getenv('SHIPPY_SPECS')) {
            $folders[] = rtrim($private, '/');
        }

        return $folders;
    }

    public static function locateFile(string $file): ?string
    {
        foreach (self::folders() as $folder) {
            if (file_exists($folder . '/' . $file)) {
                return $folder . '/' . $file;
            }
        }

        return null;
    }

    public function __construct(string $path)
    {
        $this->path = $path;
        $document = json_decode((string)file_get_contents($path), true);

        if (!is_array($document) || !isset($document['paths'])) {
            throw new RuntimeException("{$path} isn't an OpenAPI document.");
        }

        $this->document = $document;
    }

    public function getVersion(): string
    {
        return (string)($this->document['info']['version'] ?? '');
    }

    public function getTitle(): string
    {
        return (string)($this->document['info']['title'] ?? basename($this->path));
    }

    public function getDocument(): array
    {
        return $this->document;
    }

    public function validator(bool $strict = true): SchemaValidator
    {
        return new SchemaValidator($this->document, $strict);
    }

    public function schema(string $name): array
    {
        return ['$ref' => '#/components/schemas/' . $name];
    }

    /**
     * Find the operation a request was sent to. The path template is matched against the end of the request path,
     * so server prefixes such as `/mydhlapi/test` don't matter.
     *
     * @return array{path: string, method: string, operation: array, parameters: array}|null
     */
    public function findOperation(string $method, string $requestPath): ?array
    {
        $method = strtolower($method);
        $best = null;

        foreach ($this->document['paths'] as $template => $item) {
            if (!isset($item[$method])) {
                continue;
            }

            $regex = '#/' . preg_replace('#\\\{[^/]+?\\\}#', '[^/]+', preg_quote(ltrim($template, '/'), '#')) . '/?$#';

            if (preg_match($regex, $requestPath) && (!$best || strlen($template) > strlen($best['path']))) {
                $best = [
                    'path' => $template,
                    'method' => $method,
                    'operation' => $item[$method],
                    'parameters' => array_merge($item['parameters'] ?? [], $item[$method]['parameters'] ?? []),
                ];
            }
        }

        return $best;
    }

    /**
     * Validate a request against its operation: the path must exist, required query and header parameters must be
     * sent with valid values, unknown query parameters are reported, and a JSON body must match the request schema.
     *
     * @param string[] $ignoreHeaders Required headers the test doesn't control, such as authorisation
     * @param string|null $bodySchema A component schema to check the body against, in place of the operation's
     * @return string[]
     */
    public function validateRequest(RequestInterface $request, array $ignoreHeaders = [], ?string $bodySchema = null): array
    {
        $uriPath = $request->getUri()->getPath();
        $operation = $this->findOperation($request->getMethod(), $uriPath);

        if (!$operation) {
            return ["{$request->getMethod()} {$uriPath}: no matching operation in {$this->getTitle()} {$this->getVersion()}."];
        }

        $errors = [];
        $validator = $this->validator();
        $ignoreHeaders = array_map('strtolower', $ignoreHeaders);

        // Repeated keys become lists, as OpenAPI's default `form` style sends arrays
        $query = Query::parse($request->getUri()->getQuery());
        $knownQuery = [];

        foreach ($operation['parameters'] as $parameter) {
            $parameter = $validator->resolve($parameter);
            $name = $parameter['name'] ?? '';
            $in = $parameter['in'] ?? '';
            $schema = $parameter['schema'] ?? [];

            if ($in === 'query') {
                $knownQuery[$name] = true;

                if (!array_key_exists($name, $query)) {
                    if ($parameter['required'] ?? false) {
                        $errors[] = "query {$name}: is required.";
                    }

                    continue;
                }

                $errors = array_merge($errors, $this->validateParameter($validator, $query[$name], $schema, "query {$name}"));
            }

            if ($in === 'header' && !in_array(strtolower($name), $ignoreHeaders, true)) {
                if (!$request->hasHeader($name)) {
                    if ($parameter['required'] ?? false) {
                        $errors[] = "header {$name}: is required.";
                    }

                    continue;
                }

                $errors = array_merge($errors, $this->validateParameter($validator, $request->getHeaderLine($name), $schema, "header {$name}"));
            }
        }

        foreach (array_keys($query) as $name) {
            if (!isset($knownQuery[$name])) {
                $errors[] = "query {$name}: is not defined in the spec.";
            }
        }

        $body = (string)$request->getBody();
        $requestBody = $validator->resolve($operation['operation']['requestBody'] ?? []);

        if ($body !== '' && isset($requestBody['content'])) {
            $schema = $requestBody['content']['application/json']['schema'] ?? null;

            // Some specs, such as FedEx's, offer a `oneOf` of sample payloads that accept anything, beside the full schema
            if ($schema !== null && $bodySchema !== null) {
                $schema = ['$ref' => '#/components/schemas/' . $bodySchema];
            }

            if ($schema !== null) {
                $data = json_decode($body);

                if (json_last_error() !== JSON_ERROR_NONE) {
                    $errors[] = 'body: is not valid JSON.';
                } else {
                    $errors = array_merge($errors, $validator->validate($data, $schema));
                }
            }
        } else if ($body === '' && ($requestBody['required'] ?? false)) {
            $errors[] = 'body: is required.';
        }

        return $errors;
    }

    /**
     * Validate a response body against the schema documented for its status code.
     *
     * @return string[]
     */
    public function validateResponse(string $method, string $path, int|string $status, mixed $data, bool $strict = false): array
    {
        $schema = $this->responseSchema($method, $path, $status);

        if ($schema === null) {
            return ["No {$status} response schema for {$method} {$path}."];
        }

        return $this->validator($strict)->validate($data, $schema);
    }

    public function responseSchema(string $method, string $path, int|string $status): ?array
    {
        $response = $this->response($method, $path, $status);

        return $response['content']['application/json']['schema'] ?? null;
    }

    /**
     * Every example the spec gives for a response, keyed by name. A single `example` is keyed `default`.
     *
     * @return array<string, mixed>
     */
    public function responseExamples(string $method, string $path, int|string $status): array
    {
        $response = $this->response($method, $path, $status);
        $content = $response['content']['application/json'] ?? [];

        return $this->examplesFrom($content);
    }

    /**
     * Every example the spec gives for a request body, keyed by name.
     *
     * @return array<string, mixed>
     */
    public function requestExamples(string $method, string $path): array
    {
        $validator = $this->validator();
        $requestBody = $validator->resolve($this->document['paths'][$path][strtolower($method)]['requestBody'] ?? []);

        return $this->examplesFrom($requestBody['content']['application/json'] ?? []);
    }

    /**
     * Queue a documented response example as the next reply.
     */
    public function queueExample(FakeTransport $transport, string $method, string $path, int|string $status = 200, ?string $name = null): mixed
    {
        $examples = $this->responseExamples($method, $path, $status);

        if (!$examples) {
            throw new RuntimeException("{$this->getTitle()} has no {$status} example for {$method} {$path}.");
        }

        $example = $name === null ? reset($examples) : ($examples[$name] ?? throw new RuntimeException("No example named {$name}."));
        $transport->queue((int)$status, json_encode($example, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ['Content-Type' => 'application/json']);

        return $example;
    }


    // Private Methods
    // =========================================================================

    private function response(string $method, string $path, int|string $status): array
    {
        $operation = $this->document['paths'][$path][strtolower($method)] ?? null;

        if ($operation === null) {
            throw new RuntimeException("{$this->getTitle()} has no {$method} {$path} operation.");
        }

        $responses = $operation['responses'] ?? [];
        $response = $responses[(string)$status] ?? $responses[substr((string)$status, 0, 1) . 'XX'] ?? $responses['default'] ?? [];

        return $this->validator()->resolve($response);
    }

    private function examplesFrom(array $content): array
    {
        $validator = $this->validator();
        $examples = [];

        foreach ($content['examples'] ?? [] as $name => $example) {
            $example = $validator->resolve($example);

            if (array_key_exists('value', $example)) {
                $examples[$name] = $this->decodeExample($example['value']);
            }
        }

        if (array_key_exists('example', $content)) {
            $examples['default'] = $this->decodeExample($content['example']);
        }

        return $examples;
    }

    private function decodeExample(mixed $value): mixed
    {
        // Some specs give examples as JSON strings
        if (is_string($value)) {
            $decoded = json_decode($value);

            if (json_last_error() === JSON_ERROR_NONE && (is_object($decoded) || is_array($decoded))) {
                return $decoded;
            }
        }

        // Round-trip so objects decode as `stdClass`, matching how request bodies are validated
        return json_decode(json_encode($value));
    }

    private function validateParameter(SchemaValidator $validator, mixed $value, array $schema, string $label): array
    {
        $schema = $validator->resolve($schema);
        $type = $schema['type'] ?? 'string';

        // Query and header values arrive as strings, so coerce them to the declared type first
        if (is_string($value)) {
            $value = match ($type) {
                'integer' => preg_match('/^-?\d+$/', $value) ? (int)$value : $value,
                'number' => is_numeric($value) ? (float)$value : $value,
                'boolean' => in_array($value, ['true', 'false'], true) ? $value === 'true' : $value,
                'array' => [$value],
                default => $value,
            };
        }

        // A repeated key for a scalar parameter is an error, but a list parameter takes each value as an item
        if (is_array($value) && $type === 'array') {
            $itemType = $validator->resolve($schema['items'] ?? [])['type'] ?? 'string';
            $value = array_map(fn($item) => $itemType === 'integer' && preg_match('/^-?\d+$/', $item) ? (int)$item : $item, $value);
        }

        return $validator->validate($value, $schema, $label);
    }
}
