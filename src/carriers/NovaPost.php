<?php
namespace verbb\shippy\carriers;

use verbb\shippy\Shippy;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\HttpClient;
use verbb\shippy\models\Label;
use verbb\shippy\models\LabelResponse;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\PickupPointResponse;
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Request;
use verbb\shippy\models\Response;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\models\TrackingDetail;
use verbb\shippy\models\TrackingResponse;

use DateTime;
use Throwable;

use GuzzleHttp\Psr7\Query;
use Illuminate\Support\Arr;
use Psr\Http\Message\ResponseInterface;

/**
 * Nova Post through its European API, for deliveries from Poland and Nova Post's other European countries to its
 * branches, parcel lockers, partner points and addresses across Europe and to Ukraine. Rates come from the API's
 * delivery cost calculation.
 */
class NovaPost extends AbstractCarrier
{
    // Constants
    // =========================================================================

    public const PAYER_SENDER = 'Sender';
    public const PAYER_RECIPIENT = 'Recipient';
    public const PAYER_THIRD_PERSON = 'ThirdPerson';

    /**
     * The kinds of division Nova Post lists, for the `categories` pickup point option.
     */
    public const DIVISION_LOCKER = 'Postomat';
    public const DIVISION_POST_BRANCH = 'PostBranch';
    public const DIVISION_CARGO_BRANCH = 'CargoBranch';
    public const DIVISION_PARTNER_POINT = 'PUDO';

    /**
     * How many shipment numbers are tracked in one request. Nova Post doesn't document a limit.
     */
    public const TRACKING_NUMBERS_PER_REQUEST = 10;

    private const HOST_PRODUCTION = 'https://api.novapost.com/v.1.0/';
    private const HOST_SANDBOX = 'https://api-stage.novapost.pl/v.1.0/';

    // Shipments need a parcel's insurance to be more than 1, so an unpriced parcel is insured for a little more
    private const MIN_INSURANCE_COST = 1.01;

    /**
     * The tracking page's locale for each country, which is the country in a shipment number such as `SHPL…`.
     */
    private const TRACKING_LOCALES = [
        'AT' => 'de-at',
        'CZ' => 'cs-cz',
        'DE' => 'de-de',
        'EE' => 'et-ee',
        'ES' => 'es-es',
        'FR' => 'fr-fr',
        'GB' => 'en-gb',
        'HU' => 'hu-hu',
        'IT' => 'it-it',
        'LT' => 'lt-lt',
        'LV' => 'lv-lv',
        'MD' => 'ro-md',
        'NL' => 'nl-nl',
        'PL' => 'pl-pl',
        'RO' => 'ro-ro',
        'SK' => 'sk-sk',
        'UA' => 'uk-ua',
    ];

    /**
     * Each country's currency, for a calculation that doesn't name one. Nova Post prices in the sender's currency.
     */
    private const CURRENCIES = [
        'CZ' => 'CZK',
        'GB' => 'GBP',
        'HU' => 'HUF',
        'MD' => 'MDL',
        'PL' => 'PLN',
        'RO' => 'RON',
        'UA' => 'UAH',
    ];


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Nova Post';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'g';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'mm';
    }

    /**
     * Nova Post has no service codes. Shippy's services are where it delivers, a division (a branch, parcel locker or
     * partner point) or the customer's address.
     */
    public static function getServiceCodes(): array
    {
        return [
            'division' => 'Nova Post Branch or Locker',
            'address' => 'Nova Post Address Delivery',
        ];
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['division'];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF];
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        $trackingNumber = strtoupper(str_replace(' ', '', $trackingNumber));
        $locale = 'en-gb';

        if (preg_match('/^SH([A-Z]{2})\d+$/', $trackingNumber, $matches)) {
            $locale = self::TRACKING_LOCALES[$matches[1]] ?? $locale;
        }

        return "https://novapost.com/{$locale}/tracking/{$trackingNumber}";
    }


    // Properties
    // =========================================================================

    protected ?string $apiKey = null;
    protected ?string $senderDivision = null;
    protected string $payerType = self::PAYER_SENDER;
    protected ?string $payerContractNumber = null;
    protected ?string $companyTin = null;

    // Tokens for each host and API key, kept until shortly before they expire
    private static array $tokenCache = [];

    // Keys Nova Post refused, so one bad key doesn't log in again for every request
    private array $_refusedKeys = [];

    // Keys whose new token Nova Post refused straight away, so another new one isn't fetched for every request
    private array $_refusedTokens = [];


    // Public Methods
    // =========================================================================

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): NovaPost
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    /**
     * The division parcels are handed in at, as Nova Post's ID for it or its number, such as `32521/1`. Without one,
     * parcels are sent from the shipment's `from` address.
     */
    public function getSenderDivision(): ?string
    {
        return $this->senderDivision;
    }

    public function setSenderDivision(string|int|null $senderDivision): NovaPost
    {
        $this->senderDivision = $senderDivision === null ? null : (string)$senderDivision;

        return $this;
    }

    /**
     * Who pays for delivery, one of the `PAYER_*` constants.
     */
    public function getPayerType(): string
    {
        return $this->payerType;
    }

    public function setPayerType(string $payerType): NovaPost
    {
        $this->payerType = $payerType;

        return $this;
    }

    /**
     * The contract number delivery is billed to, such as `CNPP-00001797`. It's required when a third person pays.
     */
    public function getPayerContractNumber(): ?string
    {
        return $this->payerContractNumber;
    }

    public function setPayerContractNumber(?string $payerContractNumber): NovaPost
    {
        $this->payerContractNumber = $payerContractNumber;

        return $this;
    }

    /**
     * The sender company's tax number, such as its NIP in Poland.
     */
    public function getCompanyTin(): ?string
    {
        return $this->companyTin;
    }

    public function setCompanyTin(?string $companyTin): NovaPost
    {
        $this->companyTin = $companyTin;

        return $this;
    }

    public function getHttpClient(): HttpClient
    {
        // Each request sends its own token, so a refused key is reported for the request instead of thrown here
        return $this->createHttpClient([
            'base_uri' => $this->_getHost(),
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    /**
     * Calculates each service's delivery cost. A division's price is calculated for the nearest one that takes the
     * parcels, so the customer's chosen point may cost a little more or less.
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('apiKey');

        $from = $shipment->getFrom();
        $to = $shipment->getTo();
        $packages = $shipment->getPackagesForCarrier($this);
        $data = [];
        $rates = [];

        foreach ($this->_getRequestedServiceCodes() as $serviceCode) {
            $recipient = [
                'countryCode' => strtoupper($to->getCountryCode()),
            ];

            if ($this->isPickupPointService($serviceCode)) {
                $lookup = $this->_findDivisions(Failure::OPERATION_RATES, $to, ['limit' => 10]);
                $division = $this->_getFittingDivision(Arr::get($lookup, 'items', []), $packages);

                if ($division === null) {
                    $data = $this->mergeResponseErrors($data, $lookup, $serviceCode);

                    Shippy::debug('{name} Rates: no division near the address takes these parcels, so it isn’t quoted.', [
                        'name' => static::getName(),
                    ]);

                    continue;
                }

                $recipient['divisionId'] = (int)$division['id'];
            } else {
                $recipient['addressParts'] = $this->_getAddressParts($to);
            }

            $payload = array_filter([
                'payerType' => $this->payerType,
                'payerContractNumber' => $this->_getPayerContractNumber(),
                'parcels' => $this->_getParcels($shipment, $packages, false),
                'sender' => array_merge($this->_getSenderLocation($from), $this->_getSenderCompany($from)),
                'recipient' => $recipient,
            ], fn($value) => $value !== null && $value !== '');

            $result = $this->_send(Failure::OPERATION_RATES, 'POST', 'shipments/calculations', [
                'json' => $payload,
            ], fn(Response $response) => $this->_parseResponse($response));

            $data['calculations'][$serviceCode] = Arr::except($result, ['__errors', '__failures']);
            $data = $this->mergeResponseErrors($data, $result, $serviceCode);

            $services = Arr::get($result, 'services');

            if (!is_array($services) || !$services) {
                continue;
            }

            // The delivery and any extra service, such as cash on delivery, are each priced, and together are the rate
            $total = 0.0;
            $currency = null;

            foreach ($services as $service) {
                $total += is_numeric($service['cost'] ?? null) ? (float)$service['cost'] : 0.0;
                $currency ??= ($service['currencyCode'] ?? null) ?: null;
            }

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $result,
                'serviceName' => self::getServiceCodes()[$serviceCode],
                'serviceCode' => $serviceCode,
                'rate' => number_format($total, 2, '.', ''),
                'currency' => $currency ?? $this->_getCurrency($from->getCountryCode()),
            ]);
        }

        return new RateResponse([
            'response' => $data,
            'rates' => $rates,
        ]);
    }

    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('apiKey');

        $trackingNumbers = array_values(array_unique(array_filter(array_map(fn($number) => strtoupper(str_replace(' ', '', (string)$number)), $trackingNumbers))));
        $responses = [];
        $shipments = [];
        $failed = [];

        foreach (array_chunk($trackingNumbers, self::TRACKING_NUMBERS_PER_REQUEST) as $chunk) {
            $data = $this->_send(Failure::OPERATION_TRACKING, 'GET', 'shipments/tracking', [
                'query' => Query::build([
                    'numbers[]' => $chunk,
                ]),
            ], fn(Response $response) => $this->_parseResponse($response));

            $responses[implode(',', $chunk)] = $data;

            foreach ($this->_getTrackedShipments($data) as $number => $shipment) {
                $shipments[$number] = $shipment;
            }

            // Numbers in a request that failed are unknown, not missing, unless Nova Post said it found nothing
            if (!empty($data['__failures']) && !$this->_hasStatusCode($data, 404)) {
                foreach ($chunk as $number) {
                    $failed[$number] = true;
                }
            }
        }

        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $shipment = $shipments[$trackingNumber] ?? null;

            if ($shipment === null) {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'trackingNumber' => $trackingNumber,
                    'status' => isset($failed[$trackingNumber]) ? Tracking::STATUS_ERROR : Tracking::STATUS_NOT_FOUND,
                ]);

                continue;
            }

            $tracking[] = $this->_getTracking($trackingNumber, $shipment);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates one Nova Post shipment holding every package, then fetches its 100 × 100 mm marking label as a PDF.
     *
     * Options other than the label format are merged into the shipment request, such as `clientOrder`, `note`,
     * `services` for cash on delivery or `invoice` for customs. The chosen division for the `division` service is the
     * `pickupPoint` option.
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('apiKey');

        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);
        $serviceCode = (string)$rate->getServiceCode();

        if ($this->isPickupPointService($serviceCode) && !$pickupPoint) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'Nova Post’s division service needs the branch or locker the customer chose, as the `pickupPoint` label option.'),
            ]);
        }

        $payload = array_replace_recursive($this->_getShipmentPayload($shipment, $serviceCode, $pickupPoint), $options);

        $data = $this->_send(Failure::OPERATION_LABELS, 'POST', 'shipments', [
            'json' => $payload,
        ], fn(Response $response) => $this->_parseResponse($response));

        $number = (string)Arr::get($data, 'number', '');

        if ($number === '') {
            if (empty($data['__errors'])) {
                $data['__errors'] = [static::getName() . ' didn’t return a shipment number.'];
            }

            return new LabelResponse([
                'response' => $data,
                'labels' => [],
            ]);
        }

        // The shipment exists from here, so a failed download still reports its number
        $file = $this->_send(Failure::OPERATION_LABELS, 'GET', 'shipments/print', [
            'headers' => [
                'Accept' => 'application/pdf',
            ],
            'query' => Query::build([
                'numbers[]' => [$number],
                'type' => 'marking',
                'printSizeType' => 'size_100_100',
            ]),
        ], function(Response $response) {
            $httpResponse = $response->getResponse();
            $contentType = $httpResponse instanceof ResponseInterface ? $httpResponse->getHeaderLine('Content-Type') : '';

            if (!$response->getErrorMessage() && str_starts_with($response->getContent(), '%PDF')) {
                return ['content' => $response->getContent()];
            }

            if (!$response->getErrorMessage() && !str_contains($contentType, 'json')) {
                return ['__errors' => [static::getName() . ' returned a label that isn’t a PDF.']];
            }

            return $this->_parseResponse($response);
        });

        $content = (string)($file['content'] ?? '');

        if ($content === '') {
            if (empty($file['__errors'])) {
                $file['__errors'] = [static::getName() . " created shipment {$number} without a label."];
            }

            return new LabelResponse([
                'response' => $this->mergeResponseErrors($data, $file, $number),
                'labels' => [],
            ]);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => [
                new Label([
                    'carrier' => $this,
                    'response' => $data,
                    'rate' => $rate,
                    'trackingNumber' => $number,
                    'labelId' => $number,
                    'labelData' => base64_encode($content),
                    'labelMime' => 'application/pdf',
                ]),
            ],
        ]);
    }

    /**
     * Looks up Nova Post's branches, parcel lockers and partner points near an address, from its city or postcode.
     * Only divisions open and taking deliveries are returned.
     *
     * Options are `limit` (10 by default), `latitude` and `longitude` to search near a point in place of the address,
     * `search` for your own search text, `categories` to return only some kinds of division (the `DIVISION_*`
     * constants) and `language` for division names, such as `en` or `pl`.
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        $this->validate('apiKey');

        $data = $this->_findDivisions(Failure::OPERATION_PICKUP_POINTS, $address, $options);
        $latitude = is_numeric($options['latitude'] ?? null) ? (float)$options['latitude'] : null;
        $longitude = is_numeric($options['longitude'] ?? null) ? (float)$options['longitude'] : null;
        $pickupPoints = [];

        foreach (Arr::get($data, 'items', []) as $division) {
            if (!is_array($division)) {
                continue;
            }

            $pickupPoints[] = $this->_getPickupPoint($division, $latitude, $longitude);
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => $pickupPoints,
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getLogSecrets(): array
    {
        $secrets = parent::getLogSecrets();

        // The token is sent in a header, but is hidden wherever else it might show, such as an error from a proxy
        if ($token = self::$tokenCache[$this->_getTokenCacheKey()]['token'] ?? null) {
            $secrets[] = $token;
        }

        return $secrets;
    }


    // Private Methods
    // =========================================================================

    private function _getHost(): string
    {
        return $this->isProduction() ? self::HOST_PRODUCTION : self::HOST_SANDBOX;
    }

    private function _getTokenCacheKey(): string
    {
        return md5($this->_getHost() . '|' . $this->apiKey);
    }

    /**
     * Sends a request with a token, and when Nova Post no longer accepts a kept token, sends it once more with a new
     * one. A token refused as soon as it's issued isn't replaced, as another new one would be refused too.
     *
     * @return array The callback's data, or the token request's `__errors` and `__failures`
     */
    private function _send(string $operation, string $method, string $endpoint, array $payload, callable $callback): array
    {
        $data = [];
        $cacheKey = $this->_getTokenCacheKey();

        foreach ([false, true] as $refresh) {
            $issued = $refresh || !$this->_hasToken($cacheKey);
            $token = $this->_getToken($operation, $refresh);

            if (is_array($token)) {
                return $token;
            }

            $request = new Request([
                'method' => $method,
                'endpoint' => $endpoint,
                'payload' => array_replace_recursive($payload, [
                    'headers' => [
                        'Authorization' => $token,
                    ],
                ]),
            ]);

            $data = match ($operation) {
                Failure::OPERATION_RATES => $this->fetchRates($request, $callback),
                Failure::OPERATION_TRACKING => $this->fetchTracking($request, $callback),
                Failure::OPERATION_PICKUP_POINTS => $this->fetchPickupPoints($request, $callback),
                default => $this->fetchLabels($request, $callback),
            };

            if (!$this->_hasStatusCode($data, 401)) {
                unset($this->_refusedTokens[$cacheKey]);

                break;
            }

            if ($issued) {
                $this->_refusedTokens[$cacheKey] = true;

                break;
            }

            if (isset($this->_refusedTokens[$cacheKey])) {
                break;
            }
        }

        return $data;
    }

    /**
     * A token for the API key, from this request or an earlier one while it's valid, or a new one. Tokens last an
     * hour, and are replaced a minute early.
     *
     * @return string|array The token, or the token request's `__errors` and `__failures`
     */
    private function _getToken(string $operation, bool $refresh = false): string|array
    {
        $cacheKey = $this->_getTokenCacheKey();

        if (!$refresh && $this->_hasToken($cacheKey)) {
            return self::$tokenCache[$cacheKey]['token'];
        }

        unset(self::$tokenCache[$cacheKey]);

        // A key Nova Post refused isn't sent again, so it can't lock the account by retrying
        if (isset($this->_refusedKeys[$cacheKey])) {
            return $this->_copyFailures($this->_refusedKeys[$cacheKey], $operation);
        }

        $request = new Request([
            'method' => 'GET',
            'endpoint' => 'clients/authorization',
            'payload' => [
                'query' => [
                    'apiKey' => $this->apiKey,
                ],
            ],
        ]);

        // The token is cached before the response is logged, so the log hides it
        $callback = function(Response $response) use ($cacheKey) {
            $data = $this->_parseResponse($response);
            $token = $data['jwt'] ?? null;

            if (!$response->getErrorMessage() && is_string($token) && $token !== '') {
                self::$tokenCache[$cacheKey] = [
                    'token' => $token,
                    'expiresAt' => time() + $this->_getTokenLifetime($token) - 60,
                ];
            }

            return Arr::except($data, ['jwt']);
        };

        $data = match ($operation) {
            Failure::OPERATION_RATES => $this->fetchRates($request, $callback),
            Failure::OPERATION_TRACKING => $this->fetchTracking($request, $callback),
            Failure::OPERATION_PICKUP_POINTS => $this->fetchPickupPoints($request, $callback),
            default => $this->fetchLabels($request, $callback),
        };

        if ($token = self::$tokenCache[$cacheKey]['token'] ?? null) {
            return $token;
        }

        if (empty($data['__errors'])) {
            $data['__errors'] = [static::getName() . ' didn’t return a token for the API key.'];
        }

        // A timeout, server error or rate limit is worth trying again, but not a key Nova Post refused
        if ($this->_hasStatusCode($data, 401) || $this->_hasStatusCode($data, 403) || $this->_hasStatusCode($data, 422)) {
            $this->_refusedKeys[$cacheKey] = $data;
        }

        return $data;
    }

    private function _hasToken(string $cacheKey): bool
    {
        $cached = self::$tokenCache[$cacheKey] ?? null;

        return $cached && $cached['expiresAt'] > time();
    }

    /**
     * How long a token lasts in seconds, from its own issue and expiry times so the server's clock is used, or an
     * hour, as Nova Post documents.
     */
    private function _getTokenLifetime(string $token): int
    {
        $parts = explode('.', $token);
        $claims = json_decode((string)base64_decode(strtr($parts[1] ?? '', '-_', '+/')), true);

        if (is_array($claims) && is_numeric($claims['exp'] ?? null) && is_numeric($claims['iat'] ?? null)) {
            return max(120, (int)$claims['exp'] - (int)$claims['iat']);
        }

        return 3600;
    }

    /**
     * A copy of a refused key's errors for another request, so each request's failures name its own operation and
     * get their own reference.
     */
    private function _copyFailures(array $data, string $operation): array
    {
        $data['__failures'] = array_map(function($failure) use ($operation) {
            if (!$failure instanceof Failure) {
                return $failure;
            }

            return (clone $failure)->setOperation($operation)->setReference(null);
        }, $data['__failures'] ?? []);

        return $data;
    }

    private function _hasStatusCode(array $data, int $statusCode): bool
    {
        foreach ($data['__failures'] ?? [] as $failure) {
            if ($failure instanceof Failure && $failure->getStatusCode() === $statusCode) {
                return true;
            }
        }

        return false;
    }

    /**
     * The services to quote, which are the allowed services when they're restricted.
     */
    private function _getRequestedServiceCodes(): array
    {
        $serviceCodes = array_keys(self::getServiceCodes());

        if (!$this->getAllowedServiceCodes()) {
            return $serviceCodes;
        }

        return array_values(array_intersect($serviceCodes, array_map('strval', $this->getAllowedServiceCodes())));
    }

    /**
     * Searches Nova Post's divisions. Nova Post documents a search by coordinates, and its own clients search by
     * text, which matches a city or postcode. A city that finds nothing is tried again by postcode.
     */
    private function _findDivisions(string $operation, Address $address, array $options): array
    {
        $query = [
            'countryCodes[]' => [strtoupper($address->getCountryCode())],
            'statuses[]' => ['Working'],
            // Leaves out divisions that can't hand parcels to recipients
            'prohibitedIssuance' => '0',
            'limit' => (string)max(1, min(100, (int)($options['limit'] ?? 10))),
        ];

        if (!empty($options['categories'])) {
            $query['divisionCategories[]'] = array_values((array)$options['categories']);
        }

        $headers = [];

        if (!empty($options['language'])) {
            $headers['Accept-language'] = (string)$options['language'];
        }

        $searches = [];

        if (is_numeric($options['latitude'] ?? null) && is_numeric($options['longitude'] ?? null)) {
            $searches[] = [
                'latitude' => (string)$options['latitude'],
                'longitude' => (string)$options['longitude'],
            ];
        } elseif (!empty($options['search'])) {
            $searches[] = ['textSearch' => (string)$options['search']];
        } else {
            foreach (array_unique(array_filter([trim($address->getCity()), trim($address->getPostalCode())])) as $text) {
                $searches[] = ['textSearch' => $text];
            }
        }

        if (!$searches) {
            return $this->createUnavailableResponseData($operation, 'Nova Post needs a city, postcode or coordinates to find divisions.');
        }

        $data = [];

        foreach ($searches as $search) {
            $data = $this->_send($operation, 'GET', 'divisions', array_filter([
                'headers' => $headers,
                'query' => Query::build(array_merge($query, $search)),
            ]), fn(Response $response) => $this->_parseResponse($response));

            if (!empty($data['__errors']) || Arr::get($data, 'items')) {
                break;
            }
        }

        return $data;
    }

    /**
     * The first division whose parcel limits take every package, for pricing. Limits are in grams and millimetres,
     * and a division that doesn't give one isn't limited by it.
     */
    private function _getFittingDivision(array $divisions, array $packages): ?array
    {
        foreach ($divisions as $division) {
            if (!is_array($division) || !is_numeric($division['id'] ?? null)) {
                continue;
            }

            $limits = [
                (float)($division['maxLengthPlaceRecipient'] ?? 0),
                (float)($division['maxWidthPlaceRecipient'] ?? 0),
                (float)($division['maxHeightPlaceRecipient'] ?? 0),
            ];
            rsort($limits);

            $maxWeight = (float)($division['maxWeightPlaceRecipient'] ?? 0);
            $fits = true;

            foreach ($packages as $package) {
                $sides = [(float)$package->getLength(0), (float)$package->getWidth(0), (float)$package->getHeight(0)];
                rsort($sides);

                if ($maxWeight > 0 && (float)$package->getWeight(0) > $maxWeight) {
                    $fits = false;
                }

                foreach ($sides as $index => $side) {
                    if ($limits[$index] > 0 && $side > $limits[$index]) {
                        $fits = false;
                    }
                }
            }

            if ($fits) {
                return $division;
            }
        }

        return null;
    }

    private function _getPickupPoint(array $division, ?float $latitude, ?float $longitude): PickupPoint
    {
        $street = trim(Arr::get($division, 'fullAddress.street', '') . ' ' . Arr::get($division, 'fullAddress.building', ''));
        $pointLatitude = is_numeric($division['latitude'] ?? null) ? (float)$division['latitude'] : null;
        $pointLongitude = is_numeric($division['longitude'] ?? null) ? (float)$division['longitude'] : null;
        $distance = null;

        // Nova Post doesn't document its distance's unit, so it's measured from the search point
        if ($latitude !== null && $longitude !== null && $pointLatitude !== null && $pointLongitude !== null) {
            $distance = $this->_getDistance($latitude, $longitude, $pointLatitude, $pointLongitude);
        }

        return new PickupPoint([
            'carrier' => $this,
            'response' => $division,
            'id' => (string)($division['id'] ?? ''),
            'name' => ($division['name'] ?? null) ?: ($division['shortName'] ?? null),
            'type' => match ($division['divisionCategory'] ?? null) {
                self::DIVISION_LOCKER => PickupPoint::TYPE_LOCKER,
                self::DIVISION_POST_BRANCH => PickupPoint::TYPE_POST_OFFICE,
                self::DIVISION_CARGO_BRANCH => PickupPoint::TYPE_DEPOT,
                self::DIVISION_PARTNER_POINT => PickupPoint::TYPE_SHOP,
                default => null,
            },
            'address' => [
                'street1' => $street !== '' ? $street : (string)($division['address'] ?? ''),
                'city' => (string)(Arr::get($division, 'fullAddress.settlement') ?: Arr::get($division, 'settlement.name', '')),
                'postalCode' => (string)Arr::get($division, 'fullAddress.zipcode', ''),
                'countryCode' => (string)($division['countryCode'] ?? ''),
            ],
            'latitude' => $pointLatitude,
            'longitude' => $pointLongitude,
            'distance' => $distance,
            'openingHours' => $this->_getOpeningHours((array)($division['workSchedule'] ?? [])),
        ]);
    }

    /**
     * A day with a break is two periods, either side of it.
     */
    private function _getOpeningHours(array $schedule): array
    {
        $days = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];
        $openingHours = [];

        foreach ($schedule as $period) {
            $day = $days[strtolower((string)($period['day'] ?? ''))] ?? null;
            $open = substr((string)($period['from'] ?? ''), 0, 5);
            $close = substr((string)($period['to'] ?? ''), 0, 5);

            if ($day === null || $open === '' || $close === '') {
                continue;
            }

            $breakFrom = substr((string)($period['breakFrom'] ?? ''), 0, 5);
            $breakTo = substr((string)($period['breakTo'] ?? ''), 0, 5);

            if ($breakFrom !== '' && $breakTo !== '') {
                $openingHours[] = ['day' => $day, 'open' => $open, 'close' => $breakFrom];
                $openingHours[] = ['day' => $day, 'open' => $breakTo, 'close' => $close];
            } else {
                $openingHours[] = ['day' => $day, 'open' => $open, 'close' => $close];
            }
        }

        usort($openingHours, fn($a, $b) => [$a['day'], $a['open']] <=> [$b['day'], $b['open']]);

        return $openingHours;
    }

    /**
     * The distance between two points in metres.
     */
    private function _getDistance(float $fromLatitude, float $fromLongitude, float $toLatitude, float $toLongitude): int
    {
        $latitude = deg2rad($toLatitude - $fromLatitude);
        $longitude = deg2rad($toLongitude - $fromLongitude);
        $a = sin($latitude / 2) ** 2 + cos(deg2rad($fromLatitude)) * cos(deg2rad($toLatitude)) * sin($longitude / 2) ** 2;

        return (int)round(6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a)));
    }

    private function _getShipmentPayload(Shipment $shipment, string $serviceCode, ?PickupPoint $pickupPoint): array
    {
        $from = $shipment->getFrom();
        $to = $shipment->getTo();
        $packages = $shipment->getPackagesForCarrier($this);

        $recipient = array_merge($this->_getContact($to), [
            'countryCode' => strtoupper($to->getCountryCode()),
        ]);

        if ($this->isPickupPointService($serviceCode) && $pickupPoint) {
            $recipient = array_merge($recipient, $this->_getDivisionReference($pickupPoint->getId()));
        } else {
            $recipient['addressParts'] = $this->_getAddressParts($to);
        }

        $sender = array_merge($this->_getContact($from), $this->_getSenderLocation($from), $this->_getSenderCompany($from));

        $references = array_filter(array_map(fn(Package $package) => $package->getReference(), $packages));

        return array_filter([
            'status' => 'ReadyToShip',
            'clientOrder' => $references ? mb_substr((string)reset($references), 0, 50) : null,
            'payerType' => $this->payerType,
            'payerContractNumber' => $this->_getPayerContractNumber(),
            'parcels' => $this->_getParcels($shipment, $packages, true),
            'sender' => $sender,
            'recipient' => $recipient,
        ], fn($value) => $value !== null && $value !== '');
    }

    /**
     * Where parcels are sent from, for calculations and shipments: the sender's division, or their address.
     */
    private function _getSenderLocation(Address $from): array
    {
        $location = [
            'countryCode' => strtoupper($from->getCountryCode()),
        ];

        if ($this->senderDivision !== null && $this->senderDivision !== '') {
            return array_merge($location, $this->_getDivisionReference($this->senderDivision));
        }

        $location['addressParts'] = $this->_getAddressParts($from);

        return $location;
    }

    /**
     * A company sending with its tax number is billed as that company, and its own discount applies to rates too.
     */
    private function _getSenderCompany(Address $from): array
    {
        $companyTin = trim((string)$this->companyTin);

        if ($companyTin === '') {
            return [];
        }

        $companyName = trim($from->getCompanyName());

        return array_filter([
            'companyTin' => $companyTin,
            'companyName' => $companyName !== '' ? mb_substr($companyName, 0, 100) : null,
        ], fn($value) => $value !== null);
    }

    /**
     * Nova Post's IDs are numbers, and its division numbers look like `32521/1`, so either can be given.
     */
    private function _getDivisionReference(string $division): array
    {
        $division = trim($division);

        if (preg_match('/^\d+$/', $division)) {
            return ['divisionId' => (int)$division];
        }

        return ['divisionNumber' => $division];
    }

    private function _getContact(Address $address): array
    {
        $name = trim($address->getFullName());
        $companyName = trim($address->getCompanyName());

        return array_filter([
            'name' => mb_substr($name !== '' ? $name : $companyName, 0, 100),
            'companyName' => $companyName !== '' ? mb_substr($companyName, 0, 100) : null,
            'phone' => $this->_getPhone($address->getPhone()),
            'email' => trim($address->getEmail()),
        ], fn($value) => $value !== null && $value !== '');
    }

    /**
     * Nova Post wants phone numbers as digits in international form, such as `48512345678`. A local number is sent as
     * its digits, which Nova Post tries to complete.
     */
    private function _getPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
    }

    private function _getAddressParts(Address $address): array
    {
        [$street, $building, $flat] = $this->_splitStreet($address->getStreet1());
        $street2 = trim($address->getStreet2());
        $note = null;

        // A second address line is usually a flat or unit. Nova Post takes 10 characters for a flat, so a word such as
        // "Apartment" is dropped, and a line that still doesn't fit is sent whole as a note
        if ($street2 !== '') {
            $number = $this->_getFlatNumber($street2);

            if ($flat === null && $number !== '' && mb_strlen($number) <= 10) {
                $flat = $number;
            } else {
                $note = $street2;
            }
        }

        return array_filter([
            'city' => mb_substr(trim($address->getCity()), 0, 100),
            'region' => mb_substr(trim($address->getStateProvince()), 0, 100),
            'street' => mb_substr($street, 0, 100),
            'building' => $building !== null ? mb_substr($building, 0, 100) : null,
            'flat' => $flat !== null ? mb_substr($flat, 0, 10) : null,
            'postCode' => mb_substr(trim($address->getPostalCode()), 0, 10),
            'note' => $note !== null ? mb_substr($note, 0, 100) : null,
        ], fn($value) => $value !== null && $value !== '');
    }

    /**
     * A flat or unit line without a leading word such as "Apartment", "Flat", "m." or "Wohnung".
     */
    private function _getFlatNumber(string $line): string
    {
        $words = 'apartament|apartment|appartement|mieszkanie|wohnung|lokal|suite|flat|unit|apt|app|whg|lok|byt|m';

        return trim(preg_replace('/^(?:(?:' . $words . ')(?:\.|(?=[\s#\d]))\s*)?(?:(?:no|nr)\.?\s*|#\s*)?/iu', '', $line) ?? $line);
    }

    /**
     * Nova Post wants the building and flat apart from the street. They're taken from the end of the line, as in
     * "Marszałkowska 10/5", or the start, as in "10 Downing Street". Anything else is sent as the street.
     */
    private function _splitStreet(string $street): array
    {
        $street = trim($street);

        if (preg_match('/^(.*\D)\s+(\d+[A-Za-z]?)(?:\s*\/\s*([0-9A-Za-z]+))?$/u', $street, $matches)) {
            return [trim($matches[1], ' ,'), $matches[2], ($matches[3] ?? '') !== '' ? $matches[3] : null];
        }

        if (preg_match('/^(\d+[A-Za-z]?)(?:\s*\/\s*([0-9A-Za-z]+))?,?\s+(\D.*)$/u', $street, $matches)) {
            return [trim($matches[3]), $matches[1], ($matches[2] ?? '') !== '' ? $matches[2] : null];
        }

        return [$street, null, null];
    }

    /**
     * Parcels in grams and millimetres. Nova Post counts weight in steps of 10 g and drops anything under a step, so
     * weights are rounded up to one. Each parcel is insured for its price, and shipments need more than 1 in the
     * sender's currency.
     */
    private function _getParcels(Shipment $shipment, array $packages, bool $withDescription): array
    {
        $currency = $this->_getCurrency($shipment->getFrom()->getCountryCode());
        $parcels = [];

        foreach (array_values($packages) as $index => $package) {
            $parcel = [
                'cargoCategory' => $package->isDocument() ? 'documents' : 'parcel',
                'insuranceCost' => max(self::MIN_INSURANCE_COST, round($this->getPackageValue($shipment, $package, $currency), 2)),
                'rowNumber' => $index + 1,
                'width' => max(1, (int)ceil((float)$package->getWidth(2))),
                'length' => max(1, (int)ceil((float)$package->getLength(2))),
                'height' => max(1, (int)ceil((float)$package->getHeight(2))),
                'actualWeight' => max(10, (int)ceil(round((float)$package->getWeight(2), 2) / 10) * 10),
            ];

            if ($withDescription) {
                $description = trim($package->getDescription()) ?: trim($package->getContent()) ?: 'Goods';
                $parcel['parcelDescription'] = mb_substr($description, 0, 255);
            }

            $parcels[] = $parcel;
        }

        return $parcels;
    }

    /**
     * A recipient paying for delivery isn't billed to the sender's contract.
     */
    private function _getPayerContractNumber(): ?string
    {
        return $this->payerType === self::PAYER_RECIPIENT ? null : $this->payerContractNumber;
    }

    private function _getCurrency(string $countryCode): string
    {
        return self::CURRENCIES[strtoupper($countryCode)] ?? 'EUR';
    }

    /**
     * The shipments in a tracking response, keyed by number. Nova Post's example wraps each shipment in `items`, and
     * its schema gives one shipment's lists at the top level, so both are read.
     */
    private function _getTrackedShipments(array $data): array
    {
        $shipments = [];

        if (isset($data['items']) && is_array($data['items'])) {
            foreach ($data['items'] as $item) {
                if (!is_array($item)) {
                    continue;
                }

                foreach ($this->_getCurrentStatuses($item) as $current) {
                    if ($number = strtoupper((string)($current['number'] ?? ''))) {
                        $shipments[$number] = array_merge($item, ['currentStatus' => $current]);
                    }
                }
            }

            return $shipments;
        }

        $statuses = $this->_getCurrentStatuses($data);

        foreach ($statuses as $current) {
            $number = strtoupper((string)($current['number'] ?? ''));

            if ($number === '') {
                continue;
            }

            $shipment = array_merge($data, ['currentStatus' => $current]);

            // With several shipments, each keeps its own events. One shipment keeps them all, as a redirect or
            // return is listed under its own number.
            if (count($statuses) > 1) {
                foreach (['detailsTracking', 'historyOnlineTracking'] as $key) {
                    $shipment[$key] = array_values(array_filter((array)($data[$key] ?? []), fn($event) => strtoupper((string)($event['number'] ?? '')) === $number));
                }
            }

            $shipments[$number] = $shipment;
        }

        return $shipments;
    }

    private function _getCurrentStatuses(array $item): array
    {
        $current = $item['currentStatus'] ?? [];

        if (!is_array($current)) {
            return [];
        }

        return Arr::isAssoc($current) ? [$current] : array_values(array_filter($current, 'is_array'));
    }

    private function _getTracking(string $trackingNumber, array $shipment): Tracking
    {
        $current = (array)$shipment['currentStatus'];
        $deliveryType = (string)($current['deliveryType'] ?? '');
        $code = (string)($current['statusCode'] ?? '');

        // The online history leaves out duplicates, and planned events haven't happened yet
        $events = ($shipment['historyOnlineTracking'] ?? null) ?: ($shipment['detailsTracking'] ?? []);
        $events = array_values(array_filter((array)$events, fn($event) => is_array($event) && strtolower((string)($event['eventStatus'] ?? '')) !== 'future'));

        usort($events, fn($a, $b) => ($this->_parseDate($b['date'] ?? null)?->getTimestamp() ?? 0) <=> ($this->_parseDate($a['date'] ?? null)?->getTimestamp() ?? 0));

        return new Tracking([
            'carrier' => $this,
            'response' => $shipment,
            'trackingNumber' => $trackingNumber,
            'status' => $this->_mapStatus($code, $deliveryType),
            'statusDetail' => ($current['status'] ?? null) ?: null,
            'estimatedDelivery' => $this->_parseDate(($current['adjustedDate'] ?? null) ?: ($current['scheduledDate'] ?? null)),
            'details' => array_map(fn(array $event) => new TrackingDetail([
                'description' => (string)(($event['eventName'] ?? null) ?: ($event['event'] ?? '')),
                'date' => $this->_parseDate($event['date'] ?? null),
                'location' => implode(', ', array_filter([$event['divisionName'] ?? null, $event['settlementName'] ?? null, $event['countryCode'] ?? null])),
                'status' => $this->_mapStatus((string)($event['code'] ?? ''), $deliveryType),
                'statusDetail' => ($event['event'] ?? null) ?: null,
            ]), $events),
        ]);
    }

    /**
     * Maps a Nova Post status code to a Shippy status. Arriving at a division means it's ready to collect, unless
     * the parcel is going on to an address.
     */
    private function _mapStatus(string $code, string $deliveryType): string
    {
        $toAddress = (bool)preg_match('/address|door|courier/i', $deliveryType);

        return match ($code) {
            '1' => Tracking::STATUS_PRE_TRANSIT,
            '2' => Tracking::STATUS_CANCELLED,
            '4', '5', '6', '13', '16', '17', '19', '30', '31', '104', '112', '114', '115', '119', '120', '121', '122', '123', '125', '126', '127', '128', '197', '198', '199' => Tracking::STATUS_IN_TRANSIT,
            '7' => $toAddress ? Tracking::STATUS_IN_TRANSIT : Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            '8' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            '9', '10', '11' => Tracking::STATUS_DELIVERED,
            '101' => Tracking::STATUS_OUT_FOR_DELIVERY,
            '102', '106' => Tracking::STATUS_RETURN_TO_SENDER,
            '99', '103', '111', '113', '116' => Tracking::STATUS_FAILURE,
            '105', '117', '118', '130' => Tracking::STATUS_ERROR,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    private function _parseDate(mixed $value): ?DateTime
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new DateTime($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Decodes a JSON response and adds Nova Post's errors, which come as a list of messages or keyed by the field
     * they're about, such as `recipient.phone: validation.required`.
     */
    private function _parseResponse(Response $response): array
    {
        if (trim($response->getContent()) === '') {
            return [];
        }

        $data = $response->json();
        $errors = $this->_getErrorMessages($data['errors'] ?? null);

        if (!$errors && $response->getErrorMessage() && is_string($data['message'] ?? null) && $data['message'] !== '') {
            $errors[] = $data['message'];
        }

        if ($errors) {
            $data['__errors'] = $errors;
        }

        return $data;
    }

    private function _getErrorMessages(mixed $errors, string $field = ''): array
    {
        if (is_string($errors) || is_numeric($errors)) {
            $message = trim((string)$errors);

            if ($message === '') {
                return [];
            }

            return [$field !== '' ? "{$field}: {$message}" : $message];
        }

        if (!is_array($errors)) {
            return [];
        }

        $messages = [];

        foreach ($errors as $key => $value) {
            // A list or a generic `errorMessage` keeps the field it's under, if any
            $name = is_int($key) || $key === 'errorMessage' || $key === '' ? $field : ltrim($field . '.' . $key, '.');
            $messages = array_merge($messages, $this->_getErrorMessages($value, $name));
        }

        return $messages;
    }
}
