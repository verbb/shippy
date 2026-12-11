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
use Throwable;

use Illuminate\Support\Arr;

/**
 * Packeta (Zásilkovna) through the Packeta API, for Packeta's pick-up points and Z-BOXes in Czechia, Slovakia,
 * Hungary, Romania and the rest of its network, and home delivery through Packeta's own couriers and partner carriers.
 * Packeta publishes no rates API, so rates come from a price table set on the carrier.
 */
class Packeta extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * The carrier IDs Packeta uses for its own home delivery, by destination country. Packet requests send the ID as
     * the destination, in place of a pick-up point's ID. Other countries are set with `homeDeliveryCarrierIds`.
     */
    public const HOME_DELIVERY_CARRIER_IDS = [
        'CZ' => '106',
        'SK' => '131',
    ];

    /**
     * Packeta's tracking status codes, with the text it gives each one.
     */
    public const TRACKING_STATUSES = [
        1 => 'Received data',
        2 => 'Arrived',
        3 => 'Prepared for departure',
        4 => 'Departed',
        5 => 'Ready for pickup',
        6 => 'Handed to carrier',
        7 => 'Delivered',
        9 => 'Posted back',
        10 => 'Returned',
        11 => 'Cancelled',
        12 => 'Collected',
        14 => 'Customs',
        15 => 'Reverse packet arrived',
        16 => 'Delivery attempt',
        17 => 'Rejected by recipient',
        999 => 'Unknown',
    ];

    /**
     * The longest order number Packeta's packet attributes accept.
     */
    public const ORDER_NUMBER_LENGTH = 24;


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Packeta';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'mm';
    }

    /**
     * Packeta has no service codes. A packet goes to the pick-up point or carrier whose ID it's sent to, so Shippy's
     * services are the two ways Packeta delivers.
     */
    public static function getServiceCodes(): array
    {
        return [
            'pickup-point' => 'Packeta Pick-up Point',
            'home-delivery' => 'Packeta Home Delivery',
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

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        // Packeta's tracking page takes the packet ID, without the `Z` of its barcode
        $packetId = preg_replace('/\D/', '', $trackingNumber);

        return "https://tracking.packeta.com/en/?id={$packetId}";
    }


    // Properties
    // =========================================================================

    protected ?string $apiPassword = null;
    protected ?string $apiKey = null;
    protected ?string $senderLabel = null;
    protected array $homeDeliveryCarrierIds = [];


    // Public Methods
    // =========================================================================

    public function getApiPassword(): ?string
    {
        return $this->apiPassword;
    }

    public function setApiPassword(?string $apiPassword): Packeta
    {
        $this->apiPassword = $apiPassword;

        return $this;
    }

    /**
     * The API key for Packeta's pick-up point feeds. Packeta's API key is the first 16 characters of the API
     * password, so it's only needed when it differs.
     */
    public function getApiKey(): ?string
    {
        if ($this->apiKey) {
            return $this->apiKey;
        }

        return $this->apiPassword ? substr($this->apiPassword, 0, 16) : null;
    }

    public function setApiKey(?string $apiKey): Packeta
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    /**
     * The sender label from Packeta's client section, sent as the packet's `eshop`. Packeta needs it when the
     * account has more than one sender.
     */
    public function getSenderLabel(): ?string
    {
        return $this->senderLabel;
    }

    public function setSenderLabel(?string $senderLabel): Packeta
    {
        $this->senderLabel = $senderLabel;

        return $this;
    }

    /**
     * The carrier IDs for home delivery, keyed by destination country code, from Packeta's carrier feed. They're
     * added to, and replace, `HOME_DELIVERY_CARRIER_IDS`.
     */
    public function getHomeDeliveryCarrierIds(): array
    {
        $carrierIds = self::HOME_DELIVERY_CARRIER_IDS;

        foreach ($this->homeDeliveryCarrierIds as $countryCode => $carrierId) {
            $carrierIds[strtoupper((string)$countryCode)] = (string)$carrierId;
        }

        return $carrierIds;
    }

    public function setHomeDeliveryCarrierIds(array $homeDeliveryCarrierIds): Packeta
    {
        $this->homeDeliveryCarrierIds = $homeDeliveryCarrierIds;

        return $this;
    }

    public function getHttpClient(): HttpClient
    {
        // Packeta has one host, and tests packets on a merchant's own account, so `isProduction` changes nothing
        return $this->createHttpClient([
            'base_uri' => 'https://www.zasilkovna.cz/api/',
            'headers' => [
                'Content-Type' => 'text/xml; charset=utf-8',
            ],
        ]);
    }

    public function canFetchRates(): bool
    {
        return $this->getPriceTable() !== null;
    }

    /**
     * Packeta publishes no rates API, and its prices for businesses depend on the merchant's volume and contract, so
     * rates always come from the price table set on the carrier.
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        return $this->getPriceTableRateResponse($shipment, $this->_getCurrency($shipment->getFrom()->getCountryCode()));
    }

    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('apiPassword');

        $trackingNumbers = array_values(array_unique(array_filter(array_map(fn($number) => trim((string)$number), $trackingNumbers))));
        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $request = $this->_createRequest('packetTracking', [
                'packetId' => $this->_getPacketId($trackingNumber),
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_parseResponse($response, Failure::OPERATION_TRACKING, ['PacketIdFault']);
            });

            // A packet Packeta doesn't know is a fault, but it's reported as not found rather than as an error
            if (Arr::get($data, '__fault') === 'PacketIdFault') {
                $responses[$trackingNumber] = Arr::except($data, ['__fault']);

                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'trackingNumber' => $trackingNumber,
                    'status' => Tracking::STATUS_NOT_FOUND,
                ]);

                continue;
            }

            $responses[$trackingNumber] = $data;

            if (isset($data['__errors'])) {
                continue;
            }

            $records = $this->_sortRecordsNewestFirst($this->_getList(Arr::get($data, 'result.record')));
            $status = $records ? Tracking::STATUS_UNKNOWN : Tracking::STATUS_NOT_FOUND;
            $statusDetail = null;

            // Packeta's "unknown" status doesn't say where the packet is, so an earlier record decides it
            foreach ($records as $record) {
                $code = (int)Arr::get($record, 'statusCode');

                if ($recordStatus = $this->_mapTrackingStatus($code)) {
                    $status = $recordStatus;
                    $statusDetail = $this->_getStatusText($record);

                    break;
                }
            }

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => Arr::get($data, 'result', []),
                'trackingNumber' => $trackingNumber,
                'status' => $status,
                'statusDetail' => $statusDetail,
                'details' => array_map(function($record) {
                    $code = (int)Arr::get($record, 'statusCode');

                    return new TrackingDetail([
                        'description' => (string)(Arr::get($record, 'statusText') ?: $this->_getStatusText($record)),
                        'date' => $this->_parseDate(Arr::get($record, 'dateTime')),
                        'status' => $this->_mapTrackingStatus($code) ?? Tracking::STATUS_UNKNOWN,
                        'statusDetail' => $this->_getStatusText($record),
                    ]);
                }, $records),
            ]);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates a Packeta packet for each package, then fetches its label. Each packet has its own tracking number,
     * which is the packet's barcode, such as `Z1234567890`.
     *
     * Home delivery labels are the delivering carrier's own label where Packeta offers one, as Packeta asks, and
     * Packeta's label otherwise. Pass `'labelType' => 'packeta'` to always print Packeta's label.
     *
     * Options other than the label format are merged into each packet's attributes, such as `number`, `cod`,
     * `currency`, `note` or `carrierPickupPoint`. The chosen point for the pick-up point service is the
     * `pickupPoint` option.
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('apiPassword');

        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);
        $labelFormat = (string)(Arr::pull($options, 'labelFormat') ?: 'A6 on A6');
        $labelFormat = strtoupper($labelFormat) === 'ZPL' ? 'ZPL' : $labelFormat;
        $dpi = (int)(Arr::pull($options, 'dpi') ?: 203);
        $labelType = strtolower((string)Arr::pull($options, 'labelType'));
        $serviceCode = (string)$rate->getServiceCode();

        if ($this->isPickupPointService($serviceCode) && !$pickupPoint && !isset($options['addressId'])) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'Packeta’s pick-up point service needs the pick-up point the customer chose, as the `pickupPoint` label option.'),
            ]);
        }

        $toCountry = strtoupper($shipment->getTo()->getCountryCode());
        $carrierId = $this->getHomeDeliveryCarrierIds()[$toCountry] ?? null;

        if (!$this->isPickupPointService($serviceCode) && $carrierId === null && !isset($options['addressId'])) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, "Packeta’s home delivery needs the carrier ID for {$toCountry} from Packeta’s carrier feed, in the `homeDeliveryCarrierIds` setting."),
            ]);
        }

        $addressId = $this->isPickupPointService($serviceCode) && $pickupPoint ? $pickupPoint->getId() : (string)$carrierId;
        $carrierLabel = !$this->isPickupPointService($serviceCode) && $labelType !== 'packeta';
        $data = [];
        $labels = [];

        foreach ($shipment->getPackagesForCarrier($this) as $index => $package) {
            $attributes = array_replace_recursive($this->_getPacketAttributes($shipment, $package, $serviceCode, $addressId, (int)$index), $options);

            $request = $this->_createRequest('createPacket', [
                'packetAttributes' => $attributes,
            ]);

            $packetData = $this->fetchLabels($request, function(Response $response) {
                return $this->_parseResponse($response, Failure::OPERATION_LABELS);
            });

            $data['packets'][] = Arr::except($packetData, ['__errors', '__failures', '__fault']);
            $packetId = (string)Arr::get($packetData, 'result.id', '');

            if ($packetId === '') {
                if (!isset($packetData['__errors'])) {
                    $packetData['__errors'] = [static::getName() . ' didn’t return a packet ID for the package.'];
                }

                $data = $this->mergeResponseErrors($data, $packetData);

                continue;
            }

            // The packet exists from here, so a failed label still reports its tracking number
            $trackingNumber = (string)(Arr::get($packetData, 'result.barcode') ?: 'Z' . $packetId);
            $labelData = $carrierLabel ? $this->_fetchCarrierLabel($packetId, $labelFormat, $dpi) : null;

            if ($labelData === null) {
                $labelData = $this->_fetchPacketaLabel($packetId, $labelFormat, $dpi);
            }

            $content = (string)Arr::get($labelData, 'content', '');

            if ($content === '') {
                if (!isset($labelData['__errors'])) {
                    $labelData['__errors'] = [static::getName() . " created packet {$trackingNumber} without a label."];
                }

                $data = $this->mergeResponseErrors($data, $labelData, $trackingNumber);

                continue;
            }

            $labels[] = new Label([
                'carrier' => $this,
                'response' => Arr::except($packetData, ['__fault']),
                'rate' => $rate,
                'trackingNumber' => $trackingNumber,
                'labelId' => $packetId,
                'labelData' => $content,
                'labelMime' => $this->getLabelMime($labelFormat === 'ZPL' ? 'zpl' : 'pdf'),
            ]);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Looks up Packeta pick-up points and Z-BOXes in the address's country. Packeta has no search, so its whole feed
     * is downloaded and the points are ordered here. They're nearest first when `latitude` and `longitude` are given,
     * and otherwise by postcode, with points in the address's postcode and then its city first.
     *
     * Options are `limit` (10 by default), `type` (`branch` for pick-up points or `box` for Z-BOXes and other
     * boxes), `weight` in kilograms to leave out points that can't take the packet, `latitude` and `longitude`,
     * `maxDistance` in metres from those coordinates, and `language` for point details, such as `cs`.
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        if (!$this->apiKey) {
            $this->validate('apiPassword');
        }

        $countryCode = strtolower($address->getCountryCode());
        $limit = max(1, (int)($options['limit'] ?? 10));
        $type = strtolower((string)($options['type'] ?? ''));
        $feeds = in_array($type, ['branch', 'box'], true) ? [$type] : ['branch', 'box'];
        $apiKey = rawurlencode((string)$this->getApiKey());
        $data = [];
        $points = [];

        foreach ($feeds as $feed) {
            $request = new Request([
                'httpClient' => $this->createHttpClient([
                    'base_uri' => 'https://pickup-point.api.packeta.com/v5/',
                ]),
                'method' => 'GET',
                'endpoint' => "{$apiKey}/{$feed}.json",
                'payload' => [
                    'query' => [
                        'lang' => strtolower(substr((string)($options['language'] ?? 'en'), 0, 2)),
                    ],
                ],
            ]);

            $feedData = $this->fetchPickupPoints($request, function(Response $response) {
                return $response->json();
            });

            $data = $this->mergeResponseErrors($data, $feedData);

            foreach (Arr::except($feedData, ['__errors', '__failures']) as $point) {
                if (is_array($point) && $this->_isAvailablePoint($point, $countryCode, $options)) {
                    $points[] = $point;
                }
            }
        }

        $points = $this->_sortPoints($points, $address, $options);
        $points = array_slice($points, 0, $limit);
        $data['points'] = array_map(fn($point) => Arr::except($point, ['__distance']), $points);

        $pickupPoints = [];

        foreach ($points as $point) {
            $pickupPoints[] = new PickupPoint([
                'carrier' => $this,
                'response' => Arr::except($point, ['__distance']),
                'id' => (string)Arr::get($point, 'id', ''),
                'name' => Arr::get($point, 'name') ?: Arr::get($point, 'place'),
                'type' => isset($point['type']) ? PickupPoint::TYPE_LOCKER : PickupPoint::TYPE_SHOP,
                'address' => [
                    'street1' => (string)Arr::get($point, 'street', ''),
                    'city' => (string)Arr::get($point, 'city', ''),
                    'postalCode' => (string)Arr::get($point, 'zip', ''),
                    'countryCode' => strtoupper((string)Arr::get($point, 'country', '')),
                ],
                'latitude' => Arr::get($point, 'latitude'),
                'longitude' => Arr::get($point, 'longitude'),
                'distance' => $point['__distance'] ?? null,
                'openingHours' => $this->_getOpeningHours($point),
            ]);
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
        // The pickup point feeds put the API key in the URL, and it can be derived from the password
        return array_merge(parent::getLogSecrets(), [(string)$this->getApiKey()]);
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        if ($format === Label::FORMAT_ZPL) {
            return [
                'labelFormat' => 'ZPL',
                'dpi' => (string)($labelOptions['resolution'] ?? '') === '300' ? 300 : 203,
            ];
        }

        return [
            'labelFormat' => strtoupper((string)($labelOptions['size'] ?? '')) === 'A4' ? 'A6 on A4' : 'A6 on A6',
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['labelFormat'];
    }


    // Private Methods
    // =========================================================================

    /**
     * A request to Packeta's REST API, which takes the method's name as the root element and its arguments as child
     * elements, with the API password first.
     */
    private function _createRequest(string $method, array $arguments): Request
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->createElement($method);
        $document->appendChild($root);

        $this->_appendElements($document, $root, array_merge([
            'apiPassword' => (string)$this->apiPassword,
        ], $arguments));

        return new Request([
            'method' => 'POST',
            'endpoint' => 'rest',
            'payload' => [
                'body' => $document->saveXML(),
            ],
        ]);
    }

    private function _appendElements(DOMDocument $document, DOMElement $parent, array $values): void
    {
        foreach ($values as $name => $value) {
            if ($value === null) {
                continue;
            }

            // A list repeats its parent's element, such as the `attribute` items of an attribute collection
            if (is_array($value) && $this->_isList($value)) {
                foreach ($value as $item) {
                    $this->_appendElements($document, $parent, [$name => $item]);
                }

                continue;
            }

            $element = $document->createElement((string)$name);

            if (is_array($value)) {
                $this->_appendElements($document, $element, $value);
            } else {
                $element->appendChild($document->createTextNode(is_bool($value) ? ($value ? 'true' : 'false') : (string)$value));
            }

            $parent->appendChild($element);
        }
    }

    private function _getPacketAttributes(Shipment $shipment, Package $package, string $serviceCode, string $addressId, int $index): array
    {
        $from = $shipment->getFrom();
        $to = $shipment->getTo();
        [$name, $surname] = $this->_getNames($to);

        $attributes = [
            'number' => $this->_getOrderNumber($package, $index),
            'name' => $this->_truncate($name, 32),
            'surname' => $this->_truncate($surname, 32),
            'company' => $this->_truncate($to->getCompanyName(), 32),
            'email' => $to->getEmail(),
            'phone' => $to->getPhone(),
            'addressId' => $addressId,
            'currency' => strtoupper((string)($shipment->getCurrency() ?: $this->_getCurrency($from->getCountryCode()))),
            'value' => number_format((float)$package->getPrice(), 2, '.', ''),
            'weight' => number_format((float)$package->getWeight(3), 3, '.', ''),
            'eshop' => $this->senderLabel,
        ];

        // Pick-up points have their own address, so only home delivery sends the customer's
        if (!$this->isPickupPointService($serviceCode)) {
            [$street, $houseNumber] = $this->_splitStreet(trim($to->getStreet1() . ' ' . $to->getStreet2()));

            $attributes['street'] = $this->_truncate($street, 64);
            $attributes['houseNumber'] = $houseNumber;
            $attributes['city'] = $this->_truncate($to->getCity(), 32);
            $attributes['zip'] = $to->getPostalCode();
        }

        // Some of Packeta's partner carriers need the size, in whole millimetres
        $size = [
            'length' => (int)round((float)$package->getLength(0)),
            'width' => (int)round((float)$package->getWidth(0)),
            'height' => (int)round((float)$package->getHeight(0)),
        ];

        if (min($size) > 0) {
            $attributes['size'] = $size;
        }

        return array_filter($attributes, fn($value) => $value !== null && $value !== '');
    }

    /**
     * Packeta wants the first name and surname apart. A full name in one field is split at its last space, and a
     * business address with only a company name uses that as the name.
     */
    private function _getNames(Address $address): array
    {
        $name = trim($address->getFirstName());
        $surname = trim($address->getLastName());

        if ($name === '' && $surname === '') {
            $name = trim($address->getCompanyName());
        }

        if ($surname === '' && ($position = mb_strrpos($name, ' ')) !== false) {
            $surname = trim(mb_substr($name, $position + 1));
            $name = trim(mb_substr($name, 0, $position));
        }

        return [$name, $surname];
    }

    private function _getOrderNumber(Package $package, int $index): string
    {
        // Packeta needs an order number on every packet, so one is made when the package has no reference
        $reference = preg_replace('/\s+/', '', $package->getReference());

        if ($reference === '') {
            $reference = date('ymd') . '-' . bin2hex(random_bytes(4)) . '-' . ($index + 1);
        }

        return $this->_truncate($reference, self::ORDER_NUMBER_LENGTH);
    }

    /**
     * Packeta's partner carriers may need the house number apart from the street. It's taken from the end of the
     * line, as in "Na Pankráci 969/97". Anything else is sent as the street, which Packeta splits itself.
     */
    private function _splitStreet(string $street): array
    {
        if (preg_match('/^(.*\D)\s+(\d+[A-Za-z]?(?:\s*\/\s*\d+[A-Za-z]?)?)$/u', $street, $matches)) {
            return [trim($matches[1], ' ,'), str_replace(' ', '', $matches[2])];
        }

        return [$street, null];
    }

    /**
     * Fetches the delivering carrier's own label for a home delivery packet, or returns `null` when the carrier has
     * none, so Packeta's label is used instead.
     */
    private function _fetchCarrierLabel(string $packetId, string $labelFormat, int $dpi): ?array
    {
        $numberData = $this->fetchLabels($this->_createRequest('packetCourierNumber', [
            'packetId' => $packetId,
        ]), function(Response $response) {
            return $this->_parseResponse($response, Failure::OPERATION_LABELS, ['NotSupportedFault']);
        });

        if (Arr::get($numberData, '__fault') === 'NotSupportedFault') {
            return null;
        }

        $courierNumber = Arr::get($numberData, 'result');

        if (!is_string($courierNumber) || $courierNumber === '') {
            if (!isset($numberData['__errors'])) {
                $numberData['__errors'] = [static::getName() . " didn’t return the carrier’s number for packet {$packetId}."];
            }

            return $numberData;
        }

        if ($labelFormat === 'ZPL') {
            $request = $this->_createRequest('packetCourierLabelZpl', [
                'packetId' => $packetId,
                'courierNumber' => $courierNumber,
                'dpi' => $dpi,
            ]);
        } else {
            $request = $this->_createRequest('packetCourierLabelPdf', [
                'packetId' => $packetId,
                'courierNumber' => $courierNumber,
            ]);
        }

        $labelData = $this->fetchLabels($request, function(Response $response) use ($labelFormat) {
            return $this->_parseLabelResponse($response, $labelFormat, ['NotSupportedFault']);
        });

        // Some carriers offer their label as a PDF only, so Packeta's label is used for other formats
        if (Arr::get($labelData, '__fault') === 'NotSupportedFault') {
            return null;
        }

        return $labelData;
    }

    private function _fetchPacketaLabel(string $packetId, string $labelFormat, int $dpi): array
    {
        if ($labelFormat === 'ZPL') {
            $request = $this->_createRequest('packetLabelZpl', [
                'packetId' => $packetId,
                'dpi' => $dpi,
            ]);
        } else {
            $request = $this->_createRequest('packetLabelPdf', [
                'packetId' => $packetId,
                'format' => $labelFormat,
                'offset' => 0,
            ]);
        }

        return $this->fetchLabels($request, function(Response $response) use ($labelFormat) {
            return $this->_parseLabelResponse($response, $labelFormat);
        });
    }

    /**
     * Label responses carry the PDF as base64, and ZPL as HTML-escaped text, which Packeta says must be unescaped
     * before printing. Both are returned as base64 `content`.
     */
    private function _parseLabelResponse(Response $response, string $labelFormat, array $expectedFaults = []): array
    {
        $data = $this->_parseResponse($response, Failure::OPERATION_LABELS, $expectedFaults);
        $result = Arr::get($data, 'result');

        if (isset($data['__errors']) || isset($data['__fault']) || !is_string($result) || $result === '') {
            return Arr::except($data, ['result']);
        }

        if ($labelFormat === 'ZPL') {
            return ['content' => base64_encode(html_entity_decode($result, ENT_QUOTES | ENT_HTML5, 'UTF-8'))];
        }

        return ['content' => preg_replace('/\s+/', '', $result)];
    }

    /**
     * Decodes Packeta's response and adds its faults as errors. Packeta answers faults with a 200 status, a `fault`
     * status and the fault's name, and a packet's rejected attributes are listed by name.
     *
     * @param string[] $expectedFaults Faults the caller handles itself, returned as `__fault` without errors
     */
    private function _parseResponse(Response $response, string $operation, array $expectedFaults = []): array
    {
        $data = $response->xml();

        if (Arr::get($data, 'status') !== 'fault') {
            return $data;
        }

        $fault = (string)Arr::get($data, 'fault', '');

        if (in_array($fault, $expectedFaults, true)) {
            return ['__fault' => $fault];
        }

        $string = trim((string)(is_string($data['string'] ?? null) ? $data['string'] : ''));
        $messages = [];

        foreach ($this->_getList(Arr::get($data, 'detail.attributes.fault')) as $attributeFault) {
            if (is_array($attributeFault)) {
                $messages[] = trim(Arr::get($attributeFault, 'name', '') . ': ' . Arr::get($attributeFault, 'fault', ''), ': ');
            }
        }

        if (!$messages) {
            $messages[] = implode(': ', array_filter([$fault, $string])) ?: static::getName() . ' returned a fault without a reason.';
        }

        foreach ($messages as $message) {
            $data['__errors'][] = $message;

            $data['__failures'][] = $this->createFailure($operation, [
                'category' => $fault === 'IncorrectApiPasswordFault' ? Failure::CATEGORY_AUTHENTICATION : Failure::CATEGORY_CARRIER,
                'code' => $fault !== '' ? $fault : null,
                'message' => $message,
            ]);
        }

        return $data;
    }

    private function _getPacketId(string $trackingNumber): string
    {
        // Barcodes are the packet ID after a `Z`, and are printed with spaces, as in `Z 123 4567 890`
        $packetId = preg_replace('/\D/', '', $trackingNumber);

        return $packetId !== '' ? $packetId : $trackingNumber;
    }

    /**
     * A repeated XML element decodes to a list, and a single one to its own array, so both are read as a list.
     */
    private function _getList(mixed $value): array
    {
        if (!is_array($value) || $value === []) {
            return [];
        }

        return $this->_isList($value) ? $value : [$value];
    }

    private function _isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    private function _sortRecordsNewestFirst(array $records): array
    {
        // Packeta lists records oldest first. The sort keeps the order of records at the same time.
        $records = array_values(array_filter($records, 'is_array'));
        $keys = array_keys($records);

        usort($keys, function($a, $b) use ($records) {
            $first = $this->_parseDate(Arr::get($records[$a], 'dateTime'));
            $second = $this->_parseDate(Arr::get($records[$b], 'dateTime'));

            return [($second?->getTimestamp() ?? 0), $b] <=> [($first?->getTimestamp() ?? 0), $a];
        });

        return array_map(fn($key) => $records[$key], $keys);
    }

    private function _getStatusText(array $record): string
    {
        $code = (int)Arr::get($record, 'statusCode');
        $text = Arr::get($record, 'codeText');

        return is_string($text) && $text !== '' ? ucfirst($text) : (self::TRACKING_STATUSES[$code] ?? (string)$code);
    }

    private function _parseDate(mixed $value): ?DateTime
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            // Packeta's times have no offset, and are its own local time in Prague
            return new DateTime($value, new DateTimeZone('Europe/Prague'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Maps a Packeta status code to a Shippy status, or `null` for Packeta's "unknown" status.
     */
    private function _mapTrackingStatus(int $code): ?string
    {
        return match ($code) {
            1 => Tracking::STATUS_PRE_TRANSIT,
            2, 3, 4, 6, 12, 14, 15 => Tracking::STATUS_IN_TRANSIT,
            5 => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            7 => Tracking::STATUS_DELIVERED,
            9, 10 => Tracking::STATUS_RETURN_TO_SENDER,
            11 => Tracking::STATUS_CANCELLED,
            16, 17 => Tracking::STATUS_FAILURE,
            999 => null,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    private function _isAvailablePoint(array $point, string $countryCode, array $options): bool
    {
        if (strtolower((string)Arr::get($point, 'country', '')) !== $countryCode) {
            return false;
        }

        // Points not shown to customers are for the merchant's own use, and other statuses don't take packets
        if ((string)Arr::get($point, 'displayFrontend', '1') !== '1' || (string)Arr::get($point, 'status.statusId', '1') !== '1') {
            return false;
        }

        $maxWeight = (float)Arr::get($point, 'maxWeight', 0);

        if (!empty($options['weight']) && $maxWeight > 0 && (float)$options['weight'] > $maxWeight) {
            return false;
        }

        return true;
    }

    private function _sortPoints(array $points, Address $address, array $options): array
    {
        if (isset($options['latitude'], $options['longitude'])) {
            $maxDistance = (int)($options['maxDistance'] ?? 0);

            foreach ($points as $key => $point) {
                $points[$key]['__distance'] = $this->_getDistance((float)$options['latitude'], (float)$options['longitude'], (float)Arr::get($point, 'latitude'), (float)Arr::get($point, 'longitude'));

                if ($maxDistance > 0 && $points[$key]['__distance'] > $maxDistance) {
                    unset($points[$key]);
                }
            }

            usort($points, fn($a, $b) => $a['__distance'] <=> $b['__distance']);

            return $points;
        }

        $postalCode = $this->_normalizePostalCode($address->getPostalCode());
        $city = mb_strtolower(trim($address->getCity()));

        // Postcodes in Packeta's countries are numbered by region, so the nearest numbers are usually nearby
        usort($points, function($a, $b) use ($postalCode, $city) {
            return $this->_getPostcodeRank($a, $postalCode, $city) <=> $this->_getPostcodeRank($b, $postalCode, $city);
        });

        return $points;
    }

    private function _getPostcodeRank(array $point, string $postalCode, string $city): array
    {
        $pointPostalCode = $this->_normalizePostalCode((string)Arr::get($point, 'zip', ''));
        $sameCity = $city !== '' && mb_strtolower(trim((string)Arr::get($point, 'city', ''))) === $city;
        $difference = ctype_digit($postalCode) && ctype_digit($pointPostalCode) ? abs((int)$postalCode - (int)$pointPostalCode) : PHP_INT_MAX;

        return [$pointPostalCode === $postalCode && $postalCode !== '' ? 0 : 1, $sameCity ? 0 : 1, $difference];
    }

    private function _normalizePostalCode(string $postalCode): string
    {
        return preg_replace('/[\s-]/', '', $postalCode);
    }

    /**
     * The distance between two coordinates in metres, along the Earth's surface.
     */
    private function _getDistance(float $fromLatitude, float $fromLongitude, float $toLatitude, float $toLongitude): int
    {
        $latitudeDelta = deg2rad($toLatitude - $fromLatitude);
        $longitudeDelta = deg2rad($toLongitude - $fromLongitude);
        $a = sin($latitudeDelta / 2) ** 2 + cos(deg2rad($fromLatitude)) * cos(deg2rad($toLatitude)) * sin($longitudeDelta / 2) ** 2;

        return (int)round(6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a)));
    }

    private function _getOpeningHours(array $point): array
    {
        $days = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];
        $openingHours = [];

        foreach ($days as $name => $day) {
            $hours = Arr::get($point, "openingHours.regular.{$name}");

            if (!is_string($hours)) {
                continue;
            }

            // A day can have more than one range, as in "08:00-12:00, 12:45-16:30", and Packeta uses either dash
            foreach (explode(',', $hours) as $range) {
                $times = preg_split('/\s*[-–]\s*/u', trim($range));

                if (count($times) === 2 && preg_match('/^\d{1,2}:\d{2}$/', $times[0]) && preg_match('/^\d{1,2}:\d{2}$/', $times[1])) {
                    $openingHours[] = ['day' => $day, 'open' => str_pad($times[0], 5, '0', STR_PAD_LEFT), 'close' => str_pad($times[1], 5, '0', STR_PAD_LEFT)];
                }
            }
        }

        return $openingHours;
    }

    private function _getCurrency(string $countryCode): string
    {
        return match (strtoupper($countryCode)) {
            'CZ' => 'CZK',
            'HU' => 'HUF',
            'RO' => 'RON',
            'PL' => 'PLN',
            default => 'EUR',
        };
    }

    private function _truncate(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length);
    }
}
