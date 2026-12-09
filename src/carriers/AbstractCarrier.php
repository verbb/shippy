<?php
namespace verbb\shippy\carriers;

use verbb\shippy\Shippy;
use verbb\shippy\events\LabelEvent;
use verbb\shippy\events\RateEvent;
use verbb\shippy\events\TrackingEvent;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\exceptions\UnsupportedLabelFormatException;
use verbb\shippy\helpers\Json;
use verbb\shippy\models\HttpClient;
use verbb\shippy\models\Label;
use verbb\shippy\models\LabelResponse;
use verbb\shippy\models\Model;
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Request;
use verbb\shippy\models\Response;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\TrackingResponse;

use Throwable;

use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Arr;

abstract class AbstractCarrier extends Model implements CarrierInterface
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_FETCH_RATES = 'beforeFetchRates';
    public const EVENT_AFTER_FETCH_RATES = 'afterFetchRates';
    public const EVENT_BEFORE_FETCH_TRACKING = 'beforeFetchTracking';
    public const EVENT_AFTER_FETCH_TRACKING = 'afterFetchTracking';
    public const EVENT_BEFORE_FETCH_LABELS = 'beforeFetchLabels';
    public const EVENT_AFTER_FETCH_LABELS = 'afterFetchLabels';


    // Static Methods
    // =========================================================================

    abstract public static function getName(): string;
    abstract public static function getWeightUnit(Shipment $shipment): string;
    abstract public static function getDimensionUnit(Shipment $shipment): string;

    public static function getServiceCodes(): array
    {
        return [];
    }

    public static function supportsRates(): bool
    {
        return true;
    }

    public static function supportsTrackingStatus(): bool
    {
        return true;
    }

    public static function supportsLabels(): bool
    {
        return true;
    }

    public static function getSupportedLabelFormats(): array
    {
        return [];
    }
    
    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return null;
    }


    // Properties
    // =========================================================================

    protected bool $isProduction = false;
    protected array $allowedServiceCodes = [];
    protected array $settings = [];
    protected ?string $handle = null;
    protected mixed $httpHandler = null;


    // Public Methods
    // =========================================================================

    abstract public function getHttpClient(): HttpClient;
    abstract public function getRates(Shipment $shipment): ?RateResponse;
    abstract public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse;
    abstract public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse;

    public function __toString(): string
    {
        return (string)static::getName();
    }

    public function isProduction(): bool
    {
        return $this->isProduction;
    }

    public function setIsProduction(bool $isProduction): AbstractCarrier
    {
        $this->isProduction = $isProduction;
        return $this;
    }

    public function getAllowedServiceCodes(): array
    {
        return $this->allowedServiceCodes;
    }

    public function setAllowedServiceCodes(array $allowedServiceCodes): AbstractCarrier
    {
        $this->allowedServiceCodes = $allowedServiceCodes;
        return $this;
    }

    public function getSettings(): array
    {
        return $this->settings;
    }

    public function setSettings(array $settings): AbstractCarrier
    {
        $this->settings = $settings;
        return $this;
    }

    public function getHandle(): string
    {
        return $this->handle ?? $this->displayName();
    }

    public function setHandle(?string $handle): AbstractCarrier
    {
        $this->handle = $handle;
        return $this;
    }

    public function getHttpHandler(): ?callable
    {
        return $this->httpHandler;
    }

    public function setHttpHandler(?callable $httpHandler): AbstractCarrier
    {
        $this->httpHandler = $httpHandler;
        return $this;
    }

    public function canFetchRates(): bool
    {
        return static::supportsRates();
    }

    public function canFetchTrackingStatus(): bool
    {
        return static::supportsTrackingStatus();
    }

    public function canCreateLabels(): bool
    {
        return static::supportsLabels();
    }

    public function getAvailableLabelFormats(): array
    {
        return $this->canCreateLabels() ? static::getSupportedLabelFormats() : [];
    }

    public function getSetting(string $key): mixed
    {
        return Arr::get($this->settings, $key);
    }

    public function setSetting(string $key, mixed $value): AbstractCarrier
    {
        Arr::set($this->settings, $key, $value);
        return $this;
    }

    /**
     * @throws InvalidRequestException
     */
    public function validate(...$args): void
    {
        foreach ($args as $name) {
            $value = $this->$name;

            if (!isset($value)) {
                throw new InvalidRequestException("The $name parameter is required");
            }
        }
    }

    public function __sleep(): array
    {
        return array_values(array_diff(parent::__sleep(), ['httpHandler']));
    }

    public function toArray(): array
    {
        $vars = parent::toArray();
        unset($vars['httpHandler']);

        return $vars;
    }

    public function beforeFetchRates(Request $request): void
    {
        $event = new RateEvent([
            'carrier' => $this,
            'request' => $request,
        ]);

        $this->trigger(self::EVENT_BEFORE_FETCH_RATES, $event);
    }

    public function afterFetchRates(array $data): void
    {
        $event = new RateEvent([
            'carrier' => $this,
            'data' => $data,
        ]);

        $this->trigger(self::EVENT_AFTER_FETCH_RATES, $event);
    }

    public function beforeFetchTracking(Request $request): void
    {
        $event = new TrackingEvent([
            'carrier' => $this,
            'request' => $request,
        ]);

        $this->trigger(self::EVENT_BEFORE_FETCH_TRACKING, $event);
    }

    public function afterFetchTracking(array $data): void
    {
        $event = new TrackingEvent([
            'carrier' => $this,
            'data' => $data,
        ]);

        $this->trigger(self::EVENT_AFTER_FETCH_TRACKING, $event);
    }

    public function beforeFetchLabels(Request $request): void
    {
        $event = new LabelEvent([
            'carrier' => $this,
            'request' => $request,
        ]);

        $this->trigger(self::EVENT_BEFORE_FETCH_LABELS, $event);
    }

    public function afterFetchLabels(array $data): void
    {
        $event = new LabelEvent([
            'carrier' => $this,
            'data' => $data,
        ]);

        $this->trigger(self::EVENT_AFTER_FETCH_LABELS, $event);
    }


    // Protected Methods
    // =========================================================================

    protected function getLabelMime(string $format): string
    {
        $format = strtolower(trim(explode(';', $format, 2)[0]));

        if (str_contains($format, '/')) {
            return $format;
        }

        return match ($format) {
            'pdf' => 'application/pdf',
            'gif' => 'image/gif',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'svg' => 'image/svg+xml',
            'tif', 'tiff' => 'image/tiff',
            default => 'application/octet-stream',
        };
    }

    /**
     * @throws InvalidRequestException
     * @throws UnsupportedLabelFormatException
     */
    protected function resolveLabelOptions(array $options): array
    {
        $labelOptions = [
            'format' => Arr::pull($options, 'format'),
            'resolution' => Arr::pull($options, 'resolution'),
            'size' => Arr::pull($options, 'size'),
        ];

        $format = $this->normalizeLabelFormat((string)Arr::get($labelOptions, 'format'));

        if (!$format) {
            return $options;
        }

        // An explicit provider-native format takes precedence over the generic selection.
        foreach ($this->getLabelFormatOptionPaths() as $path) {
            if (Arr::has($options, $path)) {
                return $options;
            }
        }

        $supportedFormats = static::getSupportedLabelFormats();

        if (!in_array($format, $supportedFormats, true)) {
            $supported = $supportedFormats ? implode(', ', $supportedFormats) : 'none';

            throw new UnsupportedLabelFormatException(sprintf(
                '%s does not support the requested “%s” label format. Supported formats: %s.',
                static::getName(),
                $format,
                $supported
            ));
        }

        // Keep provider-specific options as the highest-precedence escape hatch.
        return array_replace_recursive($this->getLabelFormatOptions($format, $labelOptions), $options);
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        return [];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return [];
    }

    protected function normalizeLabelFormat(string $format): string
    {
        return match (strtolower(trim($format))) {
            'epl', 'epl2' => Label::FORMAT_EPL2,
            'jpeg', 'jpg' => Label::FORMAT_JPG,
            'tif', 'tiff' => Label::FORMAT_TIFF,
            'zpl', 'zpl2', 'zplii' => Label::FORMAT_ZPL,
            default => strtolower(trim($format)),
        };
    }

    protected function createHttpClient(array $config = []): HttpClient
    {
        // Route every request through the injected handler, such as for testing or request middleware
        if ($this->httpHandler && !isset($config['handler'])) {
            $config['handler'] = HttpClient::createHandlerStack($this->httpHandler);
        }

        return new HttpClient($config);
    }

    protected function fetchRates(Request $request, callable $callback): array
    {
        try {
            // Allow carriers to modify the request before it's sent
            $this->beforeFetchRates($request);

            Shippy::debug('{name} Rate Request [{method}]: {endpoint}: {payload}', [
                'name' => static::getName(),
                'method' => $request->getMethod(),
                'endpoint' => $request->getEndpoint(),
                'payload' => Json::encode($request->getPayload()),
            ]);

            // Perform the actual request to fetch the data from the carrier
            $response = $this->request($request);

            $httpClient = $request->getHttpClient();
            $baseUri = $httpClient ? (string)$httpClient->getConfig('base_uri') : '';

            if ($baseUri) {
                Shippy::debug('{name} Rate Request URI: {baseUri}{endpoint}', [
                    'name' => static::getName(),
                    'baseUri' => $baseUri,
                    'endpoint' => $request->getEndpoint(),
                ]);
            }

            // Allow carriers to define processing of the raw data from the carrier (JSON, XML, etc).
            // It should always return an array transforming the raw data
            $data = $callback($response);

            // If there's been any Guzzle-level errors, inject those into the data as a "private" key
            if ($response->getErrorMessage()) {
                $data['__errors'][] = "{$response->getStatusCode()} {$response->getErrorMessage()}";
            }

            // Allow carriers to modify the data after it's been processed
            $this->afterFetchRates($data);

            Shippy::debug('{name} Rate Response: {response}', [
                'name' => static::getName(),
                'response' => $response->getContent(),
            ]);

            return $data;
        } catch (Throwable $exception) {
            Shippy::error('{name} Rate Request Error: “{message}” {file}:{line}', [
                'name' => static::getName(),
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            return ['__errors' => [$exception->getMessage()]];
        }
    }

    protected function fetchTracking(Request $request, callable $callback): array
    {
        try {
            // Allow carriers to modify the request before it's sent
            $this->beforeFetchTracking($request);

            Shippy::debug('{name} Tracking Request: {endpoint}: {payload}', [
                'name' => static::getName(),
                'endpoint' => $request->getEndpoint(),
                'payload' => Json::encode($request->getPayload()),
            ]);

            // Perform the actual request to fetch the data from the carrier
            $response = $this->request($request);

            // Allow carriers to define processing of the raw data from the carrier (JSON, XML, etc).
            // It should always return an array transforming the raw data
            $data = $callback($response);

            // If there's been any Guzzle-level errors, inject those into the data as a "private" key
            if ($response->getErrorMessage()) {
                $data['__errors'][] = "{$response->getStatusCode()} {$response->getErrorMessage()}";
            }

            // Allow carriers to modify the data after it's been processed
            $this->afterFetchTracking($data);

            Shippy::debug('{name} Tracking Response: {response}', [
                'name' => static::getName(),
                'response' => $response->getContent(),
            ]);

            return $data;
        } catch (Throwable $exception) {
            Shippy::error('{name} Tracking Request Error: “{message}” {file}:{line}', [
                'name' => static::getName(),
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            return ['__errors' => [$exception->getMessage()]];
        }
    }

    protected function fetchLabels(Request $request, callable $callback): array
    {
        try {
            // Allow carriers to modify the request before it's sent
            $this->beforeFetchLabels($request);

            Shippy::debug('{name} Labels Request: {endpoint}: {payload}', [
                'name' => static::getName(),
                'endpoint' => $request->getEndpoint(),
                'payload' => Json::encode($request->getPayload()),
            ]);

            // Perform the actual request to fetch the data from the carrier
            $response = $this->request($request);

            // Allow carriers to define processing of the raw data from the carrier (JSON, XML, etc).
            // It should always return an array transforming the raw data
            $data = $callback($response);

            // If there's been any Guzzle-level errors, inject those into the data as a "private" key
            if ($response->getErrorMessage()) {
                $data['__errors'][] = "{$response->getStatusCode()} {$response->getErrorMessage()}";
            }

            // Allow carriers to modify the data after it's been processed
            $this->afterFetchLabels($data);

            Shippy::debug('{name} Labels Response: {response}', [
                'name' => static::getName(),
                'response' => $response->getContent(),
            ]);

            return $data;
        } catch (Throwable $exception) {
            Shippy::error('{name} Labels Request Error: “{message}” {file}:{line}', [
                'name' => static::getName(),
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            return ['__errors' => [$exception->getMessage()]];
        }
    }

    protected function request(Request $request): ?Response
    {
        try {
            // Allow requests to define an HTTP client to initiate the request with.
            $httpClient = $request->getHttpClient() ?? $this->getHttpClient();
            $request->setHttpClient($httpClient);

            $response = $httpClient->request($request->getMethod(), $request->getEndpoint(), $request->getPayload());

            return new Response([
                'statusCode' => 200,
                'response' => $response,
                'content' => $response->getBody()->getContents(),
            ]);
        } catch (Throwable $exception) {
            $messageText = $exception->getMessage();

            // Check for Guzzle errors, which are truncated in the exception `getMessage()`.
            if ($exception instanceof RequestException && $exception->getResponse()) {
                $messageText = (string)$exception->getResponse()->getBody();
            }

            Shippy::error('{name} Request Error: “{message}” {file}:{line}', [
                'name' => static::getName(),
                'message' => $messageText,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            // If this has been a response error return that to the carrier
            if ($exception instanceof RequestException && $exception->getResponse()) {
                return new Response([
                    'statusCode' => $exception->getResponse()->getStatusCode(),
                    'errorMessage' => $exception->getMessage(),
                    'response' => $exception->getResponse(),
                    'content' => $messageText,
                ]);
            }

            return new Response([
                'statusCode' => 500,
                'errorMessage' => $exception->getMessage(),
            ]);
        }

        return null;
    }
}
