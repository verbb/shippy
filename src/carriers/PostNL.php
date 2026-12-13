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
use Throwable;

use Illuminate\Support\Arr;

/**
 * PostNL rates come from PostNL's published consumer prices, or a merchant's price table. With an API key, customer
 * number and customer code from Mijn PostNL Zakelijk, labels, tracking and pickup points use PostNL's APIs: the v4
 * Shipment and Locations APIs, and the ShippingStatus API for tracking, which has no v4 replacement.
 */
class PostNL extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * PostNL's pickup location types, for the `type` pickup point option.
     */
    public const LOCATION_TYPE_RETAIL = 'retail';
    public const LOCATION_TYPE_PARCEL_LOCKER = 'parcel_locker';


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'PostNL';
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
        return "https://mijnpakket.postnl.nl/Claim?Barcode={$trackingNumber}";
    }

    public static function getServiceCodes(): array
    {
        return [
            'brief' => 'Brief',
            'brievenbuspakje' => 'Brievenbuspakje',
            'pakket-no-track-and-trace' => 'Pakket no Track & Trace',
            'pakket' => 'Pakket',
            'aangetekend' => 'Aangetekend',
            'verzekerservice' => 'Verzekerservice',
            'betaalservice' => 'Betaalservice',
            'pakket-pickup-point' => 'Pakket Pickup Point',
        ];
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['pakket-pickup-point'];
    }

    public static function supportsTrackingStatus(): bool
    {
        return true;
    }

    public static function supportsLabels(): bool
    {
        return true;
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF, Label::FORMAT_ZPL, Label::FORMAT_GIF, Label::FORMAT_JPG, Label::FORMAT_PNG];
    }


    // Properties
    // =========================================================================

    protected ?string $apiKey = null;
    protected ?string $customerNumber = null;
    protected ?string $customerCode = null;


    // Public Methods
    // =========================================================================

    /**
     * The API key for PostNL's APIs, from Mijn PostNL Zakelijk. Sandbox and production each have their own key.
     */
    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): PostNL
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    /**
     * The customer number of the PostNL account, such as `11223344`.
     */
    public function getCustomerNumber(): ?string
    {
        return $this->customerNumber;
    }

    public function setCustomerNumber(?string $customerNumber): PostNL
    {
        $this->customerNumber = $customerNumber;

        return $this;
    }

    /**
     * The customer code of the PostNL account, four letters such as `DEVC`.
     */
    public function getCustomerCode(): ?string
    {
        return $this->customerCode;
    }

    public function setCustomerCode(?string $customerCode): PostNL
    {
        $this->customerCode = $customerCode;

        return $this;
    }

    public function canFetchTrackingStatus(): bool
    {
        return (string)$this->apiKey !== '';
    }

    public function canCreateLabels(): bool
    {
        return $this->_hasAccount();
    }

    public function canFetchPickupPoints(): bool
    {
        return $this->_hasAccount();
    }

    public function getRates(Shipment $shipment): ?RateResponse
    {
        // A merchant's own prices replace the list prices
        if ($this->getPriceTable()) {
            return $this->getPriceTableRateResponse($shipment, 'EUR');
        }

        $rates = [];

        foreach (self::getServiceCodes() as $serviceCode => $serviceName) {
            if ($rate = PostNLRates::getRate($serviceCode, $this, $shipment)) {
                $rates[] = $rate;
            }
        }

        return new RateResponse([
            'rates' => $rates,
        ]);
    }

    /**
     * Tracks each barcode with PostNL's ShippingStatus API. Options are `language` for status descriptions (`EN` by
     * default, or `NL`, `DE`, `FR` or `CN`) and `maxDays`, how many days back to search.
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('apiKey');

        $query = [
            'detail' => 'true',
            'language' => strtoupper((string)($options['language'] ?? 'EN')),
        ];

        if (!empty($options['maxDays'])) {
            $query['maxDays'] = (string)(int)$options['maxDays'];
        }

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', (string)$trackingNumber);

            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'shipment/v2/status/barcode/' . rawurlencode($trackingNumber),
                'payload' => [
                    'query' => $query,
                ],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_parseResponse($response);
            });

            $responses[$trackingNumber] = $data;
            $shipmentData = $this->_getTrackedShipment($data, $trackingNumber);

            if ($shipmentData === null) {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => $data,
                    'trackingNumber' => $trackingNumber,
                    // A barcode PostNL doesn't know is answered with a warning rather than an error
                    'status' => isset($data['__errors']) ? Tracking::STATUS_ERROR : Tracking::STATUS_NOT_FOUND,
                ]);

                continue;
            }

            $statusCode = $this->_getValue($shipmentData, 'Status.StatusCode');
            $history = array_filter($this->_getList($shipmentData, 'OldStatus'), fn($status) => $this->_getValue($status, 'StatusCode') !== '99');
            $etaTo = $this->_getValue($shipmentData, 'Expectation.ETATo');

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => $shipmentData,
                'trackingNumber' => $trackingNumber,
                'status' => $this->_mapTrackingStatus($statusCode),
                'statusDetail' => $this->_getValue($shipmentData, 'Status.StatusDescription') ?: null,
                'estimatedDelivery' => $this->_parseDate($etaTo ?: $this->_getValue($shipmentData, 'DeliveryDate')),
                'weight' => $this->_getValue($shipmentData, 'Dimension.Weight') ?: null,
                'weightUnit' => $this->_getValue($shipmentData, 'Dimension.Weight') !== '' ? 'g' : null,
                'details' => array_values(array_map(function($status) {
                    $code = $this->_getValue($status, 'StatusCode');

                    return new TrackingDetail([
                        'description' => $this->_getValue($status, 'StatusDescription'),
                        'date' => $this->_parseDate($this->_getValue($status, 'TimeStamp')),
                        'status' => $this->_mapTrackingStatus($code),
                        'statusDetail' => $code,
                    ]);
                }, $history)),
            ]);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates and manifests a PostNL shipment for each package with the Shipment v4 API, which returns its barcode
     * and label in one request.
     *
     * Options other than the label format are merged into each shipment request, such as `services`,
     * `internationalShipmentData.customs`, `returnOptions` or `handoverDate`, and replace Shippy's own values. The
     * chosen point for the pickup point service is the `pickupPoint` option.
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('apiKey', 'customerNumber', 'customerCode');

        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);
        $serviceCode = (string)$rate->getServiceCode();

        if (in_array($serviceCode, ['brief', 'betaalservice'], true)) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, "PostNL doesn’t create labels for the `{$serviceCode}` service."),
            ]);
        }

        if ($this->isPickupPointService($serviceCode) && !$pickupPoint) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'PostNL’s pickup point service needs the pickup point the customer chose, as the `pickupPoint` label option.'),
            ]);
        }

        $data = [];
        $labels = [];

        foreach ($shipment->getPackagesForCarrier($this) as $package) {
            $payload = array_replace_recursive($this->_getShipmentPayload($shipment, $package, $serviceCode, $pickupPoint), $options);

            // Verzekerservice within the Benelux insures the package's value
            if ($serviceCode === 'verzekerservice' && !isset($payload['internationalShipmentData']) && empty($payload['services']['insuredValue'])) {
                $data = $this->mergeResponseErrors($data, $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'PostNL’s Verzekerservice needs the value to insure in euros, from the package price or the `services.insuredValue` label option.'));

                continue;
            }

            $request = new Request([
                'method' => 'POST',
                'endpoint' => 'shipment/delivery/v4/labelconfirm',
                'payload' => [
                    'json' => $payload,
                ],
            ]);

            $shipmentData = $this->fetchLabels($request, function(Response $response) {
                return $this->_parseResponse($response);
            });

            $data['shipments'][] = Arr::except($shipmentData, ['__errors', '__failures']);

            if (isset($shipmentData['__errors'])) {
                $data = $this->mergeResponseErrors($data, $shipmentData);

                continue;
            }

            $created = false;

            foreach ((array)Arr::get($shipmentData, 'items', []) as $item) {
                $barcode = (string)Arr::get($item, 'barcode', '');
                $label = $this->_getShippingLabel((array)Arr::get($item, 'labels', []));

                if ($barcode === '' || $label === null) {
                    continue;
                }

                $created = true;

                $labels[] = new Label([
                    'carrier' => $this,
                    'response' => $item,
                    'rate' => $rate,
                    'trackingNumber' => $barcode,
                    'labelId' => $barcode,
                    'labelData' => (string)$label['label'],
                    'labelMime' => $this->getLabelMime((string)($label['outputType'] ?? 'pdf')),
                ]);
            }

            if (!$created) {
                $data = $this->mergeResponseErrors($data, [
                    '__errors' => [static::getName() . ' didn’t return a barcode and label for the shipment.'],
                ]);
            }
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Looks up PostNL points and parcel lockers near an address with the Locations v4 API. PostNL searches from the
     * postcode, with the street, house number and city where they're given.
     *
     * Options are `limit` (PostNL returns at most 10), `type` (`retail` or `parcel_locker`, both by default),
     * `pickupDate`, the date the parcel arrives at the point (tomorrow by default), and `latitude` and `longitude` to
     * search from in place of the address.
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        $this->validate('apiKey', 'customerNumber', 'customerCode');

        $countryCode = strtoupper($address->getCountryCode());
        $types = !empty($options['type']) ? [strtolower((string)$options['type'])] : [self::LOCATION_TYPE_RETAIL, self::LOCATION_TYPE_PARCEL_LOCKER];

        $body = [
            'numberOfLocations' => max(1, min(10, (int)($options['limit'] ?? 10))),
            'locationTypes' => $types,
            'pickupDate' => $this->_getPickupDate($options['pickupDate'] ?? null),
            'customerCode' => (string)$this->customerCode,
            'customerNumber' => (string)$this->customerNumber,
        ];

        if (isset($options['latitude'], $options['longitude'])) {
            $endpoint = 'shipment/delivery/v4/locations/near-coordinates';
            $body['coordinates'] = [
                'latitude' => (float)$options['latitude'],
                'longitude' => (float)$options['longitude'],
            ];
            $body['receiverCountryIso'] = $countryCode;
        } else {
            [$street, $houseNumber, $addition] = $this->_splitStreet($address->getStreet1());

            $endpoint = 'shipment/delivery/v4/locations/near-address';
            $body['receiverAddress'] = array_filter([
                'countryIso' => $countryCode,
                'postalCode' => str_replace(' ', '', $address->getPostalCode()),
                'street' => $street,
                'houseNumber' => $houseNumber,
                'houseNumberAddition' => $addition,
                'city' => $address->getCity(),
            ], fn($value) => $value !== null && $value !== '');
        }

        $request = new Request([
            'method' => 'POST',
            'endpoint' => $endpoint,
            'payload' => [
                'json' => $body,
            ],
        ]);

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            return $this->_parseResponse($response);
        });

        $pickupPoints = [];

        foreach ((array)Arr::get($data, 'locations', []) as $location) {
            $street = trim(implode(' ', array_filter([
                Arr::get($location, 'address.street'),
                Arr::get($location, 'address.houseNumber'),
                Arr::get($location, 'address.houseNumberAddition'),
            ])));

            $distance = Arr::get($location, 'distance');

            $pickupPoints[] = new PickupPoint([
                'carrier' => $this,
                'response' => $location,
                'id' => (string)Arr::get($location, 'pickupLocationId', ''),
                'name' => Arr::get($location, 'name'),
                'type' => match (Arr::get($location, 'locationType')) {
                    self::LOCATION_TYPE_PARCEL_LOCKER => PickupPoint::TYPE_LOCKER,
                    self::LOCATION_TYPE_RETAIL => PickupPoint::TYPE_SHOP,
                    default => null,
                },
                'address' => [
                    'street1' => $street,
                    'city' => (string)Arr::get($location, 'address.city', ''),
                    'postalCode' => (string)Arr::get($location, 'address.postalCode', ''),
                    'countryCode' => (string)Arr::get($location, 'address.countryIso', ''),
                ],
                'latitude' => Arr::get($location, 'coordinates.latitude'),
                'longitude' => Arr::get($location, 'coordinates.longitude'),
                // PostNL gives the distance in kilometres
                'distance' => is_numeric($distance) ? (float)$distance * 1000 : null,
                'openingHours' => $this->_getOpeningHours((array)Arr::get($location, 'openingTimes', [])),
            ]);
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => $pickupPoints,
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        if ($this->isProduction()) {
            $url = 'https://api.postnl.nl/';
        } else {
            $url = 'https://api-sandbox.postnl.nl/';
        }

        return $this->createHttpClient([
            'base_uri' => $url,
            'headers' => [
                'apikey' => (string)$this->apiKey,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        $labelSettings = [
            'outputType' => $format,
        ];

        // PostNL prints at 200 dpi unless asked for 300 or 600
        $resolution = (string)($labelOptions['resolution'] ?? '');

        if (in_array($resolution, ['200', '300', '600'], true)) {
            $labelSettings['resolution'] = $resolution;
        }

        return [
            'labelSettings' => $labelSettings,
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['labelSettings.outputType'];
    }


    // Private Methods
    // =========================================================================

    private function _hasAccount(): bool
    {
        return (string)$this->apiKey !== '' && (string)$this->customerNumber !== '' && (string)$this->customerCode !== '';
    }

    /**
     * The Shipment v4 request for one package. PostNL picks the product from the shipment type and services.
     */
    private function _getShipmentPayload(Shipment $shipment, Package $package, string $serviceCode, ?PickupPoint $pickupPoint): array
    {
        $from = $shipment->getFrom();
        $to = $shipment->getTo();
        $international = !in_array(strtoupper($to->getCountryCode()), ['NL', 'BE'], true);

        $payload = [
            'sender' => [
                'customerNumber' => (string)$this->customerNumber,
                'customerCode' => (string)$this->customerCode,
                'address' => $this->_getAddress($from),
                'contact' => $this->_getContact($from),
            ],
            'receiver' => [
                'address' => $this->_getAddress($to),
                'contact' => $this->_getContact($to),
            ],
            'shipmentType' => 'parcel',
            'items' => [
                [
                    'dimensions' => array_filter([
                        'weight' => (int)round((float)$package->getWeight(0)),
                        'length' => (int)round((float)$package->getLength(0)),
                        'width' => (int)round((float)$package->getWidth(0)),
                        'height' => (int)round((float)$package->getHeight(0)),
                    ]),
                ],
            ],
        ];

        if ($package->getReference() !== '') {
            $payload['items'][0]['customerReferences'] = [
                'shipmentReference' => $package->getReference(),
            ];
        }

        if (!$payload['sender']['contact']) {
            unset($payload['sender']['contact']);
        }

        if (!$payload['receiver']['contact']) {
            unset($payload['receiver']['contact']);
        }

        $bundle = null;

        switch ($serviceCode) {
            case 'brievenbuspakje':
                $payload['shipmentType'] = 'letterbox';
                $bundle = 'track_trace';

                break;
            case 'pakket-no-track-and-trace':
                if ($international) {
                    $payload['shipmentType'] = 'packet';
                    $bundle = 'untracked';
                }

                break;
            case 'aangetekend':
                if ($international) {
                    $bundle = 'insured';
                } else {
                    $payload['services']['registered'] = true;
                }

                break;
            case 'verzekerservice':
                if ($international) {
                    $bundle = 'insured_plus';
                } else {
                    // PostNL insures up to €5,000
                    $value = min(5000, round($this->getPackageValue($shipment, $package, 'EUR'), 2));

                    if ($value > 0) {
                        $payload['services']['insuredValue'] = $value;
                    }
                }

                break;
            default:
                $bundle = 'track_trace';
        }

        if ($pickupPoint && $serviceCode !== 'brievenbuspakje') {
            $payload['deliveryLocation'] = [
                'pickupLocationId' => $pickupPoint->getId(),
            ];
        }

        if ($international) {
            $payload['internationalShipmentData']['bundle'] = $bundle;

            if (isset($payload['deliveryLocation'])) {
                $payload['internationalShipmentData']['pudo'] = true;
            }

            if ($payload['shipmentType'] === 'parcel') {
                $payload['receiver']['type'] = $to->getCompanyName() !== '' ? 'business' : 'consumer';
            }
        }

        return $payload;
    }

    private function _getContact(Address $address): array
    {
        $phone = preg_replace('/[^0-9+]/', '', $address->getPhone());

        return array_filter([
            // PostNL takes up to 35 characters for each name
            'firstName' => trim(mb_substr($address->getFirstName(), 0, 35)),
            'lastName' => trim(mb_substr($address->getLastName(), 0, 35)),
            'email' => $address->getEmail(),
            // PostNL wants at least seven digits, and ignores a number it can't use for notifications
            'mobileNumber' => strlen((string)$phone) >= 7 ? $phone : '',
        ], fn($value) => $value !== '');
    }

    private function _getAddress(Address $address): array
    {
        [$street, $houseNumber, $addition] = $this->_splitStreet($address->getStreet1());

        // A second address line is usually the house number addition
        if ($addition === null && $houseNumber !== null && $address->getStreet2() !== '' && mb_strlen($address->getStreet2()) <= 10) {
            $addition = $address->getStreet2();
        }

        return array_filter([
            'companyName' => trim(mb_substr($address->getCompanyName(), 0, 35)),
            'street' => $street,
            'houseNumber' => $houseNumber,
            'houseNumberAddition' => $addition,
            'postalCode' => str_replace(' ', '', $address->getPostalCode()),
            'city' => $address->getCity(),
            'countryIso' => strtoupper($address->getCountryCode()),
        ], fn($value) => $value !== null && $value !== '');
    }

    /**
     * PostNL wants the house number and its addition apart from the street. They're taken from the end of the line,
     * as in "Waldorpstraat 3 bis" or "Plein 1813 10A", or the start, as in "10 Downing Street". Anything else is sent
     * as the street.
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
     * The shipping label from a Shipment v4 item. Label-in-the-box shipments also return a return label.
     */
    private function _getShippingLabel(array $labels): ?array
    {
        $found = null;

        foreach ($labels as $label) {
            if (!is_array($label) || (string)($label['label'] ?? '') === '') {
                continue;
            }

            if (strcasecmp((string)($label['labelType'] ?? 'Label'), 'Label') === 0) {
                return $label;
            }

            $found ??= $label;
        }

        return $found;
    }

    private function _getPickupDate(mixed $date): string
    {
        if ($date instanceof DateTime) {
            return $date->format('Y-m-d');
        }

        if (is_string($date) && $date !== '') {
            return $date;
        }

        // PostNL suggests tomorrow when the delivery date isn't known
        return (new DateTime('tomorrow'))->format('Y-m-d');
    }

    private function _getOpeningHours(array $openingTimes): array
    {
        $days = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];
        $openingHours = [];

        foreach ($openingTimes as $openingTime) {
            $day = $days[strtolower((string)Arr::get($openingTime, 'day', ''))] ?? null;

            if ($day === null) {
                continue;
            }

            foreach ((array)Arr::get($openingTime, 'times', []) as $range) {
                $open = substr((string)Arr::get($range, 'from', ''), 0, 5);
                $close = substr((string)Arr::get($range, 'until', ''), 0, 5);

                if ($open !== '' && $close !== '') {
                    $openingHours[] = ['day' => $day, 'open' => $open, 'close' => $close];
                }
            }
        }

        return $openingHours;
    }

    /**
     * The shipment for a barcode from a ShippingStatus response. A multi-collo shipment lists each of its parcels.
     */
    private function _getTrackedShipment(array $data, string $barcode): ?array
    {
        $shipments = Arr::get($data, 'CompleteStatus.Shipment') ?? Arr::get($data, 'CurrentStatus.Shipment');

        if (!is_array($shipments) || !$shipments) {
            return null;
        }

        if (!$this->_isList($shipments)) {
            return $shipments;
        }

        foreach ($shipments as $shipmentData) {
            if (is_array($shipmentData) && strcasecmp($this->_getValue($shipmentData, 'Barcode'), $barcode) === 0) {
                return $shipmentData;
            }
        }

        return is_array($shipments[0]) ? $shipments[0] : null;
    }

    /**
     * A value from a ShippingStatus response, which gives empty values as `{}`.
     */
    private function _getValue(array $data, string $key): string
    {
        $value = Arr::get($data, $key);

        return is_scalar($value) ? (string)$value : '';
    }

    /**
     * A list from a ShippingStatus response, which gives a list of one as the item itself.
     */
    private function _getList(array $data, string $key): array
    {
        $value = Arr::get($data, $key);

        if (!is_array($value) || !$value) {
            return [];
        }

        return $this->_isList($value) ? array_filter($value, 'is_array') : [$value];
    }

    private function _isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    private function _parseDate(string $value): ?DateTime
    {
        if ($value === '') {
            return null;
        }

        // ShippingStatus timestamps are `dd-mm-yyyy hh:mm:ss`, sometimes with milliseconds
        $value = preg_replace('/\.\d+$/', '', $value);
        $date = DateTime::createFromFormat('d-m-Y H:i:s', $value) ?: DateTime::createFromFormat('!Y-m-d', $value);

        if ($date) {
            return $date;
        }

        try {
            return new DateTime($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Maps a PostNL status code to a Shippy status, following PostNL's published T&T status codes.
     */
    private function _mapTrackingStatus(string $code): string
    {
        return match ($code) {
            '1', '13', '14' => Tracking::STATUS_PRE_TRANSIT,
            '2', '3', '5', '6', '9', '20', '21' => Tracking::STATUS_IN_TRANSIT,
            '7' => Tracking::STATUS_OUT_FOR_DELIVERY,
            '11', '22', '23' => Tracking::STATUS_DELIVERED,
            '12' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            '4', '8', '19' => Tracking::STATUS_FAILURE,
            '15', '16', '17', '18' => Tracking::STATUS_ERROR,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    /**
     * Decodes a JSON response and adds PostNL's errors, which come in a few shapes: problem details naming each
     * rejected field, gateway messages, and ShippingStatus faults.
     */
    private function _parseResponse(Response $response): array
    {
        $content = trim($response->getContent());

        if ($content === '') {
            return [];
        }

        $data = $response->json();

        if (!$response->getErrorMessage()) {
            return $data;
        }

        $title = (string)(Arr::get($data, 'title') ?? '');
        $errors = [];

        foreach ((array)Arr::get($data, 'errors', []) as $field => $messages) {
            $errors[] = trim("{$title}: {$field}: " . implode(', ', (array)$messages), ': ');
        }

        if (!$errors) {
            $message = Arr::get($data, 'detail') ?? Arr::get($data, 'message') ?? Arr::get($data, 'fault.faultstring');

            if (is_string($message) && $message !== '') {
                $errors[] = $title !== '' && $title !== $message ? "{$title}: {$message}" : $message;
            } elseif ($title !== '') {
                $errors[] = $title;
            }
        }

        if ($errors) {
            $data['__errors'] = $errors;
        }

        return $data;
    }
}
