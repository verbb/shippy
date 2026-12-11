<?php
namespace verbb\shippy\carriers;

use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\exceptions\UnsupportedLabelFormatException;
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
use Throwable;

use Illuminate\Support\Arr;
use Psr\Http\Message\ResponseInterface;

/**
 * GLS in Germany and the other countries on GLS Group's ShipIT, through the ShipIT-Farm REST API on GLS's API gateway
 * with an OAuth2 app from the GLS developer portal. A ShipIT web backend that GLS gives a customer directly can be
 * used instead with `apiUrl`, `username` and `password`.
 *
 * GLS has no rates API and charges each business its own contract prices, so rates come from a price table.
 */
class GLSGroup extends AbstractCarrier
{
    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'GLS Group';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'cm';
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF, Label::FORMAT_PNG, Label::FORMAT_ZPL];
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return 'https://gls-group.com/GROUP/en/parcel-tracking?match=' . rawurlencode($trackingNumber);
    }

    /**
     * ShipIT picks the exact product from the route and weight, such as BusinessParcel, EuroBusinessParcel or
     * GlobalBusinessParcel, so the services are its two product groups and the delivery services booked with them.
     */
    public static function getServiceCodes(): array
    {
        return [
            'PARCEL' => 'GLS Parcel',
            'SHOP_DELIVERY' => 'GLS ShopDelivery',
            'EXPRESS' => 'GLS Express',
            'EXPRESS_0800' => 'GLS Express 08:00',
            'EXPRESS_0900' => 'GLS Express 09:00',
            'EXPRESS_1000' => 'GLS Express 10:00',
            'EXPRESS_1200' => 'GLS Express 12:00',
            'EXPRESS_1300' => 'GLS Express 13:00',
            'EXPRESS_SATURDAY_0900' => 'GLS Express Saturday 09:00',
            'EXPRESS_SATURDAY_1000' => 'GLS Express Saturday 10:00',
            'EXPRESS_SATURDAY_1200' => 'GLS Express Saturday 12:00',
        ];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['SHOP_DELIVERY'];
    }


    // Constants
    // =========================================================================

    /**
     * Each service's ShipIT product group and the ShipIT service booked with it.
     */
    public const SERVICES = [
        'PARCEL' => ['PARCEL', null],
        'SHOP_DELIVERY' => ['PARCEL', 'service_shopdelivery'],
        'EXPRESS' => ['EXPRESS', null],
        'EXPRESS_0800' => ['EXPRESS', 'service_0800'],
        'EXPRESS_0900' => ['EXPRESS', 'service_0900'],
        'EXPRESS_1000' => ['EXPRESS', 'service_1000'],
        'EXPRESS_1200' => ['EXPRESS', 'service_1200'],
        'EXPRESS_1300' => ['EXPRESS', 'service_1300'],
        'EXPRESS_SATURDAY_0900' => ['EXPRESS', 'service_saturday_0900'],
        'EXPRESS_SATURDAY_1000' => ['EXPRESS', 'service_saturday_1000'],
        'EXPRESS_SATURDAY_1200' => ['EXPRESS', 'service_saturday_1200'],
    ];

    /**
     * The most shipment units ShipIT takes in one shipment.
     */
    public const MAX_UNITS = 150;

    // ShipIT's media type for its first JSON version
    private const MEDIA_TYPE = 'application/glsVersion1+json';


    // Properties
    // =========================================================================

    protected ?string $clientId = null;
    protected ?string $clientSecret = null;
    protected ?string $contactId = null;
    protected ?string $apiUrl = null;
    protected ?string $username = null;
    protected ?string $password = null;
    protected string $middleware = 'Shippy';
    protected bool $sendShipperAddress = false;

    private static array $accessTokenCache = [];


    // Public Methods
    // =========================================================================

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    /**
     * The client ID of an app on the GLS developer portal with the ShipIT-Farm API.
     */
    public function setClientId(?string $clientId): GLSGroup
    {
        $this->clientId = $clientId;

        return $this;
    }

    public function getClientSecret(): ?string
    {
        return $this->clientSecret;
    }

    public function setClientSecret(?string $clientSecret): GLSGroup
    {
        $this->clientSecret = $clientSecret;

        return $this;
    }

    public function getContactId(): ?string
    {
        return $this->contactId;
    }

    /**
     * The shipper's Contact ID from GLS, which labels are booked on.
     */
    public function setContactId(string|int|null $contactId): GLSGroup
    {
        $this->contactId = $contactId === null ? null : (string)$contactId;

        return $this;
    }

    public function getApiUrl(): ?string
    {
        return $this->apiUrl;
    }

    /**
     * The URL of a ShipIT web backend that GLS gave the customer, such as `https://shipit-wbm-de01.gls-group.eu:8443`.
     * When it's set, requests go there with `username` and `password` instead of to the ShipIT-Farm API, and test
     * mode doesn't change it.
     */
    public function setApiUrl(?string $apiUrl): GLSGroup
    {
        $this->apiUrl = $apiUrl;

        return $this;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(?string $username): GLSGroup
    {
        $this->username = $username;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): GLSGroup
    {
        $this->password = $password;

        return $this;
    }

    public function getMiddleware(): string
    {
        return $this->middleware;
    }

    /**
     * The name of the software sending the shipment, which ShipIT records with it.
     */
    public function setMiddleware(?string $middleware): GLSGroup
    {
        $this->middleware = $middleware ?: 'Shippy';

        return $this;
    }

    public function getSendShipperAddress(): bool
    {
        return $this->sendShipperAddress;
    }

    /**
     * Whether labels send the shipment's from address. GLS takes the address from the Contact ID, and only wants it
     * sent in countries that give customers a shared Contact ID, such as the Netherlands and Hungary.
     */
    public function setSendShipperAddress(bool $sendShipperAddress): GLSGroup
    {
        $this->sendShipperAddress = $sendShipperAddress;

        return $this;
    }

    public function canFetchRates(): bool
    {
        // GLS publishes no prices for business senders, so rates need the merchant's own price table
        return parent::canFetchRates() && $this->getPriceTable() !== null;
    }

    public function canFetchTrackingStatus(): bool
    {
        return parent::canFetchTrackingStatus() && $this->_hasCredentials();
    }

    public function canCreateLabels(): bool
    {
        return parent::canCreateLabels() && $this->_hasCredentials() && (string)$this->contactId !== '';
    }

    public function canFetchPickupPoints(): bool
    {
        return parent::canFetchPickupPoints() && $this->_hasCredentials();
    }

    public function getRates(Shipment $shipment): ?RateResponse
    {
        return $this->getPriceTableRateResponse($shipment, 'EUR');
    }

    /**
     * Tracks each number with ShipIT's parcel details. A number of digits is read as GLS's parcel number, and
     * anything else as ShipIT's TrackID. ShipIT only finds parcels created with the same account.
     *
     * @throws InvalidRequestException
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->_validateCredentials();

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', (string)$trackingNumber);
            $errorCode = null;

            $request = new Request([
                'endpoint' => 'tracking/parceldetails',
                'payload' => $this->_jsonPayload([
                    (ctype_digit($trackingNumber) ? 'ParcelNumber' : 'TrackID') => $trackingNumber,
                ]),
            ]);

            $data = $this->fetchTracking($request, function(Response $response) use (&$errorCode) {
                $errorCode = $this->_getErrorHeader($response, 'error');

                return $this->_processResponse($response, Failure::OPERATION_TRACKING);
            });

            $responses[$trackingNumber] = $data;
            $unit = Arr::get($data, 'UnitDetail');

            if (is_array($unit)) {
                $tracking[] = $this->_createTracking($trackingNumber, $unit);
            } elseif ($errorCode === 'INVALID_SHIPMENT_ID') {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => $data,
                    'trackingNumber' => $trackingNumber,
                    'status' => Tracking::STATUS_NOT_FOUND,
                ]);
            }
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates one GLS shipment with a unit for each package. Options are ShipIT request fields, merged into the
     * request, such as `Shipment.IncotermCode`, `Shipment.ShipmentReference`, `CustomContent` or `PrintingOptions`,
     * apart from these:
     *
     * - `pickupPoint`, the ParcelShop a ShopDelivery parcel goes to, from `getPickupPoints()` or its ID
     * - `services`, extra ShipIT shipment services, each a service name such as `service_flexdelivery` or a service
     *   array such as `['Deposit' => ['ServiceName' => 'service_deposit', 'PlaceOfDeposit' => 'Garage']]`
     *
     * @throws InvalidRequestException
     * @throws UnsupportedLabelFormatException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->_validateCredentials();
        $this->validate('contactId');

        // The pickup point is read before the options are resolved, which removes it
        $pickupPoint = $this->getPickupPointOption($options);
        $extraServices = (array)(Arr::pull($options, 'services') ?? []);
        $options = $this->resolveLabelOptions($options);

        $serviceCode = (string)$rate->getServiceCode();
        [$product, $serviceName] = self::SERVICES[$serviceCode] ?? ['PARCEL', null];
        $services = [];

        if ($this->isPickupPointService($serviceCode)) {
            if (!$pickupPoint) {
                return $this->_labelConfigurationError('GLS ShopDelivery labels need the customer’s chosen ParcelShop as the `pickupPoint` label option.');
            }

            $services[] = [
                'ShopDelivery' => [
                    'ServiceName' => $serviceName,
                    'ParcelShopID' => $pickupPoint->getId(),
                ],
            ];
        } elseif ($serviceName) {
            $services[] = ['Service' => ['ServiceName' => $serviceName]];
        }

        foreach ($extraServices as $extraService) {
            $services[] = is_array($extraService) ? $extraService : ['Service' => ['ServiceName' => (string)$extraService]];
        }

        $packages = array_values($shipment->getPackagesForCarrier($this));

        if (count($packages) > self::MAX_UNITS) {
            return $this->_labelConfigurationError('GLS creates labels for at most ' . self::MAX_UNITS . ' packages in one shipment.');
        }

        $shipper = ['ContactID' => (string)$this->contactId];

        if ($this->sendShipperAddress) {
            $shipper['Address'] = $this->getAddress($shipment->getFrom());
        }

        $payload = [
            'Shipment' => array_filter([
                'Middleware' => $this->_truncate($this->middleware, 40),
                'Product' => $product,
                'Consignee' => $this->getConsignee($shipment->getTo()),
                'Shipper' => $shipper,
                'ShipmentUnit' => array_map(fn(Package $package) => $this->getShipmentUnit($package), $packages),
                'Service' => $services,
            ], fn($value) => $value !== []),
            'PrintingOptions' => [
                'ReturnLabels' => [
                    'TemplateSet' => 'NONE',
                    'LabelFormat' => 'PDF',
                ],
            ],
        ];

        // An explicit `PrintingOptions` replaces the default, rather than merging into it
        if (isset($options['PrintingOptions'])) {
            unset($payload['PrintingOptions']);
        }

        $payload = array_replace_recursive($payload, $options);

        $request = new Request([
            'endpoint' => 'shipments',
            'payload' => $this->_jsonPayload($payload),
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            return $this->_processResponse($response, Failure::OPERATION_LABELS);
        });

        $labels = $this->_createLabels($data, $rate);

        if (!$labels && Arr::get($data, 'CreatedShipment.ParcelData') && empty($data['__errors'])) {
            $data['__errors'][] = 'GLS created the shipment without returning a label.';
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Finds GLS ParcelShops and lockers near an address with ShipIT's ParcelShop search, or near a point when the
     * `latitude` and `longitude` options are set. Other options are `limit` (at most 100), `radius` in metres (GLS
     * searches 1 to 50 km, and 30 km by default), `type` (`SHOP`, `LOCKER`, `SHOPINSHOP` or `KEEPER`) and
     * `partnerIds`, a list of ParcelShop network partners such as `GLS_DE`.
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        if (!$this->_hasCredentials()) {
            return new PickupPointResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_PICKUP_POINTS, $this->_getCredentialsMessage('pickup points')),
            ]);
        }

        $limit = max(1, min(100, (int)($options['limit'] ?? 10)));
        $distance = null;

        if (isset($options['radius']) && is_numeric($options['radius'])) {
            $distance = (string)max(1, min(50, (int)ceil((float)$options['radius'] / 1000)));
        }

        $search = [
            'MaxNumberOfShops' => (string)$limit,
            'ParcelShopType' => isset($options['type']) ? strtoupper((string)$options['type']) : null,
            'PartnerIDs' => isset($options['partnerIds']) ? array_values((array)$options['partnerIds']) : null,
        ];

        if (isset($options['latitude'], $options['longitude'])) {
            $endpoint = 'parcelshop/distance';

            $search = array_merge([
                'Latitude' => (string)(float)$options['latitude'],
                'Longitude' => (string)(float)$options['longitude'],
                // A distance is required when searching by coordinates
                'Distance' => $distance ?? '30',
            ], $search);
        } else {
            $endpoint = 'parcelshop/address';

            $search = array_merge([
                'Street' => $this->_truncate($address->getStreet1(), 40),
                'CountryCode' => $address->getCountryCode(),
                'ZIPCode' => $address->getPostalCode(),
                'City' => $address->getCity(),
                'Distance' => $distance,
            ], $search);
        }

        $request = new Request([
            'endpoint' => $endpoint,
            'payload' => $this->_jsonPayload($this->_filter($search)),
        ]);

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            return $this->_processResponse($response, Failure::OPERATION_PICKUP_POINTS);
        });

        $pickupPoints = [];

        foreach (Arr::get($data, 'ParcelShop', []) ?? [] as $shop) {
            if (is_array($shop) && Arr::get($shop, 'ParcelShopID')) {
                $pickupPoints[] = $this->_createPickupPoint($shop, $address->getCountryCode());
            }
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => array_slice($pickupPoints, 0, $limit),
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        $headers = [
            'Accept' => self::MEDIA_TYPE . ', application/json',
        ];

        if ($this->apiUrl) {
            return $this->createHttpClient([
                'base_uri' => $this->_getWebBackendUrl(),
                'auth' => [(string)$this->username, (string)$this->password],
                'headers' => $headers,
            ]);
        }

        $baseUrl = $this->_getGatewayUrl();
        $headers['Authorization'] = 'Bearer ' . $this->getAccessToken($baseUrl);

        return $this->createHttpClient([
            'base_uri' => $baseUrl . 'shipit-farm/v1/backend/rs/',
            'headers' => $headers,
        ]);
    }


    // Protected Methods
    // =========================================================================

    /**
     * An access token from GLS's Authentication API v2 (OAuth2 client credentials), cached until shortly before it
     * expires.
     */
    protected function getAccessToken(string $baseUrl): string
    {
        $cacheKey = md5($baseUrl . '|' . $this->clientId . '|' . $this->clientSecret);
        $cachedToken = self::$accessTokenCache[$cacheKey] ?? null;

        if ($cachedToken !== null && ($cachedToken['expiresAt'] ?? 0) > time()) {
            return $cachedToken['token'];
        }

        // A failed token request throws, and is reported as the operation's failure
        $authResponse = Json::decode((string)$this->createHttpClient()
            ->request('POST', $baseUrl . 'oauth2/v2/token', [
                'auth' => [(string)$this->clientId, (string)$this->clientSecret],
                'headers' => [
                    'Accept' => 'application/json',
                ],
                'form_params' => [
                    'grant_type' => 'client_credentials',
                ],
            ])->getBody());

        $accessToken = (string)($authResponse['access_token'] ?? '');

        if ($accessToken !== '') {
            // Tokens last up to four hours
            $ttl = max(60, (int)($authResponse['expires_in'] ?? 14400) - 60);

            self::$accessTokenCache[$cacheKey] = [
                'token' => $accessToken,
                'expiresAt' => time() + $ttl,
            ];
        }

        return $accessToken;
    }

    protected function getConsignee(Address $address): array
    {
        $consignee = [
            'Address' => $this->getAddress($address),
        ];

        if ($address->isResidential()) {
            $consignee['Category'] = 'PRIVATE';
        } elseif ($address->getCompanyName() !== '') {
            $consignee['Category'] = 'BUSINESS';
        }

        return $consignee;
    }

    /**
     * A ShipIT address. The street line is sent whole, as ShipIT takes the house number in the street when it isn't
     * given separately, and a second street line goes in `Name3`.
     */
    protected function getAddress(Address $address): array
    {
        $name = trim($address->getFullName());
        $company = trim($address->getCompanyName());
        $phone = trim($address->getPhone());

        // GLS rejects phone numbers of three characters or fewer
        $phone = mb_strlen($phone) > 3 ? $this->_truncate($phone, 35) : '';

        return $this->_filter([
            'Name1' => $this->_truncate($name ?: $company, 40),
            'Name2' => $name !== '' ? $this->_truncate($company, 40) : '',
            'Name3' => $this->_truncate($address->getStreet2(), 40),
            'CountryCode' => $address->getCountryCode(),
            'Province' => $this->_truncate($address->getStateProvince(), 40),
            'ZIPCode' => $this->_truncate($address->getPostalCode(), 10),
            'City' => $this->_truncate($address->getCity(), 40),
            'Street' => $this->_truncate($address->getStreet1(), 40),
            'eMail' => $this->_truncate($address->getEmail(), 80),
            'FixedLinePhonenumber' => $phone,
            'MobilePhoneNumber' => $phone,
        ]);
    }

    protected function getShipmentUnit(Package $package): array
    {
        // GLS takes weights to two decimals, and rejects a unit without weight
        $weight = max(0.1, round((float)$package->getWeight(3), 2));

        return $this->_filter([
            'ShipmentUnitReference' => $package->getReference() !== '' ? [$this->_truncate($package->getReference(), 40)] : [],
            'Weight' => $weight,
            'Note1' => $this->_truncate($package->getDescription(), 50),
        ]);
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        $returnLabels = match ($format) {
            Label::FORMAT_PNG => ['TemplateSet' => 'NONE', 'LabelFormat' => 'PNG'],
            // ShipIT's thermal templates are for 200 and 300 dpi printers
            Label::FORMAT_ZPL => ['TemplateSet' => (int)($labelOptions['resolution'] ?? 200) >= 300 ? 'ZPL_300' : 'ZPL_200', 'LabelFormat' => 'ZEBRA'],
            default => ['TemplateSet' => 'NONE', 'LabelFormat' => 'PDF'],
        };

        return [
            'PrintingOptions' => [
                'ReturnLabels' => $returnLabels,
            ],
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['PrintingOptions'];
    }


    // Private Methods
    // =========================================================================

    private function _hasCredentials(): bool
    {
        if ($this->apiUrl) {
            return $this->username && $this->password;
        }

        return $this->clientId && $this->clientSecret;
    }

    /**
     * @throws InvalidRequestException
     */
    private function _validateCredentials(): void
    {
        if ($this->apiUrl) {
            $this->validate('username', 'password');
        } else {
            $this->validate('clientId', 'clientSecret');
        }
    }

    private function _getCredentialsMessage(string $operation): string
    {
        if ($this->apiUrl) {
            return "GLS {$operation} need the ShipIT username and password.";
        }

        return "GLS {$operation} need the client ID and secret of a GLS developer portal app.";
    }

    private function _getGatewayUrl(): string
    {
        return $this->isProduction() ? 'https://api.gls-group.net/' : 'https://api-sandbox.gls-group.net/';
    }

    /**
     * The REST base URL of a web backend, which GLS gives as the backend's address, with or without its REST path.
     */
    private function _getWebBackendUrl(): string
    {
        $url = rtrim((string)$this->apiUrl, '/');

        if (!str_ends_with($url, '/backend/rs')) {
            $url .= str_ends_with($url, '/backend') ? '/rs' : '/backend/rs';
        }

        return $url . '/';
    }

    /**
     * Request options for a JSON body in ShipIT's media type. The body is encoded here because Guzzle's `json`
     * option would replace the content type with `application/json`.
     */
    private function _jsonPayload(array $data): array
    {
        return [
            'headers' => [
                'Content-Type' => self::MEDIA_TYPE,
            ],
            'body' => Json::encode($data),
        ];
    }

    /**
     * Adds the errors ShipIT reports. ShipIT sends its errors as `error`, `message` and `args` response headers with
     * an empty body, and GLS's API gateway sends its own in the body.
     */
    private function _processResponse(Response $response, string $operation): array
    {
        $json = $response->json();
        $statusCode = $response->getResponse() ? $response->getStatusCode() : null;
        $code = $this->_getErrorHeader($response, 'error');
        $message = $this->_getErrorHeader($response, 'message');
        $messages = [];

        if ($message !== null || $code !== null) {
            $messages[] = implode(': ', array_filter([$code, $message]));
        } else {
            // The gateway lists its own errors in the body, such as for a client it doesn't know
            foreach (Arr::get($json, 'errors', []) ?? [] as $error) {
                if (is_array($error) && is_string($errorMessage = Arr::get($error, 'message')) && $errorMessage !== '') {
                    $messages[] = $errorMessage;
                }
            }

            if (!$messages && is_string($faultString = Arr::get($json, 'fault.faultstring')) && $faultString !== '') {
                $messages[] = $faultString;
            }
        }

        $isAuthentication = in_array($statusCode, [401, 403], true) || $code === 'ACCESS_TO_SHIPPER_DENIED';

        foreach ($messages as $errorMessage) {
            $json['__errors'][] = $errorMessage;

            $json['__failures'][] = $this->createFailure($operation, [
                'category' => $isAuthentication ? Failure::CATEGORY_AUTHENTICATION : Failure::CATEGORY_CARRIER,
                'code' => $code,
                'message' => $errorMessage,
                'statusCode' => $statusCode,
            ]);
        }

        return $json;
    }

    private function _getErrorHeader(Response $response, string $name): ?string
    {
        $httpResponse = $response->getResponse();

        if (!$httpResponse instanceof ResponseInterface || !$httpResponse->hasHeader($name)) {
            return null;
        }

        $value = trim($httpResponse->getHeaderLine($name));

        return $value !== '' ? $value : null;
    }

    private function _labelConfigurationError(string $message): LabelResponse
    {
        return new LabelResponse([
            'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, $message),
        ]);
    }

    /**
     * A label for each parcel when ShipIT returns a document for each, as it does for PDF labels. Otherwise one label
     * holds every document, with the first parcel's numbers and every parcel's in `trackingNumbers`.
     */
    private function _createLabels(array $data, Rate $rate): array
    {
        $parcels = array_values(array_filter(Arr::get($data, 'CreatedShipment.ParcelData', []) ?? [], 'is_array'));
        $documents = array_values(array_filter(Arr::get($data, 'CreatedShipment.PrintData', []) ?? [], 'is_array'));

        if (!$parcels || !$documents) {
            return [];
        }

        $labels = [];

        if (count($documents) === count($parcels)) {
            foreach ($parcels as $index => $parcel) {
                $labels[] = $this->_createLabel($rate, $parcel, [$documents[$index]], $parcel);
            }

            return $labels;
        }

        $trackingNumbers = array_map(fn(array $parcel) => $this->_getParcelNumber($parcel), $parcels);
        $response = array_replace(Arr::get($data, 'CreatedShipment', []), ['trackingNumbers' => $trackingNumbers]);

        return [$this->_createLabel($rate, $parcels[0], $documents, $response)];
    }

    private function _createLabel(Rate $rate, array $parcel, array $documents, array $response): Label
    {
        $content = '';

        foreach ($documents as $document) {
            $content .= $this->_decodeDocumentData(Arr::get($document, 'Data'));
        }

        $format = match (strtoupper((string)Arr::get($documents[0], 'LabelFormat', 'PDF'))) {
            'PNG' => 'png',
            'PDF' => 'pdf',
            default => 'zpl',
        };

        return new Label([
            'carrier' => $this,
            'response' => $response,
            'rate' => $rate,
            'trackingNumber' => $this->_getParcelNumber($parcel),
            'labelId' => (string)(Arr::get($parcel, 'TrackID') ?: $this->_getParcelNumber($parcel)),
            'labelData' => base64_encode($content),
            'labelMime' => $this->getLabelMime($format),
        ]);
    }

    /**
     * GLS's docs give a document's data as one base64 string, and its OpenAPI file as a list of them.
     */
    private function _decodeDocumentData(mixed $data): string
    {
        $content = '';

        foreach (is_array($data) ? $data : [$data] as $part) {
            $content .= (string)base64_decode((string)$part);
        }

        return $content;
    }

    /**
     * The parcel number printed under the label's barcode, which GLS's public tracking uses, or the TrackID without one.
     */
    private function _getParcelNumber(array $parcel): string
    {
        return (string)(Arr::get($parcel, 'ParcelNumber') ?: Arr::get($parcel, 'TrackID', ''));
    }

    private function _createTracking(string $trackingNumber, array $unit): Tracking
    {
        $history = array_values(array_filter(Arr::get($unit, 'History', []) ?? [], 'is_array'));

        // Events are listed oldest first in GLS's examples, so they're sorted to be sure
        usort($history, fn(array $a, array $b) => strcmp((string)Arr::get($b, 'Date', ''), (string)Arr::get($a, 'Date', '')));

        $latest = $history[0] ?? [];
        $status = $this->_mapTrackingStatus((string)Arr::get($latest, 'StatusCode', ''));

        if (Arr::get($unit, 'DeliveryDate')) {
            $status = Tracking::STATUS_DELIVERED;
        } elseif (!$history) {
            $status = Tracking::STATUS_PRE_TRANSIT;
        }

        $weight = Arr::get($unit, 'Weight');
        $hasWeight = is_numeric($weight);

        return new Tracking([
            'carrier' => $this,
            'response' => $unit,
            'trackingNumber' => $trackingNumber,
            'status' => $status,
            'statusDetail' => Arr::get($latest, 'Description') ?: null,
            'signedBy' => Arr::get($unit, 'Signature') ?: null,
            'weight' => $hasWeight ? (string)$weight : null,
            'weightUnit' => $hasWeight ? 'kg' : null,
            'details' => array_map(function(array $event) {
                return new TrackingDetail([
                    'description' => Arr::get($event, 'Description') ?: null,
                    'date' => $this->_parseDate((string)Arr::get($event, 'Date', '')),
                    'location' => Arr::get($event, 'Location') ?: null,
                    'status' => $this->_mapTrackingStatus((string)Arr::get($event, 'StatusCode', '')),
                    'statusDetail' => Arr::get($event, 'StatusCode') ?: null,
                ]);
            }, $history),
        ]);
    }

    private function _mapTrackingStatus(string $status): string
    {
        return match (strtoupper($status)) {
            'DATA_RECEIVED' => Tracking::STATUS_PRE_TRANSIT,
            'PICKUP', 'HUB' => Tracking::STATUS_IN_TRANSIT,
            'IN_DELIVERY' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'DELIVERED' => Tracking::STATUS_DELIVERED,
            'CANCELLED' => Tracking::STATUS_CANCELLED,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    private function _parseDate(string $date): ?DateTime
    {
        if ($date === '') {
            return null;
        }

        try {
            return new DateTime($date);
        } catch (Throwable) {
            return null;
        }
    }

    private function _createPickupPoint(array $shop, string $searchCountryCode): PickupPoint
    {
        $countryCode = strtoupper((string)Arr::get($shop, 'Address.CountryCode', ''));
        $street = trim(implode(' ', array_filter([Arr::get($shop, 'Address.Street'), Arr::get($shop, 'Address.StreetNumber')])));
        $distance = Arr::get($shop, 'AirlineDistance');
        $latitude = Arr::get($shop, 'Location.Latitude');
        $longitude = Arr::get($shop, 'Location.Longitude');

        return new PickupPoint([
            'carrier' => $this,
            'response' => $shop,
            'id' => (string)Arr::get($shop, 'ParcelShopID'),
            'name' => Arr::get($shop, 'Address.Name1') ?: null,
            'type' => strtoupper((string)Arr::get($shop, 'Type', '')) === 'LOCKER' ? PickupPoint::TYPE_LOCKER : PickupPoint::TYPE_SHOP,
            'address' => [
                'companyName' => (string)Arr::get($shop, 'Address.Name1', ''),
                'street1' => $street,
                'street2' => (string)Arr::get($shop, 'Address.Name2', ''),
                'city' => (string)Arr::get($shop, 'Address.City', ''),
                // The OpenAPI file names the postcode `Zipcode`, and GLS's docs `ZIPCode`
                'postalCode' => (string)(Arr::get($shop, 'Address.ZIPCode') ?? Arr::get($shop, 'Address.Zipcode', '')),
                // Shops are in the searched country, which fills in a missing country
                'countryCode' => strlen($countryCode) === 2 ? $countryCode : $searchCountryCode,
            ],
            'latitude' => is_numeric($latitude) ? (float)$latitude : null,
            'longitude' => is_numeric($longitude) ? (float)$longitude : null,
            // GLS gives the straight-line distance in kilometres
            'distance' => is_numeric($distance) ? (int)round((float)$distance * 1000) : null,
            'openingHours' => $this->_getOpeningHours(Arr::get($shop, 'WorkingDay', []) ?? []),
        ]);
    }

    /**
     * Opening hours for each day, with any break taken out, so a day with a lunch break has two periods.
     */
    private function _getOpeningHours(array $workingDays): array
    {
        $openingHours = [];

        foreach ($workingDays as $workingDay) {
            if (!is_array($workingDay) || !($isoDay = $this->_getIsoDay((string)Arr::get($workingDay, 'DayOfWeek', '')))) {
                continue;
            }

            $breaks = $this->_getPeriods(Arr::get($workingDay, 'Breaks.OpeningHours', []) ?? []);

            foreach ($this->_getPeriods(Arr::get($workingDay, 'OpeningHours.OpeningHours', []) ?? []) as [$open, $close]) {
                foreach ($this->_removeBreaks($open, $close, $breaks) as [$from, $to]) {
                    $openingHours[] = [
                        'day' => $isoDay,
                        'open' => sprintf('%02d:%02d', intdiv($from, 60), $from % 60),
                        'close' => sprintf('%02d:%02d', intdiv($to, 60), $to % 60),
                    ];
                }
            }
        }

        return $openingHours;
    }

    /**
     * Periods as minutes since midnight. Periods that don't open, such as the empty breaks GLS sends, are left out.
     */
    private function _getPeriods(array $hours): array
    {
        $periods = [];

        foreach ($hours as $period) {
            if (!is_array($period)) {
                continue;
            }

            $from = $this->_parseMinutes(Arr::get($period, 'From'));
            $to = $this->_parseMinutes(Arr::get($period, 'To'));

            if ($from !== null && $to !== null && $to > $from) {
                $periods[] = [$from, $to];
            }
        }

        return $periods;
    }

    private function _removeBreaks(int $open, int $close, array $breaks): array
    {
        $periods = [[$open, $close]];

        foreach ($breaks as [$breakStart, $breakEnd]) {
            $remaining = [];

            foreach ($periods as [$from, $to]) {
                if ($breakEnd <= $from || $breakStart >= $to) {
                    $remaining[] = [$from, $to];

                    continue;
                }

                if ($breakStart > $from) {
                    $remaining[] = [$from, $breakStart];
                }

                if ($breakEnd < $to) {
                    $remaining[] = [$breakEnd, $to];
                }
            }

            $periods = $remaining;
        }

        return $periods;
    }

    /**
     * ShipIT's REST times are milliseconds since midnight, offset by one hour, so 25200000 is 08:00. A time given as
     * text, as GLS's OpenAPI file describes it, is read as it's written.
     */
    private function _parseMinutes(mixed $value): ?int
    {
        if (is_int($value) || is_float($value) || (is_string($value) && preg_match('/^-?\d+$/', $value))) {
            $minutes = intdiv((int)$value, 60000) + 60;

            return $minutes >= 0 && $minutes <= 1440 ? $minutes : null;
        }

        if (is_string($value) && preg_match('/(?:^|T)(\d{1,2}):(\d{2})/', $value, $matches)) {
            return (int)$matches[1] * 60 + (int)$matches[2];
        }

        return null;
    }

    private function _getIsoDay(string $dayOfWeek): ?int
    {
        return match (strtoupper(substr(trim($dayOfWeek), 0, 3))) {
            'MON' => 1,
            'TUE' => 2,
            'WED' => 3,
            'THU' => 4,
            'FRI' => 5,
            'SAT' => 6,
            'SUN' => 7,
            default => null,
        };
    }

    private function _filter(array $values): array
    {
        return array_filter($values, fn($value) => $value !== null && $value !== '' && $value !== []);
    }

    private function _truncate(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length);
    }
}
