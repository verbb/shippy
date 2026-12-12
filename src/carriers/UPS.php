<?php
namespace verbb\shippy\carriers;

use Composer\InstalledVersions;
use Illuminate\Support\Arr;
use verbb\shippy\Shippy;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\helpers\Json;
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

class UPS extends AbstractCarrier
{
    // Constants
    // =========================================================================

    public const SIGNATURE_REQUIRED = 'required';
    public const SIGNATURE_ADULT = 'adult';

    // Codes UPS returns that aren't in a region's list, from the Shipping API's service codes
    private const EXTRA_SERVICE_NAMES = [
        '17' => 'UPS Worldwide Economy DDU',
        '71' => 'UPS Worldwide Express Freight Midday',
        '72' => 'UPS Worldwide Economy DDP',
        '74' => 'UPS Express 12:00',
        '96' => 'UPS Worldwide Express Freight',
    ];

    private const EU_COUNTRY_CODES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU',
        'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    // UPS's limits for contact names and the description of goods
    private const NAME_LENGTH = 35;
    private const DESCRIPTION_LENGTH = 50;


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'UPS';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return ($shipment->getFrom()->getCountryCode() === 'US') ? 'lb' : 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return ($shipment->getFrom()->getCountryCode() === 'US') ? 'in' : 'cm';
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_GIF, Label::FORMAT_ZPL, Label::FORMAT_EPL2, Label::FORMAT_SPL];
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return "https://wwwapps.ups.com/WebTracking/track?track=yes&trackNums={$trackingNumber}";
    }

    public static function getServiceCodes(): array
    {
        return [
            'US' => [ // United States
                '01' => 'UPS Next Day Air',
                '02' => 'UPS 2nd Day Air',
                '03' => 'UPS Ground',
                '07' => 'UPS Worldwide Express',
                '08' => 'UPS Worldwide Expedited',
                '11' => 'UPS Standard',
                '12' => 'UPS 3 Day Select',
                '13' => 'UPS Next Day Air Saver',
                '14' => 'UPS Next Day Air Early',
                '54' => 'UPS Worldwide Express Plus',
                '59' => 'UPS 2nd Day Air A.M.',
                '65' => 'UPS Worldwide Saver',
                '75' => 'UPS Heavy Goods',
            ],
            'CA' => [ // Canada
                '01' => 'UPS Express',
                '02' => 'UPS Expedited',
                '07' => 'UPS Worldwide Express',
                '08' => 'UPS Worldwide Expedited',
                '11' => 'UPS Standard',
                '12' => 'UPS 3 Day Select',
                '13' => 'UPS Express Saver',
                '14' => 'UPS Express Early',
                '54' => 'UPS Worldwide Express Plus',
                '65' => 'UPS Express Saver',
                '70' => 'UPS Access Point Economy',
            ],
            'EU' => [ // European Union
                '07' => 'UPS Express',
                '08' => 'UPS Expedited',
                '11' => 'UPS Standard',
                '54' => 'UPS Worldwide Express Plus',
                '65' => 'UPS Worldwide Saver',
                '70' => 'UPS Access Point Economy',

                '82' => 'UPS Today Standard',
                '83' => 'UPS Today Dedicated Courier',
                '84' => 'UPS Today Intercity',
                '85' => 'UPS Today Express',
                '86' => 'UPS Today Express Saver',
                '01' => 'UPS Next Day Air',
                '02' => 'UPS 2nd Day Air',
                '03' => 'UPS Ground',
                '14' => 'UPS Next Day Air Early',
            ],
            'PR' => [ // Puerto Rico
                '01' => 'UPS Next Day Air',
                '02' => 'UPS 2nd Day Air',
                '03' => 'UPS Ground',
                '07' => 'UPS Worldwide Express',
                '08' => 'UPS Worldwide Expedited',
                '14' => 'UPS Next Day Air Early',
                '54' => 'UPS Worldwide Express Plus',
                '65' => 'UPS Worldwide Saver',
            ],
            'MX' => [ // Mexico
                '07' => 'UPS Express',
                '08' => 'UPS Expedited',
                '11' => 'UPS Standard',
                '54' => 'UPS Worldwide Express Plus',
                '65' => 'UPS Worldwide Saver',
            ],
            'international' => [ // International
                '07' => 'UPS Worldwide Express',
                '08' => 'UPS Worldwide Expedited',
                '11' => 'UPS Standard',
                '54' => 'UPS Worldwide Express Plus',
                '65' => 'UPS Worldwide Saver',
            ],
        ];
    }


    // Properties
    // =========================================================================

    protected ?string $clientId = null;
    protected ?string $clientSecret = null;
    protected ?string $accountNumber = null;
    protected ?string $pickupType = '01';
    protected ?string $requireSignature = null;
    protected bool $includeInsurance = false;
    protected bool $addDeclaredValue = false;
    protected string $apiVersion = 'v2409';

    private static array $accessTokenCache = [];

    private array $pickupCodes = [
        '01' => 'Daily Pickup',
        '03' => 'Customer Counter',
        '06' => 'One Time Pickup',
        '07' => 'On Call Air',
        '19' => 'Letter Center',
        '20' => 'Air Service Center',
    ];


    // Public Methods
    // =========================================================================

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function setClientId(?string $clientId): UPS
    {
        $this->clientId = $clientId;

        return $this;
    }

    public function getClientSecret(): ?string
    {
        return $this->clientSecret;
    }

    public function setClientSecret(?string $clientSecret): UPS
    {
        $this->clientSecret = $clientSecret;

        return $this;
    }

    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): UPS
    {
        $this->accountNumber = $accountNumber;

        return $this;
    }

    public function getPickupType(): ?string
    {
        return $this->pickupType;
    }

    public function setPickupType(?string $pickupType): UPS
    {
        $this->pickupType = $pickupType;

        return $this;
    }

    public function getRequireSignature(): ?string
    {
        return $this->requireSignature;
    }

    /**
     * Requests a signature on delivery, which UPS charges for. Use `required` or `adult`, or `null` for none.
     */
    public function setRequireSignature(?string $requireSignature): UPS
    {
        $this->requireSignature = $requireSignature;

        return $this;
    }

    public function getIncludeInsurance(): bool
    {
        return $this->includeInsurance;
    }

    public function setIncludeInsurance(bool $includeInsurance): UPS
    {
        $this->includeInsurance = $includeInsurance;

        return $this;
    }

    public function getAddDeclaredValue(): bool
    {
        return $this->addDeclaredValue;
    }

    public function setAddDeclaredValue(bool $addDeclaredValue): UPS
    {
        $this->addDeclaredValue = $addDeclaredValue;

        return $this;
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('clientId', 'clientSecret');

        $payload = [
            'RateRequest' => [
                'PickupType' => [
                    // Postie sends `null` for a pickup type that was never saved
                    'Code' => $this->getPickupType() ?: '01',
                ],
                'Shipment' => [
                    'Shipper' => $this->_getRateContact($shipment->getFrom()),
                    'ShipFrom' => $this->_getRateContact($shipment->getFrom()),
                    'ShipTo' => $this->_getShipToContact($this->_getRateContact($shipment->getTo()), $shipment->getTo()),
                    'NumOfPieces' => (string)count($shipment->getPackages()),
                    'Package' => $this->getPackages($shipment),
                    'TaxInformationIndicator' => 'Y',
                ],
            ],
        ];

        $payload['RateRequest']['Shipment'] = $this->_addDeliveryConfirmation($payload['RateRequest']['Shipment'], $shipment);

        // Use for negotiated rates, but not compulsary
        if ($this->accountNumber) {
            $payload['RateRequest']['Shipment']['Shipper']['ShipperNumber'] = $this->accountNumber;

            $payload['RateRequest']['Shipment']['ShipmentRatingOptions'] = [
                'NegotiatedRatesIndicator' => 'Y',
            ];

            // Rating takes a list of charges, where Shipping takes a single charge
            $payload['RateRequest']['Shipment']['PaymentDetails'] = [
                'ShipmentCharge' => [
                    [
                        'Type' => '01',
                        'BillShipper' => [
                            'AccountNumber' => $this->accountNumber,
                        ],
                    ],
                ],
            ];
        }

        $request = new Request([
            'endpoint' => "api/rating/$this->apiVersion/Shop",
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchRates($request, function(Response $response) {
            return $response->json();
        });

        $rates = [];

        foreach (Arr::get($data, 'RateResponse.RatedShipment', []) as $shippingRate) {
            // Negotiated rates will be different to regular rates, and we should also check for taxes included
            $rate = Arr::get($shippingRate, 'NegotiatedRateCharges.TotalChargesWithTaxes.MonetaryValue') ?? Arr::get($shippingRate, 'NegotiatedRateCharges.TotalCharge.MonetaryValue') ?? Arr::get($shippingRate, 'TotalChargesWithTaxes.MonetaryValue') ?? Arr::get($shippingRate, 'TotalCharges.MonetaryValue');

            $serviceCode = (string)Arr::get($shippingRate, 'Service.Code');

            // Sanity check in case a code can't be found
            if ($serviceCode === '') {
                Shippy::debug('{name} Rate Request: Unable to find "Service.Code" for rate: {payload}', [
                    'name' => static::getName(),
                    'payload' => Json::encode($shippingRate),
                ]);

                continue;
            }

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $shippingRate,
                'serviceName' => $this->_getServiceName($shipment->getFrom()->getCountryCode(), $serviceCode),
                'serviceCode' => $serviceCode,
                'rate' => $rate,
                'currency' => Arr::get($shippingRate, 'TotalCharges.CurrencyCode'),
                'deliveryDays' => Arr::get($shippingRate, 'GuaranteedDelivery.BusinessDaysInTransit'),
                'deliveryDateGuaranteed' => Arr::exists($shippingRate, 'GuaranteedDelivery'),
            ]);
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
        $this->validate('clientId', 'clientSecret');

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', $trackingNumber);

            $request = new Request([
                'method' => 'GET',
                'endpoint' => "api/track/v1/details/{$trackingNumber}",
            ]);

            $statusCode = null;

            $data = $this->fetchTracking($request, function(Response $response) use (&$statusCode) {
                $statusCode = $response->getStatusCode();

                return $response->json();
            });

            $responses[$trackingNumber] = $data;

            // The Track API answers an unknown tracking number with a 404 and an error
            if ($statusCode === 404) {
                $error = Arr::get($data, 'response.errors.0', []);

                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => $data,
                    'trackingNumber' => $trackingNumber,
                    'status' => Tracking::STATUS_NOT_FOUND,
                    'statusDetail' => implode(': ', array_filter([Arr::get($error, 'code'), Arr::get($error, 'message')])),
                    'details' => [],
                ]);

                continue;
            }

            // Handle the new response structure
            $shipments = Arr::get($data, 'trackResponse.shipment', []);

            foreach ($shipments as $shipment) {
                $packages = Arr::get($shipment, 'package', []);
                $warnings = Arr::get($shipment, 'warnings', []);

                foreach ($packages as $package) {
                    // Extract delivery date if available
                    $deliveryDates = Arr::get($package, 'deliveryDate', []);
                    $estimatedDelivery = null;

                    if (!empty($deliveryDates)) {
                        // UPS delivery date array contains scheduling history:
                        // - SDD (Scheduled Delivery Date): Initial scheduled date
                        // - RDD (Rescheduled Delivery Date): Updated/rescheduled date
                        // - DEL (Delivered): Actual delivery date
                        // Take the last entry as it represents the most current/accurate date
                        $latestDeliveryDate = end($deliveryDates);
                        $estimatedDelivery = Arr::get($latestDeliveryDate, 'date');
                    }

                    // Parse activity/tracking details
                    $activities = Arr::get($package, 'activity', []);

                    // Get the current status from the latest (first) activity, or the package's own status without any
                    $currentStatus = Arr::get($activities, '0.status', Arr::get($package, 'currentStatus', []));
                    $status = $this->_mapTrackingStatus(Arr::get($currentStatus, 'type', ''), Arr::get($currentStatus, 'code', ''));
                    $statusDetail = Arr::get($currentStatus, 'description', '');

                    $details = array_map(function($activity) {
                        $location = '';
                        $address = Arr::get($activity, 'location.address');

                        if ($address) {
                            $locationParts = array_filter([
                                Arr::get($address, 'city'),
                                Arr::get($address, 'stateProvince'),
                                Arr::get($address, 'countryCode'),
                            ]);
                            $location = implode(', ', $locationParts);
                        }

                        $description = Arr::get($activity, 'status.description', '');

                        // Format date and time
                        $date = Arr::get($activity, 'date', '');
                        $time = Arr::get($activity, 'time', '');
                        $dateTime = '';

                        if ($date && $time) {
                            // Convert YYYYMMDD and HHMMSS to readable format
                            $formattedDate = date('Y-m-d', strtotime($date));
                            $formattedTime = date('H:i:s', strtotime($time));
                            $dateTime = $formattedDate . ' ' . $formattedTime;
                        }

                        return new TrackingDetail([
                            'location' => $location,
                            'description' => $description,
                            'date' => $dateTime,
                            'status' => $this->_mapTrackingStatus(Arr::get($activity, 'status.type', ''), Arr::get($activity, 'status.code', '')),
                            'statusDetail' => Arr::get($activity, 'status.description', '')
                        ]);
                    }, $activities);

                    $tracking[] = new Tracking([
                        'carrier' => $this,
                        'response' => $data,
                        'trackingNumber' => Arr::get($package, 'trackingNumber', $trackingNumber),
                        'status' => $status,
                        'statusDetail' => $statusDetail,
                        'estimatedDelivery' => $estimatedDelivery,
                        'details' => $details,
                        'signedBy' => Arr::get($package, 'deliveryInformation.receivedBy', null),
                        'weight' => Arr::get($package, 'weight.weight', null),
                        'weightUnit' => Arr::get($package, 'weight.unitOfMeasurement', null),
                    ]);
                }

                if (empty($packages) && !empty($warnings)) {
                    $code = Arr::get($warnings[0], 'code', '');
                    $message = Arr::get($warnings[0], 'message', 'Unknown error');
                    $status = Tracking::STATUS_UNKNOWN;

                    // If the message contains Not Found, set status as not found
                    if (str_contains(strtolower($message), 'not found')) {
                        $status = Tracking::STATUS_NOT_FOUND;
                    }

                    $tracking[] = new Tracking([
                        'carrier' => $this,
                        'response' => $data,
                        'trackingNumber' => $trackingNumber,
                        'status' => $status,
                        'statusDetail' => $code . ': ' . $message,
                        'details' => [],
                    ]);
                }
            }
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * @throws InvalidRequestException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('clientId', 'clientSecret', 'accountNumber');
        $options = $this->resolveLabelOptions($options);

        $payload = [
            'ShipmentRequest' => [
                'Request' => [
                    // Validates the postal code and state, but not the street address
                    'RequestOption' => 'nonvalidate',
                ],
                'Shipment' => [
                    'Shipper' => $this->getContact($shipment->getFrom()),
                    'ShipFrom' => $this->getContact($shipment->getFrom()),
                    'ShipTo' => $this->_getShipToContact($this->getContact($shipment->getTo()), $shipment->getTo()),
                    'Package' => array_map(function($package, Package $shipmentPackage) {
                        // Rates uses `PackagingType`, labels uses `Packaging`
                        Arr::set($package, 'Packaging', Arr::pull($package, 'PackagingType'));

                        // Shipping takes whole numbers for dimensions, which is also how UPS rounds them for billing
                        $package['Dimensions']['Length'] = $shipmentPackage->getLength(0);
                        $package['Dimensions']['Width'] = $shipmentPackage->getWidth(0);
                        $package['Dimensions']['Height'] = $shipmentPackage->getHeight(0);

                        return $package;
                    }, $this->getPackages($shipment), $shipment->getPackages()),
                    'Service' => [
                        'Code' => $rate->getServiceCode(),
                    ],
                    'PaymentInformation' => [
                        'ShipmentCharge' => [
                            'Type' => '01',
                            'BillShipper' => [
                                'AccountNumber' => $this->accountNumber,
                            ],
                        ],
                    ],
                ],

                'LabelSpecification' => array_replace_recursive([
                    'LabelImageFormat' => [
                        'Code' => 'GIF',
                    ],
                ], $options),
            ],
        ];

        $payload['ShipmentRequest']['Shipment']['Shipper']['ShipperNumber'] = $this->accountNumber;
        $payload['ShipmentRequest']['Shipment'] = $this->_addDeliveryConfirmation($payload['ShipmentRequest']['Shipment'], $shipment);

        // UPS requires a description of goods when the shipment crosses a border
        if ($shipment->getFrom()->getCountryCode() !== $shipment->getTo()->getCountryCode()) {
            if ($description = $this->_getGoodsDescription($shipment)) {
                $payload['ShipmentRequest']['Shipment']['Description'] = $description;
            }
        }

        $request = new Request([
            'endpoint' => "api/shipments/$this->apiVersion/ship",
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $defaultFormat = (string)Arr::get($payload, 'ShipmentRequest.LabelSpecification.LabelImageFormat.Code', 'GIF');
        $labels = [];

        $data = $this->fetchLabels($request, function(Response $response) use ($rate, $defaultFormat, &$labels) {
            $data = $response->json();

            $shipmentId = (string)Arr::get($data, 'ShipmentResponse.ShipmentResults.ShipmentIdentificationNumber', '');

            if ($shipmentId === '') {
                return $data;
            }

            // From v2403, `PackageResults` is always a list, with one result per package
            $packageResults = Arr::get($data, 'ShipmentResponse.ShipmentResults.PackageResults', []);

            if (!is_array($packageResults)) {
                $packageResults = [];
            } elseif (Arr::isAssoc($packageResults)) {
                $packageResults = [$packageResults];
            }

            foreach ($packageResults as $packageResult) {
                $labelData = (string)Arr::get($packageResult, 'ShippingLabel.GraphicImage', '');

                if ($labelData === '') {
                    continue;
                }

                $labels[] = new Label([
                    'carrier' => $this,
                    'response' => $data,
                    'rate' => $rate,
                    'trackingNumber' => (string)Arr::get($packageResult, 'TrackingNumber', ''),
                    'labelId' => $shipmentId,
                    'labelData' => $labelData,
                    'labelMime' => $this->getLabelMime((string)Arr::get($packageResult, 'ShippingLabel.ImageFormat.Code', $defaultFormat)),
                ]);
            }

            // UPS has created (and will bill) the shipment, so make sure a missing label isn't silent
            if (!$packageResults || count($labels) < count($packageResults)) {
                $message = "UPS created shipment {$shipmentId} but didn't return a label for every package.";

                $data['__errors'][] = $message;
                $data['__failures'][] = $this->createFailure(Failure::OPERATION_LABELS, [
                    'category' => Failure::CATEGORY_PARSE,
                    'message' => $message,
                    'reference' => $shipmentId,
                ]);
            }

            return $data;
        });

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        if ($this->isProduction()) {
            $url = 'https://onlinetools.ups.com/';
        } else {
            $url = 'https://wwwcie.ups.com/';
        }

        $transId = bin2hex(random_bytes(10));
        $transactionSrc = 'Shippy ' . InstalledVersions::getPrettyVersion('verbb/shippy');

        // Fetch an access token first

        $accessToken = $this->getAccessToken($url);

        return $this->createHttpClient([
            'base_uri' => $url,
            'headers' => [
                'Authorization' => 'Bearer ' . $accessToken,
                'Content-Type' => 'application/json',
                'transId' => $transId,
                'transactionSrc' => $transactionSrc,
            ],
        ]);
    }

    protected function getAccessToken(string $url): string
    {
        $cacheKey = md5($url . '|' . $this->clientId);
        $cachedToken = self::$accessTokenCache[$cacheKey] ?? null;

        if ($cachedToken !== null && ($cachedToken['expiresAt'] ?? 0) > time()) {
            return $cachedToken['token'];
        }

        $headers = [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ];

        // UPS's optional merchant ID is the shipper account number
        if ($this->accountNumber) {
            $headers['x-merchant-id'] = $this->accountNumber;
        }

        $authResponse = Json::decode((string)($this->createHttpClient())
            ->request('POST', $url . "security/v1/oauth/token", [
                'headers' => $headers,
                'auth' => [$this->clientId, $this->clientSecret],
                'form_params' => [
                    'grant_type' => 'client_credentials',
                ],
            ])->getBody());

        $accessToken = $authResponse['access_token'] ?? '';

        if ($accessToken !== '') {
            $ttl = max(60, (int)($authResponse['expires_in'] ?? 3600) - 60);
            self::$accessTokenCache[$cacheKey] = [
                'token' => $accessToken,
                'expiresAt' => time() + $ttl,
            ];
        }

        return $accessToken;
    }


    // Protected Methods
    // =========================================================================

    protected function getAddress(Address $address): array
    {
        $object = [
            'AddressLine' => array_filter([
                $address->getStreet1(),
                $address->getStreet2(),
                $address->getStreet3(),
            ]),
            'City' => $address->getCity(),
            'StateProvinceCode' => $address->getStateProvince(),
            'PostalCode' => $address->getPostalCode(),
            'CountryCode' => $address->getCountryCode(),
        ];

        return $object;
    }

    protected function getContact(Address $address): array
    {
        // UPS expects the company name, with the person's name to the attention of
        $fullName = trim($address->getFullName());
        $companyName = trim($address->getCompanyName()) ?: $fullName;

        $contact = [
            'Name' => mb_substr($companyName, 0, self::NAME_LENGTH),
            'AttentionName' => mb_substr($fullName ?: $companyName, 0, self::NAME_LENGTH),
            'Address' => $this->getAddress($address),
        ];

        // UPS takes up to 15 digits, without any formatting, a national `(0)` or an extension
        $phone = (string)preg_replace(['/\(\s*0\s*\)/', '/\s*(?:#|,|;|x|ext).*$/i', '/\D/'], '', $address->getPhone());

        if ($phone !== '' && strlen($phone) <= 15) {
            $contact['Phone']['Number'] = $phone;
        }

        if ($email = $address->getEmail()) {
            $contact['EMailAddress'] = $email;
        }

        return $contact;
    }

    protected function getPackages(Shipment $shipment): array
    {
        return array_map(function($package) use ($shipment) {
            $providerPackage = [
                'PackagingType' => [
                    'Code' => '02',
                ],
                'Dimensions' => [
                    'UnitOfMeasurement' => [
                        'Code' => $this->_getDimensionUnit($shipment),
                    ],
                    'Length' => $package->getLength(),
                    'Width' => $package->getWidth(),
                    'Height' => $package->getHeight(),
                ],
                'PackageWeight' => [
                    'UnitOfMeasurement' => [
                        'Code' => $this->_getWeightUnit($shipment),
                    ],
                    'Weight' => $package->getWeight(),
                ],
            ];

            // UPS insures parcels up to their declared value
            if ($this->getAddDeclaredValue() || $this->getIncludeInsurance()) {
                $providerPackage['PackageServiceOptions'] = [
                    'DeclaredValue' => [
                        'CurrencyCode' => $shipment->getCurrency(),
                        'MonetaryValue' => (string)$package->getPrice(),
                    ],
                ];
            }

            return $providerPackage;
        }, $shipment->getPackages());
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        $code = $format === Label::FORMAT_EPL2 ? 'EPL' : strtoupper($format);
        $options = [
            'LabelImageFormat' => [
                'Code' => $code,
            ],
        ];

        if ($format !== Label::FORMAT_GIF) {
            $options['LabelStockSize'] = [
                'Height' => '6',
                'Width' => '4',
            ];
        }

        return $options;
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['LabelImageFormat.Code'];
    }


    // Private Methods
    // =========================================================================

    private function _mapTrackingStatus(string $type, string $code = ''): string
    {
        // UPS reports out for delivery as an "I" activity with the "OT" code
        if ($type === 'I' && $code === 'OT') {
            return Tracking::STATUS_OUT_FOR_DELIVERY;
        }

        return match ($type) {
            'M' => Tracking::STATUS_PRE_TRANSIT,
            'I', 'P', 'U' => Tracking::STATUS_IN_TRANSIT,
            'D' => Tracking::STATUS_DELIVERED,
            'MV' => Tracking::STATUS_CANCELLED,
            'X' => Tracking::STATUS_ERROR,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    private function _getServiceName(string $countryCode, string $serviceCode): string
    {
        $serviceCodes = self::getServiceCodes();

        if (!isset($serviceCodes[$countryCode]) && in_array($countryCode, self::EU_COUNTRY_CODES, true)) {
            $countryCode = 'EU';
        }

        // Fall back to the international names, then any other region's name for the code
        $regions = array_merge([$countryCode, 'international'], array_keys($serviceCodes));

        foreach ($regions as $region) {
            if (isset($serviceCodes[$region][$serviceCode])) {
                return $serviceCodes[$region][$serviceCode];
            }
        }

        return self::EXTRA_SERVICE_NAMES[$serviceCode] ?? '';
    }

    private function _getShipToContact(array $contact, Address $address): array
    {
        // UPS only takes the residential flag for the recipient. It's an empty tag where any value is ignored, and
        // UPS's examples send `Y`.
        if ($address->isResidential()) {
            $contact['Address']['ResidentialAddressIndicator'] = 'Y';
        }

        return $contact;
    }

    private function _getRateContact(Address $address): array
    {
        // Rating has no phone or email fields, which only labels use
        $contact = $this->getContact($address);

        unset($contact['Phone'], $contact['EMailAddress']);

        return $contact;
    }

    private function _getGoodsDescription(Shipment $shipment): string
    {
        $descriptions = [];

        foreach ($shipment->getPackages() as $package) {
            $description = trim($package->getDescription() ?: $package->getContent());

            if ($description !== '') {
                $descriptions[] = $description;
            }
        }

        return mb_substr(implode(', ', array_unique($descriptions)), 0, self::DESCRIPTION_LENGTH);
    }

    private function _addDeliveryConfirmation(array $shipmentPayload, Shipment $shipment): array
    {
        $adult = $this->requireSignature === self::SIGNATURE_ADULT;

        if (!$adult && $this->requireSignature !== self::SIGNATURE_REQUIRED) {
            return $shipmentPayload;
        }

        // UPS confirms delivery per package within the US and Puerto Rico, and per shipment everywhere else
        $domestic = ['US', 'PR'];

        if (in_array($shipment->getFrom()->getCountryCode(), $domestic, true) && in_array($shipment->getTo()->getCountryCode(), $domestic, true)) {
            foreach ($shipmentPayload['Package'] as $key => $package) {
                $shipmentPayload['Package'][$key]['PackageServiceOptions']['DeliveryConfirmation']['DCISType'] = $adult ? '3' : '2';
            }
        } else {
            $shipmentPayload['ShipmentServiceOptions']['DeliveryConfirmation']['DCISType'] = $adult ? '2' : '1';
        }

        return $shipmentPayload;
    }

    private function _getWeightUnit(Shipment $shipment): string
    {
        $unit = self::getWeightUnit($shipment);

        return match ($unit) {
            'lb' => 'LBS',
            'kg' => 'KGS',
        };
    }

    private function _getDimensionUnit(Shipment $shipment): string
    {
        $unit = self::getDimensionUnit($shipment);

        return match ($unit) {
            'in' => 'IN',
            'cm' => 'CM',
        };
    }
}
