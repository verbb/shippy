<?php
namespace verbb\shippy\carriers;

use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\helpers\Json;
use verbb\shippy\helpers\Xml;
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
use DateTimeZone;
use Throwable;

use CommerceGuys\Addressing\Country\CountryRepository;
use GuzzleHttp\Psr7\Query;
use Illuminate\Support\Arr;

/**
 * DHL Paket for business customers in Germany, through DHL's Parcel DE Shipping API v2, Parcel DE Tracking and the
 * Location Finder - Unified API. DHL has no rates API and prices are set by each business's contract, so rates come
 * from a price table.
 */
class DHLParcelGermany extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * Each product's procedure, the two digits after the EKP in a billing number.
     */
    public const PRODUCT_PROCEDURES = [
        'V01PAK' => '01',
        'V53WPAK' => '53',
        'V54EPAK' => '54',
        'V62KP' => '62',
        'V66WPI' => '66',
    ];

    /**
     * The most shipments the Shipping API accepts in one request.
     */
    public const SHIPMENTS_PER_REQUEST = 30;

    public const PICKUP_POINT_PACKSTATION = 'packstation';
    public const PICKUP_POINT_POSTFILIALE = 'postfiliale';

    // Codes Parcel DE Tracking gives a failed request
    private const TRACKING_LOGIN_FAILED = '5';
    private const TRACKING_NOT_FOUND = '100';


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'DHL Parcel Germany';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'g';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'mm';
    }

    public static function getServiceCodes(): array
    {
        return [
            'V01PAK' => 'DHL Paket',
            'V62KP' => 'DHL Kleinpaket',
            'V53WPAK' => 'DHL Paket International',
            'V54EPAK' => 'DHL Europaket',
            'V66WPI' => 'Warenpost International',
        ];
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
        return "https://www.dhl.de/de/privatkunden/pakete-empfangen/verfolgen.html?piececode={$trackingNumber}";
    }


    // Properties
    // =========================================================================

    protected ?string $apiKey = null;
    protected ?string $apiSecret = null;
    protected ?string $username = null;
    protected ?string $password = null;
    protected ?string $accountNumber = null;
    protected string $participation = '01';
    protected array $billingNumbers = [];
    protected string $profile = 'STANDARD_GRUPPENPROFIL';
    protected ?string $trackingUsername = null;
    protected ?string $trackingPassword = null;
    protected ?string $locationFinderApiKey = null;

    private static array $accessTokenCache = [];


    // Public Methods
    // =========================================================================

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): DHLParcelGermany
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    public function getApiSecret(): ?string
    {
        return $this->apiSecret;
    }

    public function setApiSecret(?string $apiSecret): DHLParcelGermany
    {
        $this->apiSecret = $apiSecret;

        return $this;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(?string $username): DHLParcelGermany
    {
        $this->username = $username;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): DHLParcelGermany
    {
        $this->password = $password;

        return $this;
    }

    /**
     * The business customer's 10-digit EKP number, which starts each billing number.
     */
    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): DHLParcelGermany
    {
        $this->accountNumber = $accountNumber;

        return $this;
    }

    /**
     * The two characters that end each billing number, from the contract. Billing numbers set for a product in
     * `billingNumbers` take precedence.
     */
    public function getParticipation(): string
    {
        return $this->participation;
    }

    public function setParticipation(?string $participation): DHLParcelGermany
    {
        $this->participation = $participation ?: '01';

        return $this;
    }

    public function getBillingNumbers(): array
    {
        return $this->billingNumbers;
    }

    /**
     * Full 14-character billing numbers keyed by product code, such as `['V01PAK' => '33333333330102']`.
     */
    public function setBillingNumbers(array $billingNumbers): DHLParcelGermany
    {
        $this->billingNumbers = $billingNumbers;

        return $this;
    }

    public function getProfile(): string
    {
        return $this->profile;
    }

    public function setProfile(?string $profile): DHLParcelGermany
    {
        $this->profile = $profile ?: 'STANDARD_GRUPPENPROFIL';

        return $this;
    }

    public function getTrackingUsername(): ?string
    {
        return $this->trackingUsername;
    }

    public function setTrackingUsername(?string $trackingUsername): DHLParcelGermany
    {
        $this->trackingUsername = $trackingUsername;

        return $this;
    }

    public function getTrackingPassword(): ?string
    {
        return $this->trackingPassword;
    }

    public function setTrackingPassword(?string $trackingPassword): DHLParcelGermany
    {
        $this->trackingPassword = $trackingPassword;

        return $this;
    }

    public function getLocationFinderApiKey(): ?string
    {
        return $this->locationFinderApiKey;
    }

    public function setLocationFinderApiKey(?string $locationFinderApiKey): DHLParcelGermany
    {
        $this->locationFinderApiKey = $locationFinderApiKey;

        return $this;
    }

    /**
     * The billing number a product is booked on, from `billingNumbers` or built from the EKP, the product's
     * procedure and the participation.
     */
    public function getBillingNumber(string $product): ?string
    {
        if ($billingNumber = (string)($this->billingNumbers[$product] ?? '')) {
            return $billingNumber;
        }

        $procedure = self::PRODUCT_PROCEDURES[$product] ?? null;

        if (!$this->accountNumber || !$procedure) {
            return null;
        }

        return $this->accountNumber . $procedure . $this->participation;
    }

    public function canFetchRates(): bool
    {
        return parent::canFetchRates() && $this->getPriceTable() !== null;
    }

    public function canFetchTrackingStatus(): bool
    {
        return parent::canFetchTrackingStatus() && $this->_hasApiCredentials() && $this->_getTrackingUsername() && $this->_getTrackingPassword();
    }

    public function canCreateLabels(): bool
    {
        return parent::canCreateLabels() && $this->_hasApiCredentials() && $this->username && $this->password && ($this->accountNumber || $this->billingNumbers);
    }

    public function canFetchPickupPoints(): bool
    {
        return parent::canFetchPickupPoints() && (bool)($this->locationFinderApiKey ?: $this->apiKey);
    }

    /**
     * DHL publishes no prices for business customers, so rates come only from the price table.
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        return $this->getPriceTableRateResponse($shipment, 'EUR');
    }

    /**
     * Tracks each number with Parcel DE Tracking. Its credentials are the `trackingUsername` and `trackingPassword`
     * DHL issues for tracking, or the business customer user when they aren't set, and the gateway takes the API key
     * and secret.
     *
     * @throws InvalidRequestException
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('apiKey', 'apiSecret');

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', (string)$trackingNumber);

            $request = new Request([
                'httpClient' => $this->getTrackingHttpClient(),
                'method' => 'GET',
                'endpoint' => 'shipments',
                'payload' => [
                    'query' => [
                        'xml' => $this->_getTrackingXml($trackingNumber, (string)($options['language'] ?? 'en')),
                    ],
                ],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_parseTrackingXml($response);
            });

            $responses[$trackingNumber] = $data;
            $tracking[] = $this->_createTracking($trackingNumber, $data);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates a shipment for each package, with one label each. Options are merged into each shipment in the request,
     * such as `services`, `customs` or `refNo`, apart from these:
     *
     * - `pickupPoint`, a Packstation or Postfiliale from `getPickupPoints()`, with the customer's `postNumber`
     * - `docFormat` (`PDF` or `ZPL2`), `printFormat`, `retourePrintFormat`, `combine` and `mustEncode`, sent as query
     *   parameters
     *
     * @throws InvalidRequestException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('apiKey', 'apiSecret', 'username', 'password');

        $pickupPoint = $this->getPickupPointOption($options);
        $postNumber = trim((string)Arr::pull($options, 'postNumber'));
        $options = $this->resolveLabelOptions($options);
        $product = (string)$rate->getServiceCode();

        if (!$billingNumber = $this->getBillingNumber($product)) {
            return $this->_labelConfigurationError("There’s no billing number for “{$product}”. Set `accountNumber`, or the product’s billing number in `billingNumbers`.");
        }

        $consignee = $this->getConsignee($shipment->getTo());

        if ($pickupPoint) {
            $consignee = $this->getPickupPointConsignee($pickupPoint, $shipment->getTo(), $postNumber);

            if (is_string($consignee)) {
                return $this->_labelConfigurationError($consignee);
            }
        }

        // Query parameters are pulled out, and the rest are merged into each shipment
        $query = array_filter([
            'docFormat' => Arr::pull($options, 'docFormat'),
            'printFormat' => Arr::pull($options, 'printFormat'),
            'retourePrintFormat' => Arr::pull($options, 'retourePrintFormat'),
            'combine' => $this->_queryBoolean(Arr::pull($options, 'combine')),
            'mustEncode' => $this->_queryBoolean(Arr::pull($options, 'mustEncode')),
        ], fn($value) => $value !== null && $value !== '');

        $shipments = [];

        foreach ($shipment->getPackages() as $package) {
            $shipments[] = array_replace_recursive(array_filter([
                'product' => $product,
                'billingNumber' => $billingNumber,
                'refNo' => $this->_getReference($package),
                'shipper' => $this->getShipper($shipment->getFrom()),
                'consignee' => $consignee,
                'details' => $this->getShipmentDetails($package, $shipment),
            ], fn($value) => $value !== null), $options);
        }

        $labels = [];
        $responses = [];

        foreach (array_chunk($shipments, self::SHIPMENTS_PER_REQUEST) as $chunk) {
            $request = new Request([
                'endpoint' => 'orders',
                'payload' => [
                    'query' => $query,
                    'json' => [
                        'profile' => $this->profile,
                        'shipments' => $chunk,
                    ],
                ],
            ]);

            $data = $this->fetchLabels($request, function(Response $response) {
                return $this->_addValidationErrors($response->json(), $response->getStatusCode());
            });

            $responses[] = $data;

            foreach (Arr::get($data, 'items', []) as $item) {
                // Each shipment has its own status, so a request with several can partly succeed
                if (!is_array($item) || !($shipmentNo = (string)Arr::get($item, 'shipmentNo', '')) || !$this->_isSuccessStatus($item)) {
                    continue;
                }

                $document = Arr::get($item, 'label', []);
                $fileFormat = strtoupper((string)Arr::get($document, 'fileFormat', $query['docFormat'] ?? 'PDF'));

                // PDF labels are base64 encoded, and ZPL labels are the printer commands themselves
                $labelData = Arr::get($document, 'b64') ?: base64_encode((string)Arr::get($document, 'zpl2', ''));

                $labels[] = new Label([
                    'carrier' => $this,
                    'response' => $item,
                    'rate' => $rate,
                    'trackingNumber' => $shipmentNo,
                    'labelId' => $shipmentNo,
                    'labelData' => $labelData,
                    'labelMime' => $this->getLabelMime($fileFormat === 'ZPL2' ? 'zpl' : 'pdf'),
                ]);
            }
        }

        $data = count($responses) === 1 ? $responses[0] : $this->_combineResponses($responses);

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Looks up Packstations, post offices and DHL parcel shops in Germany near an address, with the Location Finder -
     * Unified API. Options are `limit`, `radius` in metres, and `locationTypes`, a list of `locker`, `postoffice`,
     * `postbank` and `servicepoint`.
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        if (!($this->locationFinderApiKey ?: $this->apiKey)) {
            return new PickupPointResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_PICKUP_POINTS, static::getName() . ' needs an `apiKey` or `locationFinderApiKey` for pickup points.'),
            ]);
        }

        // Packstations and Postfilialen can only be addressed in Germany
        if ($address->getCountryCode() !== 'DE') {
            return new PickupPointResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_PICKUP_POINTS, static::getName() . ' only delivers to pickup points in Germany.'),
            ]);
        }

        $locationTypes = (array)($options['locationTypes'] ?? ['locker', 'postoffice', 'postbank', 'servicepoint']);

        $query = array_filter([
            'countryCode' => 'DE',
            'postalCode' => $address->getPostalCode(),
            'addressLocality' => $address->getCity(),
            'streetAddress' => $address->getStreet1(),
            'providerType' => 'parcel',
            'locationType' => array_values($locationTypes),
            'serviceType' => 'parcel:pick-up-all',
            'radius' => $options['radius'] ?? null,
            'limit' => $options['limit'] ?? null,
        ], fn($value) => $value !== null && $value !== '' && $value !== []);

        $request = new Request([
            'httpClient' => $this->getLocationFinderHttpClient(),
            'method' => 'GET',
            'endpoint' => 'find-by-address',
            'payload' => [
                // Repeated keys for lists, rather than PHP's `locationType[0]` style
                'query' => Query::build($query),
            ],
        ]);

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            $json = $response->json();

            if ($response->getErrorMessage() && ($detail = Arr::get($json, 'detail'))) {
                $json['__errors'][] = (string)$detail;
            }

            return $json;
        });

        $pickupPoints = [];

        foreach (Arr::get($data, 'locations', []) as $location) {
            if (is_array($location) && ($pickupPoint = $this->_createPickupPoint($location))) {
                $pickupPoints[] = $pickupPoint;
            }
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => $pickupPoints,
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        $baseUrl = $this->_getBaseUrl();

        return $this->createHttpClient([
            'base_uri' => $baseUrl . 'parcel/de/shipping/v2/',
            'headers' => [
                'Authorization' => 'Bearer ' . $this->getAccessToken($baseUrl),
                'Accept' => 'application/json',
            ],
        ]);
    }

    public function getTrackingHttpClient(): HttpClient
    {
        return $this->createHttpClient([
            'base_uri' => $this->_getBaseUrl() . 'parcel/de/tracking/v0/',
            'auth' => [(string)$this->apiKey, (string)$this->apiSecret],
            'headers' => [
                'Accept' => 'application/xml',
            ],
        ]);
    }

    /**
     * The Location Finder - Unified API has only a production host. It's read-only, so lookups use it in test mode too.
     */
    public function getLocationFinderHttpClient(): HttpClient
    {
        return $this->createHttpClient([
            'base_uri' => 'https://api.dhl.com/location-finder/v1/',
            'headers' => [
                'DHL-API-Key' => (string)($this->locationFinderApiKey ?: $this->apiKey),
                'Accept' => 'application/json',
            ],
        ]);
    }


    // Protected Methods
    // =========================================================================

    /**
     * An access token from DHL's Parcel DE account authorisation (OAuth2 password grant), cached until shortly before
     * it expires.
     */
    protected function getAccessToken(string $baseUrl): string
    {
        $cacheKey = md5($baseUrl . '|' . $this->apiKey . '|' . $this->username);
        $cachedToken = self::$accessTokenCache[$cacheKey] ?? null;

        if ($cachedToken !== null && ($cachedToken['expiresAt'] ?? 0) > time()) {
            return $cachedToken['token'];
        }

        // A failed token request throws, and is reported as the operation's failure
        $authResponse = Json::decode((string)$this->createHttpClient()
            ->request('POST', $baseUrl . 'parcel/de/account/auth/ropc/v1/token', [
                'headers' => [
                    'Accept' => 'application/json',
                ],
                'form_params' => [
                    'grant_type' => 'password',
                    'username' => (string)$this->username,
                    'password' => (string)$this->password,
                    'client_id' => (string)$this->apiKey,
                    'client_secret' => (string)$this->apiSecret,
                ],
            ])->getBody());

        $accessToken = (string)($authResponse['access_token'] ?? '');

        if ($accessToken !== '') {
            // Tokens last 30 minutes
            $ttl = max(60, (int)($authResponse['expires_in'] ?? 1800) - 60);

            self::$accessTokenCache[$cacheKey] = [
                'token' => $accessToken,
                'expiresAt' => time() + $ttl,
            ];
        }

        return $accessToken;
    }

    /**
     * The sender. DHL prints `name1` most prominently, so it's the company when there is one.
     */
    protected function getShipper(Address $address): array
    {
        $fullName = trim($address->getFullName());
        $companyName = trim($address->getCompanyName());

        return $this->_filter([
            'name1' => $this->_truncate($companyName !== '' ? $companyName : $fullName, 50),
            'name2' => $companyName !== '' ? $this->_truncate($fullName, 50) : '',
            'addressStreet' => $this->_truncate($address->getStreet1(), 50),
            'postalCode' => $this->_truncate($address->getPostalCode(), 10),
            'city' => $this->_truncate($address->getCity(), 40),
            'country' => $this->getCountryCode($address->getCountryCode()),
            'contactName' => mb_strlen($fullName) >= 3 ? $this->_truncate($fullName, 80) : '',
            'email' => mb_strlen($address->getEmail()) >= 3 ? $this->_truncate($address->getEmail(), 80) : '',
        ]);
    }

    /**
     * A street address for the recipient. The house number can stay in `addressStreet`, which DHL accepts.
     */
    protected function getConsignee(Address $address): array
    {
        $fullName = trim($address->getFullName());
        $companyName = trim($address->getCompanyName());
        $phone = trim($address->getPhone());

        return $this->_filter([
            'name1' => $this->_truncate($fullName !== '' ? $fullName : $companyName, 50),
            'name2' => $fullName !== '' ? $this->_truncate($companyName, 50) : '',
            'addressStreet' => $this->_truncate($address->getStreet1(), 50),
            'additionalAddressInformation1' => $this->_truncate($address->getStreet2(), 60),
            'additionalAddressInformation2' => $this->_truncate($address->getStreet3(), 60),
            'postalCode' => $this->_truncate($address->getPostalCode(), 10),
            'city' => $this->_truncate($address->getCity(), 40),
            'state' => $address->getCountryCode() !== 'DE' ? $this->_truncate($address->getStateProvince(), 20) : '',
            'country' => $this->getCountryCode($address->getCountryCode()),
            // DHL asks for the phone number to be left out of shipments within Germany, and takes up to 20 characters
            'phone' => $address->getCountryCode() !== 'DE' && mb_strlen($phone) <= 20 ? $phone : '',
            'email' => mb_strlen($address->getEmail()) >= 3 ? $this->_truncate($address->getEmail(), 80) : '',
        ]);
    }

    /**
     * The recipient at a Packstation (`Locker`) or a Postfiliale or parcel shop (`PostOffice`), or an error message
     * when DHL's requirements can't be met. A Packstation needs the customer's PostNumber, and a Postfiliale needs
     * their PostNumber or email address.
     */
    protected function getPickupPointConsignee(PickupPoint $pickupPoint, Address $to, string $postNumber): array|string
    {
        [$kind, $number] = $this->_parsePickupPointId($pickupPoint);

        if (!$kind) {
            return "“{$pickupPoint->getId()}” isn’t a DHL Packstation or Postfiliale. Use a pickup point from `getPickupPoints()`.";
        }

        // A Packstation number is only unique within its postcode and city, so the point's own address is used
        $address = $pickupPoint->getAddress() ?? $to;
        $name = $this->_truncate(trim($to->getFullName()) ?: trim($to->getCompanyName()), 50);

        if ($kind === self::PICKUP_POINT_PACKSTATION) {
            if (!preg_match('/^\d{6,10}$/', $postNumber)) {
                return "Delivering to a DHL Packstation needs the customer’s PostNumber as the `postNumber` option.";
            }

            return [
                'name' => $name,
                'lockerID' => (int)$number,
                'postNumber' => $postNumber,
                'postalCode' => $this->_truncate($address->getPostalCode(), 10),
                'city' => $this->_truncate($address->getCity(), 40),
                'country' => 'DEU',
            ];
        }

        $email = mb_strlen($to->getEmail()) >= 3 ? $this->_truncate($to->getEmail(), 80) : '';

        if (!preg_match('/^\d{6,10}$/', $postNumber) && $email === '') {
            return "Delivering to a DHL Postfiliale needs the customer’s PostNumber as the `postNumber` option, or their email address.";
        }

        return $this->_filter([
            'name' => $name,
            'retailID' => (int)$number,
            'postNumber' => preg_match('/^\d{6,10}$/', $postNumber) ? $postNumber : '',
            'email' => $email,
            'postalCode' => $this->_truncate($address->getPostalCode(), 10),
            'city' => $this->_truncate($address->getCity(), 80),
            'country' => 'DEU',
        ]);
    }

    /**
     * A package's weight in grams, and its dimensions in millimetres when all three are known.
     */
    protected function getShipmentDetails(Package $package, Shipment $shipment): array
    {
        // Missing dimensions read as the smallest value once converted, so they're checked first
        $hasDimensions = !in_array(null, [$this->_getRawValue($package, 'length'), $this->_getRawValue($package, 'width'), $this->_getRawValue($package, 'height')], true);
        $package = $package->convertTo(static::getWeightUnit($shipment), static::getDimensionUnit($shipment));

        $details = [
            'weight' => [
                'uom' => 'g',
                'value' => (int)ceil((float)$package->getWeight(0)),
            ],
        ];

        $length = (int)round((float)$package->getLength(0));
        $width = (int)round((float)$package->getWidth(0));
        $height = (int)round((float)$package->getHeight(0));

        if ($hasDimensions && $length > 0 && $width > 0 && $height > 0) {
            $details = [
                'dim' => [
                    'uom' => 'mm',
                    'height' => $height,
                    'length' => $length,
                    'width' => $width,
                ],
            ] + $details;
        }

        return $details;
    }

    /**
     * DHL's three-letter country code for a two-letter one.
     */
    protected function getCountryCode(string $countryCode): string
    {
        try {
            return (string)(new CountryRepository())->get($countryCode)->getThreeLetterCode();
        } catch (Throwable) {
            return $countryCode;
        }
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        return [
            'docFormat' => $format === Label::FORMAT_ZPL ? 'ZPL2' : 'PDF',
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['docFormat'];
    }


    // Private Methods
    // =========================================================================

    private function _getBaseUrl(): string
    {
        return $this->isProduction() ? 'https://api-eu.dhl.com/' : 'https://api-sandbox.dhl.com/';
    }

    private function _hasApiCredentials(): bool
    {
        return $this->apiKey && $this->apiSecret;
    }

    private function _getTrackingUsername(): ?string
    {
        return $this->trackingUsername ?: $this->username;
    }

    private function _getTrackingPassword(): ?string
    {
        return $this->trackingPassword ?: $this->password;
    }

    /**
     * A package's own value for a dimension, or `null` when it's blank or zero.
     */
    private function _getRawValue(Package $package, string $name): ?float
    {
        $value = $package->toArray()[$name] ?? null;

        return is_numeric($value) && (float)$value > 0 ? (float)$value : null;
    }

    /**
     * The package's reference, which DHL prints on the label. It must be 8 to 35 characters.
     */
    private function _getReference(Package $package): ?string
    {
        $reference = trim($package->getReference());
        $length = mb_strlen($reference);

        return $length >= 8 && $length <= 35 ? $reference : null;
    }

    private function _isSuccessStatus(array $item): bool
    {
        $status = (int)Arr::get($item, 'sstatus.status', Arr::get($item, 'sstatus.statusCode', 200));

        return $status >= 200 && $status < 300;
    }

    /**
     * Adds DHL's validation errors for each shipment to `__errors`, keeping its warnings out of them.
     */
    private function _addValidationErrors(array $json, ?int $statusCode): array
    {
        foreach (Arr::get($json, 'items', []) as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            $messages = array_filter(Arr::get($item, 'validationMessages', []), function($message) {
                return is_array($message) && strtolower((string)Arr::get($message, 'validationState', 'error')) === 'error';
            });

            // DHL can repeat a message for the same shipment
            $texts = array_unique(array_map(function($message) {
                $property = (string)Arr::get($message, 'property', '');

                return trim(($property !== '' ? $property . ': ' : '') . Arr::get($message, 'validationMessage', ''));
            }, $messages));

            foreach ($texts as $text) {
                // The reference is the shipment's position in the request, counted from 1
                $failure = $this->createFailure(Failure::OPERATION_LABELS, [
                    'category' => Failure::CATEGORY_CARRIER,
                    'message' => $text,
                    'statusCode' => $statusCode,
                    'reference' => (string)($index + 1),
                ]);

                $json['__errors'][] = (string)$failure;
                $json['__failures'][] = $failure;
            }

            // A failed shipment without validation messages still says why in its status
            if (!$messages && !$this->_isSuccessStatus($item) && ($detail = Arr::get($item, 'sstatus.detail') ?: Arr::get($item, 'sstatus.title'))) {
                $json['__errors'][] = (string)$detail;
            }
        }

        return $json;
    }

    private function _combineResponses(array $responses): array
    {
        $data = ['items' => []];

        foreach ($responses as $response) {
            $data['items'] = array_merge($data['items'], Arr::get($response, 'items', []));
            $data = $this->mergeResponseErrors($data, $response);
        }

        return $data;
    }

    private function _labelConfigurationError(string $message): LabelResponse
    {
        return new LabelResponse([
            'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, $message),
        ]);
    }

    /**
     * The kind of point (Packstation or Postfiliale) and its number. IDs from `getPickupPoints()` say which, such as
     * `packstation-145`, and a bare number uses the point's `type`.
     */
    private function _parsePickupPointId(PickupPoint $pickupPoint): array
    {
        $id = strtolower(trim($pickupPoint->getId()));

        if (preg_match('/^(packstation|postfiliale)[\s:-]*(\d{3})$/', $id, $matches)) {
            return [$matches[1], $matches[2]];
        }

        if (preg_match('/^\d{3}$/', $id)) {
            return match ($pickupPoint->getType()) {
                PickupPoint::TYPE_LOCKER => [self::PICKUP_POINT_PACKSTATION, $id],
                PickupPoint::TYPE_POST_OFFICE, PickupPoint::TYPE_SHOP => [self::PICKUP_POINT_POSTFILIALE, $id],
                default => [null, null],
            };
        }

        return [null, null];
    }

    private function _createPickupPoint(array $location): ?PickupPoint
    {
        $locationType = (string)Arr::get($location, 'location.type', '');
        $number = (string)Arr::get($location, 'location.keywordId', '');

        // Only points with a three-digit Packstation or Postfiliale number can be addressed
        if (!preg_match('/^\d{3}$/', $number)) {
            return null;
        }

        [$kind, $type] = match ($locationType) {
            'locker' => [self::PICKUP_POINT_PACKSTATION, PickupPoint::TYPE_LOCKER],
            'postoffice', 'postbank' => [self::PICKUP_POINT_POSTFILIALE, PickupPoint::TYPE_POST_OFFICE],
            'servicepoint' => [self::PICKUP_POINT_POSTFILIALE, PickupPoint::TYPE_SHOP],
            default => [null, null],
        };

        if (!$kind) {
            return null;
        }

        return new PickupPoint([
            'carrier' => $this,
            'response' => $location,
            'id' => $kind . '-' . $number,
            'name' => Arr::get($location, 'name'),
            'type' => $type,
            'address' => [
                'street1' => (string)Arr::get($location, 'place.address.streetAddress', ''),
                'city' => (string)Arr::get($location, 'place.address.addressLocality', ''),
                'postalCode' => (string)Arr::get($location, 'place.address.postalCode', ''),
                'countryCode' => (string)Arr::get($location, 'place.address.countryCode', 'DE'),
            ],
            'latitude' => Arr::get($location, 'place.geo.latitude'),
            'longitude' => Arr::get($location, 'place.geo.longitude'),
            'distance' => Arr::get($location, 'distance'),
            'openingHours' => $this->_getOpeningHours(Arr::get($location, 'openingHours', [])),
        ]);
    }

    /**
     * Opening hours as ISO days and `HH:MM` times. DHL gives each day as a schema.org URL, and times as `HH:MM:SS`
     * or, in some responses, seconds after midnight.
     */
    private function _getOpeningHours(mixed $openingHours): array
    {
        $days = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];
        $periods = [];

        foreach (is_array($openingHours) ? $openingHours : [] as $period) {
            $day = $days[strtolower(basename((string)Arr::get($period, 'dayOfWeek', '')))] ?? null;
            $open = $this->_formatTime(Arr::get($period, 'opens'));
            $close = $this->_formatTime(Arr::get($period, 'closes'));

            if ($day && $open && $close) {
                $periods[] = ['day' => $day, 'open' => $open, 'close' => $close];
            }
        }

        return $periods;
    }

    private function _formatTime(mixed $time): ?string
    {
        if (is_int($time) || (is_string($time) && ctype_digit($time))) {
            $seconds = (int)$time;

            return sprintf('%02d:%02d', intdiv($seconds, 3600) % 24, intdiv($seconds % 3600, 60));
        }

        if (is_string($time) && preg_match('/^(\d{1,2}):(\d{2})/', $time, $matches)) {
            return sprintf('%02d:%s', (int)$matches[1], $matches[2]);
        }

        return null;
    }

    private function _getTrackingXml(string $trackingNumber, string $language): string
    {
        $attributes = [
            'appname' => (string)$this->_getTrackingUsername(),
            'language-code' => in_array($language, ['de', 'en'], true) ? $language : 'en',
            'password' => (string)$this->_getTrackingPassword(),
            'piece-code' => $trackingNumber,
            'request' => 'd-get-piece-detail',
        ];

        $xml = '';

        foreach ($attributes as $name => $value) {
            $xml .= ' ' . $name . '="' . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '"';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="no"?><data' . $xml . '/>';
    }

    /**
     * Parcel DE Tracking answers in XML, as nested `data` elements whose `name` says what each one is. Attributes are
     * kept as strings, because piece codes have leading zeros.
     */
    private function _parseTrackingXml(Response $response): array
    {
        $content = $response->getContent();

        if (trim($content) === '') {
            return [];
        }

        try {
            $data = Xml::getXmlEncoder()->decode($content, 'xml', ['xml_type_cast_attributes' => false]);
        } catch (Throwable $exception) {
            $response->setParseError("Unable to parse the XML response: {$exception->getMessage()}");

            return [];
        }

        $data = is_array($data) ? $data : [];
        $code = (string)Arr::get($data, '@code', '0');

        if ($code !== '' && $code !== '0') {
            $failure = $this->createFailure(Failure::OPERATION_TRACKING, [
                'category' => $code === self::TRACKING_LOGIN_FAILED ? Failure::CATEGORY_AUTHENTICATION : Failure::CATEGORY_CARRIER,
                'code' => $code,
                'message' => (string)(Arr::get($data, '@error') ?: 'Tracking request failed.'),
            ]);

            $data['__errors'][] = (string)$failure;
            $data['__failures'][] = $failure;
        }

        return $data;
    }

    private function _createTracking(string $trackingNumber, array $data): Tracking
    {
        $piece = null;

        foreach ($this->_xmlChildren($data) as $child) {
            if (Arr::get($child, '@name') === 'piece-shipment') {
                $piece = $child;

                break;
            }
        }

        // DHL lists the parcel even when the request fails, so the response's own code is checked too
        $code = (string)Arr::get($data, '@code', '0');
        $failed = $code !== '' && $code !== '0';

        if ($piece === null || $failed || (string)Arr::get($piece, '@error-status', '0') !== '0') {
            return new Tracking([
                'carrier' => $this,
                'response' => $data,
                'trackingNumber' => $trackingNumber,
                'status' => $failed && $code !== self::TRACKING_NOT_FOUND ? Tracking::STATUS_ERROR : Tracking::STATUS_NOT_FOUND,
            ]);
        }

        $events = [];

        foreach ($this->_xmlChildren($piece) as $child) {
            if (Arr::get($child, '@name') !== 'piece-event-list') {
                continue;
            }

            foreach ($this->_xmlChildren($child) as $event) {
                if (Arr::get($event, '@name') === 'piece-event') {
                    $events[] = $event;
                }
            }
        }

        // Events are listed oldest first
        $events = array_reverse($events);

        $status = $this->_mapTrackingStatus((string)Arr::get($piece, '@ice', ''));

        if (Arr::get($piece, '@delivery-event-flag') === '1') {
            $status = Tracking::STATUS_DELIVERED;
        } elseif (Arr::get($piece, '@ruecksendung') === 'true') {
            $status = Tracking::STATUS_RETURN_TO_SENDER;
        } elseif ($status === Tracking::STATUS_UNKNOWN && !$events) {
            $status = Tracking::STATUS_PRE_TRANSIT;
        }

        return new Tracking([
            'carrier' => $this,
            'response' => $piece,
            'trackingNumber' => (string)(Arr::get($piece, '@piece-code') ?: $trackingNumber),
            'status' => $status,
            'statusDetail' => Arr::get($piece, '@status') ?: Arr::get($piece, '@short-status'),
            'signedBy' => Arr::get($piece, '@recipient-id-text') ?: null,
            'details' => array_map(function(array $event) {
                $location = array_filter([
                    (string)Arr::get($event, '@event-location', ''),
                    (string)Arr::get($event, '@event-country', ''),
                ]);

                return new TrackingDetail([
                    'location' => implode(', ', $location),
                    'description' => (string)(Arr::get($event, '@event-text') ?: Arr::get($event, '@event-status') ?: Arr::get($event, '@event-short-status', '')),
                    'date' => $this->_parseTrackingDate((string)Arr::get($event, '@event-timestamp', '')),
                    'status' => $this->_mapTrackingStatus((string)Arr::get($event, '@ice', '')),
                ]);
            }, $events),
        ]);
    }

    /**
     * Child `data` elements, as a list even when there's only one.
     */
    private function _xmlChildren(array $node): array
    {
        $children = $node['data'] ?? [];

        if (!is_array($children)) {
            return [];
        }

        // A single child decodes as its own attributes, and several as a list
        return isset($children[0]) ? array_values(array_filter($children, 'is_array')) : [$children];
    }

    /**
     * Event times are German local time, such as `18.03.2016 10:02`.
     */
    private function _parseTrackingDate(string $timestamp): ?DateTime
    {
        $date = DateTime::createFromFormat('d.m.Y H:i', $timestamp, new DateTimeZone('Europe/Berlin'));

        return $date ?: null;
    }

    /**
     * DHL's international customer event (ICE) codes.
     */
    private function _mapTrackingStatus(string $ice): string
    {
        return match (strtoupper($ice)) {
            'DLVRD' => Tracking::STATUS_DELIVERED,
            'SRTED' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'PCKDU', 'SHRCU', 'LDTMV', 'ULFMV' => Tracking::STATUS_IN_TRANSIT,
            'NDELV' => Tracking::STATUS_FAILURE,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    private function _queryBoolean(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
    }

    private function _filter(array $values): array
    {
        return array_filter($values, fn($value) => $value !== null && $value !== '');
    }

    private function _truncate(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length);
    }
}
