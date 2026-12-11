<?php
namespace verbb\shippy\carriers;

use Illuminate\Support\Arr;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\HttpClient;
use verbb\shippy\models\Label;
use verbb\shippy\models\LabelResponse;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Request;
use verbb\shippy\models\Response;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\models\TrackingDetail;
use verbb\shippy\models\TrackingResponse;

class AustraliaPost extends AbstractCarrier
{
    // Constants
    // =========================================================================

    private const TRACKING_IDS_PER_REQUEST = 10;
    private const FROM_NAME_LENGTH = 40;
    private const TO_NAME_LENGTH = 35;
    private const BUSINESS_NAME_LENGTH = 40;

    // StarTrack calls these unit types. Contracts can allow others
    private const STAR_TRACK_PACKAGING_TYPES = ['CTN', 'PAL', 'SAT', 'BAG', 'ENV', 'ITM', 'JIF', 'SKI'];

    // Print groups and the layouts Australia Post accepts for each, by label format. A layout that isn't valid for
    // a group fails the whole label request. Each group's first A6 layout is the one Australia Post documents for it,
    // and Startrack Courier and On Demand have no ZPL labels.
    private const LABEL_GROUP_LAYOUTS = [
        'PDF' => [
            'Parcel Post' => ['A4-1pp', 'A4-3pp', 'A4-4pp', 'THERMAL-LABEL-A6-1PP', 'A6-1pp'],
            'Express Post' => ['A4-1pp', 'A4-3pp', 'A4-4pp', 'THERMAL-LABEL-A6-1PP', 'A6-1pp'],
            'International' => ['A4-1pp', 'A4-4pp', 'THERMAL-LABEL-A6-1PP'],
            'Commercial' => ['A4-1pp', 'A4-4pp', 'THERMAL-LABEL-A6-1PP', 'A6-1pp'],
            'StarTrack' => ['A4-1pp', 'A4-2pp', 'A4-4pp', 'A6-1pp', 'A4-1pp landscape', 'A4-2pp landscape', 'THERMAL-LABEL-A6-1PP'],
            'Startrack Courier' => ['A4-1pp', 'A4-4pp', 'A6-1pp', 'THERMAL-LABEL-A6-1PP'],
            'On Demand' => ['A4-1pp', 'A4-4pp', 'A6-1pp', 'THERMAL-LABEL-A6-1PP'],
        ],
        'ZPL' => [
            'Parcel Post' => ['THERMAL-LABEL-A6-1PP', 'A6-1pp'],
            'Express Post' => ['THERMAL-LABEL-A6-1PP', 'A6-1pp'],
            'International' => ['THERMAL-LABEL-A6-1PP'],
            'Commercial' => ['THERMAL-LABEL-A6-1PP', 'A6-1pp'],
            'StarTrack' => ['A6-1pp', 'THERMAL-LABEL-A6-1PP'],
        ],
    ];


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Australia Post';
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

    public static function isDomestic(string $countryCode): bool
    {
        return $countryCode === 'AU';
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return "https://auspost.com.au/track/track.html?id={$trackingNumber}";
    }

    public static function getServiceCodes(): array
    {
        return [
            'AU' => [
                // Domestic - Parcel
                'AUS_PARCEL_REGULAR' => 'Parcel Post',
                'AUS_PARCEL_REGULAR_SATCHEL_SMALL' => 'Parcel Post Small Satchel',
                'AUS_PARCEL_REGULAR_SATCHEL_MEDIUM' => 'Parcel Post Medium Satchel',
                'AUS_PARCEL_REGULAR_SATCHEL_LARGE' => 'Parcel Post Large Satchel',
                'AUS_PARCEL_REGULAR_SATCHEL_EXTRA_LARGE' => 'Parcel Post Extra Large Satchel',
                'AUS_PARCEL_REGULAR_PACKAGE_SMALL' => 'Parcel Post Small Package',
                'AUS_PARCEL_REGULAR_PACKAGE_MEDIUM' => 'Parcel Post Medium Package',
                'AUS_PARCEL_REGULAR_PACKAGE_LARGE' => 'Parcel Post Large Package',
                'AUS_PARCEL_REGULAR_PACKAGE_EXTRA_LARGE' => 'Parcel Post Extra Large Package',
                'AUS_PARCEL_EXPRESS' => 'Express Post',
                'AUS_PARCEL_EXPRESS_SATCHEL_SMALL' => 'Express Post Small Satchel',
                'AUS_PARCEL_EXPRESS_SATCHEL_MEDIUM' => 'Express Post Medium Satchel',
                'AUS_PARCEL_EXPRESS_SATCHEL_LARGE' => 'Express Post Large Satchel',
                'AUS_PARCEL_EXPRESS_SATCHEL_EXTRA_LARGE' => 'Express Post Extra Large Satchel',
                'AUS_PARCEL_EXPRESS_PACKAGE_SMALL' => 'Express Post Small Package',
                'AUS_PARCEL_EXPRESS_PACKAGE_MEDIUM' => 'Express Post Medium Package',
                'AUS_PARCEL_EXPRESS_PACKAGE_LARGE' => 'Express Post Large Package',
                'AUS_PARCEL_EXPRESS_PACKAGE_EXTRA_LARGE' => 'Express Post Extra Large Package',
                'AUS_PARCEL_COURIER' => 'Courier Post',
                'AUS_PARCEL_COURIER_SATCHEL_MEDIUM' => 'Courier Post Assessed Medium Satchel',

                // Domestic - StarTrack, on a StarTrack Shipping and Tracking contract
                'EXP' => 'StarTrack Road Express',
                'PRM' => 'StarTrack Premium',
                'FPP' => 'StarTrack Fixed Price Premium',

                // Domestic - Letter
                'AUS_LETTER_REGULAR_SMALL' => 'Letter Regular Small',
                'AUS_LETTER_REGULAR_MEDIUM' => 'Letter Regular Medium',
                'AUS_LETTER_REGULAR_LARGE' => 'Letter Regular Large',
                'AUS_LETTER_REGULAR_LARGE_125' => 'Letter Regular Large (125g)',
                'AUS_LETTER_REGULAR_LARGE_250' => 'Letter Regular Large (250g)',
                'AUS_LETTER_REGULAR_LARGE_500' => 'Letter Regular Large (500g)',
                'AUS_LETTER_EXPRESS_SMALL' => 'Letter Express Small',
                'AUS_LETTER_EXPRESS_MEDIUM' => 'Letter Express Medium',
                'AUS_LETTER_EXPRESS_LARGE' => 'Letter Express Large',
                'AUS_LETTER_EXPRESS_LARGE_125' => 'Letter Express Large (125g)',
                'AUS_LETTER_EXPRESS_LARGE_250' => 'Letter Express Large (250g)',
                'AUS_LETTER_EXPRESS_LARGE_500' => 'Letter Express Large (500g)',
                'AUS_LETTER_PRIORITY_SMALL' => 'Letter Priority Small',
                'AUS_LETTER_PRIORITY_MEDIUM' => 'Letter Priority Medium',
                'AUS_LETTER_PRIORITY_LARGE' => 'Letter Priority Large',
                'AUS_LETTER_PRIORITY_LARGE_125' => 'Letter Priority Large (125g)',
                'AUS_LETTER_PRIORITY_LARGE_250' => 'Letter Priority Large (250g)',
                'AUS_LETTER_PRIORITY_LARGE_500' => 'Letter Priority Large (500g)',
            ],

            'international' => [
                // International - Parcel
                'INT_PARCEL_STD_OWN_PACKAGING' => 'International Standard',
                'INT_PARCEL_EXP_OWN_PACKAGING' => 'International Express',
                'INT_PARCEL_COR_OWN_PACKAGING' => 'International Courier',
                'INT_PARCEL_AIR_OWN_PACKAGING' => 'International Economy Air',
                'INT_PARCEL_SEA_OWN_PACKAGING' => 'International Economy Sea',

                // International - Letter
                'INT_LETTER_REG_SMALL_ENVELOPE' => 'International Letter DL',
                'INT_LETTER_REG_LARGE_ENVELOPE' => 'International Letter B4',
                'INT_LETTER_EXP_OWN_PACKAGING' => 'International Letter Express',
                'INT_LETTER_COR_OWN_PACKAGING' => 'International Letter Courier',
                'INT_LETTER_AIR_OWN_PACKAGING_LIGHT' => 'International Letter Air Light',
                'INT_LETTER_AIR_OWN_PACKAGING_MEDIUM' => 'International Letter Air Medium',
                'INT_LETTER_AIR_OWN_PACKAGING_HEAVY' => 'International Letter Air Heavy',
            ],
        ];
    }


    // Properties
    // =========================================================================

    protected ?string $apiKey = null;
    protected ?string $password = null;
    protected ?string $accountNumber = null;
    protected bool $useShipmentPrices = false;
    protected bool $isStarTrack = false;
    protected string $starTrackPackagingType = 'CTN';

    protected array $pickupMethods = [
        'Daily Pickup' => '01',
        'Customer Counter' => '03',
        'One Time Pickup' => '06',
        'On Call Air Pickup' => '07',
        'Letter Center' => '19',
        'Air Service Center' => '20',
    ];

    protected array $packagingTypes = [
        'Unknown' => '00',
        'UPS Letter' => '01',
        'Customer Package' => '02',
        'UPS Tube' => '03',
        'UPS Pak' => '04',
        'UPS Express Box' => '21',
        'UPS 25kg Box' => '24',
        'UPS 10kg Box' => '25',
    ];


    // Public Methods
    // =========================================================================

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): AustraliaPost
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): AustraliaPost
    {
        $this->password = $password;

        return $this;
    }

    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): AustraliaPost
    {
        $this->accountNumber = $accountNumber;

        return $this;
    }

    public function getUseShipmentPrices(): bool
    {
        return $this->useShipmentPrices;
    }

    /**
     * Quotes Shipping and Tracking rates with Get Shipment Price, which returns the total Australia Post charges for
     * the shipment, including surcharges such as fuel. Get Item Prices, the default, prices each item without them.
     */
    public function setUseShipmentPrices(bool $useShipmentPrices): AustraliaPost
    {
        $this->useShipmentPrices = $useShipmentPrices;

        return $this;
    }

    public function isStarTrack(): bool
    {
        return $this->isStarTrack;
    }

    /**
     * Marks the account number as a StarTrack account, so its contract's StarTrack products can be quoted and
     * booked. StarTrack rates always use Get Shipment Price, and StarTrack items need a packaging type.
     */
    public function setIsStarTrack(bool $isStarTrack): AustraliaPost
    {
        $this->isStarTrack = $isStarTrack;

        return $this;
    }

    public function getStarTrackPackagingType(): string
    {
        return $this->starTrackPackagingType;
    }

    /**
     * The packaging type (StarTrack's unit type) sent for StarTrack items whose package type isn't one of
     * StarTrack's own, such as `CTN` for a carton or `SAT` for a satchel.
     */
    public function setStarTrackPackagingType(string $starTrackPackagingType): AustraliaPost
    {
        $this->starTrackPackagingType = $starTrackPackagingType;

        return $this;
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        // If using the Shipping & Tracking API, it's a whole other API structure.
        if ($this->accountNumber) {
            $this->validate('apiKey', 'password', 'accountNumber');

            [$data, $rates] = $this->_getShippingRates($shipment);
        } else {
            $this->validate('apiKey');

            $isDomestic = self::isDomestic((string)$shipment->getTo()->getCountryCode());
            $responses = [];
            $prices = [];

            // The calculator quotes a single parcel, so each package is quoted on its own
            foreach ($shipment->getPackagesForCarrier($this) as $package) {
                if ($isDomestic) {
                    $endpoint = 'postage/parcel/domestic/service.json';

                    $payload = [
                        'from_postcode' => $shipment->getFrom()->getPostalCode(),
                        'to_postcode' => $shipment->getTo()->getPostalCode(),
                        'length' => $package->getLength(1),
                        'width' => $package->getWidth(1),
                        'height' => $package->getHeight(1),
                        'weight' => $package->getWeight(1),
                    ];
                } else {
                    $endpoint = 'postage/parcel/international/service.json';

                    $payload = [
                        'country_code' => $shipment->getTo()->getCountryCode(),
                        'weight' => $package->getWeight(1),
                    ];
                }

                $request = new Request([
                    'httpClient' => $this->getRatesHttpClient(),
                    'method' => 'GET',
                    'endpoint' => $endpoint,
                    'payload' => [
                        'query' => $payload,
                    ],
                ]);

                $packageData = $this->fetchRates($request, function(Response $response) {
                    return $this->_addCarrierErrors($response, Failure::OPERATION_RATES);
                });

                $responses[] = $packageData;

                $services = Arr::get($packageData, 'services.service', []) ?? [];

                // Normalise the services from AusPost to ensure we're always dealing with a collection
                if ($services && !isset($services[0])) {
                    $services = [$services];
                }

                foreach ($services as $service) {
                    $prices[(string)Arr::get($service, 'code', '')][] = $service;
                }
            }

            // The first package's response, as a single-package shipment has always returned, with every package's errors
            $data = Arr::except($responses[0] ?? [], ['__errors', '__failures']);

            foreach ($responses as $packageData) {
                $data = $this->mergeResponseErrors($data, $packageData);
            }

            $rates = $this->_createRates($shipment, $prices, count($responses), 'price', 'name');
        }

        return new RateResponse([
            'response' => $data,
            'rates' => $rates,
        ]);
    }

    /**
     * @throws InvalidRequestException
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('apiKey');

        // Tracking uses the Shipping and Tracking API, which needs all of its credentials. A Postage Assessment
        // Calculator key alone is reported as a configuration failure, instead of throwing where it used not to.
        if (!$this->_hasShippingCredentials()) {
            return new TrackingResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_TRACKING, 'Australia Post tracking needs the Shipping and Tracking API key, password and account number.'),
            ]);
        }

        $trackingNumbers = array_map(function($trackingNumber) {
            return str_replace(' ', '', (string)$trackingNumber);
        }, array_values($trackingNumbers));

        $responses = [];
        $results = [];

        // Australia Post accepts up to 10 tracking numbers in each request
        foreach (array_chunk($trackingNumbers, self::TRACKING_IDS_PER_REQUEST) as $chunk) {
            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'shipping/v1/track',
                'payload' => [
                    'query' => [
                        'tracking_ids' => implode(',', $chunk),
                    ],
                ],
            ]);

            $chunkData = $this->fetchTracking($request, function(Response $response) {
                return $this->_addCarrierErrors($response, Failure::OPERATION_TRACKING);
            });

            $responses[implode(',', $chunk)] = $chunkData;
            $results = array_merge($results, Arr::get($chunkData, 'tracking_results', []) ?? []);
        }

        $data = $this->combineTrackingResponses($responses);

        if (count($responses) > 1) {
            $data['tracking_results'] = $results;
        }

        $tracking = [];

        foreach ($results as $result) {
            $trackingNumber = Arr::get($result, 'tracking_id', '');
            $errorCode = Arr::get($result, 'errors.0.code', '');

            $status = $this->_getTrackingResultStatus($result);

            if ($errorCode) {
                $status = $this->_mapTrackingErrorStatus($errorCode);
            }

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => $result,
                'trackingNumber' => $trackingNumber,
                'status' => $status,
                'estimatedDelivery' => null,
                'details' => array_map(function($detail) {
                    return new TrackingDetail([
                        'location' => Arr::get($detail, 'location', ''),
                        'description' => Arr::get($detail, 'description', ''),
                        'date' => Arr::get($detail, 'date', ''),
                    ]);
                }, $this->_getTrackingResultEvents($result)),
                'errors' => array_map(function($error) {
                    return [
                        'errorCode' => Arr::get($error, 'code', ''),
                        // Australia Post's own example of an unknown tracking number has a name and no message
                        'description' => Arr::get($error, 'message') ?: Arr::get($error, 'name', ''),
                    ];
                }, Arr::get($result, 'errors', []) ?? []),
            ]);
        }

        return new TrackingResponse([
            'response' => $data,
            'tracking' => $tracking,
        ]);
    }

    /**
     * @throws InvalidRequestException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('apiKey', 'password', 'accountNumber');
        $options = $this->resolveLabelOptions($options);

        $shipmentPayload = [
            'email_tracking_enabled' => true,
            'from' => $this->_getLabelAddress($shipment->getFrom(), self::FROM_NAME_LENGTH),
            'to' => $this->_getLabelAddress($shipment->getTo(), self::TO_NAME_LENGTH),
            'items' => array_map(function($package) use ($rate) {
                // Dimensions take one decimal place and weights three
                return $this->_getStarTrackItem($package, [
                    'product_id' => $rate->getServiceCode(),
                    'length' => $package->getLength(1),
                    'width' => $package->getWidth(1),
                    'height' => $package->getHeight(1),
                    'weight' => $package->getWeight(3),
                ]);
            }, $shipment->getPackages()),
        ];

        // StarTrack adds a new shipment to a matching one that hasn't been despatched, unless told not to. Each
        // label request books its own shipment unless consolidation is asked for.
        if ($this->isStarTrack) {
            $shipmentPayload['consolidate'] = (bool)Arr::get($options, 'consolidate', false);
        }

        $payload = [
            'shipments' => [$shipmentPayload],
        ];

        $request = new Request([
            'method' => 'POST',
            'endpoint' => 'shipping/v1/shipments',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            return $this->_addCarrierErrors($response, Failure::OPERATION_LABELS);
        });

        $shipmentIds = [];
        $shipmentTrackingNumbers = [];
        $itemTrackingNumbers = [];

        foreach (Arr::get($data, 'shipments', []) ?? [] as $shipmentObject) {
            $shipmentId = Arr::get($shipmentObject, 'shipment_id');

            $shipmentIds[] = [
                'shipment_id' => $shipmentId,
            ];

            foreach (Arr::get($shipmentObject, 'items', []) ?? [] as $shipmentItem) {
                $trackingNumber = Arr::get($shipmentItem, 'tracking_details.consignment_id');

                // Every item in a shipment shares its consignment
                $shipmentTrackingNumbers[$shipmentId] ??= $trackingNumber;
                $itemTrackingNumbers[Arr::get($shipmentItem, 'item_id')] = $trackingNumber;
            }
        }

        // Without shipment IDs, the Create Shipments response and its errors are returned
        $labels = [];

        // Fetch the labels for the shipment
        if ($shipmentIds) {
            $labelFormat = (string)Arr::get($options, 'format', 'PDF');

            $payload = [
                'wait_for_label_url' => true,
                'preferences' => [
                    [
                        'type' => 'PRINT',
                        'format' => $labelFormat,
                        'groups' => $this->_getLabelGroups($labelFormat, $options),
                    ],
                ],
                'shipments' => $shipmentIds,
            ];

            $request = new Request([
                'method' => 'POST',
                'endpoint' => 'shipping/v1/labels',
                'payload' => [
                    'json' => $payload,
                ],
            ]);

            $data = $this->fetchLabels($request, function(Response $response) {
                return $this->_addCarrierErrors($response, Failure::OPERATION_LABELS);
            });

            foreach (Arr::get($data, 'labels', []) ?? [] as $label) {
                // Pending or failed labels have no URL to download
                if (!$url = Arr::get($label, 'url')) {
                    $data['__errors'][] = 'Label ' . Arr::get($label, 'request_id', '') . ' has status ' . Arr::get($label, 'status', 'UNKNOWN') . '.';

                    continue;
                }

                // Labels list the shipments they cover, which match the consignments from Create Shipments
                $shipmentId = Arr::get($label, 'shipment_ids.0', Arr::get($label, 'shipments.0.shipment_id'));
                $trackingNumber = $shipmentTrackingNumbers[$shipmentId] ?? $itemTrackingNumbers[Arr::get($label, 'shipments.0.items.0.item_id')] ?? null;
                $trackingNumber = is_scalar($trackingNumber) ? (string)$trackingNumber : null;

                $labelFile = $this->_fetchLabelFile($url);

                // A failed download is reported rather than returned as the label
                if (!isset($labelFile['content'])) {
                    $data = $this->mergeResponseErrors($data, $labelFile, $trackingNumber);

                    continue;
                }

                $labels[] = new Label(array_filter([
                    'carrier' => $this,
                    'response' => $label,
                    'rate' => $rate,
                    'trackingNumber' => $trackingNumber,
                    'labelId' => Arr::get($label, 'request_id'),
                    'labelData' => base64_encode($labelFile['content']),
                    'labelMime' => $this->getLabelMime($labelFormat),
                ], fn($value) => $value !== null));
            }
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    public function canFetchTrackingStatus(): bool
    {
        return parent::canFetchTrackingStatus() && $this->_hasShippingCredentials();
    }

    public function canCreateLabels(): bool
    {
        return parent::canCreateLabels() && $this->_hasShippingCredentials();
    }

    public function getHttpClient(): HttpClient
    {
        if ($this->isProduction()) {
            $url = 'https://digitalapi.auspost.com.au/';
        } else {
            $url = 'https://digitalapi.auspost.com.au/test/';
        }

        return $this->createHttpClient([
            'base_uri' => $url,
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode($this->apiKey . ':' . $this->password),
                'Account-Number' => $this->_getAccountNumberHeader(),
                'AUTH-KEY' => $this->apiKey,
            ],
        ]);
    }

    public function getRatesHttpClient(): HttpClient
    {
        return $this->createHttpClient([
            'base_uri' => 'https://digitalapi.auspost.com.au/',
            'headers' => [
                'AUTH-KEY' => $this->apiKey,
            ],
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        return ['format' => strtoupper($format)];
    }

    // Private Methods
    // =========================================================================

    /**
     * Tracking and labels use the Shipping and Tracking API, which needs a password and account number as well as
     * the API key. The Postage Assessment Calculator only provides rates.
     */
    private function _hasShippingCredentials(): bool
    {
        return (string)$this->apiKey !== '' && (string)$this->password !== '' && (string)$this->accountNumber !== '';
    }

    /**
     * Australia Post account numbers are 10 digits and StarTrack account numbers are 8. Australia Post numbers are
     * often written without their leading zeros, which the API doesn't accept. StarTrack numbers are never padded.
     */
    private function _getAccountNumberHeader(): ?string
    {
        $accountNumber = $this->accountNumber !== null ? trim($this->accountNumber) : null;

        if (!$this->isStarTrack && $accountNumber !== null && ctype_digit($accountNumber) && strlen($accountNumber) < 8) {
            return str_pad($accountNumber, 10, '0', STR_PAD_LEFT);
        }

        return $this->accountNumber;
    }

    private function _getLabelAddress(Address $address, int $nameLength): array
    {
        return array_filter([
            'name' => mb_substr(trim($address->getFullName()), 0, $nameLength),
            'business_name' => mb_substr(trim($address->getCompanyName()), 0, self::BUSINESS_NAME_LENGTH),
            'lines' => array_values(array_filter([$address->getStreet1(), $address->getStreet2(), $address->getStreet3()])),
            'suburb' => $address->getCity(),
            'state' => $address->getStateProvince(),
            'postcode' => $address->getPostalCode(),
            'country' => $address->getCountryCode(),
            'email' => $address->getEmail(),
        ], fn($value, $key) => $key !== 'business_name' || $value !== '', ARRAY_FILTER_USE_BOTH);
    }

    /**
     * StarTrack items need a packaging type. A package type that's one of StarTrack's own is used, otherwise the
     * carrier's default.
     */
    private function _getStarTrackItem(Package $package, array $item): array
    {
        if (!$this->isStarTrack) {
            return $item;
        }

        $packageType = strtoupper(trim($package->getPackageType()));

        $item['packaging_type'] = in_array($packageType, self::STAR_TRACK_PACKAGING_TYPES, true) ? $packageType : $this->starTrackPackagingType;

        return $item;
    }

    /**
     * Print preferences for every label group the format supports, so labels print for whichever products the
     * shipment uses. Each group gets the requested layout when it's valid for that group, else the group's own A6
     * layout for an A6 request, else its first layout. A layout in `layoutTypes` for a group is sent as given.
     */
    private function _getLabelGroups(string $format, array $options): array
    {
        $groupLayouts = self::LABEL_GROUP_LAYOUTS[strtoupper($format)] ?? self::LABEL_GROUP_LAYOUTS['PDF'];
        $layout = (string)Arr::get($options, 'layoutType', 'A4-1pp');
        $layouts = Arr::get($options, 'layoutTypes', []);
        $layouts = is_array($layouts) ? $layouts : [];
        $groups = [];

        foreach ($groupLayouts as $group => $validLayouts) {
            $groups[] = [
                'group' => $group,
                'layout' => isset($layouts[$group]) ? (string)$layouts[$group] : $this->_getGroupLayout($layout, $validLayouts),
                'branded' => Arr::get($options, 'branded', true),
                'left_offset' => Arr::get($options, 'leftOffset', 0),
                'top_offset' => Arr::get($options, 'topOffset', 0),
            ];
        }

        return $groups;
    }

    private function _getGroupLayout(string $layout, array $validLayouts): string
    {
        foreach ($validLayouts as $validLayout) {
            if (strcasecmp($layout, $validLayout) === 0) {
                return $layout;
            }
        }

        if (stripos($layout, 'A6') !== false) {
            foreach ($validLayouts as $validLayout) {
                if (stripos($validLayout, 'A6') !== false) {
                    return $validLayout;
                }
            }
        }

        return $validLayouts[0];
    }

    /**
     * Rates from the Shipping and Tracking API, for an account's contract products.
     */
    private function _getShippingRates(Shipment $shipment): array
    {
        // Both price requests take an Australian postcode only, so another country's postcode would be priced as Australian
        if (!self::isDomestic((string)$shipment->getTo()->getCountryCode())) {
            return [$this->createUnavailableResponseData(Failure::OPERATION_RATES, 'Australia Post Shipping and Tracking rates are only available for destinations in Australia.'), []];
        }

        $items = array_map(function($package) {
            return $this->_getStarTrackItem($package, [
                'length' => $package->getLength(1),
                'width' => $package->getWidth(1),
                'height' => $package->getHeight(1),
                // Weights take up to three decimal places, so a weight just over a price band isn't priced in the band below it
                'weight' => $package->getWeight(3),
            ]);
        }, $shipment->getPackages());

        // StarTrack prices whole shipments only, so Australia Post quotes StarTrack products with Get Shipment Price
        $useShipmentPrices = $this->useShipmentPrices || $this->isStarTrack;

        if ($useShipmentPrices) {
            // Without a product ID, Australia Post prices the shipment with every product on the account
            $payload = [
                'shipments' => [
                    [
                        'from' => [
                            'suburb' => $shipment->getFrom()->getCity(),
                            'state' => $shipment->getFrom()->getStateProvince(),
                            'postcode' => $shipment->getFrom()->getPostalCode(),
                        ],
                        'to' => [
                            'suburb' => $shipment->getTo()->getCity(),
                            'state' => $shipment->getTo()->getStateProvince(),
                            'postcode' => $shipment->getTo()->getPostalCode(),
                        ],
                        'items' => $items,
                    ],
                ],
            ];

            $endpoint = 'shipping/v1/prices/shipments';
        } else {
            $payload = [
                'from' => [
                    'postcode' => $shipment->getFrom()->getPostalCode(),
                ],
                'to' => [
                    'postcode' => $shipment->getTo()->getPostalCode(),
                ],
                'items' => $items,
            ];

            $endpoint = 'shipping/v1/prices/items';
        }

        $request = new Request([
            'method' => 'POST',
            'endpoint' => $endpoint,
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchRates($request, function(Response $response) {
            return $this->_addCarrierErrors($response, Failure::OPERATION_RATES);
        });

        $prices = [];

        if ($useShipmentPrices) {
            // Each priced shipment is for one product, with its total including surcharges
            foreach (Arr::get($data, 'shipments', []) ?? [] as $pricedShipment) {
                $productId = (string)Arr::get($pricedShipment, 'items.0.product_id', '');

                $prices[$productId][] = array_merge($pricedShipment, [
                    'product_id' => $productId,
                    'total_cost' => Arr::get($pricedShipment, 'shipment_summary.total_cost', 0),
                ]);
            }

            return [$data, $this->_createRates($shipment, $prices, 1, 'total_cost', 'product_id')];
        }

        // Each item is priced separately, so a product's rate is its price for every item
        foreach (Arr::get($data, 'items', []) ?? [] as $item) {
            foreach (Arr::get($item, 'prices', []) ?? [] as $service) {
                $prices[(string)Arr::get($service, 'product_id', '')][] = $service;
            }
        }

        return [$data, $this->_createRates($shipment, $prices, count(Arr::get($data, 'items', []) ?? []), 'calculated_price', 'product_type')];
    }

    /**
     * Creates a rate for each service that can carry every package or item, priced as the total for all of them.
     *
     * @param array $prices Each service's price responses, keyed by service code
     */
    private function _createRates(Shipment $shipment, array $prices, int $count, string $priceKey, string $nameKey): array
    {
        $rates = [];

        // Service names are listed by destination
        $serviceRegion = Arr::get(self::getServiceCodes(), self::isDomestic((string)$shipment->getTo()->getCountryCode()) ? 'AU' : 'international', []);

        foreach ($prices as $serviceCode => $services) {
            // A service that can't carry every package can't carry the shipment
            if (count($services) < $count) {
                continue;
            }

            $service = $services[0];
            $rate = Arr::get($service, $priceKey, 0);

            if (count($services) > 1) {
                $rate = array_sum(array_map(fn($service) => (float)Arr::get($service, $priceKey, 0), $services));
                $rate = number_format($rate, 2, '.', '');
            }

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $service,
                'serviceName' => Arr::get($serviceRegion, $serviceCode, Arr::get($service, $nameKey, '')),
                'serviceCode' => (string)$serviceCode,
                'rate' => (string)$rate,
            ]);
        }

        return $rates;
    }

    /**
     * Adds the errors Australia Post returns in a response body, for both the Shipping and Tracking API and the
     * Postage Assessment Calculator, so they're reported with their code and message.
     */
    private function _addCarrierErrors(Response $response, string $operation): array
    {
        $json = $response->json();
        $errors = Arr::get($json, 'errors', []) ?? [];

        // Item prices report errors for each item
        foreach (Arr::get($json, 'items', []) ?? [] as $item) {
            if (is_array($item)) {
                $errors = array_merge($errors, Arr::get($item, 'errors', []) ?? []);
            }
        }

        foreach ($errors as $error) {
            if (!is_array($error) || !($message = Arr::get($error, 'message') ?: Arr::get($error, 'name'))) {
                continue;
            }

            // Rate limit errors name their code `error_code` instead of `code`
            $code = Arr::get($error, 'code') ?? Arr::get($error, 'error_code');
            $message = implode(': ', array_filter([$code, $message]));

            $json['__errors'][] = $message;

            $json['__failures'][] = $this->createFailure($operation, [
                'category' => Failure::CATEGORY_CARRIER,
                'code' => $code !== null ? (string)$code : null,
                'message' => $message,
                'statusCode' => $response->getResponse() ? $response->getStatusCode() : null,
            ]);
        }

        // The Postage Assessment Calculator returns a single error message
        if ($message = Arr::get($json, 'error.errorMessage')) {
            $json['__errors'][] = (string)$message;
        }

        return $json;
    }

    /**
     * An article has its status on the result. A consignment, which Shippy stores as a label's tracking number,
     * has a status for each of its articles instead. A StarTrack consignment also has its own status and events.
     */
    private function _getTrackingResultStatus(array $result): string
    {
        $statuses = [Arr::get($result, 'status'), Arr::get($result, 'consignment.status')];

        foreach (Arr::get($result, 'trackable_items', []) ?? [] as $trackableItem) {
            $statuses[] = Arr::get($trackableItem, 'status');

            foreach (Arr::get($trackableItem, 'items', []) ?? [] as $item) {
                $statuses[] = Arr::get($item, 'status');
            }
        }

        $statuses = array_values(array_filter($statuses, fn($status) => is_string($status) && $status !== ''));

        // A consignment's own status can be a pointer to its articles, so use the first status Shippy knows
        foreach ($statuses as $status) {
            if (($mapped = $this->_mapTrackingStatus($status)) !== Tracking::STATUS_UNKNOWN) {
                return $mapped;
            }
        }

        return Tracking::STATUS_UNKNOWN;
    }

    private function _getTrackingResultEvents(array $result): array
    {
        $events = Arr::get($result, 'consignment.events', []) ?? [];

        foreach (Arr::get($result, 'trackable_items', []) ?? [] as $trackableItem) {
            $events = array_merge($events, Arr::get($trackableItem, 'events', []) ?? []);

            foreach (Arr::get($trackableItem, 'items', []) ?? [] as $item) {
                $events = array_merge($events, Arr::get($item, 'events', []) ?? []);
            }
        }

        return $events;
    }

    private function _mapTrackingStatus(string $status): string
    {
        return match (strtolower($status)) {
            // StarTrack consignments and freight items have their own statuses, listed beside Australia Post's
            'created', 'sealed', 'incomplete', 'unconfirmed' => Tracking::STATUS_PENDING,
            'initiated', 'awaiting collection', 'confirmed', 'ready for pickup' => Tracking::STATUS_PRE_TRANSIT,
            'in transit', 'held by courier', 'article damaged', 'possible delay', 'picked up', 'partial pickup', 'at delivery depot', 'booked in', 'partial delivery' => Tracking::STATUS_IN_TRANSIT,
            'on board for delivery' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'delivered', 'delivered in full', 'item delivered' => Tracking::STATUS_DELIVERED,
            'unsuccessful pickup', 'cannot be delivered', 'unsuccessful delivery', 'to be re-delivered', 'final shortage' => Tracking::STATUS_FAILURE,
            'cancelled', 'deleted' => Tracking::STATUS_CANCELLED,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    private function _mapTrackingErrorStatus(string $status): string
    {
        return match (strtolower($status)) {
            'esb-10001', '51104', 'esb-10002' => Tracking::STATUS_NOT_FOUND,
            'esb-20010', '51100', 'esb-20050' => Tracking::STATUS_FAILURE,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    private function _fetchLabelFile(string $url): array
    {
        return $this->fetchLabelFile(new Request([
            'method' => 'GET',
            'endpoint' => $url,
            'httpClient' => $this->createHttpClient(),
        ]));
    }
}
