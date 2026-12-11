<?php
namespace verbb\shippy\carriers;

use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\exceptions\UnsupportedLabelFormatException;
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
use DateTimeInterface;
use DOMDocument;
use DOMElement;
use Throwable;

use Illuminate\Support\Arr;

/**
 * DPD Netherlands and DPD Belux (Belgium and Luxembourg) through the DPD Shipper Webservice, a SOAP API both business
 * units run on their own hosts with the same schemas. A DelisID and password are exchanged for a token that lasts a
 * day, and DPD allows at most 10 logins a day, so the token is cached and can be stored between requests.
 *
 * DPD has no rates API and charges each business its own contract prices, so rates come from a price table.
 */
class DPDBenelux extends AbstractCarrier
{
    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'DPD Benelux';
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
        return [Label::FORMAT_PDF, Label::FORMAT_ZPL];
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return 'https://www.dpdgroup.com/nl/mydpd/my-parcels/search?lang=en&parcelNumber=' . rawurlencode(str_replace(' ', '', $trackingNumber));
    }

    /**
     * DPD's services, which each business unit books with its own product codes. DPD ParcelLetter and DPD Express
     * 8:30 are only offered by DPD Netherlands.
     */
    public static function getServiceCodes(): array
    {
        return [
            'Business' => 'DPD Business',
            'Business_Saturday' => 'DPD Business Saturday',
            'Home' => 'DPD Home',
            'Home_Saturday' => 'DPD Home Saturday',
            'Shop' => 'DPD Shop',
            'Express_830' => 'DPD Express 8:30',
            'Express_10' => 'DPD Express 10:00',
            'Express_12' => 'DPD Express 12:00',
            'Express_Guarantee' => 'DPD Express Guarantee',
            'ParcelLetter' => 'DPD ParcelLetter',
        ];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['Shop'];
    }


    // Constants
    // =========================================================================

    public const BUSINESS_UNIT_NL = 'nl';
    public const BUSINESS_UNIT_BE = 'be';

    // DPD allows 30 orders in one request, and each order holds a shipment's parcels
    public const MAX_ORDERS = 30;

    private const HOSTS = [
        self::BUSINESS_UNIT_NL => [
            'live' => 'https://wsshipper.dpd.nl/soap/services/',
            'stage' => 'https://wsshippertest.dpd.nl/soap/services/',
        ],
        self::BUSINESS_UNIT_BE => [
            'live' => 'https://wsshipper.dpd.be/soap/services/',
            'stage' => 'https://shipperadmintest.dpd.be/PublicApi/soap/services/',
        ],
    ];

    // Each service's DPD product, by business unit
    private const PRODUCTS = [
        self::BUSINESS_UNIT_NL => [
            'Business' => 'B2B',
            'Business_Saturday' => 'B2B',
            'Home' => 'B2C',
            'Home_Saturday' => 'B2C',
            'Shop' => 'PSD',
            'Express_830' => 'AM0',
            'Express_10' => 'AM1',
            'Express_12' => 'AM2',
            'Express_Guarantee' => 'PM2',
            'ParcelLetter' => 'PL',
        ],
        self::BUSINESS_UNIT_BE => [
            'Business' => 'CL',
            'Business_Saturday' => 'CL',
            'Home' => 'CL',
            'Home_Saturday' => 'CL',
            'Shop' => 'CL',
            'Express_10' => 'E10',
            'Express_12' => 'E12',
            'Express_Guarantee' => 'E18',
        ],
    ];

    private const SOAP_NAMESPACE = 'http://schemas.xmlsoap.org/soap/envelope/';
    private const AUTHENTICATION_NAMESPACE = 'http://dpd.com/common/service/types/Authentication/2.0';
    private const LOGIN_NAMESPACE = 'http://dpd.com/common/service/types/LoginService/2.1';
    private const SHIPMENT_NAMESPACE = 'http://dpd.com/common/service/types/ShipmentService/3.5';
    private const PARCEL_SHOP_FINDER_NAMESPACE = 'http://dpd.com/common/service/types/ParcelShopFinderService/5.0';
    private const PARCEL_LIFE_CYCLE_NAMESPACE = 'http://dpd.com/common/service/types/ParcelLifeCycleService/2.0';

    // Errors for a token DPD no longer accepts, after which DPD asks for one new login
    private const EXPIRED_TOKEN_ERRORS = ['LOGIN_5', 'LOGIN_6'];

    // The order of each request type's fields, which the schema's sequences require
    private const PRINT_OPTIONS_FIELDS = ['printerLanguage', 'paperFormat', 'printer', 'startPosition', 'printerResolution', 'isELabel', 'dropOffType'];
    private const GENERAL_SHIPMENT_DATA_FIELDS = ['mpsId', 'cUser', 'mpsCustomerReferenceNumber1', 'mpsCustomerReferenceNumber2', 'mpsCustomerReferenceNumber3', 'mpsCustomerReferenceNumber4', 'identificationNumber', 'sendingDepot', 'product', 'mpsCompleteDelivery', 'mpsCompleteDeliveryLabel', 'mpsVolume', 'mpsWeight', 'mpsExpectedSendingDate', 'mpsExpectedSendingTime', 'sender', 'senderMaskingAddress', 'recipient'];
    private const ADDRESS_FIELDS = ['name1', 'name2', 'street', 'houseNo', 'street2', 'state', 'country', 'zipCode', 'city', 'gln', 'customerNumber', 'type', 'contact', 'phone', 'fax', 'email', 'comment', 'iaccount', 'eoriNumber', 'vatNumber', 'idDocType', 'idDocNumber', 'webSite', 'referenceNumber', 'destinationCountryRegistration'];
    private const PARCEL_FIELDS = ['parcelLabelNumber', 'customerReferenceNumber1', 'customerReferenceNumber2', 'customerReferenceNumber3', 'customerReferenceNumber4', 'swap', 'volume', 'weight', 'hazardousLimitedQuantities', 'higherInsurance', 'content', 'addService', 'messageNumber', 'function', 'parameter', 'cod', 'international', 'hazardous', 'printInfo1OnParcelLabel', 'info1', 'info2', 'returns', 'customsTransportCost', 'customsTransportCostCurrency', 'goodsExpirationDate', 'goodsMinimumStorageTemperature', 'goodsMaximumStorageTemperature', 'goodsDescription', 'customsReference'];
    private const PRODUCT_AND_SERVICE_DATA_FIELDS = ['orderType', 'saturdayDelivery', 'exWorksDelivery', 'guarantee', 'tyres', 'personalDelivery', 'pickup', 'parcelShopDelivery', 'predict', 'personalDeliveryNotification', 'proactiveNotification', 'delivery', 'invoiceAddress', 'countrySpecificService', 'ageCheck', 'returnAddress'];

    // Weekday names in the languages DPD's messages can be in
    private const WEEKDAYS = [
        'monday' => 1, 'maandag' => 1, 'lundi' => 1, 'montag' => 1,
        'tuesday' => 2, 'dinsdag' => 2, 'mardi' => 2, 'dienstag' => 2,
        'wednesday' => 3, 'woensdag' => 3, 'mercredi' => 3, 'mittwoch' => 3,
        'thursday' => 4, 'donderdag' => 4, 'jeudi' => 4, 'donnerstag' => 4,
        'friday' => 5, 'vrijdag' => 5, 'vendredi' => 5, 'freitag' => 5,
        'saturday' => 6, 'zaterdag' => 6, 'samedi' => 6, 'samstag' => 6,
        'sunday' => 7, 'zondag' => 7, 'dimanche' => 7, 'sonntag' => 7,
    ];


    // Properties
    // =========================================================================

    protected ?string $delisId = null;
    protected ?string $password = null;
    protected string $businessUnit = self::BUSINESS_UNIT_NL;
    protected ?string $language = null;
    protected ?string $depot = null;
    protected string $labelSize = 'A6';
    protected ?string $labelStartPosition = null;
    protected ?string $authToken = null;
    protected ?string $authTokenExpires = null;
    protected mixed $authTokenCallback = null;

    // Tokens for each host and DelisID, kept for the rest of the request
    private static array $authTokenCache = [];

    // Logins DPD refused, so tracking several parcels doesn't log in again for each one
    private array $_failedLogins = [];


    // Public Methods
    // =========================================================================

    public function getDelisId(): ?string
    {
        return $this->delisId;
    }

    public function setDelisId(?string $delisId): DPDBenelux
    {
        $this->delisId = $delisId;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): DPDBenelux
    {
        $this->password = $password;

        return $this;
    }

    public function getBusinessUnit(): string
    {
        return $this->businessUnit;
    }

    /**
     * The DPD business unit the account belongs to, `nl` for DPD Netherlands or `be` for DPD Belux, which also serves
     * Luxembourg. Each has its own hosts, credentials and product codes.
     */
    public function setBusinessUnit(?string $businessUnit): DPDBenelux
    {
        $businessUnit = strtolower(trim((string)$businessUnit));

        $this->businessUnit = in_array($businessUnit, [self::BUSINESS_UNIT_BE, 'lu'], true) ? self::BUSINESS_UNIT_BE : self::BUSINESS_UNIT_NL;

        return $this;
    }

    /**
     * The language of DPD's messages and weekday names. DPD Netherlands documents `nl_NL` and `en_US`, and DPD Belux
     * `en_EN` and `nl_NL`, so it defaults to the business unit's English.
     */
    public function getLanguage(): string
    {
        return $this->language ?: ($this->businessUnit === self::BUSINESS_UNIT_BE ? 'en_EN' : 'en_US');
    }

    public function setLanguage(?string $language): DPDBenelux
    {
        $this->language = $language ?: null;

        return $this;
    }

    public function getDepot(): ?string
    {
        return $this->depot;
    }

    /**
     * The four-digit DPD depot labels are sent from, such as `0522`. DPD's login returns the account's depot, which
     * is used when this isn't set.
     */
    public function setDepot(string|int|null $depot): DPDBenelux
    {
        $this->depot = $depot === null || $depot === '' ? null : str_pad((string)$depot, 4, '0', STR_PAD_LEFT);

        return $this;
    }

    public function getLabelSize(): string
    {
        return $this->labelSize;
    }

    /**
     * `A6` for one label per page, or `A4` for four labels on each A4 page.
     */
    public function setLabelSize(string $labelSize): DPDBenelux
    {
        $this->labelSize = strtoupper(trim($labelSize));

        return $this;
    }

    public function getLabelStartPosition(): ?string
    {
        return $this->labelStartPosition;
    }

    /**
     * Where the first label goes on an A4 page: `UPPER_LEFT`, `UPPER_RIGHT`, `LOWER_LEFT` or `LOWER_RIGHT`.
     */
    public function setLabelStartPosition(?string $labelStartPosition): DPDBenelux
    {
        $this->labelStartPosition = $labelStartPosition ?: null;

        return $this;
    }

    public function getAuthToken(): ?string
    {
        return $this->authToken;
    }

    /**
     * A token from an earlier login, such as one saved from `authTokenCallback`, so a new request doesn't log in again.
     */
    public function setAuthToken(?string $authToken): DPDBenelux
    {
        $this->authToken = $authToken ?: null;

        return $this;
    }

    public function getAuthTokenExpires(): ?string
    {
        return $this->authTokenExpires;
    }

    /**
     * When the saved token expires, as DPD gave it (UTC, such as `2026-12-12T08:37:02.635Z`).
     */
    public function setAuthTokenExpires(DateTimeInterface|string|null $authTokenExpires): DPDBenelux
    {
        $this->authTokenExpires = $authTokenExpires instanceof DateTimeInterface ? $authTokenExpires->format(DateTimeInterface::ATOM) : ($authTokenExpires ?: null);

        return $this;
    }

    public function getAuthTokenCallback(): ?callable
    {
        return $this->authTokenCallback;
    }

    /**
     * Called after each login with the new `authToken`, `authTokenExpires` and `depot`, so they can be saved and set on
     * the carrier for later requests. DPD bans accounts that log in more than 10 times a day.
     */
    public function setAuthTokenCallback(?callable $authTokenCallback): DPDBenelux
    {
        $this->authTokenCallback = $authTokenCallback;

        return $this;
    }

    public function canFetchRates(): bool
    {
        // DPD publishes no prices for business senders, so rates need the merchant's own price table
        return $this->getPriceTable() !== null;
    }

    public function canFetchTrackingStatus(): bool
    {
        return parent::canFetchTrackingStatus() && $this->_hasCredentials();
    }

    public function canCreateLabels(): bool
    {
        return parent::canCreateLabels() && $this->_hasCredentials();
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
     * Tracks each parcel number with the Parcel Life Cycle service, which takes one 14-digit number at a time.
     *
     * @throws InvalidRequestException
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('delisId');

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', (string)$trackingNumber);

            // DPD only allows real parcel numbers to be tracked, so others aren't sent
            if (!preg_match('/^\d{14}$/', $trackingNumber)) {
                $responses[$trackingNumber] = $this->createUnavailableResponseData(Failure::OPERATION_TRACKING, 'DPD parcel numbers have 14 digits, but “' . $trackingNumber . '” doesn’t.');

                continue;
            }

            $data = $this->_send(Failure::OPERATION_TRACKING, 'ParcelLifeCycleService/V2_0', self::PARCEL_LIFE_CYCLE_NAMESPACE, 'getTrackingData', function() use ($trackingNumber) {
                return [
                    'parcelLabelNumber' => $trackingNumber,
                ];
            });

            $responses[$trackingNumber] = $data;
            $result = Arr::get($data, 'getTrackingDataResponse.trackingresult');

            if (!is_array($result)) {
                continue;
            }

            $tracking[] = $this->_getTracking($trackingNumber, $result, $data);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates the shipment as one DPD order with a parcel for each package, so DPD returns one PDF (or ZPL file)
     * with every package's label. The response has one label, whose tracking number is the first parcel's and whose
     * `trackingNumbers` lists every parcel's. Shipments to the United Kingdom are sent as one order for each package,
     * because DPD doesn't allow multi-parcel shipments there.
     *
     * @throws InvalidRequestException
     * @throws UnsupportedLabelFormatException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('delisId');

        // The pickup point is read before the options are resolved, which removes it
        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);

        $serviceCode = (string)$rate->getServiceCode();
        $product = self::PRODUCTS[$this->businessUnit][$serviceCode] ?? null;

        if ($product === null) {
            $message = array_key_exists($serviceCode, static::getServiceCodes())
                ? static::getServiceCodes()[$serviceCode] . ' isn’t offered by DPD Belux.'
                : 'DPD Benelux has no “' . $serviceCode . '” service.';

            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, $message),
            ]);
        }

        $to = $shipment->getTo();
        $notification = $this->_getNotification($to);
        $productAndServiceData = ['orderType' => 'consignment'];

        if (str_ends_with($serviceCode, '_Saturday')) {
            $productAndServiceData['saturdayDelivery'] = true;
        }

        if ($this->isPickupPointService($serviceCode)) {
            if (!$pickupPoint) {
                return new LabelResponse([
                    'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'DPD Shop labels need the customer’s chosen DPD Pickup parcel shop as the `pickupPoint` label option.'),
                ]);
            }

            if (!ctype_digit($pickupPoint->getId())) {
                return new LabelResponse([
                    'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'DPD parcel shop IDs are numbers, but the `pickupPoint` label option is “' . $pickupPoint->getId() . '”.'),
                ]);
            }

            // DPD tells the customer when the parcel arrives at the shop, so it needs their email address or phone
            if (!$notification) {
                return new LabelResponse([
                    'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'DPD Shop labels need the customer’s email address or phone number, which DPD uses to tell them their parcel has arrived.'),
                ]);
            }

            $productAndServiceData['parcelShopDelivery'] = [
                'parcelShopId' => $pickupPoint->getId(),
                'parcelShopNotification' => $notification,
            ];
        } elseif (str_starts_with($serviceCode, 'Home') && $notification) {
            // DPD Home tells the customer when their parcel will be delivered
            $productAndServiceData['predict'] = $notification;
        }

        $packages = array_values($shipment->getPackagesForCarrier($this));
        $parcels = [];

        foreach ($packages as $package) {
            $parcels[] = $this->_getParcel($package);
        }

        // DPD has no multi-parcel shipments to the United Kingdom, so each package there is its own order
        $parcelGroups = $to->getCountryCode() === 'GB' ? array_map(fn($parcel) => [$parcel], $parcels) : [$parcels];

        if (count($parcelGroups) > self::MAX_ORDERS) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'DPD creates labels for at most ' . self::MAX_ORDERS . ' packages to the United Kingdom at a time.'),
            ]);
        }

        // Label options are Shipper Webservice fields. `parcels` applies to every package.
        $printOptions = Arr::pull($options, 'printOptions', []) ?? [];
        $generalShipmentDataOptions = Arr::pull($options, 'generalShipmentData', []) ?? [];
        $parcelOptions = Arr::pull($options, 'parcels', []) ?? [];
        $productAndServiceDataOptions = Arr::pull($options, 'productAndServiceData', []) ?? [];

        $data = $this->_send(Failure::OPERATION_LABELS, 'ShipmentService/V3_5/', self::SHIPMENT_NAMESPACE, 'storeOrders', function(array $authentication) use ($shipment, $product, $productAndServiceData, $parcelGroups, $printOptions, $generalShipmentDataOptions, $parcelOptions, $productAndServiceDataOptions) {
            $generalShipmentData = array_replace_recursive([
                'sendingDepot' => $this->depot ?? $authentication['depot'] ?? null,
                'product' => $product,
                'sender' => $this->_getAddress($shipment->getFrom()),
                'recipient' => $this->_getAddress($shipment->getTo()),
            ], $generalShipmentDataOptions);

            foreach (['sender', 'senderMaskingAddress', 'recipient'] as $address) {
                if (is_array($generalShipmentData[$address] ?? null)) {
                    $generalShipmentData[$address] = $this->_orderFields($generalShipmentData[$address], self::ADDRESS_FIELDS);
                }
            }

            $orders = [];

            foreach ($parcelGroups as $parcels) {
                $orders[] = [
                    'generalShipmentData' => $this->_orderFields($generalShipmentData, self::GENERAL_SHIPMENT_DATA_FIELDS),
                    'parcels' => array_map(fn($parcel) => $this->_orderFields(array_replace_recursive($parcel, $parcelOptions), self::PARCEL_FIELDS), $parcels),
                    'productAndServiceData' => $this->_orderFields(array_replace_recursive($productAndServiceData, $productAndServiceDataOptions), self::PRODUCT_AND_SERVICE_DATA_FIELDS),
                ];
            }

            return [
                'printOptions' => $this->_orderFields(array_replace([
                    'printerLanguage' => 'PDF',
                    'paperFormat' => $this->labelSize,
                    'startPosition' => $this->labelStartPosition,
                ], $printOptions), self::PRINT_OPTIONS_FIELDS),
                'order' => $orders,
            ];
        }, true);

        $result = Arr::get($data, 'storeOrdersResponse.orderResult', []) ?? [];
        $labelData = (string)Arr::get($result, 'parcellabelsPDF', '');
        $trackingNumbers = [];
        $mpsIds = [];

        foreach ($this->_toList(Arr::get($result, 'shipmentResponses')) as $shipmentResponse) {
            if ($mpsId = (string)Arr::get($shipmentResponse, 'mpsId', '')) {
                $mpsIds[] = $mpsId;
            }

            foreach ($this->_toList(Arr::get($shipmentResponse, 'parcelInformation')) as $parcelInformation) {
                if ($parcelLabelNumber = (string)Arr::get($parcelInformation, 'parcelLabelNumber', '')) {
                    $trackingNumbers[] = $parcelLabelNumber;
                }
            }
        }

        $labels = [];

        if ($labelData !== '') {
            $isZpl = strtoupper((string)Arr::get($printOptions, 'printerLanguage', 'PDF')) === 'ZPL';

            $labels[] = new Label([
                'carrier' => $this,
                'response' => array_replace(Arr::except($result, ['parcellabelsPDF']), [
                    'trackingNumbers' => $trackingNumbers,
                    'mpsIds' => $mpsIds,
                ]),
                'rate' => $rate,
                'trackingNumber' => $trackingNumbers[0] ?? '',
                'labelId' => $mpsIds[0] ?? ($trackingNumbers[0] ?? ''),
                'labelData' => $labelData,
                'labelMime' => $this->getLabelMime($isZpl ? 'zpl' : 'pdf'),
            ]);
        } elseif (empty($data['__errors']) && $result) {
            $data['__errors'][] = 'DPD accepted the shipment without returning a label.';
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Finds DPD Pickup parcel shops and lockers near an address with the Parcel Shop Finder, by the address's
     * country, postcode, city and street, or by coordinates when the `latitude` and `longitude` options are set. The
     * `type` option limits an address search to `Parcelshop` or `Locker`, and `hideClosed` leaves out closed shops.
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        if (!$this->_hasCredentials()) {
            return new PickupPointResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_PICKUP_POINTS, 'DPD pickup points need the DelisID and password.'),
            ]);
        }

        // DPD Netherlands returns at most 100 shops, and DPD Belux 10
        $limit = max(1, min(100, (int)($options['limit'] ?? 10)));
        $hideClosed = isset($options['hideClosed']) ? (bool)$options['hideClosed'] : null;

        if (isset($options['latitude'], $options['longitude'])) {
            $operation = 'findParcelShopsByGeoData';

            $body = [
                'longitude' => (float)$options['longitude'],
                'latitude' => (float)$options['latitude'],
                'limit' => $limit,
                'hideClosed' => $hideClosed,
            ];
        } else {
            $operation = 'findParcelShops';
            [$street, $houseNo] = $this->_splitStreet($address->getStreet1());

            $body = [
                'country' => $address->getCountryCode(),
                'zipCode' => $this->_formatPostalCode($address->getPostalCode()),
                'city' => $address->getCity(),
                'street' => $street,
                'houseNo' => $houseNo,
                'limit' => $limit,
                'hideClosed' => $hideClosed,
                'type' => $options['type'] ?? null,
            ];
        }

        $data = $this->_send(Failure::OPERATION_PICKUP_POINTS, 'ParcelShopFinderService/V5_0', self::PARCEL_SHOP_FINDER_NAMESPACE, $operation, fn() => $body);

        $pickupPoints = [];

        foreach ($this->_toList(Arr::get($data, $operation . 'Response.parcelShop')) as $shop) {
            if (!is_array($shop) || !Arr::get($shop, 'parcelShopId')) {
                continue;
            }

            $pickupPoints[] = $this->_getPickupPoint($shop, $address->getCountryCode());
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => array_slice($pickupPoints, 0, $limit),
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        return $this->createHttpClient([
            'base_uri' => self::HOSTS[$this->businessUnit][$this->isProduction() ? 'live' : 'stage'],
            'headers' => [
                'Content-Type' => 'text/xml; charset=utf-8',
                'Accept' => 'text/xml',
            ],
        ]);
    }

    public function __sleep(): array
    {
        return array_values(array_diff(parent::__sleep(), ['authTokenCallback']));
    }

    public function toArray(): array
    {
        $vars = parent::toArray();
        unset($vars['authTokenCallback']);

        return $vars;
    }


    // Protected Methods
    // =========================================================================

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        if ($format === Label::FORMAT_ZPL) {
            // DPD only prints ZPL labels at A6
            return [
                'printOptions' => [
                    'printerLanguage' => 'ZPL',
                    'paperFormat' => 'A6',
                ],
            ];
        }

        $size = strtoupper(trim((string)($labelOptions['size'] ?? '')));

        return [
            'printOptions' => array_filter([
                'printerLanguage' => 'PDF',
                'paperFormat' => in_array($size, ['A4', 'A6'], true) ? $size : null,
            ]),
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['printOptions.printerLanguage'];
    }


    // Private Methods
    // =========================================================================

    private function _hasCredentials(): bool
    {
        return $this->delisId && ($this->password || $this->authToken);
    }

    /**
     * Sends a SOAP request with an authentication token, logging in first when there's no valid token. When DPD says
     * the token has expired, it logs in once more and sends the request again, as DPD asks.
     *
     * @param callable $getBody Returns the request element's content, given the login's `authToken` and `depot`
     */
    private function _send(string $operation, string $endpoint, string $namespace, string $element, callable $getBody, bool $needsDepot = false): array
    {
        $authentication = $this->_getAuthentication($operation, false, $needsDepot);

        if (isset($authentication['__errors'])) {
            return $authentication;
        }

        $data = $this->_fetch($operation, $endpoint, $namespace, $element, $getBody($authentication), $authentication['authToken']);

        if (!$this->_hasExpiredToken($data)) {
            return $data;
        }

        $authentication = $this->_getAuthentication($operation, true);

        if (isset($authentication['__errors'])) {
            return $authentication;
        }

        return $this->_fetch($operation, $endpoint, $namespace, $element, $getBody($authentication), $authentication['authToken']);
    }

    private function _fetch(string $operation, string $endpoint, string $namespace, string $element, array $body, ?string $authToken): array
    {
        $authentication = $authToken === null ? null : [
            'delisId' => $this->delisId,
            'authToken' => $authToken,
            'messageLanguage' => $this->getLanguage(),
        ];

        $request = new Request([
            'endpoint' => $endpoint,
            'payload' => [
                'headers' => [
                    'SOAPAction' => $namespace . '/' . $element,
                ],
                'body' => $this->_getEnvelope($namespace, $element, $body, $authentication),
            ],
        ]);

        $callback = function(Response $response) use ($operation) {
            return $this->_processResponse($response, $operation);
        };

        return match ($operation) {
            Failure::OPERATION_TRACKING => $this->fetchTracking($request, $callback),
            Failure::OPERATION_PICKUP_POINTS => $this->fetchPickupPoints($request, $callback),
            default => $this->fetchLabels($request, $callback),
        };
    }

    /**
     * The token and depot to send requests with: the carrier's saved token while it's valid, one from an earlier
     * login in this request, or a new login. DPD allows 10 logins a day, so a new one is only made when needed.
     *
     * @return array The `authToken` and `depot`, or the login's `__errors` and `__failures`
     */
    private function _getAuthentication(string $operation, bool $refresh = false, bool $needsDepot = false): array
    {
        $cacheKey = md5(self::HOSTS[$this->businessUnit][$this->isProduction() ? 'live' : 'stage'] . '|' . $this->delisId);

        if (!$refresh) {
            if ($this->authToken && $this->_isValid($this->authTokenExpires) && (!$needsDepot || $this->depot)) {
                return [
                    'authToken' => $this->authToken,
                    'depot' => $this->depot,
                ];
            }

            $cached = self::$authTokenCache[$cacheKey] ?? null;

            if ($cached && $this->_isValid($cached['authTokenExpires'])) {
                return $cached;
            }
        }

        unset(self::$authTokenCache[$cacheKey]);

        if (!$this->password) {
            return $this->createUnavailableResponseData($operation, 'DPD’s saved token has expired, and a new one needs the password.');
        }

        // DPD can block an account that logs in too often, so a login it refused isn't repeated with the same details
        $loginKey = $cacheKey . '|' . md5($this->password);

        if (isset($this->_failedLogins[$loginKey])) {
            return $this->_copyLoginFailure($this->_failedLogins[$loginKey], $operation);
        }

        $data = $this->_fetch($operation, 'LoginService/V2_1', self::LOGIN_NAMESPACE, 'getAuth', [
            'delisId' => $this->delisId,
            'password' => $this->password,
            'messageLanguage' => $this->getLanguage(),
        ], null);

        $login = Arr::get($data, 'getAuthResponse.return', []) ?? [];
        $authToken = (string)Arr::get($login, 'authToken', '');

        if (!empty($data['__errors']) || $authToken === '') {
            if (empty($data['__errors'])) {
                $data['__errors'][] = 'DPD’s login returned no token.';
            }

            // A timeout or server error is worth trying again, but not a refused login
            foreach ($data['__failures'] ?? [] as $failure) {
                if ($failure instanceof Failure && $failure->getCategory() === Failure::CATEGORY_AUTHENTICATION) {
                    $this->_failedLogins[$loginKey] = $this->_copyLoginFailure($data, $operation);

                    break;
                }
            }

            return $data;
        }

        $authentication = [
            'authToken' => $authToken,
            'authTokenExpires' => (string)Arr::get($login, 'authTokenExpires', '') ?: null,
            'depot' => (string)Arr::get($login, 'depot', '') ?: null,
        ];

        self::$authTokenCache[$cacheKey] = $authentication;

        $this->authToken = $authentication['authToken'];
        $this->authTokenExpires = $authentication['authTokenExpires'];

        if ($this->authTokenCallback) {
            call_user_func($this->authTokenCallback, $authentication, $this);
        }

        return $authentication;
    }

    /**
     * Whether a token expiry is still a minute away. A token without an expiry is taken as valid until DPD says
     * otherwise.
     */
    private function _isValid(?string $expires): bool
    {
        if (!$expires) {
            return true;
        }

        try {
            return (new DateTime($expires))->getTimestamp() > time() + 60;
        } catch (Throwable) {
            return true;
        }
    }

    private function _hasExpiredToken(array $data): bool
    {
        foreach ($data['__failures'] ?? [] as $failure) {
            if ($failure instanceof Failure && in_array($failure->getCode(), self::EXPIRED_TOKEN_ERRORS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A SOAP 1.1 envelope, with DPD's authentication header when there's a token. The request's child elements are
     * unqualified, as DPD's schemas declare them.
     */
    private function _getEnvelope(string $namespace, string $element, array $body, ?array $authentication): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');

        $envelope = $document->createElementNS(self::SOAP_NAMESPACE, 'soapenv:Envelope');
        $document->appendChild($envelope);

        $header = $document->createElementNS(self::SOAP_NAMESPACE, 'soapenv:Header');
        $envelope->appendChild($header);

        if ($authentication) {
            $authenticationElement = $document->createElementNS(self::AUTHENTICATION_NAMESPACE, 'auth:authentication');
            $header->appendChild($authenticationElement);
            $this->_appendXml($authenticationElement, $authentication);
        }

        $soapBody = $document->createElementNS(self::SOAP_NAMESPACE, 'soapenv:Body');
        $envelope->appendChild($soapBody);

        $requestElement = $document->createElementNS($namespace, 'ns:' . $element);
        $soapBody->appendChild($requestElement);
        $this->_appendXml($requestElement, $body);

        return (string)$document->saveXML();
    }

    private function _appendXml(DOMElement $parent, array $data): void
    {
        foreach ($data as $name => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            // A list is a repeated element, such as each `order` or `parcels`
            $values = is_array($value) && $this->_isList($value) ? $value : [$value];

            foreach ($values as $item) {
                if ($item === null || $item === '') {
                    continue;
                }

                $element = $parent->ownerDocument->createElement((string)$name);
                $parent->appendChild($element);

                if (is_array($item)) {
                    $this->_appendXml($element, $item);
                } else {
                    $element->appendChild($parent->ownerDocument->createTextNode(is_bool($item) ? ($item ? 'true' : 'false') : (string)$item));
                }
            }
        }
    }

    private function _isList(array $value): bool
    {
        return $value !== [] && array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * The SOAP body's content with namespace prefixes removed, and DPD's errors added. DPD returns SOAP faults for
     * rejected logins, expired tokens and invalid requests, and lists a shipment's own errors in `faults`.
     */
    private function _processResponse(Response $response, string $operation): array
    {
        $xml = $this->_stripPrefixes($response->xml());
        $data = Arr::get($xml, 'Body', []);
        $data = is_array($data) ? $data : [];
        $statusCode = $response->getResponse() ? $response->getStatusCode() : null;

        $errors = [];

        if (is_array($fault = Arr::get($data, 'Fault'))) {
            $details = Arr::get($fault, 'detail');
            $details = is_array($details) ? $details : [];

            foreach ($details as $detail) {
                foreach ($this->_toList($detail) as $item) {
                    if (is_array($item)) {
                        $errors[] = [Arr::get($item, 'errorCode') ?? Arr::get($item, 'faultCode'), Arr::get($item, 'errorMessage') ?? Arr::get($item, 'message') ?? Arr::get($item, 'faultstring')];
                    }
                }
            }

            if (!$errors) {
                $errors[] = [null, Arr::get($fault, 'faultstring')];
            }

            unset($data['Fault']);
        }

        foreach ($this->_toList(Arr::get($data, 'storeOrdersResponse.orderResult.shipmentResponses')) as $shipmentResponse) {
            foreach ($this->_toList(Arr::get($shipmentResponse, 'faults')) as $fault) {
                if (is_array($fault)) {
                    $errors[] = [Arr::get($fault, 'faultCode'), Arr::get($fault, 'message')];
                }
            }
        }

        foreach ($errors as [$code, $message]) {
            $code = is_scalar($code) && (string)$code !== '' ? (string)$code : null;
            $message = implode(': ', array_filter([$code, is_scalar($message) ? trim((string)$message) : '']));

            if ($message === '') {
                continue;
            }

            $data['__errors'][] = $message;

            $data['__failures'][] = $this->createFailure($operation, [
                'category' => $this->_isAuthenticationError($code) ? Failure::CATEGORY_AUTHENTICATION : Failure::CATEGORY_CARRIER,
                'code' => $code,
                'message' => $message,
                'statusCode' => $statusCode,
            ]);
        }

        return $data;
    }

    private function _isAuthenticationError(?string $code): bool
    {
        return $code !== null && (str_starts_with($code, 'LOGIN_') || str_contains($code, 'AUTHENTICATION'));
    }

    private function _stripPrefixes(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }

        $result = [];

        foreach ($data as $key => $value) {
            // Namespace declarations aren't data
            if (is_string($key) && str_starts_with($key, '@xmlns')) {
                continue;
            }

            if (is_string($key) && ($position = strpos($key, ':')) !== false && !str_starts_with($key, '@')) {
                $key = substr($key, $position + 1);
            }

            $result[$key] = $this->_stripPrefixes($value);
        }

        return $result;
    }

    /**
     * A repeated element as a list, as the XML decoder returns one occurrence as the element itself.
     */
    private function _toList(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        return is_array($value) && $this->_isList($value) ? $value : [$value];
    }

    /**
     * Puts a request type's fields in the order its schema's sequence requires, such as after label options added
     * fields to it. Fields the schema doesn't list go last.
     */
    private function _orderFields(array $data, array $order): array
    {
        $ordered = array_intersect_key(array_replace(array_flip($order), $data), $data);

        return $ordered + $data;
    }

    private function _getAddress(Address $address): array
    {
        [$street, $houseNo] = $this->_splitStreet($address->getStreet1());
        $fullName = trim($address->getFullName());
        $companyName = trim($address->getCompanyName());

        return [
            // DPD prints `name1` most prominently, so it's the company when there is one
            'name1' => $this->_truncate($companyName !== '' ? $companyName : $fullName),
            'name2' => $companyName !== '' ? $this->_truncate($fullName) : '',
            'street' => $this->_truncate($street),
            'houseNo' => $this->_truncate($houseNo, 8),
            'street2' => $this->_truncate($address->getStreet2()),
            // DPD only takes a state for the United States
            'state' => $address->getCountryCode() === 'US' ? $address->getStateProvince() : '',
            'country' => $address->getCountryCode(),
            'zipCode' => $this->_formatPostalCode($address->getPostalCode()),
            'city' => $this->_truncate($address->getCity()),
            'type' => $companyName !== '' ? 'B' : 'P',
            'contact' => $this->_truncate($fullName),
            'phone' => $this->_truncate($address->getPhone(), 30),
            'email' => $this->_truncate($address->getEmail(), 50),
        ];
    }

    /**
     * The notification DPD sends the customer for DPD Home and DPD Shop, by email when there's an address and
     * otherwise by text message, in the language of DPD's messages.
     */
    private function _getNotification(Address $address): ?array
    {
        $language = strtoupper(substr($this->getLanguage(), 0, 2));

        if ($address->getEmail() !== '') {
            return [
                'channel' => 1,
                'value' => $this->_truncate($address->getEmail(), 50),
                'language' => $language,
            ];
        }

        if ($address->getPhone() !== '') {
            return [
                'channel' => 3,
                'value' => $this->_truncate($address->getPhone(), 50),
                'language' => $language,
            ];
        }

        return null;
    }

    private function _getParcel(Package $package): array
    {
        $dimensions = [(float)$package->getLength(2), (float)$package->getWidth(2), (float)$package->getHeight(2)];

        // A missing dimension comes through as a tiny placeholder, so anything under half a centimetre isn't sent
        if (min($dimensions) < 0.5) {
            $dimensions = [0, 0, 0];
        }

        [$length, $width, $height] = array_map(fn(float $value) => (int)ceil($value), $dimensions);

        return [
            'customerReferenceNumber1' => $this->_truncate($package->getReference()),
            // Length, width and height in centimetres, as `LLLWWWHHH`. DPD needs them to make a small parcel.
            'volume' => $length > 0 && $width > 0 && $height > 0 && max($length, $width, $height) <= 999 ? sprintf('%03d%03d%03d', $length, $width, $height) : null,
            // Decagrams
            'weight' => max(1, (int)round((float)$package->getWeight(3) * 100)),
        ];
    }

    /**
     * A copy of a refused login's errors for another request, so each request's failures name its own operation and
     * get their own reference.
     */
    private function _copyLoginFailure(array $data, string $operation): array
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
     * Splits a street line into the street and the house number DPD takes separately, such as "Pakket Onderweg 1" or
     * "5 Rue de Lobau". A Belgian box number, such as "Kerkstraat 12 bus 4" or "Rue de la Loi 16 bte 3", stays with
     * the house number as `12/4`, as DPD has no field for it. DPD Belux also accepts the number in the street, so a
     * line without one is sent as it is.
     */
    private function _splitStreet(string $street1): array
    {
        $street = trim($street1);
        $number = '\d+\s*[a-zA-Z]{0,2}(?:\s*[-\/]\s*\d*\s*[a-zA-Z]{0,2})?';
        $box = '(?:\s+(?:bus|bte|boîte|boite|box|b\.)\s*([a-zA-Z0-9]{1,8}))?';

        if (preg_match('/^(.+?)[\s,]+(' . $number . ')' . $box . '$/iu', $street, $matches)) {
            $houseNo = preg_replace('/\s+/', '', $matches[2]);

            if (($matches[3] ?? '') !== '') {
                $houseNo .= '/' . $matches[3];
            }

            return [trim($matches[1], ' ,'), $houseNo];
        }

        if (preg_match('/^(' . $number . ')[\s,]+(.+)$/u', $street, $matches)) {
            return [trim($matches[2], ' ,'), preg_replace('/\s+/', '', $matches[1])];
        }

        return [$street, ''];
    }

    /**
     * DPD takes postcodes without spaces or dashes, such as `5688HB`.
     */
    private function _formatPostalCode(string $postalCode): string
    {
        return mb_substr(preg_replace('/[\s\-]+/', '', $postalCode), 0, 9);
    }

    private function _truncate(string $value, int $length = 35): string
    {
        return mb_substr(trim($value), 0, $length);
    }

    private function _getPickupPoint(array $shop, string $searchCountryCode): PickupPoint
    {
        $countryCode = strtoupper((string)Arr::get($shop, 'country', ''));

        if (strlen($countryCode) !== 2) {
            $countryCode = $searchCountryCode;
        }

        $distance = Arr::get($shop, 'distance');
        $latitude = Arr::get($shop, 'latitude');
        $longitude = Arr::get($shop, 'longitude');

        return new PickupPoint([
            'carrier' => $this,
            'response' => $shop,
            'id' => (string)Arr::get($shop, 'parcelShopId'),
            'name' => (string)Arr::get($shop, 'company', '') ?: null,
            'type' => match ((string)Arr::get($shop, 'pudoType', '')) {
                '400' => PickupPoint::TYPE_LOCKER,
                '100', '200', '501' => PickupPoint::TYPE_SHOP,
                '300' => PickupPoint::TYPE_DEPOT,
                default => null,
            },
            'address' => [
                'companyName' => (string)Arr::get($shop, 'company', ''),
                'street1' => trim(implode(' ', array_filter([Arr::get($shop, 'street'), Arr::get($shop, 'houseNo')], 'is_string'))),
                'city' => (string)(Arr::get($shop, 'city') ?: Arr::get($shop, 'town', '')),
                'postalCode' => (string)Arr::get($shop, 'zipCode', ''),
                'countryCode' => $countryCode,
                'phone' => is_string($phone = Arr::get($shop, 'phone')) ? $phone : '',
                'email' => is_string($email = Arr::get($shop, 'email')) ? $email : '',
            ],
            'latitude' => is_numeric($latitude) ? (float)$latitude : null,
            'longitude' => is_numeric($longitude) ? (float)$longitude : null,
            // DPD gives the distance in kilometres
            'distance' => is_numeric($distance) ? (int)round((float)$distance * 1000) : null,
            'openingHours' => $this->_getOpeningHours($this->_toList(Arr::get($shop, 'openingHours'))),
        ]);
    }

    /**
     * DPD gives each day a morning and an afternoon, where `00:00` to `00:00` means closed. A morning that ends when
     * the afternoon starts is one period.
     */
    private function _getOpeningHours(array $days): array
    {
        $openingHours = [];

        foreach ($days as $index => $day) {
            if (!is_array($day)) {
                continue;
            }

            // The weekday is named in the message language. DPD lists the days from Monday, which is the fallback.
            $weekday = mb_strtolower(trim((string)(Arr::get($day, 'weekday') ?? Arr::get($day, 'weekDay', ''))));
            $isoDay = self::WEEKDAYS[$weekday] ?? (count($days) === 7 ? $index + 1 : null);

            if (!$isoDay) {
                continue;
            }

            $periods = [
                [$this->_formatTime(Arr::get($day, 'openMorning')), $this->_formatTime(Arr::get($day, 'closeMorning'))],
                [$this->_formatTime(Arr::get($day, 'openAfternoon')), $this->_formatTime(Arr::get($day, 'closeAfternoon'))],
            ];

            $periods = array_values(array_filter($periods, fn($period) => $period[0] && $period[1] && $period[1] !== '00:00'));

            if (count($periods) === 2 && $periods[0][1] === $periods[1][0]) {
                $periods = [[$periods[0][0], $periods[1][1]]];
            }

            foreach ($periods as [$open, $close]) {
                $openingHours[] = [
                    'day' => $isoDay,
                    'open' => $open,
                    'close' => $close,
                ];
            }
        }

        return $openingHours;
    }

    private function _formatTime(mixed $time): ?string
    {
        if (!is_string($time) || !preg_match('/^(\d{1,2}):?(\d{2})/', trim($time), $matches)) {
            return null;
        }

        return sprintf('%02d:%s', $matches[1], $matches[2]);
    }

    private function _getTracking(string $trackingNumber, array $result, array $data): Tracking
    {
        $statusInfos = array_values(array_filter($this->_toList(Arr::get($result, 'statusInfo')), function($statusInfo) {
            return is_array($statusInfo) && Arr::get($statusInfo, 'statusHasBeenReached') === 'true';
        }));

        $current = null;

        foreach ($statusInfos as $statusInfo) {
            if (Arr::get($statusInfo, 'isCurrentStatus') === 'true') {
                $current = $statusInfo;
            }
        }

        $current ??= end($statusInfos) ?: null;

        // Before DPD has the parcel, only the shipment's data is known
        $status = $current ? $this->_mapTrackingStatus((string)Arr::get($current, 'status', '')) : Tracking::STATUS_PRE_TRANSIT;

        $details = array_map(function(array $statusInfo) {
            return new TrackingDetail([
                'description' => $this->_getContent(Arr::get($statusInfo, 'description')) ?: $this->_getContent(Arr::get($statusInfo, 'label')),
                'date' => $this->_parseDate($this->_getContent(Arr::get($statusInfo, 'date'))),
                'location' => $this->_getContent(Arr::get($statusInfo, 'location')) ?: null,
                'status' => $this->_mapTrackingStatus((string)Arr::get($statusInfo, 'status', '')),
                'statusDetail' => $this->_getContent(Arr::get($statusInfo, 'label')) ?: null,
            ]);
        }, $statusInfos);

        return new Tracking([
            'carrier' => $this,
            'response' => $data,
            'trackingNumber' => $trackingNumber,
            'status' => $status,
            'statusDetail' => $current ? ($this->_getContent(Arr::get($current, 'label')) ?: null) : null,
            // Newest first
            'details' => array_reverse($details),
        ]);
    }

    /**
     * The text of DPD's tracking content, which is a line (`content`) or an item with a list of lines.
     */
    private function _getContent(mixed $item): string
    {
        if (!is_array($item)) {
            return is_scalar($item) ? trim((string)$item) : '';
        }

        $content = $item['content'] ?? null;

        if (is_string($content)) {
            return trim($content);
        }

        $lines = array_map(fn($line) => is_array($line) ? trim((string)($line['content'] ?? '')) : '', $this->_toList($content));

        return trim(implode(' ', array_filter($lines)));
    }

    /**
     * DPD's examples show dates as `5/28/2025 8:52:14 PM`. Other formats are left to `DateTime` to read.
     */
    private function _parseDate(string $date): DateTime|string|null
    {
        if ($date === '') {
            return null;
        }

        return DateTime::createFromFormat('n/j/Y g:i:s A', $date) ?: $date;
    }

    private function _mapTrackingStatus(string $status): string
    {
        return match (strtolower($status)) {
            'shipment' => Tracking::STATUS_PRE_TRANSIT,
            'pickedup', 'betweendepots', 'depot', 'customs', 'warehouse', 'consolidation', 'returningfromdelivery' => Tracking::STATUS_IN_TRANSIT,
            'courier' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'parcelshop' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            'deliveryfailure' => Tracking::STATUS_FAILURE,
            'delivered' => Tracking::STATUS_DELIVERED,
            default => Tracking::STATUS_UNKNOWN,
        };
    }
}
