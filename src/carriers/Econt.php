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
use DateTimeZone;
use Throwable;

use Illuminate\Support\Arr;
use Psr\Http\Message\ResponseInterface;

/**
 * Econt Express, Bulgaria's largest courier, through its e-Econt services. Econt quotes its own prices, and delivers
 * to the customer's address, to an Econt office or to an Econtomat parcel machine.
 */
class Econt extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * The largest parcel an Econtomat takes, in centimetres. Econt allows one parcel per Econtomat shipment.
     */
    public const MACHINE_MAX_DIMENSIONS = [61, 44, 37];

    /**
     * Econt gives times as moments in Bulgarian time.
     */
    public const TIMEZONE = 'Europe/Sofia';


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Econt';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'cm';
    }

    /**
     * Econt has no service codes of its own. It prices a shipment by where it's delivered, so Shippy's services are
     * the delivery types.
     */
    public static function getServiceCodes(): array
    {
        return [
            'door' => 'Econt to Address',
            'office' => 'Econt to Office',
            'aps' => 'Econt to Econtomat',
        ];
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['office', 'aps'];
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
        return "https://www.econt.com/services/track-shipment/{$trackingNumber}";
    }


    // Properties
    // =========================================================================

    protected ?string $username = null;
    protected ?string $password = null;
    protected ?string $senderOfficeCode = null;


    // Public Methods
    // =========================================================================

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(?string $username): Econt
    {
        $this->username = $username;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): Econt
    {
        $this->password = $password;

        return $this;
    }

    /**
     * The Econt office you hand parcels in at. Without one, shipments are sent from the shipment's `from` address,
     * where a courier collects them.
     */
    public function getSenderOfficeCode(): ?string
    {
        return $this->senderOfficeCode;
    }

    public function setSenderOfficeCode(?string $senderOfficeCode): Econt
    {
        $this->senderOfficeCode = $senderOfficeCode;

        return $this;
    }

    public function getHttpClient(): HttpClient
    {
        if ($this->isProduction()) {
            $url = 'https://ee.econt.com/services/';
        } else {
            $url = 'https://demo.econt.com/ee/services/';
        }

        return $this->createHttpClient([
            'base_uri' => $url,
            'auth' => [$this->username, $this->password],
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ]);
    }

    /**
     * Econt calculates each service's price for the shipment. Office and Econtomat prices are calculated for the
     * office and Econtomat nearest the `to` address, because Econt prices those deliveries by the point they go to.
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('username', 'password');

        $packages = $shipment->getPackagesForCarrier($this);
        $serviceCodes = $this->_getRequestedServiceCodes();
        $pointCodes = [];

        // Only one parcel up to the Econtomat size goes to an Econtomat, so it isn't quoted for others
        if (!$this->_fitsMachine($packages)) {
            $serviceCodes = array_values(array_diff($serviceCodes, ['aps']));
        }

        if (array_intersect($serviceCodes, static::getPickupPointServiceCodes())) {
            $pointCodes = $this->_getNearestPointCodes($shipment->getTo());
        }

        $labels = [];

        foreach ($serviceCodes as $serviceCode) {
            $receiver = $this->_getReceiver($shipment->getTo(), $serviceCode, $pointCodes[$serviceCode] ?? null);

            // There's no office or Econtomat to price the delivery to
            if ($receiver !== null) {
                $labels[$serviceCode] = array_merge($this->_getSender($shipment->getFrom(), false), $receiver, $this->_getParcels($packages));
            }
        }

        if (!$labels) {
            return new RateResponse([
                'response' => [],
                'rates' => [],
            ]);
        }

        // Every service is calculated in one request, which returns a result for each in order
        $request = new Request([
            'endpoint' => 'Shipments/LabelService.createLabels.json',
            'payload' => [
                'json' => [
                    'labels' => array_values($labels),
                    'mode' => 'calculate',
                ],
            ],
        ]);

        $data = $this->fetchRates($request, function(Response $response) {
            return $this->_parseResponse($response, Failure::OPERATION_RATES);
        });

        $results = array_values((array)Arr::get($data, 'results', []));
        $rates = [];

        foreach (array_keys($labels) as $index => $serviceCode) {
            $result = (array)($results[$index] ?? []);

            if ($error = Arr::get($result, 'error')) {
                $data = $this->mergeResponseErrors($data, ['__errors' => $this->_getErrorMessages((array)$error)], $serviceCode);

                continue;
            }

            $price = Arr::get($result, 'label.totalPrice');

            if (!is_numeric($price)) {
                continue;
            }

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $result,
                'serviceName' => self::getServiceCodes()[$serviceCode],
                'serviceCode' => $serviceCode,
                'rate' => (string)$price,
                'currency' => $this->_getCurrency(Arr::get($result, 'label.currency')),
                'deliveryDate' => $this->_parseTime(Arr::get($result, 'label.expectedDeliveryDate')),
            ]);
        }

        return new RateResponse([
            'response' => $data,
            'rates' => $rates,
        ]);
    }

    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('username', 'password');

        $trackingNumbers = array_values(array_unique(array_filter(array_map(fn($number) => str_replace(' ', '', (string)$number), $trackingNumbers))));

        $request = new Request([
            'endpoint' => 'Shipments/ShipmentService.getShipmentStatuses.json',
            'payload' => [
                'json' => [
                    'shipmentNumbers' => $trackingNumbers,
                ],
            ],
        ]);

        $data = $this->fetchTracking($request, function(Response $response) {
            return $this->_parseResponse($response, Failure::OPERATION_TRACKING);
        });

        $results = (array)Arr::get($data, 'shipmentStatuses', []);
        $tracking = [];

        foreach ($trackingNumbers as $index => $trackingNumber) {
            $result = $this->_findTrackingResult($results, $trackingNumber, $index);

            if ($result === null) {
                if (!isset($data['__errors'])) {
                    $tracking[] = new Tracking([
                        'carrier' => $this,
                        'trackingNumber' => $trackingNumber,
                        'status' => Tracking::STATUS_NOT_FOUND,
                    ]);
                }

                continue;
            }

            $tracking[] = $this->_getTracking($trackingNumber, $result);
        }

        return new TrackingResponse([
            'response' => $data,
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates one Econt shipment holding every package, with one tracking number and one PDF label.
     *
     * The office and Econtomat services need the point the customer chose, as the `pickupPoint` option. Other options
     * are merged into Econt's label, such as `services` for cash on delivery, `shipmentDescription` or
     * `paymentReceiverMethod`. `requestCourierTimeFrom` and `requestCourierTimeTo` ask Econt to collect the shipment.
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('username', 'password');

        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);
        $serviceCode = (string)$rate->getServiceCode();

        if ($this->isPickupPointService($serviceCode) && !$pickupPoint) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'Econt’s office and Econtomat services need the point the customer chose, as the `pickupPoint` label option.'),
            ]);
        }

        $packages = $shipment->getPackagesForCarrier($this);

        $payload = array_filter([
            'requestCourierTimeFrom' => Arr::pull($options, 'requestCourierTimeFrom'),
            'requestCourierTimeTo' => Arr::pull($options, 'requestCourierTimeTo'),
        ]);

        $label = array_merge(
            $this->_getSender($shipment->getFrom(), true),
            $this->_getReceiver($shipment->getTo(), $serviceCode, $pickupPoint?->getId(), true) ?? [],
            $this->_getParcels($packages),
            [
                // Econt requires a description of the contents
                'shipmentDescription' => $this->_getDescription($packages),
                // A shipment due on a weekend or public holiday is delivered on the next working day
                'holidayDeliveryDay' => 'workday',
            ]
        );

        $payload['label'] = array_replace_recursive($label, $options);
        $payload['mode'] = 'create';

        $request = new Request([
            'endpoint' => 'Shipments/LabelService.createLabel.json',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            return $this->_parseResponse($response, Failure::OPERATION_LABELS);
        });

        $trackingNumber = (string)Arr::get($data, 'label.shipmentNumber', '');
        $pdfUrl = (string)Arr::get($data, 'label.pdfURL', '');
        $labels = [];

        if ($trackingNumber === '') {
            if (!isset($data['__errors'])) {
                $data = $this->mergeResponseErrors($data, ['__errors' => [static::getName() . ' didn’t return a shipment number.']]);
            }
        } elseif ($pdfUrl === '') {
            $data = $this->mergeResponseErrors($data, ['__errors' => [static::getName() . " created shipment {$trackingNumber} without a label."]], $trackingNumber);
        } else {
            // The label's URL carries its own key, so it's fetched without the account's login
            $labelFile = $this->fetchLabels(new Request([
                'httpClient' => $this->createHttpClient(),
                'method' => 'GET',
                'endpoint' => $this->_getSecureUrl($pdfUrl),
            ]), function(Response $response) {
                return $this->_parseLabelFile($response);
            });

            // The shipment exists even when its label can't be downloaded, so its number is kept with the failure
            if (!isset($labelFile['content'])) {
                $data = $this->mergeResponseErrors($data, $labelFile, $trackingNumber);
            } else {
                $labels[] = new Label([
                    'carrier' => $this,
                    'response' => $data,
                    'rate' => $rate,
                    'trackingNumber' => $trackingNumber,
                    'labelId' => $trackingNumber,
                    'labelData' => base64_encode($labelFile['content']),
                    'labelMime' => $this->getLabelMime($labelFile['contentType'] ?: 'pdf'),
                ]);
            }
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Looks up Econt offices and Econtomats in the address's town, nearest first. Shippy places the address with
     * Econt to find its town, from the street where there is one and the town centre otherwise. When Econt can't
     * place it, the offices Econt finds nearest the address are returned instead, which never include Econtomats.
     *
     * Options are `limit` (10 by default), `type` (`office` or `aps` for one kind of point), `cityId` (Econt's ID for
     * the town, to list its points without placing the address) and `language` (`en` for the English names Econt
     * gives, in place of Bulgarian).
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        $this->validate('username', 'password');

        $cityId = isset($options['cityId']) ? (int)$options['cityId'] : null;
        $location = null;

        if (!$cityId) {
            [$cityId, $location] = $this->_placeAddress($address);
        }

        if ($cityId) {
            $request = new Request([
                'endpoint' => 'Nomenclatures/NomenclaturesService.getOffices.json',
                'payload' => [
                    'json' => [
                        'countryCode' => strtoupper($address->getCountryCode() ?: 'BG'),
                        'cityID' => $cityId,
                    ],
                ],
            ]);
        } else {
            $request = new Request([
                'endpoint' => 'Nomenclatures/AddressService.getNearestOffices.json',
                'payload' => [
                    'json' => [
                        'address' => $this->_getAddress($address),
                        'shipmentType' => 'pack',
                    ],
                ],
            ]);
        }

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            return $this->_parseResponse($response, Failure::OPERATION_PICKUP_POINTS);
        });

        $english = strtolower((string)($options['language'] ?? '')) === 'en';
        $type = strtolower((string)($options['type'] ?? ''));
        $pickupPoints = [];

        foreach ((array)Arr::get($data, 'offices', []) as $office) {
            // Points that don't take parcels, such as pallet depots, aren't pickup points
            $shipmentTypes = (array)(Arr::get($office, 'shipmentTypes') ?? []);

            if ($shipmentTypes && !in_array('courier', $shipmentTypes, true)) {
                continue;
            }

            $isMachine = (bool)Arr::get($office, 'isAPS');

            if (($type === 'office' && $isMachine) || ($type === 'aps' && !$isMachine)) {
                continue;
            }

            $pickupPoints[] = $this->_getPickupPoint($office, $isMachine, $english, $location);
        }

        // Points Econt found nearest the address are already in order
        if ($location) {
            usort($pickupPoints, fn(PickupPoint $a, PickupPoint $b) => ($a->getDistance() ?? PHP_INT_MAX) <=> ($b->getDistance() ?? PHP_INT_MAX));
        }

        $limit = (int)($options['limit'] ?? 10);

        if ($limit > 0) {
            $pickupPoints = array_slice($pickupPoints, 0, $limit);
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => $pickupPoints,
        ]);
    }


    // Private Methods
    // =========================================================================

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
     * The codes of the office and Econtomat nearest an address, keyed by service code, for pricing.
     */
    private function _getNearestPointCodes(Address $address): array
    {
        try {
            $response = $this->getPickupPoints($address, ['limit' => 0]);
        } catch (Throwable $exception) {
            Shippy::error('{name}: {message}', [
                'name' => static::getName(),
                'message' => $exception->getMessage(),
            ]);

            return [];
        }

        $codes = [];

        foreach ($response->getPickupPoints() as $pickupPoint) {
            $serviceCode = $pickupPoint->getType() === PickupPoint::TYPE_LOCKER ? 'aps' : 'office';
            $codes[$serviceCode] ??= $pickupPoint->getId();
        }

        if (!$codes) {
            Shippy::debug('{name} Rates: no office or Econtomat found near the address, so only address delivery is quoted.', [
                'name' => static::getName(),
            ]);
        }

        return $codes;
    }

    /**
     * Econt's town ID and the coordinates for an address, or nulls when Econt can't place it. When there's no street,
     * or Econt doesn't know it, the town centre is tried, which Econt places for most towns.
     */
    private function _placeAddress(Address $address): array
    {
        $payload = $this->_getAddress($address);
        $attempts = [];

        if (isset($payload['fullAddress'])) {
            $attempts[] = $payload;
        }

        $attempts[] = Arr::except($payload, ['fullAddress']) + ['quarter' => 'център'];

        foreach ($attempts as $attempt) {
            $response = $this->request(new Request([
                'endpoint' => 'Nomenclatures/AddressService.validateAddress.json',
                'payload' => [
                    'json' => [
                        'address' => $attempt,
                    ],
                ],
            ]));

            if (!$response || $response->getErrorMessage()) {
                continue;
            }

            $data = $response->json();
            $cityId = Arr::get($data, 'address.city.id');
            $latitude = Arr::get($data, 'address.location.latitude');
            $longitude = Arr::get($data, 'address.location.longitude');

            if (is_numeric($cityId)) {
                return [
                    (int)$cityId,
                    is_numeric($latitude) && is_numeric($longitude) ? [(float)$latitude, (float)$longitude] : null,
                ];
            }
        }

        return [null, null];
    }

    private function _getPickupPoint(array $office, bool $isMachine, bool $english, ?array $location): PickupPoint
    {
        $name = $english ? (Arr::get($office, 'nameEn') ?: Arr::get($office, 'name')) : (Arr::get($office, 'name') ?: Arr::get($office, 'nameEn'));
        $city = $english ? (Arr::get($office, 'address.city.nameEn') ?: Arr::get($office, 'address.city.name')) : (Arr::get($office, 'address.city.name') ?: Arr::get($office, 'address.city.nameEn'));
        $street = trim(Arr::get($office, 'address.street', '') . ' ' . Arr::get($office, 'address.num', ''));

        // The full address starts with the town, which the point's address already has
        if ($street === '') {
            $street = trim((string)(Arr::get($office, 'address.fullAddress') ?? ''));
            $town = trim((string)(Arr::get($office, 'address.city.name') ?? ''));

            if ($town !== '' && str_starts_with($street, $town)) {
                $street = trim(substr($street, strlen($town)));
            }
        }

        $latitude = Arr::get($office, 'address.location.latitude');
        $longitude = Arr::get($office, 'address.location.longitude');
        $distance = null;

        if ($location && is_numeric($latitude) && is_numeric($longitude)) {
            $distance = $this->_getDistance($location[0], $location[1], (float)$latitude, (float)$longitude);
        }

        return new PickupPoint([
            'carrier' => $this,
            'response' => $office,
            'id' => (string)Arr::get($office, 'code', ''),
            'name' => $name,
            'type' => $isMachine ? PickupPoint::TYPE_LOCKER : PickupPoint::TYPE_POST_OFFICE,
            'address' => [
                'street1' => $street,
                'city' => (string)$city,
                'postalCode' => (string)(Arr::get($office, 'address.city.postCode') ?? ''),
                'countryCode' => (string)(Arr::get($office, 'address.city.country.code2') ?? ''),
            ],
            'latitude' => $latitude,
            'longitude' => $longitude,
            'distance' => $distance,
            'openingHours' => $this->_getOpeningHours($office, $isMachine),
        ]);
    }

    /**
     * Econt gives an office's weekday hours and its half-day (Saturday) hours. Econtomats are open every day.
     */
    private function _getOpeningHours(array $office, bool $isMachine): array
    {
        $openingHours = [];
        $normal = [$this->_formatTime(Arr::get($office, 'normalBusinessHoursFrom')), $this->_formatTime(Arr::get($office, 'normalBusinessHoursTo'))];
        $halfDay = [$this->_formatTime(Arr::get($office, 'halfDayBusinessHoursFrom')), $this->_formatTime(Arr::get($office, 'halfDayBusinessHoursTo'))];

        foreach (range(1, 7) as $day) {
            [$open, $close] = $isMachine || $day <= 5 ? $normal : ($day === 6 ? $halfDay : [null, null]);

            if ($open !== null && $close !== null && $open !== $close) {
                $openingHours[] = ['day' => $day, 'open' => $open, 'close' => $close];
            }
        }

        return $openingHours;
    }

    private function _getDistance(float $fromLatitude, float $fromLongitude, float $toLatitude, float $toLongitude): int
    {
        $latitudeDelta = deg2rad($toLatitude - $fromLatitude);
        $longitudeDelta = deg2rad($toLongitude - $fromLongitude);

        $a = sin($latitudeDelta / 2) ** 2 + cos(deg2rad($fromLatitude)) * cos(deg2rad($toLatitude)) * sin($longitudeDelta / 2) ** 2;

        return (int)round(6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a)));
    }

    private function _getSender(Address $from, bool $withContact): array
    {
        $sender = $withContact ? $this->_getContacts($from, 'sender') : [];

        if ($this->senderOfficeCode) {
            $sender['senderOfficeCode'] = $this->senderOfficeCode;
        } else {
            $sender['senderAddress'] = $this->_getAddress($from);
        }

        return $sender;
    }

    /**
     * The receiver's part of the label, or `null` for a pickup point service without a point.
     */
    private function _getReceiver(Address $to, string $serviceCode, ?string $pointCode, bool $withContact = false): ?array
    {
        $receiver = $withContact ? $this->_getContacts($to, 'receiver') : [];

        if ($this->isPickupPointService($serviceCode)) {
            if ($pointCode === null || $pointCode === '') {
                return null;
            }

            $receiver['receiverOfficeCode'] = $pointCode;
        } else {
            $receiver['receiverAddress'] = $this->_getAddress($to);
        }

        return $receiver;
    }

    /**
     * A business is the client, with the person at the address as its agent.
     */
    private function _getContacts(Address $address, string $prefix): array
    {
        $person = array_filter([
            'name' => trim($address->getFullName()),
            'phones' => array_values(array_filter([$address->getPhone()])),
            'email' => $address->getEmail(),
        ]);

        $companyName = trim($address->getCompanyName());

        if ($companyName === '') {
            return ["{$prefix}Client" => $person];
        }

        $contacts = [
            "{$prefix}Client" => array_filter([
                'name' => $companyName,
                'phones' => $person['phones'] ?? [],
                'email' => $person['email'] ?? null,
            ]),
        ];

        if (isset($person['name'])) {
            $contacts["{$prefix}Agent"] = $person;
        }

        return $contacts;
    }

    /**
     * Econt reads the street, number and other details from one line, so both address lines are sent together.
     */
    private function _getAddress(Address $address): array
    {
        $payload = [
            'city' => [
                'country' => [
                    'code2' => strtoupper($address->getCountryCode() ?: 'BG'),
                ],
                'name' => $address->getCity(),
                'postCode' => $address->getPostalCode(),
            ],
        ];

        $fullAddress = implode(', ', array_filter([trim($address->getStreet1()), trim($address->getStreet2())]));

        if ($fullAddress !== '') {
            $payload['fullAddress'] = $fullAddress;
        }

        return $payload;
    }

    /**
     * @param Package[] $packages
     */
    private function _getParcels(array $packages): array
    {
        $weight = 0.0;
        $packs = [];

        foreach ($packages as $package) {
            $weight += (float)$package->getWeight(3);

            $packs[] = array_filter([
                'weight' => (float)$package->getWeight(3),
                'length' => (float)$package->getLength(1),
                'width' => (float)$package->getWidth(1),
                'height' => (float)$package->getHeight(1),
            ]);
        }

        return [
            'shipmentType' => 'pack',
            'packCount' => max(1, count($packs)),
            'weight' => round($weight, 3),
            'packs' => $packs,
        ];
    }

    /**
     * @param Package[] $packages
     */
    private function _fitsMachine(array $packages): bool
    {
        if (count($packages) > 1) {
            return false;
        }

        foreach ($packages as $package) {
            $dimensions = [(float)$package->getLength(1), (float)$package->getWidth(1), (float)$package->getHeight(1)];
            rsort($dimensions);

            foreach (self::MACHINE_MAX_DIMENSIONS as $index => $maximum) {
                if ($dimensions[$index] > $maximum) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param Package[] $packages
     */
    private function _getDescription(array $packages): string
    {
        foreach ($packages as $package) {
            $description = trim($package->getDescription() ?: $package->getContent());

            if ($description !== '') {
                return $description;
            }
        }

        return 'Goods';
    }

    private function _findTrackingResult(array $results, string $trackingNumber, int $index): ?array
    {
        foreach ($results as $result) {
            if ((string)Arr::get($result, 'status.shipmentNumber', '') === $trackingNumber) {
                return $result;
            }
        }

        // Numbers Econt doesn't know have no status, so they're matched by their place in the request
        $result = $results[$index] ?? null;

        if (is_array($result) && (string)Arr::get($result, 'status.shipmentNumber', '') === '') {
            return $result;
        }

        return null;
    }

    private function _getTracking(string $trackingNumber, array $result): Tracking
    {
        if ($error = Arr::get($result, 'error')) {
            $messages = $this->_getErrorMessages((array)$error);
            $message = implode(' ', $messages);

            // "Не е намерена пратка" is Econt's "shipment not found"
            $notFound = !$message || str_contains(mb_strtolower($message), 'не е намерена') || str_contains(strtolower($message), 'not found');

            return new Tracking([
                'carrier' => $this,
                'response' => $result,
                'trackingNumber' => $trackingNumber,
                'status' => $notFound ? Tracking::STATUS_NOT_FOUND : Tracking::STATUS_ERROR,
                'errors' => $notFound ? [] : $messages,
            ]);
        }

        $status = (array)Arr::get($result, 'status', []);
        $toPoint = !in_array(Arr::get($status, 'receiverDeliveryType'), [null, '', 'door'], true);

        $events = (array)(Arr::get($status, 'trackingEvents') ?? []);

        usort($events, function($a, $b) {
            return ($this->_parseTime(Arr::get($b, 'time'))?->getTimestamp() ?? 0) <=> ($this->_parseTime(Arr::get($a, 'time'))?->getTimestamp() ?? 0);
        });

        $statusDetail = Arr::get($status, 'shortDeliveryStatusEn') ?: Arr::get($status, 'shortDeliveryStatus');
        $trackingStatus = $this->_mapSummaryStatus((string)Arr::get($status, 'shortDeliveryStatusEn', ''), $toPoint);

        if ($trackingStatus === null && Arr::get($status, 'deliveryTime')) {
            $trackingStatus = Tracking::STATUS_DELIVERED;
        }

        if ($trackingStatus === null && $events) {
            $trackingStatus = $this->_mapEventStatus((string)Arr::get($events[0], 'destinationType', ''), $toPoint);
        }

        $weight = Arr::get($status, 'weight');

        return new Tracking([
            'carrier' => $this,
            'response' => $result,
            'trackingNumber' => $trackingNumber,
            'status' => $trackingStatus ?? Tracking::STATUS_PRE_TRANSIT,
            'statusDetail' => $statusDetail ?: null,
            'estimatedDelivery' => $this->_parseTime(Arr::get($status, 'expectedDeliveryDate')),
            'weight' => is_numeric($weight) ? (string)$weight : null,
            'weightUnit' => is_numeric($weight) ? 'kg' : null,
            'details' => array_map(function($event) use ($toPoint) {
                $type = (string)Arr::get($event, 'destinationType', '');

                return new TrackingDetail([
                    'description' => Arr::get($event, 'destinationDetailsEn') ?: Arr::get($event, 'destinationDetails'),
                    'date' => $this->_parseTime(Arr::get($event, 'time')),
                    'location' => implode(', ', array_filter([
                        Arr::get($event, 'officeNameEn') ?: Arr::get($event, 'officeName'),
                        Arr::get($event, 'cityNameEn') ?: Arr::get($event, 'cityName'),
                        Arr::get($event, 'countryCode'),
                    ])),
                    'status' => $this->_mapEventStatus($type, $toPoint),
                    'statusDetail' => $type,
                ]);
            }, $events),
        ]);
    }

    /**
     * Maps Econt's short delivery status, in English, to a Shippy status, or `null` for one Shippy doesn't know.
     */
    private function _mapSummaryStatus(string $status, bool $toPoint): ?string
    {
        return match (strtolower(trim($status))) {
            'prepared in eecont', 'awaiting delivery to econt' => Tracking::STATUS_PRE_TRANSIT,
            'accepted in econt', 'in route', 'in pick up courier', 'accepted in office', 'arrival departure from hub', 'in delivery courier\'s office', 'in delivery courier’s office' => Tracking::STATUS_IN_TRANSIT,
            'in courier' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'arrived in office' => $toPoint ? Tracking::STATUS_AVAILABLE_FOR_PICKUP : Tracking::STATUS_IN_TRANSIT,
            'delivered' => Tracking::STATUS_DELIVERED,
            'cancelled after sending', 'cancelled before sending' => Tracking::STATUS_CANCELLED,
            'is returning to sender', 'returned to sender' => Tracking::STATUS_RETURN_TO_SENDER,
            default => null,
        };
    }

    /**
     * Maps an Econt tracking event's `destinationType` to a Shippy status.
     */
    private function _mapEventStatus(string $type, bool $toPoint): string
    {
        return match ($type) {
            'prepared' => Tracking::STATUS_PRE_TRANSIT,
            'courier_direction', 'office', 'in_pickup_courier', 'in_pickup_office', 'arrival_departure_from_hub', 'instruction', 'redirect' => Tracking::STATUS_IN_TRANSIT,
            'courier', 'in_delivery_courier' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'in_delivery_office' => $toPoint ? Tracking::STATUS_AVAILABLE_FOR_PICKUP : Tracking::STATUS_IN_TRANSIT,
            'client' => Tracking::STATUS_DELIVERED,
            'first_try', 'second_try', 'failed_delivery' => Tracking::STATUS_FAILURE,
            'return', 'is_returning_to_sender', 'returned_to_sender' => Tracking::STATUS_RETURN_TO_SENDER,
            'destroy' => Tracking::STATUS_ERROR,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    /**
     * Decodes a JSON response and adds Econt's errors, which nest the field's name before the problem, as in
     * "receiver: Invalid city".
     */
    private function _parseResponse(Response $response, string $operation): array
    {
        $content = trim($response->getContent());

        if ($content === '') {
            return [];
        }

        $data = $response->json();

        if (!$response->getErrorMessage() && !isset($data['innerErrors'])) {
            return $data;
        }

        $errors = $this->_getErrorMessages($data);

        if (!$errors) {
            return $data;
        }

        $data['__errors'] = $errors;

        // Econt answers a wrong username or password ("потребителско име") with the same error type as a bad field
        if (str_contains(mb_strtolower(implode(' ', $errors)), 'потребителско име')) {
            $data['__failures'] = [
                $this->createFailure($operation, [
                    'category' => Failure::CATEGORY_AUTHENTICATION,
                    'message' => implode(' ', $errors),
                    'statusCode' => $response->getStatusCode(),
                ]),
            ];
        }

        return $data;
    }

    private function _getErrorMessages(array $error): array
    {
        $message = trim((string)($error['message'] ?? ''));
        $messages = [];

        foreach ((array)($error['innerErrors'] ?? []) as $innerError) {
            if (is_array($innerError)) {
                $messages = array_merge($messages, $this->_getErrorMessages($innerError));
            }
        }

        if (!$messages) {
            return $message !== '' ? [$message] : [];
        }

        if ($message === '') {
            return $messages;
        }

        return array_map(fn($innerMessage) => "{$message} {$innerMessage}", $messages);
    }

    /**
     * Econt sends times as milliseconds since the epoch.
     */
    private function _parseTime(mixed $value): ?DateTime
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (is_numeric($value)) {
                $date = new DateTime('@' . intdiv((int)$value, 1000));
            } else {
                $date = new DateTime((string)$value);
            }

            return $date->setTimezone(new DateTimeZone(self::TIMEZONE));
        } catch (Throwable) {
            return null;
        }
    }

    private function _formatTime(mixed $value): ?string
    {
        return $this->_parseTime($value)?->format('H:i');
    }

    private function _getCurrency(mixed $currency): string
    {
        $currency = trim((string)$currency);

        return match (mb_strtolower($currency)) {
            '', '€', 'eur' => 'EUR',
            'лв', 'лв.', 'bgn' => 'BGN',
            default => strtoupper($currency),
        };
    }

    /**
     * The label file's content and type. Econt's label host sends the file without its length and then drops the
     * connection without closing it cleanly, which OpenSSL 3 reports as an error after the whole file has arrived. A
     * complete PDF is kept, so only a cut-off file is an error.
     */
    private function _parseLabelFile(Response $response): ?array
    {
        $content = $response->getContent();

        if ($response->getErrorMessage() && $response->getStatusCode() === 200 && str_starts_with($content, '%PDF') && str_ends_with(rtrim($content), '%%EOF')) {
            $response->setErrorMessage(null);
        }

        // The request's own failure is reported for it
        if ($response->getErrorMessage()) {
            return null;
        }

        if ($content === '') {
            return ['__errors' => [static::getName() . ' returned an empty label file.']];
        }

        $httpResponse = $response->getResponse();

        return [
            'content' => $content,
            'contentType' => $httpResponse instanceof ResponseInterface ? $httpResponse->getHeaderLine('Content-Type') : '',
        ];
    }

    /**
     * Econt links its labels over plain HTTP, which its hosts also serve over HTTPS.
     */
    private function _getSecureUrl(string $url): string
    {
        $host = (string)parse_url($url, PHP_URL_HOST);

        if (str_starts_with($url, 'http://') && ($host === 'econt.com' || str_ends_with($host, '.econt.com'))) {
            return 'https://' . substr($url, 7);
        }

        return $url;
    }
}
