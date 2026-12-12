<?php
namespace verbb\shippy\carriers;

use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\exceptions\UnsupportedLabelFormatException;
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
use DateTimeInterface;
use DOMDocument;
use DOMElement;
use Throwable;

use Illuminate\Support\Arr;

/**
 * bpost through the Shipping Manager API, a REST API with XML bodies for bpost's bpack parcels. Labels are made in two
 * steps, by creating a Shipping Manager order and then fetching its labels. Tracking uses bpost's Track & Trace API,
 * and pickup points its GeoLocator API, each with their own credentials.
 *
 * bpost has no rates API and charges each business its own contract prices, so rates come from a price table. bpost
 * has no test environment either, so every request goes to its live hosts.
 */
class Bpost extends AbstractCarrier
{
    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'bpost';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'g';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'mm';
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF, Label::FORMAT_PNG, Label::FORMAT_ZPL];
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return 'https://track.bpost.cloud/btr/web/#/search?itemCode=' . rawurlencode($trackingNumber) . '&lang=EN';
    }

    /**
     * bpost's bpack products for sending parcels. Its returns products and its pallet and bus products aren't
     * included.
     */
    public static function getServiceCodes(): array
    {
        return [
            'BPACK_24H_PRO' => 'bpost bpack 24h Pro',
            'BPACK_24H_BUSINESS' => 'bpost bpack 24h business',
            'BPACK_XL' => 'bpost bpack XL',
            'BPACK_AT_BPOST' => 'bpost bpack@bpost',
            'BPACK_247' => 'bpost bpack 24/7',
            'BPACK_EUROPE_BUSINESS' => 'bpost bpack Europe Business',
            'BPACK_WORLD_BUSINESS' => 'bpost bpack World Business',
            'BPACK_WORLD_EXPRESS_PRO' => 'bpost bpack World Express Pro',
            'BPACK_AT_BPOST_INTERNATIONAL' => 'bpost bpack@bpost international',
        ];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['BPACK_AT_BPOST', 'BPACK_247', 'BPACK_AT_BPOST_INTERNATIONAL'];
    }


    // Constants
    // =========================================================================

    public const SHIPPING_MANAGER_URL = 'https://shm-rest.bpost.cloud/services/shm/';
    public const TRACKING_URL = 'https://api.parcel.bpost.cloud/services/trackedmail/';
    public const GEOLOCATOR_URL = 'https://pudo.bpost.cloud/Locator/';

    // GeoLocator returns at most 20 points
    public const MAX_PICKUP_POINTS = 20;

    // GeoLocator point types, which add up to search several at once
    public const POINT_TYPE_POST_OFFICE = 1;
    public const POINT_TYPE_POST_POINT = 2;
    public const POINT_TYPE_PARCEL_LOCKER = 4;
    public const POINT_TYPE_CLICK_AND_COLLECT = 8;
    public const POINT_TYPE_PARCEL_POINT = 16;

    private const NAMESPACES = [
        'tns' => 'http://schema.post.be/shm/deepintegration/v5/',
        'common' => 'http://schema.post.be/shm/deepintegration/v5/common',
        'national' => 'http://schema.post.be/shm/deepintegration/v5/national',
        'international' => 'http://schema.post.be/shm/deepintegration/v5/international',
    ];

    // Each service's bpost product name and delivery method
    private const PRODUCTS = [
        'BPACK_24H_PRO' => ['bpack 24h Pro', 'atHome'],
        'BPACK_24H_BUSINESS' => ['bpack 24h business', 'atHome'],
        'BPACK_XL' => ['bpack XL', 'atHome'],
        'BPACK_AT_BPOST' => ['bpack@bpost', 'atBpost'],
        'BPACK_247' => ['bpack 24/7', 'at24-7'],
        'BPACK_EUROPE_BUSINESS' => ['bpack Europe Business', 'international'],
        'BPACK_WORLD_BUSINESS' => ['bpack World Business', 'international'],
        'BPACK_WORLD_EXPRESS_PRO' => ['bpack World Express Pro', 'international'],
        'BPACK_AT_BPOST_INTERNATIONAL' => ['bpack@bpost international', 'atIntlPugo'],
    ];

    // Notification options, sent by email or text message
    private const NOTIFICATIONS = ['infoDistributed', 'infoNextDay', 'infoReminder', 'keepMeInformed'];

    // Options that are only switched on
    private const FLAGS = ['signed', 'saturdayDelivery', 'automaticSecondPresentation', 'fragile'];


    // Properties
    // =========================================================================

    protected ?string $accountId = null;
    protected ?string $passphrase = null;
    protected ?string $trackingPassword = null;
    protected ?string $geoLocatorApiKey = null;
    protected ?string $costCenter = null;
    protected string $language = 'EN';
    protected string $labelFormat = 'PDF';
    protected string $labelSize = 'A6';


    // Public Methods
    // =========================================================================

    public function getAccountId(): ?string
    {
        return $this->accountId;
    }

    public function setAccountId(string|int|null $accountId): Bpost
    {
        $this->accountId = $accountId === null ? null : (string)$accountId;

        return $this;
    }

    public function getPassphrase(): ?string
    {
        return $this->passphrase;
    }

    /**
     * The Shipping Manager web service passphrase, from the Admin panel of Shipping Manager.
     */
    public function setPassphrase(?string $passphrase): Bpost
    {
        $this->passphrase = $passphrase;

        return $this;
    }

    public function getTrackingPassword(): ?string
    {
        return $this->trackingPassword;
    }

    /**
     * The Track & Trace API password, which bpost's eSolutions team gives on request.
     */
    public function setTrackingPassword(?string $trackingPassword): Bpost
    {
        $this->trackingPassword = $trackingPassword;

        return $this;
    }

    public function getGeoLocatorApiKey(): ?string
    {
        return $this->geoLocatorApiKey;
    }

    /**
     * The GeoLocator API key for pickup points, which bpost's eSolutions team gives on request.
     */
    public function setGeoLocatorApiKey(?string $geoLocatorApiKey): Bpost
    {
        $this->geoLocatorApiKey = $geoLocatorApiKey;

        return $this;
    }

    public function getCostCenter(): ?string
    {
        return $this->costCenter;
    }

    /**
     * Groups orders on bpost's invoice, such as by shop or warehouse.
     */
    public function setCostCenter(?string $costCenter): Bpost
    {
        $this->costCenter = $costCenter;

        return $this;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    /**
     * The language of bpost's messages to the customer, `EN`, `NL`, `FR` or `DE`. Pickup point names are in Dutch,
     * or in French when this is `FR`.
     */
    public function setLanguage(string $language): Bpost
    {
        $this->language = strtoupper(trim($language));

        return $this;
    }

    public function getLabelFormat(): string
    {
        return $this->labelFormat;
    }

    /**
     * `PDF`, `PNG` or `ZPL`.
     */
    public function setLabelFormat(string $labelFormat): Bpost
    {
        $this->labelFormat = strtoupper(trim($labelFormat));

        return $this;
    }

    public function getLabelSize(): string
    {
        return $this->labelSize;
    }

    /**
     * `A6` for one label per page, or `A4`. ZPL labels are always A6.
     */
    public function setLabelSize(string $labelSize): Bpost
    {
        $this->labelSize = strtoupper(trim($labelSize));

        return $this;
    }

    public function canFetchRates(): bool
    {
        // bpost publishes no prices for business contracts, so rates need the merchant's own price table
        return $this->getPriceTable() !== null;
    }

    public function canFetchTrackingStatus(): bool
    {
        return parent::canFetchTrackingStatus() && $this->accountId && $this->trackingPassword;
    }

    public function canCreateLabels(): bool
    {
        return parent::canCreateLabels() && $this->accountId && $this->passphrase;
    }

    public function canFetchPickupPoints(): bool
    {
        return parent::canFetchPickupPoints() && $this->accountId && $this->geoLocatorApiKey;
    }

    public function getRates(Shipment $shipment): ?RateResponse
    {
        return $this->getPriceTableRateResponse($shipment, 'EUR');
    }

    /**
     * Tracks each bpost barcode with the Track & Trace API's `trackingInfo`, which uses the account ID and the
     * tracking password.
     *
     * @throws InvalidRequestException
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('accountId', 'trackingPassword');

        $httpClient = $this->createHttpClient([
            'base_uri' => self::TRACKING_URL,
            'auth' => [(string)$this->accountId, (string)$this->trackingPassword],
        ]);

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', (string)$trackingNumber);

            $request = new Request([
                'httpClient' => $httpClient,
                'method' => 'GET',
                'endpoint' => 'item/' . rawurlencode($trackingNumber) . '/trackingInfo',
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_processShippingManagerResponse($response, Failure::OPERATION_TRACKING);
            });

            $responses[$trackingNumber] = $data;

            if (!Arr::get($data, 'itemCode') && !Arr::get($data, 'stateInfo')) {
                continue;
            }

            $tracking[] = $this->_getTracking($data, $trackingNumber);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates a Shipping Manager order with a box for each package, then fetches the order's labels. bpost returns
     * the labels as one file or one file for each box, and each becomes a label whose `trackingNumbers` lists the
     * barcodes printed on it.
     *
     * @throws InvalidRequestException
     * @throws UnsupportedLabelFormatException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('accountId', 'passphrase');

        // The pickup point is read before the options are resolved, which removes it
        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);

        $serviceCode = (string)$rate->getServiceCode();

        if (!isset(self::PRODUCTS[$serviceCode])) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, '“' . $serviceCode . '” isn’t a bpost service code.'),
            ]);
        }

        if ($this->isPickupPointService($serviceCode) && ($error = $this->_validatePickupPoint($pickupPoint, $serviceCode, $shipment->getTo()))) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, $error),
            ]);
        }

        $packages = array_values($shipment->getPackagesForCarrier($this));

        if (!$packages) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'bpost needs at least one package.'),
            ]);
        }

        $labelFormat = strtoupper((string)($options['labelFormat'] ?? $this->labelFormat));
        $labelSize = strtoupper((string)($options['labelSize'] ?? $this->labelSize));

        if (!in_array($labelFormat, ['PDF', 'PNG', 'ZPL'], true) || !in_array($labelSize, ['A4', 'A6'], true)) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'bpost labels are PDF, PNG or ZPL files in A4 or A6, but “' . $labelFormat . '” in “' . $labelSize . '” was asked for.'),
            ]);
        }

        // bpost only prints ZPL labels in A6
        if ($labelFormat === 'ZPL') {
            $labelSize = 'A6';
        }

        $reference = trim((string)($options['reference'] ?? '')) ?: $this->_generateReference($packages);

        $boxes = [];

        foreach ($packages as $package) {
            $boxes[] = $this->_getBox($shipment, $package, $serviceCode, $pickupPoint, $options);
        }

        $order = array_filter([
            'tns:accountId' => (string)$this->accountId,
            'tns:reference' => mb_substr($reference, 0, 100),
            'tns:costCenter' => $this->_truncate((string)($options['costCenter'] ?? $this->costCenter), 50),
            'tns:box' => $boxes,
        ], fn($value) => $value !== '' && $value !== null);

        $request = new Request([
            'method' => 'POST',
            'endpoint' => rawurlencode((string)$this->accountId) . '/orders/',
            'payload' => [
                'headers' => [
                    'Content-Type' => 'application/vnd.bpost.shm-order-v5+XML',
                ],
                'body' => $this->_toXml('tns:order', $order),
            ],
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            return $this->_processShippingManagerResponse($response, Failure::OPERATION_LABELS);
        });

        // An order that wasn't created has no labels to fetch
        if (!empty($data['__errors'])) {
            return new LabelResponse([
                'response' => $data,
            ]);
        }

        $path = rawurlencode((string)$this->accountId) . '/orders/' . rawurlencode($reference) . '/labels/' . $labelSize;

        if (!empty($options['withReturnLabels'])) {
            $path .= '/withReturnLabels';
        }

        $request = new Request([
            'method' => 'GET',
            'endpoint' => $path,
            'payload' => [
                'headers' => [
                    'Content-Type' => 'application/vnd.bpost.shm-labelRequest-v5+XML',
                    'Accept' => match ($labelFormat) {
                        'PNG' => 'application/vnd.bpost.shm-label-image-v3.4+XML',
                        'ZPL' => 'application/vnd.bpost.shm-label-zpl-v5+XML',
                        default => 'application/vnd.bpost.shm-label-pdf-v3.4+XML',
                    },
                ],
            ],
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            return $this->_processShippingManagerResponse($response, Failure::OPERATION_LABELS);
        });

        // The order stays in Shipping Manager, so its labels can be fetched again with its reference
        $data['reference'] = $reference;

        $labels = [];

        foreach ($this->_toList(Arr::get($data, 'label')) as $labelData) {
            if ($label = $this->_getLabel($labelData, $rate, $reference)) {
                $labels[] = $label;
            }
        }

        if (!$labels && empty($data['__errors'])) {
            $data['__errors'][] = 'bpost created order “' . $reference . '” without returning a label.';
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Finds bpost post offices, post points, parcel points and parcel lockers near an address with the GeoLocator
     * API. It searches by the address's street, house number, postcode (or city) and country. The `service` option
     * limits the search to the points a service delivers to, and `type` to bpost's own point types.
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        if (!$this->accountId || !$this->geoLocatorApiKey) {
            return new PickupPointResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_PICKUP_POINTS, 'bpost pickup points need the account ID and the GeoLocator API key.'),
            ]);
        }

        $limit = max(1, min(self::MAX_PICKUP_POINTS, (int)($options['limit'] ?? 10)));
        $countryCode = $address->getCountryCode() ?: 'BE';
        [$street, $number] = $this->_splitStreet($address->getStreet1(), $address->getStreet2());

        $query = [
            'Function' => 'search',
            'Partner' => (string)$this->accountId,
            'Language' => $this->_getGeoLocatorLanguage($options),
            'Street' => $street,
            'Number' => $number,
            'Zone' => $address->getPostalCode() ?: $address->getCity(),
            'Country' => $countryCode,
            'Type' => (string)$this->_getPointType($options, $countryCode),
            'Limit' => (string)$limit,
            'CheckDate' => '1',
            'CheckOpen' => '1',
            'Info' => '1',
            'IncludeBoxNumber' => '1',
        ];

        // The date bpost expects to deliver the parcel, so only points open to receive it are returned
        if ($deliveryDate = $options['deliveryDate'] ?? null) {
            $query['DD'] = $deliveryDate instanceof DateTimeInterface ? $deliveryDate->format('d-m-Y') : (string)$deliveryDate;
        }

        $request = new Request([
            'httpClient' => $this->createHttpClient([
                'base_uri' => self::GEOLOCATOR_URL,
                'headers' => [
                    'x-api-key' => (string)$this->geoLocatorApiKey,
                    'Accept-Encoding' => 'gzip',
                ],
            ]),
            'method' => 'GET',
            'endpoint' => '',
            'payload' => [
                'query' => $query,
            ],
        ]);

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            return $this->_processGeoLocatorResponse($response);
        });

        $pickupPoints = [];

        foreach ($this->_toList(Arr::get($data, 'PoiList.Poi')) as $poi) {
            if (!is_array($poi) || !is_array($record = Arr::get($poi, 'Record')) || !$this->_getString($record, 'Id')) {
                continue;
            }

            $pickupPoints[] = $this->_getPickupPoint($record, $poi, $countryCode);
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => array_slice($pickupPoints, 0, $limit),
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        // bpost has no test environment, so the live host is used in test mode too
        return $this->createHttpClient([
            'base_uri' => self::SHIPPING_MANAGER_URL,
            'auth' => [(string)$this->accountId, (string)$this->passphrase],
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        $options = [
            'labelFormat' => strtoupper($format),
        ];

        $size = strtoupper(trim((string)($labelOptions['size'] ?? '')));

        if (in_array($size, ['A4', 'A6'], true)) {
            $options['labelSize'] = $size;
        }

        return $options;
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['labelFormat'];
    }


    // Private Methods
    // =========================================================================

    /**
     * A box for one package, with the sender, the delivery method for the service, and the package's reference as
     * the remark bpost prints under the delivery address.
     */
    private function _getBox(Shipment $shipment, Package $package, string $serviceCode, ?PickupPoint $pickupPoint, array $options): array
    {
        [$product, $method] = self::PRODUCTS[$serviceCode];
        $from = $shipment->getFrom();
        $to = $shipment->getTo();
        $weight = $this->_getWeight($package);

        $box = [];

        // Without a sender, bpost prints the sender address set in Shipping Manager
        if (trim($from->getStreet1()) !== '') {
            $box['tns:sender'] = $this->_getParty($from);
        }

        if (in_array($method, ['atHome', 'atBpost', 'at24-7'], true)) {
            $deliveryMethod = [
                'national:product' => $product,
                'national:options' => $this->_getOptions($serviceCode, $to, $options),
                'national:weight' => $weight,
            ];

            // bpack XL needs the parcel's size, in millimetres
            if ($serviceCode === 'BPACK_XL') {
                $deliveryMethod['national:height'] = (int)round((float)$package->getHeight(0));
                $deliveryMethod['national:length'] = (int)round((float)$package->getLength(0));
                $deliveryMethod['national:width'] = (int)round((float)$package->getWidth(0));
            }

            $requestedDeliveryDate = $this->_formatDate($options['requestedDeliveryDate'] ?? null);

            if ($method === 'atHome') {
                $deliveryMethod['national:receiver'] = $this->_getParty($to);
            } elseif ($method === 'atBpost') {
                $deliveryMethod['national:pugoId'] = $pickupPoint->getId();
                $deliveryMethod['national:pugoName'] = $this->_truncate((string)$pickupPoint->getName(), 40);
                $deliveryMethod['national:pugoAddress'] = $this->_getPickupPointAddress($pickupPoint);
                $deliveryMethod['national:receiverName'] = $this->_getName($to);
                $deliveryMethod['national:receiverCompany'] = $this->_truncate($to->getCompanyName(), 40);
            } else {
                $deliveryMethod['national:parcelsDepotId'] = $pickupPoint->getId();
                $deliveryMethod['national:parcelsDepotName'] = $this->_truncate((string)$pickupPoint->getName(), 40);
                $deliveryMethod['national:parcelsDepotAddress'] = $this->_getPickupPointAddress($pickupPoint);

                // A customer without a bpost parcel locker account is told by email when their parcel arrives
                $deliveryMethod['national:unregistered'] = array_filter([
                    'national:language' => in_array($this->language, ['EN', 'NL', 'FR'], true) ? $this->language : 'EN',
                    'national:mobilePhone' => $this->_truncate($to->getPhone(), 20),
                    'national:emailAddress' => trim($to->getEmail()),
                ], fn($value) => $value !== '');

                $deliveryMethod['national:receiverName'] = $this->_getName($to);
                $deliveryMethod['national:receiverCompany'] = $this->_truncate($to->getCompanyName(), 40);
            }

            $deliveryMethod['national:requestedDeliveryDate'] = $requestedDeliveryDate;

            $box['tns:nationalBox'] = [
                'national:' . $method => $this->_filter($deliveryMethod),
            ];
        } else {
            $deliveryMethod = [
                'international:product' => $product,
                'international:options' => $this->_getOptions($serviceCode, $to, $options),
                'international:receiver' => $this->_getParty($to),
                'international:parcelWeight' => $weight,
            ];

            $parcelContents = $this->_getParcelContents($options['parcelContents'] ?? null);

            // Outside Europe, bpost needs the parcel's weight and value to match its contents
            if ($parcelContents) {
                $deliveryMethod['international:parcelWeight'] = (int)array_sum(array_column($parcelContents, 'international:nettoWeight'));
            }

            // bpack Europe Business doesn't need a customs declaration
            if ($serviceCode !== 'BPACK_EUROPE_BUSINESS') {
                $deliveryMethod['international:customsInfo'] = $this->_getCustomsInfo($shipment, $package, $parcelContents, $options);
                $deliveryMethod['international:parcelContents'] = $parcelContents ? ['international:parcelContent' => $parcelContents] : null;
            }

            if ($method === 'atIntlPugo') {
                // bpost takes the pickup point's name and address as the receiver's company and address
                $deliveryMethod['international:receiver'] = $this->_filter([
                    'common:name' => $this->_getName($to),
                    'common:company' => $this->_truncate((string)$pickupPoint->getName(), 40),
                    'common:address' => $this->_getPickupPointAddress($pickupPoint),
                    'common:emailAddress' => $this->_getEmail($to),
                    'common:phoneNumber' => $this->_truncate($to->getPhone(), 20),
                ]);

                $deliveryMethod['international:pugoId'] = $pickupPoint->getId();
                $deliveryMethod['international:pugoName'] = $this->_truncate((string)$pickupPoint->getName(), 40);
                $deliveryMethod['international:pugoAddress'] = $this->_getPickupPointAddress($pickupPoint);
            }

            $box['tns:internationalBox'] = [
                'international:' . $method => $this->_filter($deliveryMethod),
            ];
        }

        $box['tns:remark'] = $this->_truncate((string)($options['remark'] ?? $package->getReference()), 50);
        $box['tns:additionalCustomerReference'] = $this->_truncate((string)($options['additionalCustomerReference'] ?? ''), 50);

        return $this->_filter($box);
    }

    /**
     * The options for a box, from the label options named after bpost's own options. A pickup point service tells
     * the customer when their parcel is ready to collect, unless the `keepMeInformed` option is `false`.
     */
    private function _getOptions(string $serviceCode, Address $to, array $options): ?array
    {
        $result = [];

        if (in_array($serviceCode, ['BPACK_AT_BPOST', 'BPACK_AT_BPOST_INTERNATIONAL'], true)) {
            $options['keepMeInformed'] ??= true;
        }

        foreach (self::NOTIFICATIONS as $name) {
            if ($notification = $this->_getNotification($options[$name] ?? null, $to, $serviceCode === 'BPACK_AT_BPOST_INTERNATIONAL')) {
                $result['common:' . $name] = $notification;
            }
        }

        foreach (self::FLAGS as $name) {
            if (!empty($options[$name])) {
                $result['common:' . $name] = true;
            }
        }

        $insured = $options['insured'] ?? null;

        if ($insured === true || $insured === 'basic') {
            $result['common:insured'] = ['common:basicInsurance' => true];
        } elseif (in_array((string)$insured, ['1', '2', '3'], true)) {
            $result['common:insured'] = ['common:additionalInsurance' => ['@value' => (string)$insured]];
        }

        if (is_array($cod = $options['cod'] ?? null)) {
            $result['common:cod'] = [
                'common:codAmount' => (int)round((float)($cod['amount'] ?? 0) * 100),
                'common:iban' => str_replace(' ', '', (string)($cod['iban'] ?? '')),
                'common:bic' => strtoupper(trim((string)($cod['bic'] ?? ''))),
            ];
        }

        return $result ?: null;
    }

    /**
     * A notification option, which is `true` to use the customer's email address (or their phone number when they
     * have no email address), or an array with an `emailAddress` or `mobilePhone`.
     */
    private function _getNotification(mixed $value, Address $to, bool $emailOnly): ?array
    {
        if (!$value) {
            return null;
        }

        $email = is_array($value) ? trim((string)($value['emailAddress'] ?? '')) : $this->_getEmail($to);
        $phone = is_array($value) ? trim((string)($value['mobilePhone'] ?? '')) : $this->_truncate($to->getPhone(), 20);

        $notification = [
            '@language' => in_array($this->language, ['EN', 'NL', 'FR', 'DE'], true) ? $this->language : 'EN',
        ];

        // bpost sends each notification by one method only
        if ($email !== '') {
            $notification['common:emailAddress'] = $email;
        } elseif ($phone !== '' && !$emailOnly) {
            $notification['common:mobilePhone'] = $phone;
        } else {
            return null;
        }

        return $notification;
    }

    private function _getCustomsInfo(Shipment $shipment, Package $package, array $parcelContents, array $options): array
    {
        $value = $parcelContents ? array_sum(array_column($parcelContents, 'international:valueOfItem')) : (int)round((float)$package->getPrice() * 100);
        $currency = strtoupper((string)$shipment->getCurrency());

        // bpost only takes these currencies, and uses euros when there isn't one, so a package price in any other
        // currency would be wrong
        if (!in_array($currency, ['', 'EUR', 'GBP', 'USD', 'CNY'], true)) {
            $currency = '';
            $value = $parcelContents ? $value : 0;
        }

        $customsInfo = [
            'parcelValue' => $value > 0 ? (int)$value : null,
            'contentDescription' => $this->_truncate($package->getDescription() ?: $package->getContent() ?: ($package->isDocument() ? 'Documents' : 'Goods'), 50),
            'shipmentType' => $package->isDocument() ? 'DOCUMENTS' : 'OTHER',
            'parcelReturnInstructions' => 'RTS',
            'privateAddress' => $shipment->getTo()->getCompanyName() === '' ? 'true' : 'false',
            'currency' => $currency !== '' ? $currency : null,
        ];

        foreach ((array)($options['customsInfo'] ?? []) as $key => $optionValue) {
            if (array_key_exists($key, $customsInfo) || in_array($key, ['amtPostagePaidByAddresse'], true)) {
                $customsInfo[$key] = is_bool($optionValue) ? ($optionValue ? 'true' : 'false') : $optionValue;
            }
        }

        $result = [];

        // The schema sets the order of these fields
        foreach (['parcelValue', 'contentDescription', 'shipmentType', 'parcelReturnInstructions', 'privateAddress', 'currency', 'amtPostagePaidByAddresse'] as $key) {
            $result['international:' . $key] = $customsInfo[$key] ?? null;
        }

        return $this->_filter($result);
    }

    /**
     * The `parcelContents` label option, a list of items with bpost's field names, for shipments outside Europe.
     */
    private function _getParcelContents(mixed $items): array
    {
        $parcelContents = [];

        foreach (is_array($items) ? $items : [] as $item) {
            if (!is_array($item)) {
                continue;
            }

            $parcelContents[] = [
                'international:numberOfItemType' => (int)($item['numberOfItemType'] ?? 1),
                'international:valueOfItem' => (int)($item['valueOfItem'] ?? 0),
                'international:itemDescription' => $this->_truncate((string)($item['itemDescription'] ?? ''), 30),
                'international:nettoWeight' => (int)($item['nettoWeight'] ?? 0),
                'international:hsTariffCode' => preg_replace('/\D/', '', (string)($item['hsTariffCode'] ?? '')),
                'international:originOfGoods' => strtoupper((string)($item['originOfGoods'] ?? '')),
            ];
        }

        // bpost takes up to 10 items for each parcel
        return array_slice($parcelContents, 0, 10);
    }

    private function _getParty(Address $address): array
    {
        return $this->_filter([
            'common:name' => $this->_getName($address),
            'common:company' => $this->_truncate($address->getCompanyName(), 40),
            'common:address' => $this->_getAddress($address),
            'common:emailAddress' => $this->_getEmail($address),
            'common:phoneNumber' => $this->_truncate($address->getPhone(), 20),
        ]);
    }

    private function _getAddress(Address $address): array
    {
        [$street, $number, $box] = $this->_splitStreet($address->getStreet1(), $address->getStreet2());
        $street2 = trim($address->getStreet2());

        return $this->_filter([
            'common:streetName' => $this->_truncate($street, 40),
            // The second line is sent when it wasn't read as the house number
            'common:addressLineTwo' => $street2 !== '' && $street2 !== $number ? $this->_truncate($street2, 40) : '',
            'common:number' => $this->_truncate($number, 8),
            'common:box' => $this->_truncate($box, 8),
            'common:postalCode' => $this->_truncate($address->getPostalCode(), 8),
            'common:locality' => $this->_truncate($address->getCity(), 40),
            'common:countryCode' => strtoupper($address->getCountryCode()),
        ]);
    }

    /**
     * A pickup point's address, from the street and number GeoLocator gives when the point came from
     * `getPickupPoints()`, or else read from its address.
     */
    private function _getPickupPointAddress(PickupPoint $pickupPoint): array
    {
        $address = $pickupPoint->getAddress() ?? new Address();
        $record = Arr::get($pickupPoint->getResponse(), 'Record', []);
        $record = is_array($record) ? $record : [];

        if ($this->_getString($record, 'Street') !== '') {
            $street = $this->_getString($record, 'Street');
            $number = $this->_getString($record, 'Number');
            $box = $this->_getString($record, 'BoxNumber');
        } else {
            [$street, $number, $box] = $this->_splitStreet($address->getStreet1(), $address->getStreet2());
        }

        return $this->_filter([
            'common:streetName' => $this->_truncate($street, 40),
            'common:number' => $this->_truncate($number, 8),
            'common:box' => $this->_truncate($box, 8),
            'common:postalCode' => $this->_truncate($address->getPostalCode(), 8),
            'common:locality' => $this->_truncate($address->getCity(), 40),
            'common:countryCode' => strtoupper($address->getCountryCode() ?: 'BE'),
        ]);
    }

    /**
     * Pickup point services need the point's name and address, which bpost prints on the label, and parcel lockers
     * need the customer's email address, where bpost sends the code to open the locker.
     */
    private function _validatePickupPoint(?PickupPoint $pickupPoint, string $serviceCode, Address $to): ?string
    {
        $name = self::getServiceCodes()[$serviceCode];

        if (!$pickupPoint) {
            return $name . ' labels need the customer’s chosen pickup point as the `pickupPoint` label option.';
        }

        if (!preg_match('/^[0-9A-Z_]{1,20}$/', $pickupPoint->getId())) {
            return 'bpost pickup point IDs are up to 20 digits, capital letters or underscores, but the `pickupPoint` label option is “' . $pickupPoint->getId() . '”.';
        }

        $address = $pickupPoint->getAddress();

        if (!$pickupPoint->getName() || !$address || $address->getStreet1() === '' || $address->getPostalCode() === '' || $address->getCity() === '') {
            return $name . ' labels need the pickup point’s name and address, so pass the point from `getPickupPoints()` as the `pickupPoint` label option.';
        }

        if ($serviceCode === 'BPACK_247' && $this->_getEmail($to) === '') {
            return $name . ' labels need the customer’s email address, where bpost sends the code for the parcel locker.';
        }

        return null;
    }

    private function _getLabel(mixed $labelData, Rate $rate, string $reference): ?Label
    {
        if (!is_array($labelData)) {
            return null;
        }

        $barcodes = [];

        foreach ($this->_toList(Arr::get($labelData, 'barcodeWithReference')) as $barcodeWithReference) {
            if (is_array($barcodeWithReference) && ($barcode = $this->_getString($barcodeWithReference, 'barcode')) !== '') {
                $barcodes[] = $barcode;
            }
        }

        foreach ($this->_toList(Arr::get($labelData, 'barcode')) as $barcode) {
            if (is_scalar($barcode) && trim((string)$barcode) !== '') {
                $barcodes[] = trim((string)$barcode);
            }
        }

        $zplCode = $this->_getString($labelData, 'zplCode');
        $bytes = preg_replace('/\s+/', '', $this->_getString($labelData, 'bytes'));
        $labelContent = $zplCode !== '' ? base64_encode($zplCode) : $bytes;

        if ($labelContent === '') {
            return null;
        }

        // Return labels, which `withReturnLabels` adds, have barcodes ending in 050
        $returnBarcodes = array_values(array_filter($barcodes, fn($barcode) => str_ends_with($barcode, '050')));
        $trackingNumbers = array_values(array_diff($barcodes, $returnBarcodes));
        $mimeType = $this->_getString($labelData, 'mimeType');

        return new Label([
            'carrier' => $this,
            'response' => array_replace(Arr::except($labelData, ['bytes', 'zplCode']), [
                'reference' => $reference,
                'trackingNumbers' => $trackingNumbers,
                'returnTrackingNumbers' => $returnBarcodes,
            ]),
            'rate' => $rate,
            'trackingNumber' => $trackingNumbers[0] ?? ($barcodes[0] ?? ''),
            'labelId' => $trackingNumbers[0] ?? ($barcodes[0] ?? ''),
            'labelData' => $labelContent,
            'labelMime' => $this->getLabelMime(match (true) {
                $zplCode !== '', $mimeType === 'text/zpl' => 'zpl',
                $mimeType === 'image/png' => 'png',
                default => 'pdf',
            }),
        ]);
    }

    private function _getTracking(array $data, string $trackingNumber): Tracking
    {
        $states = [];

        foreach ($this->_toList(Arr::get($data, 'stateInfo')) as $stateInfo) {
            if (is_array($stateInfo)) {
                $states[] = $stateInfo;
            }
        }

        // bpost lists events oldest first
        usort($states, fn(array $a, array $b) => strcmp($this->_getString($a, 'time'), $this->_getString($b, 'time')));

        $details = array_reverse(array_map(function(array $stateInfo) {
            $time = $this->_getString($stateInfo, 'time');

            return new TrackingDetail([
                'description' => $this->_getString($stateInfo, 'stateDescription') ?: null,
                'date' => $time !== '' ? $time : null,
                'status' => $this->_mapTrackingStatus($this->_getString($stateInfo, 'stateCode'), $this->_getString($stateInfo, 'stateDescription')),
                'statusDetail' => $this->_getString($stateInfo, 'stateCode') ?: null,
            ]);
        }, $states));

        $latest = $states ? end($states) : [];
        $weight = $this->_getString($data, 'itemDetail.weightInGrams');

        return new Tracking([
            'carrier' => $this,
            'response' => $data,
            'trackingNumber' => $this->_getString($data, 'itemCode') ?: $trackingNumber,
            'status' => $latest ? $this->_mapTrackingStatus($this->_getString($latest, 'stateCode'), $this->_getString($latest, 'stateDescription')) : Tracking::STATUS_UNKNOWN,
            'statusDetail' => $latest ? ($this->_getString($latest, 'stateDescription') ?: null) : null,
            'weight' => $weight !== '' ? $weight : null,
            'weightUnit' => $weight !== '' ? 'g' : null,
            'details' => $details,
        ]);
    }

    /**
     * bpost's status codes, from section E.6.2 of its integration manual. Some codes cover several events, which
     * their description tells apart, such as T03 for a parcel arriving at a pickup point or being collected there.
     */
    private function _mapTrackingStatus(string $code, string $description): string
    {
        $code = strtoupper(trim($code));
        $description = strtolower($description);

        if ($code === 'T03') {
            return match (true) {
                str_contains($description, 'deliveredtoreceiver') => Tracking::STATUS_DELIVERED,
                str_contains($description, 'refused'), str_contains($description, 'notpickedup') => Tracking::STATUS_FAILURE,
                default => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            };
        }

        return match (true) {
            $code === 'Z01' => Tracking::STATUS_PRE_TRANSIT,
            $code === 'L00' => Tracking::STATUS_OUT_FOR_DELIVERY,
            in_array($code, ['N07', 'N74', 'N92'], true) => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            $code === 'I58', str_starts_with($code, 'U') => Tracking::STATUS_DELIVERED,
            // S codes are a parcel delivered back to the sender
            in_array($code, ['B11', 'B18', 'B28'], true), str_starts_with($code, 'S') => Tracking::STATUS_RETURN_TO_SENDER,
            in_array($code, ['N02', 'N04', 'N14'], true) => Tracking::STATUS_IN_TRANSIT,
            str_starts_with($code, 'B'), str_starts_with($code, 'N') => Tracking::STATUS_FAILURE,
            (bool)preg_match('/^[ACIPRT]\d/', $code) => Tracking::STATUS_IN_TRANSIT,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    private function _getPickupPoint(array $record, array $poi, string $countryCode): PickupPoint
    {
        $type = (int)$this->_getString($record, 'Type');
        $street = trim(implode(' ', array_filter([$this->_getString($record, 'Street'), $this->_getString($record, 'Number')])));
        $distance = $this->_getString($poi, 'Distance');
        $latitude = $this->_getString($record, 'Latitude');
        $longitude = $this->_getString($record, 'Longitude');

        return new PickupPoint([
            'carrier' => $this,
            'response' => $poi,
            'id' => $this->_getString($record, 'Id'),
            'name' => $this->_getString($record, 'Name') ?: null,
            'type' => match ($type) {
                self::POINT_TYPE_POST_OFFICE => PickupPoint::TYPE_POST_OFFICE,
                self::POINT_TYPE_PARCEL_LOCKER => PickupPoint::TYPE_LOCKER,
                default => PickupPoint::TYPE_SHOP,
            },
            'address' => [
                'companyName' => $this->_getString($record, 'Name'),
                'street1' => $street,
                'street2' => $this->_getString($record, 'BoxNumber'),
                'city' => $this->_getString($record, 'City'),
                'postalCode' => $this->_getString($record, 'Zip'),
                'countryCode' => strtoupper($this->_getString($record, 'Country') ?: $countryCode),
            ],
            'latitude' => is_numeric($latitude) ? (float)$latitude : null,
            'longitude' => is_numeric($longitude) ? (float)$longitude : null,
            // GeoLocator gives the distance in metres
            'distance' => is_numeric($distance) ? (int)round((float)$distance) : null,
            'openingHours' => $this->_getOpeningHours(Arr::get($record, 'Hours', [])),
        ]);
    }

    private function _getOpeningHours(mixed $hours): array
    {
        $openingHours = [];
        $days = ['Monday' => 1, 'Tuesday' => 2, 'Wednesday' => 3, 'Thursday' => 4, 'Friday' => 5, 'Saturday' => 6, 'Sunday' => 7];

        if (!is_array($hours)) {
            return [];
        }

        foreach ($days as $dayName => $day) {
            $times = $hours[$dayName] ?? null;

            if (!is_array($times)) {
                continue;
            }

            // Each day has a morning and an afternoon period, and a point open all day only uses the morning one
            foreach ([['AMOpen', 'AMClose'], ['PMOpen', 'PMClose']] as [$openKey, $closeKey]) {
                $open = $this->_formatTime($this->_getString($times, $openKey));
                $close = $this->_formatTime($this->_getString($times, $closeKey));

                if ($open && $close) {
                    $openingHours[] = [
                        'day' => $day,
                        'open' => $open,
                        'close' => $close,
                    ];
                }
            }
        }

        return $openingHours;
    }

    /**
     * The GeoLocator point types to search for, from the `type` option, or the points the `service` option delivers
     * to. Without either, every point a bpost service delivers to in Belgium, or post points elsewhere.
     */
    private function _getPointType(array $options, string $countryCode): int
    {
        if (isset($options['type']) && (int)$options['type'] > 0) {
            return (int)$options['type'];
        }

        $national = self::POINT_TYPE_POST_OFFICE | self::POINT_TYPE_POST_POINT | self::POINT_TYPE_PARCEL_POINT;

        return match ((string)($options['service'] ?? '')) {
            'BPACK_AT_BPOST' => $national,
            'BPACK_247' => self::POINT_TYPE_PARCEL_LOCKER,
            'BPACK_AT_BPOST_INTERNATIONAL' => self::POINT_TYPE_POST_POINT,
            default => $countryCode === 'BE' ? $national | self::POINT_TYPE_PARCEL_LOCKER : self::POINT_TYPE_POST_POINT,
        };
    }

    private function _getGeoLocatorLanguage(array $options): string
    {
        $language = strtoupper((string)($options['language'] ?? $this->language));

        // GeoLocator answers in Dutch or French
        return $language === 'FR' ? 'FR' : 'NL';
    }

    /**
     * Shipping Manager and Track & Trace report a failed request as XML: a `businessException` or `systemException`
     * with a message, or an `invalidSelection` listing errors. Errors from the web server in front of them are text.
     */
    private function _processShippingManagerResponse(Response $response, string $operation): array
    {
        $isError = (bool)$response->getErrorMessage();
        $data = $this->_parseXml($response, !$isError);
        $statusCode = $response->getResponse() ? $response->getStatusCode() : null;

        $messages = [];

        if ($isError || isset($data['error']) || isset($data['message'])) {
            foreach (array_merge($this->_toList($data['message'] ?? null), $this->_toList($data['error'] ?? null)) as $message) {
                if (is_scalar($message) && ($message = trim((string)preg_replace('/\s+/', ' ', (string)$message))) !== '') {
                    $messages[] = $message;
                }
            }
        }

        // A plain text error, such as for an unknown order
        if ($isError && !$messages && !$data) {
            $text = trim((string)preg_replace('/\s+/', ' ', strip_tags($response->getContent())));

            if ($text !== '' && mb_strlen($text) <= 300) {
                $messages[] = $text;
            }
        }

        $code = $this->_getString($data, 'code');

        foreach ($messages as $message) {
            $data['__errors'][] = $message;

            $data['__failures'][] = $this->createFailure($operation, [
                'category' => in_array($statusCode, [401, 403], true) ? Failure::CATEGORY_AUTHENTICATION : Failure::CATEGORY_CARRIER,
                'code' => $code !== '' ? $code : null,
                'message' => $message,
                'statusCode' => $statusCode,
            ]);
        }

        return $data;
    }

    /**
     * GeoLocator reports a failed search as a `TaxipostLocator` document of the `TaxipostLocatorError` type.
     */
    private function _processGeoLocatorResponse(Response $response): array
    {
        $isError = (bool)$response->getErrorMessage();
        $data = $this->_parseXml($response, !$isError);

        if (strcasecmp((string)($data['@type'] ?? ''), 'TaxipostLocatorError') === 0) {
            $message = $this->_getString($data, 'txt') ?: $this->_getString($data, 'Txt') ?: 'bpost couldn’t search for pickup points.';
            $code = $this->_getString($data, 'status') ?: $this->_getString($data, 'Status');

            $data['__errors'][] = $message;

            $data['__failures'][] = $this->createFailure(Failure::OPERATION_PICKUP_POINTS, [
                'category' => Failure::CATEGORY_CARRIER,
                'code' => $code !== '' ? $code : null,
                'message' => $message,
                'statusCode' => $response->getResponse() ? $response->getStatusCode() : null,
            ]);
        }

        return $data;
    }

    /**
     * The response's XML as an array, with namespace prefixes removed from element names. A body that isn't XML is a
     * parse error, unless the request already failed.
     */
    private function _parseXml(Response $response, bool $reportParseError): array
    {
        $content = $response->getContent();

        if (trim($content) === '') {
            return [];
        }

        try {
            $data = Xml::getXmlEncoder()->decode($content, 'xml', ['xml_type_cast_attributes' => false]);
        } catch (Throwable $exception) {
            if ($reportParseError) {
                $response->setParseError("Unable to parse the XML response: {$exception->getMessage()}");
            }

            return [];
        }

        return is_array($data) ? $this->_removePrefixes($data) : [];
    }

    private function _removePrefixes(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($key)) {
                if (str_starts_with($key, '@xmlns')) {
                    continue;
                }

                $prefix = str_starts_with($key, '@') ? '@' : '';
                $name = ltrim($key, '@');
                $key = $prefix . (str_contains($name, ':') ? substr($name, strpos($name, ':') + 1) : $name);
            }

            $result[$key] = is_array($value) ? $this->_removePrefixes($value) : $value;
        }

        return $result;
    }

    /**
     * Writes an element and its children as XML. Keys are prefixed element names, `@` keys are attributes, lists
     * repeat an element, `true` is an empty element, and `null` leaves it out.
     */
    private function _toXml(string $rootName, array $data): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->createElementNS(self::NAMESPACES['tns'], $rootName);
        $document->appendChild($root);

        // Every namespace is declared on the root, so the elements inside don't repeat them
        foreach (self::NAMESPACES as $prefix => $namespace) {
            $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:' . $prefix, $namespace);
        }

        $this->_appendXml($document, $root, $data);

        // Elements created on their own declare their namespace again, which reloading cleans up
        $clean = new DOMDocument('1.0', 'UTF-8');
        $clean->loadXML((string)$document->saveXML(), LIBXML_NSCLEAN);

        return (string)$clean->saveXML();
    }

    private function _appendXml(DOMDocument $document, DOMElement $parent, array $data): void
    {
        foreach ($data as $key => $value) {
            $key = (string)$key;

            if (str_starts_with($key, '@')) {
                $parent->setAttribute(substr($key, 1), (string)$value);

                continue;
            }

            $prefix = (string)strstr($key, ':', true);
            $values = is_array($value) && $this->_isList($value) ? $value : [$value];

            foreach ($values as $item) {
                if ($item === null || $item === false) {
                    continue;
                }

                $element = $document->createElementNS(self::NAMESPACES[$prefix] ?? self::NAMESPACES['tns'], $key);

                if (is_array($item)) {
                    $this->_appendXml($document, $element, $item);
                } elseif ($item !== true) {
                    $element->appendChild($document->createTextNode((string)$item));
                }

                $parent->appendChild($element);
            }
        }
    }

    private function _isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * Removes empty values, keeping `0`.
     */
    private function _filter(array $data): array
    {
        return array_filter($data, fn($value) => $value !== null && $value !== '' && $value !== []);
    }

    private function _toList(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        return is_array($value) && $this->_isList($value) ? $value : [$value];
    }

    private function _getString(array $data, string $key): string
    {
        $value = Arr::get($data, $key);

        // An empty element is read as an empty array or a value under `#`
        if (is_array($value)) {
            $value = $value['#'] ?? '';
        }

        return is_scalar($value) ? trim((string)$value) : '';
    }

    /**
     * Splits a street line into the street, house number and box (bus or boîte) number bpost takes separately, such
     * as "Rue de la Loi 16 bte 3" or "Kerkstraat 12/3". When the first line has no number, a short second line with a
     * digit is used as the house number.
     */
    private function _splitStreet(string $street1, string $street2): array
    {
        $street = trim($street1);
        $number = '\d+\s*[a-zA-Z]?(?:\s*-\s*\d+\s*[a-zA-Z]?)?';
        $box = '(?:\s*(?:\/|\s(?:bus|bte|boîte|boite|box|b\.))\s*([a-zA-Z0-9]{1,8}))?';

        if (preg_match('/^(.+?)[\s,]+(' . $number . ')' . $box . '$/iu', $street, $matches)) {
            return [trim($matches[1], ' ,'), preg_replace('/\s+/', '', $matches[2]), $matches[3] ?? ''];
        }

        if (preg_match('/^(' . $number . ')[\s,]+(.+)$/u', $street, $matches)) {
            return [trim($matches[2], ' ,'), preg_replace('/\s+/', '', $matches[1]), ''];
        }

        $line2 = trim($street2);

        if ($line2 !== '' && mb_strlen($line2) <= 8 && preg_match('/\d/', $line2)) {
            return [$street, $line2, ''];
        }

        return [$street, '', ''];
    }

    private function _getName(Address $address): string
    {
        $name = trim($address->getFullName()) ?: $address->getCompanyName();

        return $this->_truncate($name, 40);
    }

    /**
     * The address's email, left out when it's longer than bpost allows.
     */
    private function _getEmail(Address $address): string
    {
        $email = trim($address->getEmail());

        return mb_strlen($email) <= 50 ? $email : '';
    }

    private function _getWeight(Package $package): int
    {
        // Weights are whole grams
        return max(1, (int)ceil((float)$package->getWeight(3)));
    }

    /**
     * A reference for the Shipping Manager order. bpost adds boxes to an existing order with the same reference, so
     * each shipment gets its own: the first package's reference with the time, or the time alone.
     */
    private function _generateReference(array $packages): string
    {
        $prefix = '';

        foreach ($packages as $package) {
            if ($package->getReference() !== '') {
                $prefix = mb_substr($package->getReference(), 0, 60) . '-';

                break;
            }
        }

        return $prefix . (new DateTime())->format('YmdHis') . '-' . bin2hex(random_bytes(3));
    }

    private function _formatDate(mixed $date): ?string
    {
        if ($date instanceof DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        return $date ? (string)$date : null;
    }

    private function _formatTime(string $time): ?string
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})/', $time, $matches)) {
            return null;
        }

        return sprintf('%02d:%s', $matches[1], $matches[2]);
    }

    private function _truncate(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length);
    }
}
