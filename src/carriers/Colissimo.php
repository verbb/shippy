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
use Throwable;

use Illuminate\Support\Arr;
use Psr\Http\Message\ResponseInterface;

/**
 * Colissimo, La Poste's parcel service. Rates come from La Poste's public prices, or a price table set on the
 * carrier. Labels are created with Colissimo's Shipping Web Service (SLS) and pickup points found with its Point
 * Retrait web service, both of which need a Colissimo business account. Tracking uses La Poste's Suivi API, which
 * needs its own key from La Poste's developer portal.
 *
 * Colissimo has no test host, so labels are always created on its live service. La Poste only bills a label once
 * it's scanned in its network.
 */
class Colissimo extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * The product code for pickup point labels, Colissimo's generic code for every type of point.
     */
    public const PRODUCT_CODE_PICKUP_POINT = 'HD';


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Colissimo';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'g';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'mm';
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return "https://www.colissimo.fr/portail_colissimo/suivre.do?language=fr_FR&parcelnumber={$trackingNumber}";
    }

    public static function getServiceCodes(): array
    {
        return [
            'france' => 'France',
            'emballage-france' => 'Emballage France',
            'outremer' => 'Outre-Mer',
            'europe' => 'Europe',
            'economique-outremer' => 'Economique Outre-Mer',
            'international' => 'International',
            'emballage-international' => 'Emballage International',
            'pickup-point' => 'Point Retrait',
        ];
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['pickup-point'];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF, Label::FORMAT_ZPL];
    }


    // Properties
    // =========================================================================

    protected ?string $apiKey = null;
    protected ?string $contractNumber = null;
    protected ?string $password = null;
    protected ?string $okapiKey = null;
    protected ?string $commercialName = null;
    protected bool $requireSignature = false;
    protected string $trackingLanguage = 'fr_FR';


    // Public Methods
    // =========================================================================

    /**
     * The API key from the Colissimo Box customer area, for labels and pickup points. It replaces the contract
     * number and password, which Colissimo has deprecated.
     */
    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): Colissimo
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    public function getContractNumber(): ?string
    {
        return $this->contractNumber;
    }

    public function setContractNumber(?string $contractNumber): Colissimo
    {
        $this->contractNumber = $contractNumber;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): Colissimo
    {
        $this->password = $password;

        return $this;
    }

    /**
     * The `X-Okapi-Key` of a La Poste developer portal app subscribed to the Suivi API, for tracking.
     */
    public function getOkapiKey(): ?string
    {
        return $this->okapiKey;
    }

    public function setOkapiKey(?string $okapiKey): Colissimo
    {
        $this->okapiKey = $okapiKey;

        return $this;
    }

    /**
     * The shop name Colissimo shows in its emails to the recipient of a pickup point parcel. It defaults to the
     * sender's company name.
     */
    public function getCommercialName(): ?string
    {
        return $this->commercialName;
    }

    public function setCommercialName(?string $commercialName): Colissimo
    {
        $this->commercialName = $commercialName;

        return $this;
    }

    /**
     * Whether home deliveries are made against a signature, which uses Colissimo's "with signature" products.
     */
    public function getRequireSignature(): bool
    {
        return $this->requireSignature;
    }

    public function setRequireSignature(bool $requireSignature): Colissimo
    {
        $this->requireSignature = $requireSignature;

        return $this;
    }

    /**
     * The language of tracking events, one of `fr_FR`, `en_GB`, `de_DE`, `es_ES`, `it_IT` or `nl_NL`.
     */
    public function getTrackingLanguage(): string
    {
        return $this->trackingLanguage;
    }

    public function setTrackingLanguage(string $trackingLanguage): Colissimo
    {
        $this->trackingLanguage = $trackingLanguage;

        return $this;
    }

    public function canFetchTrackingStatus(): bool
    {
        return (string)$this->okapiKey !== '';
    }

    public function canCreateLabels(): bool
    {
        return $this->_hasAccountCredentials();
    }

    public function canFetchPickupPoints(): bool
    {
        return $this->_hasAccountCredentials();
    }

    public function getRates(Shipment $shipment): ?RateResponse
    {
        // A merchant's own prices replace the list prices
        if ($this->getPriceTable()) {
            return $this->getPriceTableRateResponse($shipment, 'EUR');
        }

        $rates = [];

        foreach (self::getServiceCodes() as $serviceCode => $serviceName) {
            // La Poste's public prices don't cover pickup point delivery, so it's only quoted from a price table
            if ($this->isPickupPointService($serviceCode)) {
                continue;
            }

            if ($rate = ColissimoRates::getRate($serviceCode, $this, $shipment)) {
                $rates[] = $rate;
            }
        }

        return new RateResponse([
            'rates' => $rates,
        ]);
    }

    /**
     * Tracks parcels with La Poste's Suivi API, one number per request. It also tracks Chronopost parcels and La Poste's
     * tracked letters.
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        if (!$this->canFetchTrackingStatus()) {
            return new TrackingResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_TRACKING, 'Colissimo tracking needs a La Poste Suivi API key, as the `okapiKey` setting.'),
            ]);
        }

        $trackingNumbers = array_values(array_unique(array_filter(array_map(fn($number) => str_replace(' ', '', (string)$number), $trackingNumbers))));

        $httpClient = $this->createHttpClient([
            'base_uri' => 'https://api.laposte.fr/',
            'headers' => [
                'X-Okapi-Key' => (string)$this->okapiKey,
                'Accept' => 'application/json',
            ],
        ]);

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $request = new Request([
                'httpClient' => $httpClient,
                'method' => 'GET',
                'endpoint' => 'suivi/v2/idships/' . rawurlencode($trackingNumber),
                'payload' => [
                    'query' => [
                        'lang' => $this->trackingLanguage,
                    ],
                ],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_parseSuiviResponse($response);
            });

            $responses[$trackingNumber] = $data;
            $shipmentData = Arr::get($data, 'shipment');

            if (!is_array($shipmentData)) {
                // Suivi answers an unknown number with a 404, and a malformed one with a 400
                $returnCode = (int)Arr::get($data, 'returnCode', 0);

                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => Arr::except($data, ['__errors', '__failures']),
                    'trackingNumber' => $trackingNumber,
                    'status' => $returnCode === 404 ? Tracking::STATUS_NOT_FOUND : Tracking::STATUS_ERROR,
                ]);

                continue;
            }

            $tracking[] = $this->_getTracking($trackingNumber, $shipmentData);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates a Colissimo label for each package with the Shipping Web Service.
     *
     * The rate's service picks the Colissimo product: home delivery with or without a signature (see
     * `requireSignature`), and `HD` for the pickup point service, which needs the customer's chosen point as the
     * `pickupPoint` option. Other options are merged into each `generateLabel` request, such as
     * `['letter' => ['service' => ['productCode' => 'DOS']]]` or a `customsDeclarations` block for parcels that need a
     * CN23.
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        if (!$this->canCreateLabels()) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'Colissimo labels need a Colissimo API key, or a contract number and password.'),
            ]);
        }

        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);
        $serviceCode = (string)$rate->getServiceCode();

        if ($this->isPickupPointService($serviceCode) && !$pickupPoint) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'Colissimo’s pickup point service needs the pickup point the customer chose, as the `pickupPoint` label option.'),
            ]);
        }

        $httpClient = $this->_createSlsClient();
        $data = [];
        $labels = [];

        foreach ($shipment->getPackagesForCarrier($this) as $package) {
            $payload = array_replace_recursive($this->_getLabelPayload($shipment, $package, $serviceCode, $pickupPoint), $options);
            $outputPrintingType = (string)Arr::get($payload, 'outputFormat.outputPrintingType', '');

            $request = new Request([
                'httpClient' => $httpClient,
                'method' => 'POST',
                'endpoint' => 'sls-ws/SlsServiceWSRest/2.0/generateLabel',
                'payload' => [
                    'json' => $payload,
                ],
            ]);

            $labelData = $this->fetchLabels($request, function(Response $response) {
                return $this->_parseLabelResponse($response);
            });

            $trackingNumber = (string)Arr::get($labelData, 'labelV2Response.parcelNumber', '');
            $content = Arr::pull($labelData, '__label');
            $cn23 = Arr::pull($labelData, '__cn23');

            // Keep the CN23 customs form, which comes as its own PDF, with the label's response
            if (is_string($cn23) && $cn23 !== '') {
                $labelData['cn23'] = base64_encode($cn23);
            }

            $data['labels'][] = Arr::except($labelData, ['__errors', '__failures', 'cn23']);

            if ($trackingNumber === '' || !is_string($content) || $content === '') {
                if (!isset($labelData['__errors'])) {
                    $labelData['__errors'] = [$trackingNumber === '' ? 'Colissimo didn’t return a parcel number for the label.' : "Colissimo created parcel {$trackingNumber} without a label."];
                }

                $data = $this->mergeResponseErrors($data, $labelData, $trackingNumber !== '' ? $trackingNumber : null);

                continue;
            }

            $labels[] = new Label([
                'carrier' => $this,
                'response' => $labelData,
                'rate' => $rate,
                'trackingNumber' => $trackingNumber,
                'labelId' => $trackingNumber,
                'labelData' => base64_encode($content),
                'labelMime' => $this->getLabelMime(str_starts_with($outputPrintingType, 'PDF') ? 'pdf' : strtolower(substr($outputPrintingType, 0, 3))),
            ]);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Looks up Colissimo pickup points near an address with the Point Retrait web service: post offices, partner
     * shops and Pickup Station lockers, nearest first.
     *
     * Options are `limit`, `weight` in grams (the points must accept it, 1 kg by default), `shippingDate` as a
     * `DateTime` or `d/m/Y` (tomorrow by default, for points open then), `filterRelay` (`1` for every type of point, the
     * default, or `0` for post offices only) and `lang` for the response (`FR` by default).
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        if (!$this->canFetchPickupPoints()) {
            return new PickupPointResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_PICKUP_POINTS, 'Colissimo pickup points need a Colissimo API key, or a contract number and password.'),
            ]);
        }

        $countryCode = strtoupper($address->getCountryCode());
        $shippingDate = $options['shippingDate'] ?? new DateTime('tomorrow', new DateTimeZone('Europe/Paris'));

        $body = $this->_soapEnvelope('http://v2.pointretrait.geopost.com/', 'findRDVPointRetraitAcheminement', array_merge($this->_getPointRetraitCredentials(), [
            'address' => $address->getStreet1(),
            'zipCode' => $address->getPostalCode(),
            'city' => $address->getCity(),
            'countryCode' => $countryCode,
            'weight' => (string)max(1, (int)($options['weight'] ?? 1000)),
            'shippingDate' => $shippingDate instanceof DateTime ? $shippingDate->format('d/m/Y') : (string)$shippingDate,
            'filterRelay' => (string)($options['filterRelay'] ?? '1'),
            'lang' => (string)($options['lang'] ?? 'FR'),
            // Searches outside France use Colissimo's international network of points
            'optionInter' => $countryCode === 'FR' ? '0' : '1',
        ]));

        $request = new Request([
            'httpClient' => $this->_createSlsClient(),
            'method' => 'POST',
            'endpoint' => 'pointretrait-ws-cxf/PointRetraitServiceWS/2.0',
            'payload' => [
                'headers' => [
                    'Content-Type' => 'text/xml; charset=utf-8',
                    'SOAPAction' => '',
                ],
                'body' => $body,
            ],
        ]);

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            $result = $this->_getSoapResult($response, 'findRDVPointRetraitAcheminementResponse');

            if (($errorCode = (int)Arr::get($result, 'errorCode', 0)) !== 0) {
                $result['__errors'][] = trim($errorCode . ': ' . $this->_text(Arr::get($result, 'errorMessage')), ': ');
            }

            return $result;
        });

        $pickupPoints = [];

        foreach ($this->_toList(Arr::get($data, 'listePointRetraitAcheminement')) as $point) {
            $pickupPoints[] = new PickupPoint([
                'carrier' => $this,
                'response' => $point,
                'id' => $this->_text($point['identifiant'] ?? null),
                'name' => $this->_text($point['nom'] ?? null) ?: null,
                'type' => match ($this->_text($point['typeDePoint'] ?? null)) {
                    'PCS' => PickupPoint::TYPE_LOCKER,
                    'A2P', 'CMT' => PickupPoint::TYPE_SHOP,
                    'BPR', 'BDP', 'ACP', 'CDI' => PickupPoint::TYPE_POST_OFFICE,
                    default => null,
                },
                'address' => [
                    'street1' => $this->_text($point['adresse1'] ?? null),
                    'street2' => $this->_text($point['adresse2'] ?? null),
                    'street3' => $this->_text($point['adresse3'] ?? null),
                    'city' => $this->_text($point['localite'] ?? null),
                    'postalCode' => $this->_text($point['codePostal'] ?? null),
                    'countryCode' => $this->_text($point['codePays'] ?? null) ?: $countryCode,
                ],
                'latitude' => $this->_coordinate($point['coordGeolocalisationLatitude'] ?? null),
                'longitude' => $this->_coordinate($point['coordGeolocalisationLongitude'] ?? null),
                'distance' => is_numeric($point['distanceEnMetre'] ?? null) ? (int)$point['distanceEnMetre'] : null,
                'openingHours' => $this->_getOpeningHours($point),
            ]);
        }

        if (!empty($options['limit'])) {
            $pickupPoints = array_slice($pickupPoints, 0, max(1, (int)$options['limit']));
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => $pickupPoints,
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        return $this->createHttpClient();
    }


    // Protected Methods
    // =========================================================================

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        $highResolution = (string)($labelOptions['resolution'] ?? '') === '300';

        return [
            'outputFormat' => [
                'outputPrintingType' => match ($format) {
                    Label::FORMAT_ZPL => $highResolution ? 'ZPL_10x15_300dpi' : 'ZPL_10x15_203dpi',
                    default => strtoupper((string)($labelOptions['size'] ?? '')) === 'A4' ? 'PDF_A4_300dpi' : 'PDF_10x15_300dpi',
                },
            ],
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['outputFormat.outputPrintingType'];
    }


    // Private Methods
    // =========================================================================

    private function _hasAccountCredentials(): bool
    {
        return (string)$this->apiKey !== '' || ((string)$this->contractNumber !== '' && (string)$this->password !== '');
    }

    private function _createSlsClient(): HttpClient
    {
        $headers = [
            'Accept' => '*/*',
        ];

        // The API key replaces the contract number and password, which are sent in the body
        if ((string)$this->apiKey !== '') {
            $headers['apiKey'] = (string)$this->apiKey;
        }

        return $this->createHttpClient([
            'base_uri' => 'https://ws.colissimo.fr/',
            'headers' => $headers,
        ]);
    }

    private function _getLabelPayload(Shipment $shipment, Package $package, string $serviceCode, ?PickupPoint $pickupPoint): array
    {
        $from = $shipment->getFrom();
        $to = $shipment->getTo();
        $isPickupPoint = $this->isPickupPointService($serviceCode);

        $payload = [
            'outputFormat' => [
                'x' => 0,
                'y' => 0,
                'outputPrintingType' => 'PDF_10x15_300dpi',
            ],
            'letter' => [
                'service' => array_filter([
                    'productCode' => $this->_getProductCode($serviceCode),
                    'depositDate' => (new DateTime('now', new DateTimeZone('Europe/Paris')))->format('Y-m-d'),
                    'orderNumber' => $package->getReference() ?: null,
                    'commercialName' => $isPickupPoint ? ($this->commercialName ?: $from->getCompanyName() ?: null) : null,
                ]),
                'parcel' => array_filter([
                    // Colissimo takes kilograms with at most two decimals, and at least 10 g
                    'weight' => max(0.01, round((float)$package->getWeight(0) / 1000, 2)),
                    'pickupLocationId' => $isPickupPoint && $pickupPoint ? $pickupPoint->getId() : null,
                ]),
                'sender' => [
                    'address' => $this->_getAddress($from, false),
                ],
                'addressee' => [
                    'address' => $this->_getAddress($to, true),
                ],
            ],
        ];

        // The API key replaces these, and they're deprecated, so they're only sent without one
        if ((string)$this->apiKey === '') {
            $payload = array_merge([
                'contractNumber' => (string)$this->contractNumber,
                'password' => (string)$this->password,
            ], $payload);
        }

        return $payload;
    }

    private function _getProductCode(string $serviceCode): string
    {
        if ($this->isPickupPointService($serviceCode)) {
            return self::PRODUCT_CODE_PICKUP_POINT;
        }

        return match ($serviceCode) {
            'outremer' => $this->requireSignature ? 'CDS' : 'COM',
            'economique-outremer' => $this->requireSignature ? 'ECOS' : 'ECO',
            // Colissimo picks the international product for the destination from these
            default => $this->requireSignature ? 'DOS' : 'DOM',
        };
    }

    private function _getAddress(Address $address, bool $isAddressee): array
    {
        $values = [
            'companyName' => $address->getCompanyName(),
            'lastName' => $address->getLastName(),
            'firstName' => $address->getFirstName(),
            // Line 1 is the building or residence, line 2 the number and street, and line 3 a locality
            'line1' => $address->getStreet2(),
            'line2' => $address->getStreet1(),
            'line3' => $address->getStreet3(),
            'countryCode' => strtoupper($address->getCountryCode()),
            'city' => $address->getCity(),
            'zipCode' => $address->getPostalCode(),
            'email' => $address->getEmail(),
            'stateOrProvinceCode' => $address->getStateProvince(),
        ];

        // Colissimo texts the recipient's mobile number with delivery updates. Numbers can have up to 15 characters,
        // and a longer one fails the label, so leave it out rather than sending a wrong number
        $phone = (string)preg_replace('/[^\d+]/', '', (string)preg_replace('/\(\s*0\s*\)/', '', $address->getPhone()));
        $values[$isAddressee ? 'mobileNumber' : 'phoneNumber'] = strlen($phone) <= 15 ? $phone : '';

        // Colissimo asks for optional fields to be left out rather than sent empty
        return array_filter($values, fn($value) => $value !== null && $value !== '');
    }

    /**
     * Reads a `generateLabel` response. A label comes back as a multipart body, with the JSON as the `jsonInfos` part
     * and the label and CN23 as binary parts. Errors come back as JSON.
     */
    private function _parseLabelResponse(Response $response): array
    {
        $content = $response->getContent();
        $httpResponse = $response->getResponse();
        $contentType = $httpResponse instanceof ResponseInterface ? $httpResponse->getHeaderLine('Content-Type') : '';

        $parts = $this->_parseMultipart($content, $contentType);

        if ($parts === null) {
            $data = trim($content) === '' ? [] : $response->json();
        } else {
            $data = [];

            foreach ($parts as $part) {
                $id = trim($part['id'], '<>');

                if ($id === 'jsonInfos' || str_contains($part['type'], 'json')) {
                    $data = array_merge($data, (array)json_decode($part['body'], true));
                } elseif ($id === 'label' || $id === 'cn23') {
                    $data['__' . $id] = $part['body'];
                }
            }
        }

        foreach ((array)Arr::get($data, 'messages', []) as $message) {
            if (strtoupper((string)Arr::get($message, 'type', '')) === 'ERROR') {
                $data['__errors'][] = trim(Arr::get($message, 'id', '') . ': ' . Arr::get($message, 'messageContent', ''), ': ');
            }
        }

        return $data;
    }

    /**
     * Splits a multipart body into its parts, or returns `null` when the body isn't multipart. The boundary is read
     * from the content type, or from the body's first line.
     *
     * @return array<array{id: string, type: string, body: string}>|null
     */
    private function _parseMultipart(string $content, string $contentType): ?array
    {
        $boundary = null;

        if (preg_match('/boundary="?([^";]+)"?/i', $contentType, $matches)) {
            $boundary = $matches[1];
        } elseif (preg_match('/^\s*--([^\r\n]+)\r?\n/', $content, $matches)) {
            $boundary = trim($matches[1]);
        }

        if ($boundary === null || !str_contains($content, '--' . $boundary)) {
            return null;
        }

        $parts = [];

        foreach (explode('--' . $boundary, $content) as $section) {
            // The preamble before the first boundary and the closing `--` hold no part
            if (!preg_match('/\r?\n\r?\n/', $section, $separator, PREG_OFFSET_CAPTURE) || str_starts_with($section, '--')) {
                continue;
            }

            $offset = $separator[0][1];
            $headers = substr($section, 0, $offset);
            $body = substr($section, $offset + strlen($separator[0][0]));

            // The line break before the next boundary belongs to the boundary
            $body = preg_replace('/\r?\n$/', '', $body);

            $parts[] = [
                'id' => preg_match('/^Content-ID:\s*(.+)$/mi', $headers, $match) ? trim($match[1]) : '',
                'type' => preg_match('/^Content-Type:\s*(.+)$/mi', $headers, $match) ? strtolower(trim($match[1])) : '',
                'body' => $body,
            ];
        }

        return $parts;
    }

    private function _parseSuiviResponse(Response $response): array
    {
        $content = trim($response->getContent());

        if ($content === '') {
            return [];
        }

        $data = $response->json();

        // Errors are `returnCode` and `returnMessage`, or `code` and `message` from La Poste's gateway
        if ($response->getErrorMessage() || (int)Arr::get($data, 'returnCode', 200) >= 300) {
            $message = (string)(Arr::get($data, 'returnMessage') ?: Arr::get($data, 'message', ''));
            $code = (string)(Arr::get($data, 'returnCode') ?: Arr::get($data, 'code', ''));

            if ($message !== '' || $code !== '') {
                $data['__errors'][] = trim($code . ': ' . $message, ': ');
            }
        }

        return $data;
    }

    private function _getTracking(string $trackingNumber, array $shipmentData): Tracking
    {
        $events = (array)Arr::get($shipmentData, 'event', []);

        // Events are listed newest first, with a falling `order`, but they're sorted by date in case
        usort($events, function($a, $b) {
            $first = $this->_parseDate(Arr::get($a, 'date'));
            $second = $this->_parseDate(Arr::get($b, 'date'));

            return [($second?->getTimestamp() ?? 0), (int)Arr::get($b, 'order', 0)] <=> [($first?->getTimestamp() ?? 0), (int)Arr::get($a, 'order', 0)];
        });

        $status = Tracking::STATUS_PRE_TRANSIT;
        $statusDetail = null;

        if ($latest = $events[0] ?? null) {
            $status = $this->_mapTrackingStatus((string)Arr::get($latest, 'code', ''));
            $statusDetail = Arr::get($latest, 'label');
        }

        return new Tracking([
            'carrier' => $this,
            'response' => $shipmentData,
            'trackingNumber' => $trackingNumber,
            'status' => $status,
            'statusDetail' => $statusDetail,
            'estimatedDelivery' => $this->_parseDate(Arr::get($shipmentData, 'estimDate')),
            'details' => array_map(function($event) {
                $code = (string)Arr::get($event, 'code', '');

                return new TrackingDetail([
                    'description' => Arr::get($event, 'label'),
                    'date' => $this->_parseDate(Arr::get($event, 'date')),
                    'status' => $this->_mapTrackingStatus($code),
                    'statusDetail' => $code,
                ]);
            }, $events),
        ]);
    }

    /**
     * Maps a Suivi event code to a Shippy status. Suivi uses the same codes for Colissimo, Chronopost and tracked
     * letters.
     */
    private function _mapTrackingStatus(string $code): string
    {
        return match ($code) {
            'DR1' => Tracking::STATUS_PRE_TRANSIT,
            'PC1', 'PC2', 'ET1', 'ET2', 'ET3', 'ET4', 'EP1', 'DO1', 'DO2', 'DO3', 'PB2' => Tracking::STATUS_IN_TRANSIT,
            'MD2' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'AG1' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            'DI1' => Tracking::STATUS_DELIVERED,
            // `DI2` is a parcel delivered back to its sender
            'RE1', 'DI2' => Tracking::STATUS_RETURN_TO_SENDER,
            'PB1', 'ND1' => Tracking::STATUS_FAILURE,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    private function _getPointRetraitCredentials(): array
    {
        // The elements are in the order the schema's sequence requires
        if ((string)$this->apiKey !== '') {
            return ['apikey' => (string)$this->apiKey];
        }

        return [
            'accountNumber' => (string)$this->contractNumber,
            'password' => (string)$this->password,
        ];
    }

    private function _soapEnvelope(string $namespace, string $operation, array $values): string
    {
        $xml = '';

        foreach ($values as $name => $value) {
            $xml .= "<{$name}>" . htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</{$name}>";
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns="' . $namespace . '">'
            . '<soapenv:Header/><soapenv:Body>'
            . "<ns:{$operation}>{$xml}</ns:{$operation}>"
            . '</soapenv:Body></soapenv:Envelope>';
    }

    /**
     * The `return` element of a SOAP response, with a fault added as an error.
     */
    private function _getSoapResult(Response $response, string $responseElement): array
    {
        if (trim($response->getContent()) === '') {
            return [];
        }

        $body = Arr::get($this->_stripPrefixes($response->xml()), 'Body', []);

        if (!is_array($body)) {
            return [];
        }

        $result = Arr::get($body, "{$responseElement}.return", []);
        $result = is_array($result) ? $result : [];

        if ($fault = $this->_text(Arr::get($body, 'Fault.faultstring'))) {
            $result['__errors'][] = $fault;
        }

        return $result;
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

    private function _coordinate(mixed $value): ?float
    {
        $value = str_replace(',', '.', $this->_text($value));

        return is_numeric($value) ? (float)$value : null;
    }

    /**
     * Opening hours are given per day as `HH:MM-HH:MM HH:MM-HH:MM`, with `00:00-00:00` for a closed period.
     */
    private function _getOpeningHours(array $point): array
    {
        $days = ['Lundi' => 1, 'Mardi' => 2, 'Mercredi' => 3, 'Jeudi' => 4, 'Vendredi' => 5, 'Samedi' => 6, 'Dimanche' => 7];
        $openingHours = [];

        foreach ($days as $name => $day) {
            preg_match_all('/(\d{1,2}:\d{2})\s*-\s*(\d{1,2}:\d{2})/', $this->_text($point["horairesOuverture{$name}"] ?? null), $ranges, PREG_SET_ORDER);

            foreach ($ranges as $range) {
                $open = str_pad($range[1], 5, '0', STR_PAD_LEFT);
                $close = str_pad($range[2], 5, '0', STR_PAD_LEFT);

                if ($open !== $close) {
                    $openingHours[] = ['day' => $day, 'open' => $open, 'close' => $close];
                }
            }
        }

        return $openingHours;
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
}
