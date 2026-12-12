<?php
namespace verbb\shippy\carriers;

use verbb\shippy\Shippy;
use verbb\shippy\events\LabelEvent;
use verbb\shippy\events\PickupPointEvent;
use verbb\shippy\events\RateEvent;
use verbb\shippy\events\TrackingEvent;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\exceptions\UnsupportedLabelFormatException;
use verbb\shippy\helpers\Json;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\HttpClient;
use verbb\shippy\models\Label;
use verbb\shippy\models\LabelResponse;
use verbb\shippy\models\Model;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\PickupPointResponse;
use verbb\shippy\models\PriceTable;
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Request;
use verbb\shippy\models\Response;
use verbb\shippy\models\Package;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\TrackingResponse;

use Throwable;
use UnexpectedValueException;

use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Arr;
use Psr\Http\Message\ResponseInterface;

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
    public const EVENT_BEFORE_FETCH_PICKUP_POINTS = 'beforeFetchPickupPoints';
    public const EVENT_AFTER_FETCH_PICKUP_POINTS = 'afterFetchPickupPoints';

    private const LOG_REDACTED = '[redacted]';
    private const LOG_SECRET_NAMES = 'password|passphrase|secret|token|api[-_]?key|authorization';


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

    public static function supportsPickupPoints(): bool
    {
        return false;
    }

    /**
     * The service codes that only deliver to a pickup point, so a label for them needs the `pickupPoint` option.
     */
    public static function getPickupPointServiceCodes(): array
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
    protected ?PriceTable $priceTable = null;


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

    public function canFetchPickupPoints(): bool
    {
        return static::supportsPickupPoints();
    }

    public function isPickupPointService(string $serviceCode): bool
    {
        return in_array($serviceCode, array_map('strval', static::getPickupPointServiceCodes()), true);
    }

    /**
     * The merchant's own prices, which carriers with static rates use in place of the list prices Shippy ships.
     */
    public function getPriceTable(): ?PriceTable
    {
        return $this->priceTable;
    }

    /**
     * Accepts a `PriceTable`, or its config as an array, such as `['currency' => 'EUR', 'rows' => [...]]`.
     */
    public function setPriceTable(PriceTable|array|null $priceTable): AbstractCarrier
    {
        $this->priceTable = is_array($priceTable) ? new PriceTable($priceTable) : $priceTable;

        return $this;
    }

    /**
     * Looks up the pickup points near an address. Carriers that support pickup points override this, and
     * `canFetchPickupPoints()` says whether one does. Options are carrier-specific, apart from `limit`, the most
     * points to return, which carriers apply where they can.
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        return new PickupPointResponse([
            'response' => $this->createUnavailableResponseData(Failure::OPERATION_PICKUP_POINTS, static::getName() . ' doesn’t support pickup points.'),
        ]);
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

    public function beforeFetchPickupPoints(Request $request): void
    {
        $event = new PickupPointEvent([
            'carrier' => $this,
            'request' => $request,
        ]);

        $this->trigger(self::EVENT_BEFORE_FETCH_PICKUP_POINTS, $event);
    }

    public function afterFetchPickupPoints(array $data): void
    {
        $event = new PickupPointEvent([
            'carrier' => $this,
            'data' => $data,
        ]);

        $this->trigger(self::EVENT_AFTER_FETCH_PICKUP_POINTS, $event);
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
        // The chosen pickup point is read with `getPickupPointOption()`, so it never reaches a carrier's own payload
        unset($options['pickupPoint']);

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

    /**
     * The pickup point chosen for a label, from the `pickupPoint` option. It can be a `PickupPoint`, its config as
     * an array, or the carrier's ID for the point.
     */
    protected function getPickupPointOption(array $options): ?PickupPoint
    {
        $pickupPoint = $options['pickupPoint'] ?? null;

        if (is_array($pickupPoint)) {
            $pickupPoint = new PickupPoint($pickupPoint);
        } elseif (is_string($pickupPoint) || is_int($pickupPoint)) {
            $pickupPoint = new PickupPoint(['id' => $pickupPoint]);
        }

        if (!$pickupPoint instanceof PickupPoint || $pickupPoint->getId() === '') {
            return null;
        }

        return $pickupPoint;
    }

    /**
     * Rates from the carrier's price table, for carriers with static rates. Carriers that ship list prices call
     * this when a price table is set, and carriers without public prices always call it, so a missing table is
     * reported as a configuration failure. Only services in `getServiceCodes()` are rated, when the carrier lists any.
     *
     * @param string|null $currency The currency to use when the table doesn't set one
     */
    protected function getPriceTableRateResponse(Shipment $shipment, ?string $currency = null): RateResponse
    {
        if (!$this->priceTable) {
            return new RateResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_RATES, static::getName() . ' has no public prices, so it needs a price table for rates.'),
            ]);
        }

        $rates = $this->priceTable->getRates($shipment, $this, $currency);

        // Rows for services the carrier doesn't list are ignored, because labels can't be booked on them
        if ($serviceCodes = static::getServiceCodes()) {
            $rates = array_values(array_filter($rates, fn(Rate $rate) => array_key_exists((string)$rate->getServiceCode(), $serviceCodes)));
        }

        return new RateResponse([
            'rates' => $rates,
        ]);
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

    protected function createFailure(string $operation, array $config = []): Failure
    {
        return new Failure(array_replace([
            'carrier' => $this->getHandle(),
            'operation' => $operation,
        ], $config));
    }

    protected function fetchRates(Request $request, callable $callback): array
    {
        return $this->_fetch(Failure::OPERATION_RATES, $request, $callback);
    }

    protected function fetchTracking(Request $request, callable $callback): array
    {
        return $this->_fetch(Failure::OPERATION_TRACKING, $request, $callback);
    }

    protected function fetchLabels(Request $request, callable $callback): array
    {
        return $this->_fetch(Failure::OPERATION_LABELS, $request, $callback);
    }

    protected function fetchPickupPoints(Request $request, callable $callback): array
    {
        return $this->_fetch(Failure::OPERATION_PICKUP_POINTS, $request, $callback);
    }

    /**
     * Response data for an operation the carrier can no longer perform, such as when its API has been shut down.
     * It's reported as a configuration failure without sending a request.
     */
    protected function createUnavailableResponseData(string $operation, string $message): array
    {
        Shippy::warning('{name}: {message}', [
            'name' => static::getName(),
            'message' => $message,
        ]);

        return [
            '__errors' => [$message],
            '__failures' => [
                $this->createFailure($operation, [
                    'category' => Failure::CATEGORY_CONFIGURATION,
                    'message' => $message,
                ]),
            ],
        ];
    }

    /**
     * Fetches a label file, such as from a URL the carrier returned when creating the label. A failed or empty
     * download returns its errors and failures instead of throwing, ready for `mergeResponseErrors()`.
     *
     * @return array The file's `content` and `contentType`, or its `__errors` and `__failures`
     */
    protected function fetchLabelFile(Request $request): array
    {
        return $this->fetchLabels($request, function(Response $response) {
            // The request's own failure is reported for it
            if ($response->getErrorMessage()) {
                return null;
            }

            if ($response->getContent() === '') {
                return ['__errors' => [static::getName() . ' returned an empty label file.']];
            }

            $httpResponse = $response->getResponse();

            return [
                'content' => $response->getContent(),
                'contentType' => $httpResponse instanceof ResponseInterface ? $httpResponse->getHeaderLine('Content-Type') : '',
            ];
        });
    }

    /**
     * A package's value for a carrier that only takes it in one currency. Without a conversion, a value in another
     * currency would be wrong, so it's 0. A shipment that doesn't say its currency is taken to be in the carrier's.
     */
    protected function getPackageValue(Shipment $shipment, Package $package, string $currency): float
    {
        $shipmentCurrency = strtoupper(trim((string)$shipment->getCurrency()));

        if ($shipmentCurrency !== '' && $shipmentCurrency !== strtoupper($currency)) {
            return 0;
        }

        return (float)$package->getPrice();
    }

    /**
     * Adds the errors and failures from one set of response data to another, such as a label download's or each
     * tracking number's, so none are lost. A reference, such as the tracking number, is recorded on failures
     * that don't have one.
     */
    protected function mergeResponseErrors(array $data, array $from, ?string $reference = null): array
    {
        $errors = $from['__errors'] ?? [];

        $failures = Failure::reconcile($from['__failures'] ?? [], $errors, [
            'carrier' => $this->getHandle(),
        ]);

        if ($reference !== null) {
            foreach ($failures as $failure) {
                if ($failure->getReference() === null) {
                    $failure->setReference($reference);
                }
            }
        }

        if ($errors) {
            $data['__errors'] = array_merge($data['__errors'] ?? [], $errors);
        }

        if ($failures) {
            $data['__failures'] = array_merge($data['__failures'] ?? [], $failures);
        }

        return $data;
    }

    /**
     * Combines the response data from fetching tracking numbers one at a time. The result is the last number's
     * data, as it has always been, with every number's errors and failures.
     *
     * @param array $responses Response data keyed by tracking number
     */
    protected function combineTrackingResponses(array $responses): array
    {
        $data = Arr::except($responses ? end($responses) : [], ['__errors', '__failures']);

        foreach ($responses as $trackingNumber => $response) {
            $data = $this->mergeResponseErrors($data, $response, (string)$trackingNumber);
        }

        return $data;
    }

    /**
     * Returns the values that must never reach Shippy's log, such as passwords, API keys and tokens. These are the
     * carrier's own settings whose names end in password, passphrase, secret, token or key. A carrier can add others,
     * such as an access token it fetches at runtime.
     *
     * @return string[]
     */
    protected function getLogSecrets(): array
    {
        $secrets = [];

        foreach (get_object_vars($this) as $name => $value) {
            if (is_string($value) && preg_match('/(password|passphrase|secret|token|key)$/i', $name)) {
                $secrets[] = $value;
            }
        }

        return $secrets;
    }

    protected function request(Request $request): ?Response
    {
        try {
            // Allow requests to define an HTTP client to initiate the request with.
            $httpClient = $request->getHttpClient() ?? $this->getHttpClient();
            $request->setHttpClient($httpClient);

            $response = $httpClient->request($request->getMethod(), $request->getEndpoint(), $request->getPayload());

            return new Response([
                'statusCode' => $response->getStatusCode(),
                'response' => $response,
                'content' => (string)$response->getBody(),
            ]);
        } catch (Throwable $exception) {
            $messageText = $exception->getMessage();

            // Check for Guzzle errors, which are truncated in the exception `getMessage()`.
            if ($exception instanceof RequestException && $exception->getResponse()) {
                $messageText = (string)$exception->getResponse()->getBody();
            }

            Shippy::error('{name} Request Error: “{message}” {file}:{line}', [
                'name' => static::getName(),
                'message' => $this->_redactLogText($this->_redactLogMarkup($messageText)),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            // Guzzle's message includes the request URL, which can hold credentials, and it reaches the caller as an
            // error, so the carrier's secrets are hidden as they are in the log
            $errorMessage = $this->_redactLogText($exception->getMessage());

            // If this has been a response error return that to the carrier
            if ($exception instanceof RequestException && $exception->getResponse()) {
                return new Response([
                    'statusCode' => $exception->getResponse()->getStatusCode(),
                    'errorMessage' => $errorMessage,
                    'response' => $exception->getResponse(),
                    'content' => $messageText,
                ]);
            }

            return new Response([
                'statusCode' => 500,
                'errorMessage' => $errorMessage,
            ]);
        }

        return null;
    }


    // Private Methods
    // =========================================================================

    private function _fetch(string $operation, Request $request, callable $callback): array
    {
        $label = match ($operation) {
            Failure::OPERATION_RATES => 'Rate',
            Failure::OPERATION_TRACKING => 'Tracking',
            Failure::OPERATION_PICKUP_POINTS => 'Pickup Points',
            default => 'Labels',
        };

        $parsing = false;
        $response = null;

        try {
            // Allow carriers to modify the request before it's sent
            match ($operation) {
                Failure::OPERATION_RATES => $this->beforeFetchRates($request),
                Failure::OPERATION_TRACKING => $this->beforeFetchTracking($request),
                Failure::OPERATION_PICKUP_POINTS => $this->beforeFetchPickupPoints($request),
                default => $this->beforeFetchLabels($request),
            };

            Shippy::debug('{name} {label} Request [{method}]: {endpoint}: {payload}', [
                'name' => static::getName(),
                'label' => $label,
                'method' => $request->getMethod(),
                'endpoint' => $this->_redactLogText($request->getEndpoint()),
                'payload' => $this->_redactLogText(Json::encode($this->_redactLogPayload($request->getPayload()))),
            ]);

            // Perform the actual request to fetch the data from the carrier
            $response = $this->request($request);

            $httpClient = $request->getHttpClient();
            $baseUri = $httpClient ? (string)$httpClient->getConfig('base_uri') : '';

            if ($baseUri) {
                Shippy::debug('{name} {label} Request URI: {baseUri}{endpoint}', [
                    'name' => static::getName(),
                    'label' => $label,
                    'baseUri' => $baseUri,
                    'endpoint' => $this->_redactLogText($request->getEndpoint()),
                ]);
            }

            // Allow carriers to define processing of the raw data from the carrier (JSON, XML, etc).
            // It should always return an array transforming the raw data
            $parsing = true;
            $data = $callback($response);
            $parsing = false;

            // Carriers can return nothing when the request failed, as its error is still reported
            if ($data === null && $response->getErrorMessage()) {
                $data = [];
            }

            if (!is_array($data)) {
                throw new UnexpectedValueException(static::getName() . ' returned ' . get_debug_type($data) . ' instead of an array when processing its response.');
            }

            $data = $this->_addResponseFailures($operation, $response, $data);

            // Allow carriers to modify the data after it's been processed
            match ($operation) {
                Failure::OPERATION_RATES => $this->afterFetchRates($data),
                Failure::OPERATION_TRACKING => $this->afterFetchTracking($data),
                Failure::OPERATION_PICKUP_POINTS => $this->afterFetchPickupPoints($data),
                default => $this->afterFetchLabels($data),
            };

            // Label files are binary, so only their size is logged
            $content = $response->getContent();

            Shippy::debug('{name} {label} Response: {response}', [
                'name' => static::getName(),
                'label' => $label,
                'response' => preg_match('//u', $content) ? $this->_redactLogText($this->_redactLogMarkup($content)) : '[' . strlen($content) . ' bytes]',
            ]);

            return $data;
        } catch (Throwable $exception) {
            Shippy::error('{name} {label} Request Error: “{message}” {file}:{line}', [
                'name' => static::getName(),
                'label' => $label,
                'message' => $this->_redactLogText($exception->getMessage()),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            $errors = [];
            $failures = [];

            // Keep the request's own error, which is often why its response couldn't be processed
            if ($response && ($requestFailure = $this->_createRequestFailure($operation, $response))) {
                $errors[] = (string)$requestFailure;
                $failures[] = $requestFailure;
            }

            $message = $this->_redactLogText($exception->getMessage());

            $failure = Failure::fromException($exception, [
                'carrier' => $this->getHandle(),
                'operation' => $operation,
                'message' => $message,
                'statusCode' => $this->_getStatusCode($response),
            ]);

            // An exception while processing the carrier's response means it wasn't what was expected
            if ($parsing) {
                $failure->setCategory(Failure::CATEGORY_PARSE);
            }

            $errors[] = $message;
            $failures[] = $failure;

            return [
                '__errors' => $errors,
                '__failures' => $failures,
            ];
        }
    }

    /**
     * Hides credentials in a request payload before it's logged: Guzzle's `auth` option, and any header, field or XML
     * element whose name looks like a password, secret, token, API key or authorisation.
     */
    private function _redactLogPayload(array $payload, bool $isTopLevel = true): array
    {
        foreach ($payload as $key => $value) {
            if (is_string($key) && (($isTopLevel && $key === 'auth') || preg_match('/' . self::LOG_SECRET_NAMES . '/i', $key))) {
                $payload[$key] = self::LOG_REDACTED;
            } elseif (is_array($value)) {
                $payload[$key] = $this->_redactLogPayload($value, false);
            } elseif (is_string($value)) {
                $payload[$key] = $this->_redactLogMarkup($value);
            }
        }

        return $payload;
    }

    /**
     * Hides the values of XML elements and JSON fields whose names look like credentials, in a request or response body
     * sent as a string, such as a token a login returns.
     */
    private function _redactLogMarkup(string $body): string
    {
        $body = preg_replace('/<((?:[\w.-]+:)?[\w.-]*(?:' . self::LOG_SECRET_NAMES . ')[\w.-]*)(\s[^>]*)?>[^<]*<\/\1>/i', '<$1$2>' . self::LOG_REDACTED . '</$1>', $body) ?? $body;

        return preg_replace('/("[^"]*(?:' . self::LOG_SECRET_NAMES . ')[^"]*"\s*:\s*)"(?:[^"\\\\]|\\\\.)*"/i', '$1"' . self::LOG_REDACTED . '"', $body) ?? $body;
    }

    /**
     * Replaces the carrier's secrets wherever they appear in text about to be logged or returned as an error, as they
     * are and as they'd be escaped in JSON, XML, a URL, or XML inside a URL.
     */
    private function _redactLogText(string $text): string
    {
        $search = [];

        foreach ($this->getLogSecrets() as $secret) {
            $secret = (string)$secret;

            // Very short values would hide unrelated text, and aren't real credentials
            if (strlen($secret) < 4) {
                continue;
            }

            $xml = htmlspecialchars($secret, ENT_QUOTES | ENT_XML1);

            foreach ([$secret, $xml, rawurlencode($secret), urlencode($secret), rawurlencode($xml), urlencode($xml)] as $form) {
                $search[] = $form;

                foreach ([0, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
                    $search[] = substr((string)json_encode($form, $flags), 1, -1);
                }
            }
        }

        $search = array_unique(array_filter($search, fn(string $form) => $form !== ''));

        if (!$search) {
            return $text;
        }

        // Replace longer forms first, so a secret inside another is still hidden whole
        usort($search, fn(string $a, string $b) => strlen($b) <=> strlen($a));

        return str_replace($search, self::LOG_REDACTED, $text);
    }

    private function _addResponseFailures(string $operation, Response $response, array $data): array
    {
        $statusCode = $this->_getStatusCode($response);

        // Errors the carrier reported in its response
        $failures = Failure::reconcile($data['__failures'] ?? [], $data['__errors'] ?? [], [
            'carrier' => $this->getHandle(),
            'operation' => $operation,
            'statusCode' => $statusCode,
        ]);

        $errors = $data['__errors'] ?? [];

        if ($failure = $this->_createRequestFailure($operation, $response)) {
            // HTTP errors keep the "{status} {message}" string Shippy has always reported
            $errors[] = (string)$failure;
            $failures[] = $failure;
        } elseif ($parseError = $response->getParseError()) {
            $errors[] = $parseError;

            $failures[] = $this->createFailure($operation, [
                'category' => Failure::CATEGORY_PARSE,
                'message' => $parseError,
                'statusCode' => $statusCode,
            ]);
        }

        if ($errors) {
            $data['__errors'] = $errors;
        }

        if ($failures) {
            $data['__failures'] = $failures;
        }

        return $data;
    }

    private function _createRequestFailure(string $operation, Response $response): ?Failure
    {
        if (!$errorMessage = $response->getErrorMessage()) {
            return null;
        }

        $statusCode = $this->_getStatusCode($response);

        $category = match (true) {
            $statusCode === null => Failure::CATEGORY_TRANSPORT,
            in_array($statusCode, [401, 403], true) => Failure::CATEGORY_AUTHENTICATION,
            default => Failure::CATEGORY_HTTP,
        };

        return $this->createFailure($operation, [
            'category' => $category,
            'message' => $errorMessage,
            'statusCode' => $statusCode,
        ]);
    }

    private function _getStatusCode(?Response $response): ?int
    {
        if (!$response) {
            return null;
        }

        // Without a response from the carrier, `request()` records a 500 status that the carrier never sent
        if ($response->getResponse() === null && in_array($response->getStatusCode(), [null, 500], true)) {
            return null;
        }

        return $response->getStatusCode();
    }
}
