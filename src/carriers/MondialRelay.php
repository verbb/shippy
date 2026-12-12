<?php
namespace verbb\shippy\carriers;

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
use DOMDocument;
use DOMElement;

use Illuminate\Support\Arr;

/**
 * Mondial Relay, InPost's Point Relais® and locker network in France, Belgium, Luxembourg, the Netherlands, Spain,
 * Portugal and beyond. Mondial Relay runs two APIs with separate credentials from its Connect extranet. Its SOAP web
 * service (API1) finds Points Relais® and tracks parcels, and its Dual Carrier API (API2) creates shipments and
 * labels. Mondial Relay publishes no rates API, so rates come from a price table set on the carrier.
 *
 * API1 has no test host, so pickup points and tracking always use Mondial Relay's live service, which only reads data.
 * Labels use API2's sandbox until `isProduction` is set.
 */
class MondialRelay extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * Mondial Relay's delivery mode for each service.
     */
    public const DELIVERY_MODES = [
        'point-relais' => '24R',
        'point-relais-xl' => '24L',
        'home-delivery' => 'HOM',
    ];

    /**
     * API1's status codes, with the reason Mondial Relay gives each one. Codes 80 to 83 are tracking statuses.
     */
    public const STATUS_MESSAGES = [
        1 => 'Incorrect merchant',
        2 => 'Merchant number empty',
        3 => 'Incorrect merchant account number',
        5 => 'Incorrect merchant shipment reference',
        7 => 'Incorrect consignee reference',
        8 => 'Incorrect password or hash',
        9 => 'Unknown or not unique city',
        16 => 'Incorrect country code',
        19 => 'Incorrect postal code',
        20 => 'Incorrect parcel weight',
        24 => 'Incorrect shipment number',
        40 => 'Missing parameters',
        49 => 'Incorrect action',
        67 => 'Incorrect latitude',
        68 => 'Incorrect longitude',
        69 => 'Incorrect merchant code',
        70 => 'Incorrect Point Relais number',
        74 => 'Incorrect language',
        80 => 'Recorded parcel',
        81 => 'Parcel in process at Mondial Relay',
        82 => 'Delivered parcel',
        83 => 'Anomaly',
        91 => 'Point Relais type not allowed for the account',
        93 => 'No information given by the sorting plan',
        94 => 'Unknown parcel',
        95 => 'Merchant account not activated',
        97 => 'Incorrect security key',
        98 => 'Generic error (incorrect parameters)',
        99 => 'Generic error of the service system',
    ];

    private const API1_URL = 'https://api.mondialrelay.com/Web_Services.asmx';
    private const API1_NAMESPACE = 'http://www.mondialrelay.fr/webservice/';
    private const API2_REQUEST_NAMESPACE = 'http://www.example.org/Request';

    // API1 codes for the merchant code or private key being wrong
    private const API1_AUTHENTICATION_CODES = [1, 2, 3, 8, 69, 95, 97];

    // API1 codes for a shipment number Mondial Relay doesn't know
    private const API1_NOT_FOUND_CODES = [24, 94];

    // API2 codes for the login, password or customer ID being wrong
    private const API2_AUTHENTICATION_CODES = ['10000', '10001', '10002', '10005', '10066'];

    // International dialling codes for the countries Mondial Relay delivers to, for phone numbers given without one
    private const DIALLING_CODES = [
        'AT' => '43',
        'BE' => '32',
        'CH' => '41',
        'DE' => '49',
        'ES' => '34',
        'FR' => '33',
        'GB' => '44',
        'IE' => '353',
        'IT' => '39',
        'LU' => '352',
        'MC' => '377',
        'NL' => '31',
        'PL' => '48',
        'PT' => '351',
    ];


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Mondial Relay';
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
            'point-relais' => 'Mondial Relay Point Relais',
            'point-relais-xl' => 'Mondial Relay Point Relais XL',
            'home-delivery' => 'Mondial Relay Home Delivery',
        ];
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['point-relais', 'point-relais-xl'];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF, Label::FORMAT_ZPL];
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return 'https://www.mondialrelay.fr/suivi-de-colis/?numeroExpedition=' . rawurlencode($trackingNumber);
    }


    // Properties
    // =========================================================================

    protected ?string $merchantId = null;
    protected ?string $privateKey = null;
    protected ?string $apiLogin = null;
    protected ?string $apiPassword = null;
    protected ?string $customerId = null;
    protected string $culture = 'fr-FR';

    // API1 security codes sent, which are kept out of the log, as the private key could be guessed from them
    private array $_securityCodes = [];

    // Logins Mondial Relay refused, so they aren't sent again for each package or tracking number
    private array $_refusedLogins = [];


    // Public Methods
    // =========================================================================

    /**
     * Your API1 merchant code (the "Enseigne"), such as `BDTEST13`, from the web service settings in Connect. Pickup
     * points and tracking need it.
     */
    public function getMerchantId(): ?string
    {
        return $this->merchantId;
    }

    public function setMerchantId(?string $merchantId): MondialRelay
    {
        $this->merchantId = $merchantId;

        return $this;
    }

    /**
     * Your API1 private key, which signs each request and is never sent.
     */
    public function getPrivateKey(): ?string
    {
        return $this->privateKey;
    }

    public function setPrivateKey(?string $privateKey): MondialRelay
    {
        $this->privateKey = $privateKey;

        return $this;
    }

    /**
     * Your API2 login, from "Configuration des API" (API version 2.0) in Connect. Labels need it.
     */
    public function getApiLogin(): ?string
    {
        return $this->apiLogin;
    }

    public function setApiLogin(?string $apiLogin): MondialRelay
    {
        $this->apiLogin = $apiLogin;

        return $this;
    }

    /**
     * Your API2 password, from "Configuration des API" in Connect.
     */
    public function getApiPassword(): ?string
    {
        return $this->apiPassword;
    }

    public function setApiPassword(?string $apiPassword): MondialRelay
    {
        $this->apiPassword = $apiPassword;

        return $this;
    }

    /**
     * Your API2 customer ID, 2 to 8 characters, from "Configuration des API" in Connect.
     */
    public function getCustomerId(): ?string
    {
        return $this->customerId;
    }

    public function setCustomerId(?string $customerId): MondialRelay
    {
        $this->customerId = $customerId;

        return $this;
    }

    /**
     * The culture for labels and API2 messages, such as `fr-FR` (the default) or `en-GB`. Its language is also used
     * for tracking events.
     */
    public function getCulture(): string
    {
        return $this->culture;
    }

    public function setCulture(string $culture): MondialRelay
    {
        $this->culture = $culture;

        return $this;
    }

    public function getHttpClient(): HttpClient
    {
        return $this->createHttpClient();
    }

    public function canFetchRates(): bool
    {
        return $this->getPriceTable() !== null;
    }

    public function canFetchTrackingStatus(): bool
    {
        return $this->_hasApi1Credentials();
    }

    public function canCreateLabels(): bool
    {
        return $this->_hasApi2Credentials();
    }

    public function canFetchPickupPoints(): bool
    {
        return $this->_hasApi1Credentials();
    }

    /**
     * Mondial Relay publishes no rates API, and its prices depend on the merchant's contract, so rates always come from
     * the price table set on the carrier.
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        return $this->getPriceTableRateResponse($shipment, 'EUR');
    }

    /**
     * Tracks shipments with API1's `WSI2_TracingColisDetaille`, one 8-digit shipment number per request. Mondial
     * Relay asks that a shipment isn't tracked more than 4 to 6 times a day, and not at all once it's delivered.
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        if (!$this->canFetchTrackingStatus()) {
            return new TrackingResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_TRACKING, 'Mondial Relay tracking needs an API1 merchant code and private key.'),
            ]);
        }

        $trackingNumbers = array_values(array_unique(array_filter(array_map(fn($number) => preg_replace('/\s+/', '', (string)$number), $trackingNumbers))));
        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $data = $this->_fetchUnlessRefused($this->_getApi1Login(), Failure::OPERATION_TRACKING, function() use ($trackingNumber) {
                $request = $this->_createApi1Request('WSI2_TracingColisDetaille', [
                    'Enseigne' => $this->_getMerchantId(),
                    'Expedition' => $trackingNumber,
                    'Langue' => $this->_getLanguage(),
                ]);

                return $this->fetchTracking($request, function(Response $response) {
                    return $this->_getApi1Result($response, 'WSI2_TracingColisDetaille', Failure::OPERATION_TRACKING, array_merge(range(80, 89), self::API1_NOT_FOUND_CODES));
                });
            });

            $responses[$trackingNumber] = $data;
            $code = (int)$this->_text($data['STAT'] ?? null);

            if (isset($data['__errors']) || in_array($code, self::API1_NOT_FOUND_CODES, true)) {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => Arr::except($data, ['__errors', '__failures']),
                    'trackingNumber' => $trackingNumber,
                    'status' => isset($data['__errors']) ? Tracking::STATUS_ERROR : Tracking::STATUS_NOT_FOUND,
                ]);

                continue;
            }

            $tracking[] = $this->_getTracking($trackingNumber, $code, $data);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates a Mondial Relay shipment and label for each package with API2, which is Mondial Relay's only
     * maintained way to create shipments. Each package is its own single-parcel shipment, with the 8-digit shipment
     * number as its tracking number.
     *
     * Point Relais® services need the customer's chosen point as the `pickupPoint` option. Other options are
     * `outputType` (`PdfUrl`, `ZplCode` or `IplCode`) and `outputFormat` (`10x15`, `A4` or `A5` for PDFs, or the
     * printer model for ZPL and IPL), `collectionMode` (`CCC` by default, or `REL` to drop the parcel at a
     * Point Relais®) and `collectionLocation`, `deliveryMode` to send another Mondial Relay delivery mode, `content`
     * for the label's description of the parcel, `deliveryInstruction`, `customerNo`, and `options` for Mondial
     * Relay's option keys and values, such as `['ASS' => '3']` for insurance.
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        if (!$this->canCreateLabels()) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'Mondial Relay labels need an API2 login, password and customer ID.'),
            ]);
        }

        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);
        $serviceCode = (string)$rate->getServiceCode();
        $deliveryMode = strtoupper((string)(Arr::pull($options, 'deliveryMode') ?: (self::DELIVERY_MODES[$serviceCode] ?? '')));

        if ($deliveryMode === '') {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, "“{$serviceCode}” isn’t a Mondial Relay service. Use one of its service codes, or set the `deliveryMode` label option."),
            ]);
        }

        $isPickupPoint = $this->isPickupPointService($serviceCode) || in_array($deliveryMode, ['24R', '24L'], true);

        if ($isPickupPoint && !$pickupPoint) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'Mondial Relay’s Point Relais® services need the point the customer chose, as the `pickupPoint` label option.'),
            ]);
        }

        $settings = [
            'outputType' => (string)(Arr::pull($options, 'outputType') ?: 'PdfUrl'),
            'outputFormat' => (string)Arr::pull($options, 'outputFormat'),
            'deliveryMode' => $deliveryMode,
            'deliveryLocation' => $isPickupPoint ? $this->_getLocation($pickupPoint, $shipment->getTo()) : '',
            'collectionMode' => strtoupper((string)(Arr::pull($options, 'collectionMode') ?: 'CCC')),
            'collectionLocation' => (string)Arr::pull($options, 'collectionLocation'),
            'content' => (string)Arr::pull($options, 'content'),
            'deliveryInstruction' => (string)Arr::pull($options, 'deliveryInstruction'),
            'customerNo' => (string)Arr::pull($options, 'customerNo'),
            'options' => (array)(Arr::pull($options, 'options') ?: []),
        ];

        if ($settings['outputFormat'] === '') {
            $settings['outputFormat'] = match (strtolower($settings['outputType'])) {
                'zplcode' => 'Generic_ZPL_10x15_200dpi',
                'iplcode' => 'Generic_IPL_10x15_204dpi',
                default => '10x15',
            };
        }

        $baseUri = $this->isProduction() ? 'https://connect-api.mondialrelay.com/api/' : 'https://connect-api-sandbox.mondialrelay.com/api/';
        $httpClient = $this->createHttpClient([
            'base_uri' => $baseUri,
        ]);
        $login = implode('|', ['api2', $baseUri, trim((string)$this->apiLogin), trim((string)$this->customerId), md5((string)$this->apiPassword)]);

        $data = [];
        $labels = [];

        foreach ($shipment->getPackagesForCarrier($this) as $package) {
            $shipmentData = $this->_fetchUnlessRefused($login, Failure::OPERATION_LABELS, function() use ($httpClient, $shipment, $package, $settings) {
                $request = new Request([
                    'httpClient' => $httpClient,
                    'method' => 'POST',
                    'endpoint' => 'shipment',
                    'payload' => [
                        'headers' => [
                            'Accept' => 'application/xml',
                            'Content-Type' => 'text/xml; charset=utf-8',
                        ],
                        'body' => $this->_getShipmentXml($shipment, $package, $settings),
                    ],
                ]);

                return $this->fetchLabels($request, function(Response $response) {
                    return $this->_getApi2Result($response);
                });
            });

            $shipmentResult = $this->_toList(Arr::get($shipmentData, 'ShipmentsList.Shipment'))[0] ?? [];
            $trackingNumber = $this->_text($shipmentResult['@ShipmentNumber'] ?? null);
            $label = $this->_toList(Arr::get($shipmentResult, 'LabelList.Label'))[0] ?? [];
            $output = $this->_text($label['Output'] ?? null);

            $data['shipments'][] = Arr::except($shipmentData, ['__errors', '__failures']);

            if (isset($shipmentData['__errors']) || $trackingNumber === '' || $output === '') {
                if (!isset($shipmentData['__errors'])) {
                    $shipmentData['__errors'] = [$trackingNumber === '' ? 'Mondial Relay didn’t return a shipment number for the package.' : "Mondial Relay created shipment {$trackingNumber} without a label."];
                }

                $data = $this->mergeResponseErrors($data, $shipmentData, $trackingNumber !== '' ? $trackingNumber : null);

                continue;
            }

            $labelData = $this->_getLabelData($settings['outputType'], $output);

            if (!isset($labelData['content'])) {
                $data = $this->mergeResponseErrors($data, $labelData, $trackingNumber);

                continue;
            }

            $labels[] = new Label([
                'carrier' => $this,
                'response' => $shipmentData,
                'rate' => $rate,
                'trackingNumber' => $trackingNumber,
                'labelId' => $trackingNumber,
                'labelData' => $labelData['content'],
                'labelMime' => $labelData['mime'],
            ]);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Looks up Points Relais® and lockers near an address with API1's `WSI4_PointRelais_Recherche`, nearest first.
     * Mondial Relay returns at most 30 points, all in the address's country.
     *
     * Options are `limit` (10 by default, 30 at most), `latitude` and `longitude` to search around a point in place of
     * the postcode, `maxDistance` in kilometres (Mondial Relay's default is 50), `weight` in kilograms, `service` to
     * find points for a Shippy service (`point-relais-xl` finds XL points), `action` for Mondial Relay's own search
     * type, such as `SMA` or `APM`, `delay` for the days before the parcel is sent, so only points open then are
     * returned, and `id` to look up one point by its number.
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        if (!$this->canFetchPickupPoints()) {
            return new PickupPointResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_PICKUP_POINTS, 'Mondial Relay pickup points need an API1 merchant code and private key.'),
            ]);
        }

        $countryCode = strtoupper($address->getCountryCode());
        $limit = min(30, max(1, (int)($options['limit'] ?? 10)));
        $hasCoordinates = is_numeric($options['latitude'] ?? null) && is_numeric($options['longitude'] ?? null);
        $action = (string)($options['action'] ?? '');

        if ($action === '' && isset($options['service'])) {
            $action = (string)$options['service'] === 'point-relais-xl' ? '24L' : '';
        }

        $parameters = [
            'Enseigne' => $this->_getMerchantId(),
            'Pays' => $countryCode,
            'NumPointRelais' => isset($options['id']) ? $this->_getPointNumber((string)$options['id']) : '',
            'Ville' => '',
            'CP' => $hasCoordinates ? '' : trim($address->getPostalCode()),
            'Latitude' => $hasCoordinates ? $this->_formatCoordinate((float)$options['latitude']) : '',
            'Longitude' => $hasCoordinates ? $this->_formatCoordinate((float)$options['longitude']) : '',
            'Taille' => '',
            'Poids' => isset($options['weight']) ? (string)max(15, (int)round((float)$options['weight'] * 1000)) : '',
            'Action' => strtoupper($action),
            'DelaiEnvoi' => isset($options['delay']) ? (string)(int)$options['delay'] : '',
            'RayonRecherche' => isset($options['maxDistance']) ? (string)(int)$options['maxDistance'] : '',
            'TypeActivite' => '',
            'NombreResultats' => (string)$limit,
        ];

        $data = $this->_fetchUnlessRefused($this->_getApi1Login(), Failure::OPERATION_PICKUP_POINTS, function() use ($parameters) {
            return $this->fetchPickupPoints($this->_createApi1Request('WSI4_PointRelais_Recherche', $parameters), function(Response $response) {
                return $this->_getApi1Result($response, 'WSI4_PointRelais_Recherche', Failure::OPERATION_PICKUP_POINTS);
            });
        });

        $pickupPoints = [];

        foreach ($this->_toList(Arr::get($data, 'PointsRelais.PointRelais_Details')) as $point) {
            $id = $this->_text($point['Num'] ?? null);

            if ($id === '') {
                continue;
            }

            $distance = $this->_text($point['Distance'] ?? null);

            $pickupPoints[] = new PickupPoint([
                'carrier' => $this,
                'response' => $point,
                'id' => $id,
                'name' => trim($this->_text($point['LgAdr1'] ?? null) . ' ' . $this->_text($point['LgAdr2'] ?? null)) ?: null,
                'address' => [
                    'street1' => $this->_text($point['LgAdr3'] ?? null),
                    'street2' => $this->_text($point['LgAdr4'] ?? null),
                    'city' => $this->_text($point['Ville'] ?? null),
                    'postalCode' => $this->_text($point['CP'] ?? null),
                    'countryCode' => $this->_text($point['Pays'] ?? null) ?: $countryCode,
                ],
                'latitude' => $this->_coordinate($point['Latitude'] ?? null),
                'longitude' => $this->_coordinate($point['Longitude'] ?? null),
                'distance' => is_numeric($distance) ? (int)$distance : null,
                'openingHours' => $this->_getOpeningHours($point),
            ]);
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => array_slice($pickupPoints, 0, $limit),
        ]);
    }


    // Protected Methods
    // =========================================================================

    /**
     * API1's security code is a hash of the private key and the request's other values, which are logged, so it's
     * kept out of the log as well, or the key could be guessed from it.
     */
    protected function getLogSecrets(): array
    {
        return array_merge(parent::getLogSecrets(), array_values($this->_securityCodes));
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        if ($format === Label::FORMAT_ZPL) {
            return [
                'outputType' => 'ZplCode',
                'outputFormat' => 'Generic_ZPL_10x15_200dpi',
            ];
        }

        $size = strtoupper((string)($labelOptions['size'] ?? ''));

        return [
            'outputType' => 'PdfUrl',
            'outputFormat' => in_array($size, ['A4', 'A5'], true) ? $size : '10x15',
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['outputType'];
    }


    // Private Methods
    // =========================================================================

    private function _hasApi1Credentials(): bool
    {
        return trim((string)$this->merchantId) !== '' && (string)$this->privateKey !== '';
    }

    private function _hasApi2Credentials(): bool
    {
        return trim((string)$this->apiLogin) !== '' && (string)$this->apiPassword !== '' && trim((string)$this->customerId) !== '';
    }

    private function _getMerchantId(): string
    {
        return strtoupper(trim((string)$this->merchantId));
    }

    /**
     * The two-letter language from the culture, such as `FR` for `fr-FR`.
     */
    private function _getLanguage(): string
    {
        $language = strtoupper(substr(trim($this->culture), 0, 2));

        return preg_match('/^[A-Z]{2}$/', $language) ? $language : 'FR';
    }

    private function _getCulture(): string
    {
        return preg_match('/^\w{2}-\w{2}$/', trim($this->culture)) ? trim($this->culture) : 'fr-FR';
    }

    /**
     * A request to API1. Its security code is the MD5 hash, in upper case, of every parameter's value in the order
     * sent, followed by the private key.
     */
    private function _createApi1Request(string $method, array $parameters): Request
    {
        $parameters['Security'] = strtoupper(md5(implode('', $parameters) . (string)$this->privateKey));
        $this->_securityCodes[$parameters['Security']] = $parameters['Security'];

        $body = '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            . '<soap:Body>'
            . '<' . $method . ' xmlns="' . self::API1_NAMESPACE . '">';

        foreach ($parameters as $name => $value) {
            $body .= "<{$name}>" . htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</{$name}>";
        }

        $body .= "</{$method}></soap:Body></soap:Envelope>";

        return new Request([
            'httpClient' => $this->createHttpClient(),
            'method' => 'POST',
            'endpoint' => self::API1_URL,
            'payload' => [
                'headers' => [
                    'Content-Type' => 'text/xml; charset=utf-8',
                    'SOAPAction' => '"' . self::API1_NAMESPACE . $method . '"',
                ],
                'body' => $body,
            ],
        ]);
    }

    /**
     * Decodes an XML response. Mondial Relay sends UTF-8, but its guide shows a response declared as UTF-16, which the
     * XML parser refuses to read as UTF-8, so a UTF-16 declaration on text without UTF-16's null bytes is read as
     * UTF-8. The response keeps its own content for the log.
     */
    private function _getXml(Response $response): array
    {
        $content = $response->getContent();

        if (str_contains($content, "\0")) {
            return $response->xml();
        }

        $declaration = '/^((?:\xEF\xBB\xBF)?\s*<\?xml\b[^>]*?\bencoding\s*=\s*)(["\'])utf-?16(?:le|be)?\2/i';
        $utf8 = preg_replace($declaration, '$1$2utf-8$2', $content, 1);

        if ($utf8 === null || $utf8 === $content) {
            return $response->xml();
        }

        $response->setContent($utf8);
        $data = $response->xml();
        $response->setContent($content);

        return $data;
    }

    private function _getApi1Login(): string
    {
        return implode('|', ['api1', $this->_getMerchantId(), md5((string)$this->privateKey)]);
    }

    /**
     * Fetches a request unless Mondial Relay already refused the same login, which isn't sent again. Mondial Relay may
     * block a login that fails too often. A timeout or server error is tried again, as it may not happen twice.
     */
    private function _fetchUnlessRefused(string $login, string $operation, callable $fetch): array
    {
        if (isset($this->_refusedLogins[$login])) {
            return $this->_copyRefusal($this->_refusedLogins[$login], $operation);
        }

        $data = $fetch();

        foreach ($data['__failures'] ?? [] as $failure) {
            if ($failure instanceof Failure && $failure->getCategory() === Failure::CATEGORY_AUTHENTICATION) {
                $this->_refusedLogins[$login] = $this->_copyRefusal($data, $operation);

                break;
            }
        }

        return $data;
    }

    /**
     * A copy of a refused login's errors for another request, so each request's failures name its own operation and
     * get their own reference.
     */
    private function _copyRefusal(array $data, string $operation): array
    {
        $data['__failures'] = array_map(function($failure) use ($operation) {
            if (!$failure instanceof Failure) {
                return $failure;
            }

            return (clone $failure)->setOperation($operation)->setReference(null);
        }, $data['__failures'] ?? []);

        return $data;
    }

    /**
     * The result element of an API1 response, with a SOAP fault or an error status added as an error.
     *
     * @param int[] $acceptedCodes Status codes other than 0 that aren't errors, such as tracking statuses
     */
    private function _getApi1Result(Response $response, string $method, string $operation, array $acceptedCodes = []): array
    {
        if (trim($response->getContent()) === '') {
            return [];
        }

        $body = Arr::get($this->_stripPrefixes($this->_getXml($response)), 'Body', []);

        if (!is_array($body)) {
            return [];
        }

        $result = Arr::get($body, "{$method}Response.{$method}Result", []);
        $result = is_array($result) ? Arr::except($result, ['@xmlns']) : [];

        if ($fault = $this->_text(Arr::get($body, 'Fault.faultstring'))) {
            $result['__errors'][] = $fault;

            return $result;
        }

        // A failed request has no result to read
        if ($response->getErrorMessage()) {
            return $result;
        }

        $status = $this->_text($result['STAT'] ?? null);
        $code = (int)$status;

        if ($status === '') {
            $result['__errors'][] = 'Mondial Relay returned no status for the request.';
        } elseif ($code !== 0 && !in_array($code, $acceptedCodes, true)) {
            $message = 'Mondial Relay status ' . $code . ': ' . (self::STATUS_MESSAGES[$code] ?? 'Unknown error');

            $result['__errors'][] = $message;
            $result['__failures'][] = $this->createFailure($operation, [
                'category' => in_array($code, self::API1_AUTHENTICATION_CODES, true) ? Failure::CATEGORY_AUTHENTICATION : Failure::CATEGORY_CARRIER,
                'code' => (string)$code,
                'message' => $message,
            ]);
        }

        return $result;
    }

    /**
     * Decodes an API2 response, adding its errors from the status list. Warnings don't stop a shipment, so they stay
     * in the response only. The response repeats the request's context, password included, so that's left out.
     */
    private function _getApi2Result(Response $response): array
    {
        $data = Arr::except($this->_getXml($response), ['Context', '@xmlns', '@xmlns:xsd', '@xmlns:xsi']);

        foreach ($this->_toList(Arr::get($data, 'StatusList.Status')) as $status) {
            $code = $this->_text($status['@Code'] ?? null);
            $level = strtolower($this->_text($status['@Level'] ?? null));

            // The sandbox adds a status 0 saying nothing was recorded
            if ($code === '0' || $code === '' || str_contains($level, 'warning')) {
                continue;
            }

            $message = trim($code . ': ' . $this->_text($status['@Message'] ?? null), ': ');

            $data['__errors'][] = $message;
            $data['__failures'][] = $this->createFailure(Failure::OPERATION_LABELS, [
                'category' => in_array($code, self::API2_AUTHENTICATION_CODES, true) ? Failure::CATEGORY_AUTHENTICATION : Failure::CATEGORY_CARRIER,
                'code' => $code,
                'message' => $message,
            ]);
        }

        return $data;
    }

    /**
     * Builds the shipment creation request for one package, with elements in the order of Mondial Relay's schema.
     */
    private function _getShipmentXml(Shipment $shipment, Package $package, array $settings): string
    {
        $document = new DOMDocument('1.0', 'utf-8');
        $root = $document->createElementNS(self::API2_REQUEST_NAMESPACE, 'ShipmentCreationRequest');
        $document->appendChild($root);

        $context = $this->_append($root, 'Context');
        $this->_append($context, 'Login', trim((string)$this->apiLogin));
        $this->_append($context, 'Password', (string)$this->apiPassword);
        $this->_append($context, 'CustomerId', strtoupper(trim((string)$this->customerId)));
        $this->_append($context, 'Culture', $this->_getCulture());
        $this->_append($context, 'VersionAPI', '1.0');

        $outputOptions = $this->_append($root, 'OutputOptions');
        $this->_append($outputOptions, 'OutputFormat', $settings['outputFormat']);
        $this->_append($outputOptions, 'OutputType', $settings['outputType']);

        $shipmentElement = $this->_append($this->_append($root, 'ShipmentsList'), 'Shipment');
        $orderNo = $this->_clean(strtoupper($package->getReference()), '/[^0-9A-Z_ -]/', 15, '');
        $customerNo = $this->_clean(strtoupper($settings['customerNo']), '/[^0-9A-Z]/', 9, '');

        if ($orderNo !== '') {
            $this->_append($shipmentElement, 'OrderNo', $orderNo);
        }

        if ($customerNo !== '') {
            $this->_append($shipmentElement, 'CustomerNo', $customerNo);
        }

        $this->_append($shipmentElement, 'ParcelCount', '1');

        // Mondial Relay only takes the value in euros
        $this->_append($shipmentElement, 'ShipmentValue', null, [
            'Amount' => number_format($this->getPackageValue($shipment, $package, 'EUR'), 2, '.', ''),
            'Currency' => 'EUR',
        ]);

        if ($settings['options']) {
            $optionList = $this->_append($shipmentElement, 'Options');

            foreach ($settings['options'] as $key => $value) {
                $this->_append($optionList, 'Option', null, ['Key' => (string)$key, 'Value' => (string)$value]);
            }
        }

        $this->_append($shipmentElement, 'DeliveryMode', null, ['Mode' => $settings['deliveryMode'], 'Location' => $settings['deliveryLocation']]);
        $this->_append($shipmentElement, 'CollectionMode', null, ['Mode' => $settings['collectionMode'], 'Location' => $settings['collectionLocation']]);

        $parcel = $this->_append($this->_append($shipmentElement, 'Parcels'), 'Parcel');
        $content = $this->_clean($this->_ascii($settings['content']), "/[^0-9A-Za-z_\\-'., \\/]/", 40);

        if ($content !== '') {
            $this->_append($parcel, 'Content', $content);
        }

        // Dimensions are in whole centimetres, and some flows need them
        $dimensions = [
            'Length' => (int)ceil((float)$package->getLength(2)),
            'Width' => (int)ceil((float)$package->getWidth(2)),
            'Depth' => (int)ceil((float)$package->getHeight(2)),
        ];

        if (min($dimensions) > 0) {
            foreach ($dimensions as $name => $value) {
                $this->_append($parcel, $name, null, ['Value' => (string)$value, 'Unit' => 'cm']);
            }
        }

        // Weights are in grams, 10 at least
        $this->_append($parcel, 'Weight', null, [
            'Value' => (string)max(10, (int)round((float)$package->getWeight(4) * 1000)),
            'Unit' => 'gr',
        ]);

        $instruction = $this->_clean($this->_ascii($settings['deliveryInstruction']), "/[^0-9A-Za-z_\\-'., \\/]/", 30);

        if ($instruction !== '') {
            $this->_append($shipmentElement, 'DeliveryInstruction', $instruction);
        }

        $this->_appendAddress($this->_append($shipmentElement, 'Sender'), $shipment->getFrom(), false);
        $this->_appendAddress($this->_append($shipmentElement, 'Recipient'), $shipment->getTo(), true);

        return $document->saveXML();
    }

    private function _appendAddress(DOMElement $parent, Address $address, bool $isRecipient): void
    {
        $element = $this->_append($parent, 'Address');
        $countryCode = strtoupper($address->getCountryCode());
        $firstName = $this->_text30($address->getFirstName());
        $lastName = $this->_text30($address->getLastName());
        $companyName = $this->_text30($address->getCompanyName());
        $phone = $this->_formatPhone($address->getPhone(), $countryCode);

        // A person's name takes the place of the first additional line, so a company name moves to the second
        $hasName = $firstName !== '' || $lastName !== '';

        $values = [
            'Firstname' => $firstName,
            'Lastname' => $lastName,
            'Streetname' => $this->_clean($this->_ascii($address->getStreet1()), "/[^0-9A-Za-z_\\-'., \\/]/", 40),
            'CountryCode' => $countryCode,
            'PostCode' => mb_substr(trim($address->getPostalCode()), 0, 10),
            'City' => $this->_text30($address->getCity()),
            'AddressAdd1' => $hasName ? '' : $companyName,
            'AddressAdd2' => $hasName ? $companyName : '',
            'AddressAdd3' => $this->_text30(trim($address->getStreet2() . ' ' . $address->getStreet3())),
            'PhoneNo' => $phone,
            'MobileNo' => $isRecipient ? $phone : '',
            'Email' => mb_substr(trim($address->getEmail()), 0, 70),
        ];

        foreach ($values as $name => $value) {
            if ($value !== '') {
                $this->_append($element, $name, $value);
            }
        }
    }

    private function _append(DOMElement $parent, string $name, ?string $value = null, array $attributes = []): DOMElement
    {
        $document = $parent->ownerDocument;
        $element = $document->createElementNS(self::API2_REQUEST_NAMESPACE, $name);

        if ($value !== null) {
            $element->appendChild($document->createTextNode($value));
        }

        foreach ($attributes as $attribute => $attributeValue) {
            $element->setAttribute($attribute, (string)$attributeValue);
        }

        $parent->appendChild($element);

        return $element;
    }

    /**
     * The delivery location for a Point Relais®, which Mondial Relay writes as the country and point number, such as
     * `FR-012345`. The point's own country is used, or the recipient's when only the point's number is known.
     */
    private function _getLocation(PickupPoint $pickupPoint, Address $to): string
    {
        $id = strtoupper(trim($pickupPoint->getId()));

        if (preg_match('/^([A-Z]{2})-?(\d+)$/', $id, $matches)) {
            return $matches[1] . '-' . $matches[2];
        }

        $countryCode = $pickupPoint->getAddress()?->getCountryCode() ?: $to->getCountryCode();

        return strtoupper($countryCode) . '-' . $id;
    }

    /**
     * The 6-digit number API1 takes to look up one point, from a number or a location such as `FR-12345`.
     */
    private function _getPointNumber(string $id): string
    {
        $number = preg_replace('/\D/', '', $id);

        return $number !== '' ? str_pad($number, 6, '0', STR_PAD_LEFT) : '';
    }

    /**
     * A PDF label is fetched from the URL Mondial Relay returns, and ZPL or IPL comes back as base64.
     */
    private function _getLabelData(string $outputType, string $output): array
    {
        if (strtolower($outputType) !== 'pdfurl') {
            return [
                'content' => preg_replace('/\s+/', '', $output),
                'mime' => $this->getLabelMime(strtolower($outputType) === 'zplcode' ? Label::FORMAT_ZPL : 'application/octet-stream'),
            ];
        }

        $file = $this->fetchLabelFile(new Request([
            'httpClient' => $this->createHttpClient(),
            'method' => 'GET',
            'endpoint' => $output,
        ]));

        if (!isset($file['content'])) {
            return $file;
        }

        return [
            'content' => base64_encode($file['content']),
            'mime' => $this->getLabelMime(Label::FORMAT_PDF),
        ];
    }

    private function _getTracking(string $trackingNumber, int $code, array $data): Tracking
    {
        $events = [];

        // Mondial Relay lists a fixed number of rows, oldest first, and leaves the stages not reached yet empty
        foreach ($this->_toList(Arr::get($data, 'Tracing.ret_WSI2_sub_TracingColisDetaille')) as $event) {
            if ($this->_text($event['Libelle'] ?? null) !== '') {
                $events[] = $event;
            }
        }

        $events = array_reverse($events);
        $status = $this->_mapTrackingStatus($code);

        return new Tracking([
            'carrier' => $this,
            'response' => $data,
            'trackingNumber' => $trackingNumber,
            'status' => $status,
            'statusDetail' => $this->_text($data['Libelle01'] ?? null) ?: (self::STATUS_MESSAGES[$code] ?? null),
            'details' => array_map(function(array $event) {
                $location = $this->_text($event['Emplacement'] ?? null);
                $pointNumber = $this->_text($event['Relais_Num'] ?? null);

                if ($location === '' && $pointNumber !== '') {
                    $location = trim($this->_text($event['Relais_Pays'] ?? null) . ' ' . $pointNumber);
                }

                return new TrackingDetail([
                    'description' => $this->_text($event['Libelle'] ?? null),
                    'date' => $this->_parseDate($this->_text($event['Date'] ?? null), $this->_text($event['Heure'] ?? null)),
                    'location' => $location !== '' ? $location : null,
                ]);
            }, $events),
        ]);
    }

    /**
     * Maps API1's tracking status codes, which describe the shipment as a whole, to a Shippy status.
     */
    private function _mapTrackingStatus(int $code): string
    {
        return match ($code) {
            80 => Tracking::STATUS_PRE_TRANSIT,
            81 => Tracking::STATUS_IN_TRANSIT,
            82 => Tracking::STATUS_DELIVERED,
            83 => Tracking::STATUS_FAILURE,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    /**
     * Tracking dates are `dd/mm/yy` and times `HH:MM`, in French time.
     */
    private function _parseDate(string $date, string $time): ?DateTime
    {
        if (!preg_match('/^(\d{2})\/(\d{2})\/(\d{2}|\d{4})$/', $date, $matches)) {
            return null;
        }

        $year = strlen($matches[3]) === 2 ? '20' . $matches[3] : $matches[3];
        $time = preg_match('/^\d{1,2}:\d{2}$/', $time) ? $time : '00:00';

        $parsed = DateTime::createFromFormat('Y-m-d H:i', "{$year}-{$matches[2]}-{$matches[1]} {$time}", new DateTimeZone('Europe/Paris'));

        return $parsed ?: null;
    }

    /**
     * Opening hours come as four `HHMM` times a day, two ranges of opening and closing, with `0000` for none.
     */
    private function _getOpeningHours(array $point): array
    {
        $days = ['Lundi' => 1, 'Mardi' => 2, 'Mercredi' => 3, 'Jeudi' => 4, 'Vendredi' => 5, 'Samedi' => 6, 'Dimanche' => 7];
        $openingHours = [];

        foreach ($days as $name => $day) {
            $times = Arr::get($point, "Horaires_{$name}.string", []);
            $times = array_values(array_map(fn($time) => $this->_text($time), is_array($times) ? $times : [$times]));

            for ($index = 0; $index + 1 < count($times); $index += 2) {
                $open = $this->_time($times[$index]);
                $close = $this->_time($times[$index + 1]);

                if ($open !== null && $close !== null && $open !== $close) {
                    $openingHours[] = ['day' => $day, 'open' => $open, 'close' => $close];
                }
            }
        }

        return $openingHours;
    }

    private function _time(string $value): ?string
    {
        return preg_match('/^(\d{2}):?(\d{2})$/', $value, $matches) ? $matches[1] . ':' . $matches[2] : null;
    }

    /**
     * API1 coordinates have two digits before the point and seven after, such as `48.8566000` or `-02.3522000`.
     */
    private function _formatCoordinate(float $value): string
    {
        return ($value < 0 ? '-' : '') . str_pad(number_format(abs($value), 7, '.', ''), 10, '0', STR_PAD_LEFT);
    }

    private function _coordinate(mixed $value): ?float
    {
        $value = str_replace(',', '.', $this->_text($value));

        return is_numeric($value) ? (float)$value : null;
    }

    /**
     * Mondial Relay wants phone numbers with their international dialling code, such as `+33612345678`. A national
     * number is given the code for the address's country, and a number that can't be written that way is left out.
     */
    private function _formatPhone(string $phone, string $countryCode): string
    {
        // A national prefix written after the country code, such as `+33 (0)6 12 34 56 78`, isn't dialled
        $phone = preg_replace('/[^\d+]/', '', (string)preg_replace('/\(\s*0\s*\)/', '', $phone));

        if (str_starts_with($phone, '00')) {
            $phone = '+' . substr($phone, 2);
        } elseif (!str_starts_with($phone, '+') && $phone !== '' && isset(self::DIALLING_CODES[$countryCode])) {
            $phone = '+' . self::DIALLING_CODES[$countryCode] . ltrim($phone, '0');
        }

        return preg_match('/^\+\d{3,19}$/', $phone) ? $phone : '';
    }

    private function _text30(string $value): string
    {
        return $this->_clean($this->_ascii($value), "/[^0-9A-Za-z_\\-'., \\/]/", 30);
    }

    /**
     * Keeps only the characters Mondial Relay's field rules allow, with spaces collapsed, cut to the field's length.
     * Other characters become spaces in text, and are dropped from codes.
     */
    private function _clean(string $value, string $disallowed, int $length, string $replacement = ' '): string
    {
        $value = preg_replace('/\s+/', ' ', (string)preg_replace($disallowed, $replacement, $value));

        return trim(substr(trim($value), 0, $length));
    }

    /**
     * Mondial Relay's text fields take plain letters only, so accented letters are written without their accents.
     */
    private function _ascii(string $value): string
    {
        $map = [
            'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Æ' => 'AE', 'Ç' => 'C',
            'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
            'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O', 'Ø' => 'O', 'Œ' => 'OE',
            'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ý' => 'Y', 'Ÿ' => 'Y', 'ß' => 'ss',
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'œ' => 'oe',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
            'Ą' => 'A', 'ą' => 'a', 'Ć' => 'C', 'ć' => 'c', 'Ę' => 'E', 'ę' => 'e', 'Ł' => 'L', 'ł' => 'l',
            'Ń' => 'N', 'ń' => 'n', 'Ś' => 'S', 'ś' => 's', 'Ź' => 'Z', 'ź' => 'z', 'Ż' => 'Z', 'ż' => 'z',
            '’' => "'", '‘' => "'",
        ];

        return strtr($value, $map);
    }

    /**
     * Element names keep the prefix the response used for their namespace, which isn't fixed.
     */
    private function _stripPrefixes(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $stripped = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && !str_starts_with($key, '@') && str_contains($key, ':')) {
                $key = substr($key, strpos($key, ':') + 1);
            }

            $stripped[$key] = $this->_stripPrefixes($item);
        }

        return $stripped;
    }

    /**
     * A repeated element decodes as a list, and a single one as the element itself.
     */
    private function _toList(mixed $value): array
    {
        if (!is_array($value) || $value === []) {
            return [];
        }

        return array_values($value) === $value ? array_values(array_filter($value, 'is_array')) : [$value];
    }

    private function _text(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value['#'] ?? '';
        }

        return is_scalar($value) ? trim((string)$value) : '';
    }
}
