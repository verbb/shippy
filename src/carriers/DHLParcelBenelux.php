<?php
namespace verbb\shippy\carriers;

use verbb\shippy\Shippy;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\helpers\Json;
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
use Exception;
use Throwable;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Support\Arr;

/**
 * DHL Parcel in the Netherlands, Belgium and Luxembourg (DHL eCommerce Benelux), through DHL's API gateway. DHL
 * publishes no prices for business customers, so rates come from a price table. Labels need a My DHL Portal business
 * account, and tracking and the DHL ServicePoint finder need no credentials.
 */
class DHLParcelBenelux extends AbstractCarrier
{
    // Constants
    // =========================================================================

    public const PARCEL_TYPE_XSMALL = 'XSMALL';
    public const PARCEL_TYPE_SMALL = 'SMALL';
    public const PARCEL_TYPE_SMALL_MEDIUM = 'SMALL_MEDIUM';
    public const PARCEL_TYPE_MEDIUM = 'MEDIUM';

    /**
     * The shipment options each service books. DHL picks the product from these, the parcel type and the
     * destination.
     */
    public const SERVICE_OPTIONS = [
        'door' => ['DOOR'],
        'evening' => ['DOOR', 'EVE'],
        'saturday' => ['DOOR', 'S'],
        'express' => ['DOOR', 'EXP'],
        'mailbox' => ['BP'],
        'servicepoint' => ['PS'],
    ];


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'DHL Parcel Benelux';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'cm';
    }

    public static function getServiceCodes(): array
    {
        return [
            'door' => 'DHL Parcel',
            'evening' => 'DHL Parcel Evening Delivery',
            'saturday' => 'DHL Parcel Saturday Delivery',
            'express' => 'DHL Parcel Express',
            'mailbox' => 'DHL Mailbox Parcel',
            'servicepoint' => 'DHL Parcel to a ServicePoint',
        ];
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['servicepoint'];
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF, Label::FORMAT_ZPL];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return 'https://www.dhlparcel.nl/nl/volg-uw-zending-0?tt=' . rawurlencode($trackingNumber);
    }


    // Properties
    // =========================================================================

    protected ?string $userId = null;
    protected ?string $apiKey = null;
    protected ?string $accountId = null;

    private static array $accessTokenCache = [];


    // Public Methods
    // =========================================================================

    /**
     * The user ID from an API key created in My DHL Portal.
     */
    public function getUserId(): ?string
    {
        return $this->userId;
    }

    public function setUserId(?string $userId): DHLParcelBenelux
    {
        $this->userId = $userId;

        return $this;
    }

    /**
     * The key DHL gives with the user ID, which it shows only once.
     */
    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): DHLParcelBenelux
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    /**
     * The account number shipments are booked on, from DHL.
     */
    public function getAccountId(): ?string
    {
        return $this->accountId;
    }

    public function setAccountId(?string $accountId): DHLParcelBenelux
    {
        $this->accountId = $accountId;

        return $this;
    }

    public function canFetchRates(): bool
    {
        return parent::canFetchRates() && $this->getPriceTable() !== null;
    }

    public function canCreateLabels(): bool
    {
        return parent::canCreateLabels() && $this->userId && $this->apiKey && $this->accountId;
    }

    /**
     * DHL publishes no prices for business customers, so rates come only from the price table.
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        return $this->getPriceTableRateResponse($shipment, 'EUR');
    }

    /**
     * Tracks the numbers in one request, which needs no credentials. DHL returns the full details, such as the
     * planned delivery time and who signed, only when the receiver's postcode is given, either as the `postalCode`
     * option or after a `+` in a tracking number, such as `3SABC1234567+3542AD`. A number DHL can't find is
     * `not_found`.
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $postalCode = $this->_normalizePostalCode((string)($options['postalCode'] ?? ''));
        $keys = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', (string)$trackingNumber);

            if ($trackingNumber === '') {
                continue;
            }

            $keys[$trackingNumber] = $postalCode !== '' && !str_contains($trackingNumber, '+') ? "{$trackingNumber}+{$postalCode}" : $trackingNumber;
        }

        if (!$keys) {
            return new TrackingResponse([
                'response' => [],
                'tracking' => [],
            ]);
        }

        $data = $this->_fetchPieces(array_values($keys));
        $results = array_fill_keys(array_keys($keys), $data ?? []);

        // DHL refuses the whole request when it can't find one or more of the numbers, so try each on its own
        if ($data === null && count($keys) > 1) {
            $data = [];

            foreach ($keys as $trackingNumber => $key) {
                $results[$trackingNumber] = $this->_fetchPieces([$key]) ?? [];
                $data['items'] = array_merge($data['items'] ?? [], (array)Arr::get($results[$trackingNumber], 'items', []));
                $data = $this->mergeResponseErrors($data, $results[$trackingNumber], (string)$trackingNumber);
            }
        }

        $data ??= [];
        $tracking = [];

        foreach ($results as $trackingNumber => $result) {
            $tracking[] = $this->_createTracking((string)$trackingNumber, $result);
        }

        return new TrackingResponse([
            'response' => $data,
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates a shipment for each package, then downloads its label. Options are merged into each shipment request,
     * such as `orderReference`, `customsDeclaration`, `onBehalfOf` or `product`, apart from these:
     *
     * - `pickupPoint`, the DHL ServicePoint the customer chose, for the ServicePoint service
     * - `shipmentOptions`, more DHL shipment options to add, as keys or as `['key' => 'REFERENCE', 'input' => '…']`
     * - `parcelType`, to use in place of the one chosen from each package's weight
     * - `labelFormat`, the label's media type, `application/pdf` or `application/zpl`
     *
     * @throws InvalidRequestException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('userId', 'apiKey', 'accountId');

        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);
        $labelFormat = (string)(Arr::pull($options, 'labelFormat') ?: 'application/pdf');
        $extraOptions = (array)(Arr::pull($options, 'shipmentOptions') ?? []);
        $parcelType = (string)(Arr::pull($options, 'parcelType') ?? '');
        $serviceCode = (string)$rate->getServiceCode();

        if (!isset(self::SERVICE_OPTIONS[$serviceCode])) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, static::getName() . " has no service “{$serviceCode}”."),
            ]);
        }

        if ($this->isPickupPointService($serviceCode) && !$pickupPoint) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, static::getName() . '’s ServicePoint service needs the DHL ServicePoint the customer chose, as the `pickupPoint` label option.'),
            ]);
        }

        try {
            $httpClient = $this->getHttpClient();
        } catch (Throwable $exception) {
            return new LabelResponse([
                'response' => $this->_getAccessFailureData($exception),
            ]);
        }

        $shipmentOptions = $this->_getShipmentOptions($serviceCode, $pickupPoint, $extraOptions);
        $data = [];
        $labels = [];

        foreach ($shipment->getPackagesForCarrier($this) as $package) {
            $payload = array_replace_recursive($this->_getShipmentPayload($shipment, $package, $serviceCode, $shipmentOptions, $parcelType), $options);

            $request = new Request([
                'httpClient' => $httpClient,
                'method' => 'POST',
                'endpoint' => 'shipments',
                'payload' => [
                    'json' => $payload,
                ],
            ]);

            $shipmentData = $this->fetchLabels($request, function(Response $response) {
                return $this->_parseResponse($response);
            });

            $data['shipments'][] = Arr::except($shipmentData, ['__errors', '__failures']);

            $piece = Arr::get($shipmentData, 'pieces.0', []);
            $labelId = (string)Arr::get($piece, 'labelId', '');
            $trackingNumber = (string)(Arr::get($piece, 'trackerCode') ?: Arr::get($shipmentData, 'shipmentTrackerCode', ''));

            if ($labelId === '') {
                if (!isset($shipmentData['__errors'])) {
                    $shipmentData['__errors'] = [static::getName() . ' didn’t return a label for the shipment.'];
                }

                $data = $this->mergeResponseErrors($data, $shipmentData, $trackingNumber !== '' ? $trackingNumber : null);

                continue;
            }

            // The shipment exists from here, so a failed download still reports its tracking number
            $file = $this->fetchLabelFile(new Request([
                'httpClient' => $httpClient,
                'method' => 'GET',
                'endpoint' => 'labels/' . rawurlencode($labelId),
                'payload' => [
                    'headers' => [
                        'Accept' => $labelFormat,
                    ],
                ],
            ]));

            if (!isset($file['content'])) {
                $data = $this->mergeResponseErrors($data, $file, $trackingNumber !== '' ? $trackingNumber : $labelId);

                continue;
            }

            $labels[] = new Label([
                'carrier' => $this,
                'response' => $shipmentData,
                'rate' => $rate,
                'trackingNumber' => $trackingNumber,
                'labelId' => $labelId,
                'labelData' => base64_encode($file['content']),
                'labelMime' => $this->getLabelMime($labelFormat),
            ]);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Looks up DHL ServicePoints near an address, nearest first, which needs no credentials. Options are `limit`
     * (10 by default), `latitude`, `longitude` and `radius` in metres to search around a point, `lockers` (`false`
     * to leave out parcel lockers) and `serviceType` (`parcel-last-mile` by default, for points that hand parcels
     * to customers).
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        $countryCode = strtoupper($address->getCountryCode());

        if (isset($options['latitude'], $options['longitude'])) {
            $query = [
                'latitude' => (string)$options['latitude'],
                'longitude' => (string)$options['longitude'],
                'radius' => isset($options['radius']) ? (string)(int)$options['radius'] : null,
            ];
        } else {
            [$street, $houseNumber] = $this->_splitStreet($address->getStreet1());

            $query = [
                'postalCode' => $this->_normalizePostalCode($address->getPostalCode(), $countryCode),
                'city' => $address->getCity(),
                'street' => $street,
                'houseNumber' => $houseNumber,
            ];
        }

        $query['limit'] = (string)max(1, min(50, (int)($options['limit'] ?? 10)));
        $query['serviceType'] = array_key_exists('serviceType', $options) ? $options['serviceType'] : 'parcel-last-mile';

        if (isset($options['lockers'])) {
            $query['isLocker'] = $options['lockers'] ? 'true' : 'false';
        }

        $request = new Request([
            'httpClient' => $this->_getPublicHttpClient(),
            'method' => 'GET',
            'endpoint' => 'parcel-shop-locations/' . rawurlencode($countryCode),
            'payload' => [
                'query' => array_filter($query, fn($value) => $value !== null && $value !== ''),
            ],
        ]);

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            return $this->_parseResponse($response);
        });

        $pickupPoints = [];

        foreach (Arr::get($data, 'items', []) as $location) {
            if (!is_array($location) || (string)Arr::get($location, 'id', '') === '') {
                continue;
            }

            $street = trim(implode(' ', array_filter([
                Arr::get($location, 'address.street'),
                Arr::get($location, 'address.number'),
                Arr::get($location, 'address.addition'),
            ], fn($value) => is_scalar($value) && (string)$value !== '')));

            $pickupPoints[] = new PickupPoint([
                'carrier' => $this,
                'response' => $location,
                'id' => (string)$location['id'],
                'name' => (string)Arr::get($location, 'name', ''),
                'type' => $this->_getPickupPointType((string)Arr::get($location, 'shopType', '')),
                'address' => [
                    'street1' => $street,
                    'city' => (string)Arr::get($location, 'address.city', ''),
                    'postalCode' => (string)(Arr::get($location, 'address.postalCode') ?: Arr::get($location, 'address.zipCode', '')),
                    'countryCode' => (string)Arr::get($location, 'address.countryCode', ''),
                ],
                'latitude' => Arr::get($location, 'geoLocation.latitude'),
                'longitude' => Arr::get($location, 'geoLocation.longitude'),
                'distance' => Arr::get($location, 'distance'),
                'openingHours' => $this->_getOpeningHours((array)Arr::get($location, 'openingTimes', [])),
            ]);
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => $pickupPoints,
        ]);
    }

    /**
     * The client for the endpoints that need a token, which it fetches when there isn't a current one. A token
     * DHL refuses throws.
     */
    public function getHttpClient(): HttpClient
    {
        $baseUrl = $this->_getBaseUrl();

        return $this->createHttpClient([
            'base_uri' => $baseUrl,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->getAccessToken($baseUrl),
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);
    }


    // Protected Methods
    // =========================================================================

    /**
     * @throws Exception
     */
    protected function getAccessToken(string $baseUrl): string
    {
        $cacheKey = md5($baseUrl . '|' . $this->userId . '|' . $this->apiKey);
        $cachedToken = self::$accessTokenCache[$cacheKey] ?? null;

        if ($cachedToken !== null && ($cachedToken['expiresAt'] ?? 0) > time()) {
            return $cachedToken['token'];
        }

        $authResponse = Json::decode((string)$this->createHttpClient()
            ->request('POST', $baseUrl . 'authenticate/api-key', [
                'headers' => [
                    'Accept' => 'application/json',
                ],
                'json' => [
                    'userId' => (string)$this->userId,
                    'key' => (string)$this->apiKey,
                ],
            ])->getBody());

        $accessToken = $authResponse['accessToken'] ?? '';

        if (!is_string($accessToken) || $accessToken === '') {
            throw new Exception(static::getName() . ' didn’t return an access token.');
        }

        // The expiry is a Unix time, and a token is dropped a minute early so a request never sends a stale one
        $expiresAt = (int)($authResponse['accessTokenExpiration'] ?? 0) ?: time() + 600;

        self::$accessTokenCache[$cacheKey] = [
            'token' => $accessToken,
            'expiresAt' => $expiresAt - 60,
        ];

        return $accessToken;
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        return [
            'labelFormat' => $format === Label::FORMAT_ZPL ? 'application/zpl' : 'application/pdf',
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['labelFormat'];
    }


    // Private Methods
    // =========================================================================

    private function _getBaseUrl(): string
    {
        return $this->isProduction() ? 'https://api-gw.dhlparcel.nl/' : 'https://api-gw-accept.dhlparcel.nl/';
    }

    private function _getPublicHttpClient(): HttpClient
    {
        return $this->createHttpClient([
            'base_uri' => $this->_getBaseUrl(),
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);
    }

    /**
     * Response data for a token DHL refused or couldn't issue, so the labels report it rather than throwing.
     */
    private function _getAccessFailureData(Throwable $exception): array
    {
        $statusCode = null;
        $message = $exception->getMessage();

        if ($exception instanceof RequestException && $exception->getResponse()) {
            $statusCode = $exception->getResponse()->getStatusCode();
            $reason = $this->_getErrorMessages(Json::decode((string)$exception->getResponse()->getBody()));
            $message = static::getName() . ' refused the API key' . ($reason ? ': ' . implode(' ', $reason) : " ({$statusCode}).");
        }

        Shippy::error('{name}: {message}', [
            'name' => static::getName(),
            'message' => $message,
        ]);

        $failure = $this->createFailure(Failure::OPERATION_LABELS, [
            // A refused or empty token response is an authentication failure, and no response at all a transport one
            'category' => $exception instanceof TransferException && $statusCode === null ? Failure::CATEGORY_TRANSPORT : Failure::CATEGORY_AUTHENTICATION,
            'message' => $message,
            'statusCode' => $statusCode,
            'exception' => $exception,
        ]);

        return [
            '__errors' => [$message],
            '__failures' => [$failure],
        ];
    }

    /**
     * The service's shipment options, then any others asked for. The ServicePoint option carries the point's ID.
     */
    private function _getShipmentOptions(string $serviceCode, ?PickupPoint $pickupPoint, array $extraOptions): array
    {
        $shipmentOptions = [];

        foreach (self::SERVICE_OPTIONS[$serviceCode] as $key) {
            $shipmentOptions[$key] = $key === 'PS' && $pickupPoint ? ['key' => 'PS', 'input' => $pickupPoint->getId()] : ['key' => $key];
        }

        foreach ($extraOptions as $option) {
            $option = is_array($option) ? $option : ['key' => (string)$option];
            $key = strtoupper((string)($option['key'] ?? ''));

            if ($key !== '') {
                $shipmentOptions[$key] = array_merge($option, ['key' => $key]);
            }
        }

        return array_values($shipmentOptions);
    }

    private function _getShipmentPayload(Shipment $shipment, Package $package, string $serviceCode, array $shipmentOptions, string $parcelType): array
    {
        $receiver = $this->_getContact($shipment->getTo());

        // Delivery to a ServicePoint, a mailbox, or in the evening or on a Saturday is for consumers only
        if ($serviceCode !== 'door' && $serviceCode !== 'express') {
            $receiver['address']['isBusiness'] = false;
        }

        $piece = [
            'parcelType' => $parcelType !== '' ? $parcelType : $this->_getParcelType($package, $serviceCode),
            'quantity' => 1,
        ];

        $weight = round((float)$package->getWeight(), 2);

        if ($weight > 0) {
            $piece['weight'] = $weight;
        }

        $dimensions = $this->_getDimensions($package);

        // Packages without dimensions leave them for DHL to take from the parcel type
        if (min($dimensions) > 0) {
            $piece['dimensions'] = $dimensions;
        }

        $shipper = $this->_getContact($shipment->getFrom());
        $shipper['address']['isBusiness'] = true;

        return [
            'shipmentId' => $this->_createUuid(),
            'receiver' => $receiver,
            'shipper' => $shipper,
            'accountId' => (string)$this->accountId,
            'options' => $shipmentOptions,
            'returnLabel' => false,
            'pieces' => [$piece],
        ];
    }

    /**
     * The smallest parcel type that holds a package's weight and size. DHL checks both against the type it's given, so
     * a light but long package needs a larger type than its weight alone. A mailbox parcel is always the smallest
     * type, and a package too big for every type is sent as `MEDIUM` for DHL to report.
     */
    private function _getParcelType(Package $package, string $serviceCode): string
    {
        if ($serviceCode === 'mailbox') {
            return self::PARCEL_TYPE_XSMALL;
        }

        $weight = (float)$package->getWeight();
        $dimensions = array_values($this->_getDimensions($package));

        // DHL's maximum weight in kilograms, and length, width and height in centimetres, for each type
        $limits = [
            self::PARCEL_TYPE_SMALL => [10, 80, 60, 50],
            self::PARCEL_TYPE_SMALL_MEDIUM => [20, 80, 60, 50],
            self::PARCEL_TYPE_MEDIUM => [31, 180, 100, 50],
        ];

        foreach ($limits as $parcelType => [$maxWeight, $maxLength, $maxWidth, $maxHeight]) {
            if ($weight <= $maxWeight && $dimensions[0] <= $maxLength && $dimensions[1] <= $maxWidth && $dimensions[2] <= $maxHeight) {
                return $parcelType;
            }
        }

        return self::PARCEL_TYPE_MEDIUM;
    }

    /**
     * A package's dimensions in centimetres, longest first, as DHL measures the length as the longest side.
     */
    private function _getDimensions(Package $package): array
    {
        $sides = [
            round((float)$package->getLength(), 1),
            round((float)$package->getWidth(), 1),
            round((float)$package->getHeight(), 1),
        ];

        rsort($sides);

        return array_combine(['length', 'width', 'height'], $sides);
    }

    private function _getContact(Address $address): array
    {
        [$street, $number, $addition] = $this->_splitStreet($address->getStreet1());
        $street2 = trim($address->getStreet2());

        // A short second line, such as "bis" or "3 hoog", is the house number's addition
        if ($addition === null && $street2 !== '' && mb_strlen($street2) <= 10) {
            $addition = $street2;
        }

        $countryCode = strtoupper($address->getCountryCode());
        $companyName = trim($address->getCompanyName());

        $contact = [
            'name' => array_filter([
                'firstName' => trim($address->getFirstName()),
                'lastName' => trim($address->getLastName()),
                'companyName' => $companyName,
            ], fn($value) => $value !== ''),
            'address' => array_filter([
                'countryCode' => $countryCode,
                'postalCode' => $this->_normalizePostalCode($address->getPostalCode(), $countryCode),
                'city' => $address->getCity(),
                'street' => $street,
                'number' => $number,
                'addition' => $addition,
                'isBusiness' => $companyName !== '',
            ], fn($value) => $value !== null && $value !== ''),
            'email' => $address->getEmail(),
            'phoneNumber' => $address->getPhone(),
        ];

        return array_filter($contact, fn($value) => $value !== null && $value !== '');
    }

    /**
     * Splits a street line into the street, the house number and its addition, such as "Reactorweg 25 A". A line
     * that starts with the number, as in Belgium and Luxembourg it sometimes does, is split too.
     */
    private function _splitStreet(string $street): array
    {
        $street = trim($street);

        if (preg_match('/^(.*\S)\s+(\d+)\s*[-\/]?\s*([A-Za-z0-9]{1,6}(?:\s[A-Za-z0-9]{1,4})?)?$/u', $street, $matches) && preg_match('/\D/u', $matches[1])) {
            return [trim($matches[1], ' ,'), $matches[2], ($matches[3] ?? '') !== '' ? $matches[3] : null];
        }

        if (preg_match('/^(\d+)\s*([A-Za-z]{1,2})?,?\s+(\D.*)$/u', $street, $matches)) {
            return [trim($matches[3]), $matches[1], ($matches[2] ?? '') !== '' ? $matches[2] : null];
        }

        return [$street, null, null];
    }

    /**
     * Dutch postcodes are checked as "9999XX", so their space is removed.
     */
    private function _normalizePostalCode(string $postalCode, string $countryCode = 'NL'): string
    {
        $postalCode = strtoupper(trim($postalCode));

        return $countryCode === 'NL' ? str_replace(' ', '', $postalCode) : $postalCode;
    }

    private function _createUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function _getPickupPointType(string $shopType): ?string
    {
        $shopType = strtolower($shopType);

        return match (true) {
            $shopType === 'parcelshop' => PickupPoint::TYPE_SHOP,
            str_contains($shopType, 'locker'), str_contains($shopType, 'station') => PickupPoint::TYPE_LOCKER,
            str_contains($shopType, 'postoffice') => PickupPoint::TYPE_POST_OFFICE,
            default => null,
        };
    }

    private function _getOpeningHours(array $openingTimes): array
    {
        $openingHours = [];

        foreach ($openingTimes as $openingTime) {
            $day = (int)Arr::get($openingTime, 'weekDay', 0);
            $open = substr((string)Arr::get($openingTime, 'timeFrom', ''), 0, 5);
            $close = substr((string)Arr::get($openingTime, 'timeTo', ''), 0, 5);

            if ($day >= 1 && $day <= 7 && $open !== '' && $close !== '') {
                $openingHours[] = ['day' => $day, 'open' => $open, 'close' => $close];
            }
        }

        return $openingHours;
    }

    /**
     * Fetches the pieces for some tracking keys, or `null` when DHL answers with a 404, which means it couldn't find
     * one or more of them.
     */
    private function _fetchPieces(array $keys): ?array
    {
        $request = new Request([
            'httpClient' => $this->_getPublicHttpClient(),
            'method' => 'GET',
            'endpoint' => 'track-trace',
            'payload' => [
                'query' => [
                    'key' => implode(',', $keys),
                ],
            ],
        ]);

        $data = $this->fetchTracking($request, function(Response $response) {
            return $this->_parseResponse($response);
        });

        foreach ($data['__failures'] ?? [] as $failure) {
            if ($failure->getStatusCode() === 404) {
                return null;
            }
        }

        return $data;
    }

    /**
     * The tracking for a number from a track-trace response, which lists a piece for each number it found.
     */
    private function _createTracking(string $trackingNumber, array $data): Tracking
    {
        $barcode = explode('+', $trackingNumber, 2)[0];
        $piece = null;

        foreach ((array)Arr::get($data, 'items', []) as $item) {
            if (is_array($item) && ((string)Arr::get($item, 'barcode', '') === $barcode || in_array($barcode, (array)Arr::get($item, 'barcodes', []), true))) {
                $piece = $item;

                break;
            }
        }

        if ($piece === null) {
            return new Tracking([
                'carrier' => $this,
                'trackingNumber' => $barcode,
                'status' => isset($data['__errors']) ? Tracking::STATUS_ERROR : Tracking::STATUS_NOT_FOUND,
                'errors' => $data['__errors'] ?? [],
                'response' => $data,
            ]);
        }

        // Leg events record the shipment's registration and routing, so they're left out of the history
        $events = array_values(array_filter((array)Arr::get($piece, 'events', []), function($event) {
            return is_array($event) && Arr::get($event, 'category') !== 'LEG';
        }));

        $latest = $events ? end($events) : null;
        $status = $latest ? $this->_mapTrackingStatus((string)Arr::get($latest, 'category', '')) : Tracking::STATUS_PRE_TRANSIT;

        if ((string)Arr::get($piece, 'deliveredAt', '') !== '') {
            $status = Tracking::STATUS_DELIVERED;
        }

        $plannedTimeframe = (string)(Arr::get($piece, 'plannedDeliveryTimeframe') ?: ($latest ? Arr::get($latest, 'plannedDeliveryTimeframe', '') : ''));
        $weight = Arr::get($piece, 'weight');

        return new Tracking([
            'carrier' => $this,
            'response' => $piece,
            'trackingNumber' => $barcode,
            'status' => $status,
            'statusDetail' => $latest ? (string)Arr::get($latest, 'status', '') : null,
            'estimatedDelivery' => $this->_parseDate(explode('/', $plannedTimeframe, 2)[0]) ?? $this->_parseDate(Arr::get($piece, 'transitTime.expectedDeliveryMoment')),
            'signedBy' => $latest ? (Arr::get($latest, 'signer') ?: null) : null,
            'weight' => is_numeric($weight) ? (string)$weight : null,
            'weightUnit' => is_numeric($weight) ? 'kg' : null,
            'details' => array_map(function($event) {
                $code = (string)Arr::get($event, 'status', '');

                return new TrackingDetail([
                    'description' => ucfirst(strtolower(str_replace('_', ' ', $code))),
                    'date' => $this->_parseDate(Arr::get($event, 'timestamp')),
                    'location' => Arr::get($event, 'deliveryAddress.city') ?: null,
                    'status' => $this->_mapTrackingStatus((string)Arr::get($event, 'category', '')),
                    'statusDetail' => $code,
                ]);
            }, array_reverse($events)),
        ]);
    }

    private function _mapTrackingStatus(string $category): string
    {
        return match ($category) {
            'DATA_RECEIVED', 'LEG' => Tracking::STATUS_PRE_TRANSIT,
            'UNDERWAY', 'CUSTOMS', 'INTERVENTION' => Tracking::STATUS_IN_TRANSIT,
            'IN_DELIVERY' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'DELIVERED' => Tracking::STATUS_DELIVERED,
            'EXCEPTION', 'PROBLEM' => Tracking::STATUS_FAILURE,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    private function _parseDate(mixed $date): ?DateTime
    {
        if (!is_string($date) || trim($date) === '') {
            return null;
        }

        try {
            return new DateTime($date);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * DHL answers with an object or a list. Lists are kept under `items`, so errors can be added beside them.
     */
    private function _parseResponse(Response $response): array
    {
        $content = trim($response->getContent());

        // Some errors are plain text
        if ($response->getErrorMessage() && $content !== '' && !in_array($content[0], ['{', '['], true)) {
            return ['__errors' => [$content]];
        }

        if ($content === '') {
            return [];
        }

        $json = $response->json();

        if ($json !== [] && array_keys($json) === range(0, count($json) - 1)) {
            $json = ['items' => $json];
        }

        if ($response->getErrorMessage() && ($messages = $this->_getErrorMessages($json))) {
            $json['__errors'] = $messages;
        }

        return $json;
    }

    private function _getErrorMessages(array $json): array
    {
        $messages = [];

        foreach (['message', 'error', 'details', 'errors'] as $key) {
            foreach ((array)($json[$key] ?? []) as $field => $value) {
                if (is_array($value)) {
                    $value = $value['message'] ?? $value['description'] ?? Json::encode($value);
                }

                if (is_scalar($value) && (string)$value !== '') {
                    $messages[] = is_string($field) ? "{$field}: {$value}" : (string)$value;
                }
            }
        }

        return array_values(array_unique($messages));
    }
}
