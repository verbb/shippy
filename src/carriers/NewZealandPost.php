<?php
namespace verbb\shippy\carriers;

use Exception;
use Illuminate\Support\Arr;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\helpers\Json;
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

class NewZealandPost extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * How many times the label status is checked, a second apart, as NZ Post recommends.
     */
    public const LABEL_STATUS_ATTEMPTS = 30;


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'New Zealand Post';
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
        return [Label::FORMAT_PDF, Label::FORMAT_PNG];
    }

    public static function isDomestic(string $countryCode): bool
    {
        return $countryCode === 'NZ';
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return "https://www.nzpost.co.nz/tools/tracking?trackid={$trackingNumber}";
    }


    // Properties
    // =========================================================================

    protected ?string $clientId = null;
    protected ?string $clientSecret = null;
    protected ?string $accountNumber = null;
    protected ?string $siteCode = null;

    private static array $accessTokenCache = [];


    // Public Methods
    // =========================================================================

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function setClientId(?string $clientId): NewZealandPost
    {
        $this->clientId = $clientId;
        return $this;
    }

    public function getClientSecret(): ?string
    {
        return $this->clientSecret;
    }

    public function setClientSecret(?string $clientSecret): NewZealandPost
    {
        $this->clientSecret = $clientSecret;
        return $this;
    }

    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): NewZealandPost
    {
        $this->accountNumber = $accountNumber;
        return $this;
    }

    public function getSiteCode(): ?string
    {
        return $this->siteCode;
    }

    public function setSiteCode(?string $siteCode): NewZealandPost
    {
        $this->siteCode = $siteCode;
        return $this;
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('clientId', 'clientSecret', 'accountNumber');

        $isDomestic = self::isDomestic($shipment->getTo()->getCountryCode());
        $packages = $shipment->getPackagesForCarrier($this);

        if (!$packages) {
            return new RateResponse([
                'response' => $this->_createConfigurationError(Failure::OPERATION_RATES, 'New Zealand Post needs at least one package.'),
            ]);
        }

        $responses = [];
        $quotes = [];

        // NZ Post rates a single parcel, so each package is rated on its own
        foreach ($packages as $package) {
            $request = new Request([
                'method' => 'GET',
                'endpoint' => $isDomestic ? 'shippingoptions/2.0/domestic' : 'shippingoptions/2.0/international',
                'payload' => [
                    'query' => $isDomestic ? $this->_getDomesticRateQuery($shipment, $package) : $this->_getInternationalRateQuery($shipment, $package),
                ],
            ]);

            $packageData = $this->fetchRates($request, function(Response $response) {
                return $this->_parseResponse($response, Failure::OPERATION_RATES);
            });

            $responses[] = $packageData;

            foreach (Arr::get($packageData, 'services') ?? [] as $service) {
                $quotes[(string)Arr::get($service, 'service_code')][] = $service;
            }
        }

        // The first package's response, as a single-package shipment has always returned, with every package's errors
        $data = Arr::except($responses[0], ['__errors', '__failures']);

        foreach ($responses as $packageData) {
            $data = $this->mergeResponseErrors($data, $packageData);
        }

        $rates = [];

        foreach ($quotes as $serviceCode => $services) {
            // A service that can't carry every package can't carry the shipment
            if (count($services) < count($packages)) {
                continue;
            }

            $price = array_sum(array_map(fn(array $service) => $this->_getServicePrice($service, $isDomestic), $services));

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $services[0],
                'serviceName' => Arr::get($services[0], 'description'),
                'serviceCode' => (string)$serviceCode,
                'rate' => (string)round($price, 2),
                'currency' => 'NZD',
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
                'endpoint' => "parceltrack/3.0/parcels/{$trackingNumber}",
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_parseResponse($response, Failure::OPERATION_TRACKING);
            });

            $responses[$trackingNumber] = $data;

            $events = Arr::get($data, 'results.tracking_events');
            $events = is_array($events) ? array_values(array_filter($events, 'is_array')) : [];

            // A tracking number NZ Post couldn't look up has its errors instead of events
            if (!$events && ($failure = $this->_getCarrierFailure($data))) {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => $data,
                    'trackingNumber' => $trackingNumber,
                    'status' => $this->_isNotFound($failure) ? Tracking::STATUS_NOT_FOUND : Tracking::STATUS_ERROR,
                    'statusDetail' => $failure->getMessage(),
                    'details' => [],
                ]);

                continue;
            }

            $latestEvent = $this->_getLatestEvent($events);

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => $data,
                'trackingNumber' => $trackingNumber,
                'status' => $this->_getTrackingStatus($events),
                'statusDetail' => $latestEvent ? ($this->_getString($latestEvent, 'status_description') ?: null) : null,
                'signedBy' => $latestEvent ? ($this->_getString($latestEvent, 'signed_by.name') ?: null) : null,
                'estimatedDelivery' => null,
                'details' => array_map(function(array $event) {
                    return new TrackingDetail([
                        'description' => $this->_getString($event, 'event_description'),
                        'date' => $this->_getString($event, 'event_datetime'),
                        'status' => $this->_mapTrackingStatus($this->_getString($event, 'event_edifact_code')) ?? Tracking::STATUS_UNKNOWN,
                        'statusDetail' => $this->_getString($event, 'status_description') ?: null,
                    ]);
                }, $events),
            ]);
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

        // Labels are picked up from, and manifested against, the sender's site code
        $siteCode = trim((string)$this->siteCode);

        if ($siteCode === '') {
            throw new InvalidRequestException('The siteCode parameter is required');
        }

        $siteCode = ctype_digit($siteCode) ? (int)$siteCode : $siteCode;

        $options = $this->resolveLabelOptions($options);
        $labelFormat = strtoupper((string)Arr::get($options, 'format', 'PDF'));

        if (self::isDomestic($shipment->getTo()->getCountryCode())) {
            $payload = [
                'carrier' => 'COURIERPOST',
                'format' => $labelFormat,
                'account_number' => $this->accountNumber,
                'sender_details' => [
                    'name' => $shipment->getFrom()->getFullName(),
                    'phone' => $shipment->getFrom()->getPhone(),
                    'email' => $shipment->getFrom()->getEmail(),
                    'site_code' => $siteCode,
                ],
                'receiver_details' => [
                    'name' => $shipment->getTo()->getFullName(),
                    'phone' => $shipment->getTo()->getPhone(),
                    'email' => $shipment->getTo()->getEmail(),
                ],
                'pickup_address' => [
                    'street' => $shipment->getFrom()->getStreet1(),
                    'suburb' => $shipment->getFrom()->getCity(),
                    'city' => $shipment->getFrom()->getCity(),
                    'postcode' => $shipment->getFrom()->getPostalCode(),
                    'country_code' => $shipment->getFrom()->getCountryCode(),
                ],
                'delivery_address' => [
                    'street' => $shipment->getTo()->getStreet1(),
                    'suburb' => $shipment->getTo()->getCity(),
                    'city' => $shipment->getTo()->getCity(),
                    'postcode' => $shipment->getTo()->getPostalCode(),
                    'country_code' => $shipment->getTo()->getCountryCode(),
                ],
                'parcel_details' => array_map(function(Package $package) use ($rate) {
                    return [
                        'service_code' => $rate->getServiceCode(),
                        'return_indicator' => 'OUTBOUND',
                        'dimensions' => [
                            'length_cm' => (float)$package->getLength(1),
                            'width_cm' => (float)$package->getWidth(1),
                            'height_cm' => (float)$package->getHeight(1),
                            'weight_kg' => (float)$package->getWeight(3),
                        ],
                    ];
                }, $shipment->getPackages()),
            ];
        } else {
            $payload = [
                'carrier' => 'PARCELPOST',
                'format' => $labelFormat,
                'sender_details' => [
                    'name' => $shipment->getFrom()->getFullName(),
                    'phone' => $shipment->getFrom()->getPhone(),
                    'email' => $shipment->getFrom()->getEmail(),
                    'site_code' => $siteCode,
                ],
                'receiver_details' => [
                    'name' => $shipment->getTo()->getFullName(),
                    'phone' => $shipment->getTo()->getPhone(),
                    'email' => $shipment->getTo()->getEmail(),
                ],
                'pickup_address' => [
                    'street' => $shipment->getFrom()->getStreet1(),
                    'suburb' => $shipment->getFrom()->getCity(),
                    'city' => $shipment->getFrom()->getCity(),
                    'postcode' => $shipment->getFrom()->getPostalCode(),
                    'state' => $shipment->getFrom()->getStateProvince(),
                    'country_code' => $shipment->getFrom()->getCountryCode(),
                ],
                'return_address' => [
                    'street' => $shipment->getFrom()->getStreet1(),
                    'suburb' => $shipment->getFrom()->getCity(),
                    'city' => $shipment->getFrom()->getCity(),
                    'postcode' => $shipment->getFrom()->getPostalCode(),
                    'state' => $shipment->getFrom()->getStateProvince(),
                    'country_code' => $shipment->getFrom()->getCountryCode(),
                ],
                'delivery_address' => [
                    'street' => $shipment->getTo()->getStreet1(),
                    'suburb' => $shipment->getTo()->getCity(),
                    'city' => $shipment->getTo()->getCity(),
                    'postcode' => $shipment->getTo()->getPostalCode(),
                    'state' => $shipment->getTo()->getStateProvince(),
                    'country_code' => $shipment->getTo()->getCountryCode(),
                ],
                'parcel_details' => array_map(function(Package $package) use ($rate) {
                    return [
                        'service_code' => $rate->getServiceCode(),
                        'undeliverable_instructions' => 'RETURN',
                        'insurance_required' => false,
                        'postage_paid_amount' => 0.01,
                        'currency' => 'NZD',
                        'nature_of_transaction_code' => '91',
                        'dimensions' => [
                            'length_cm' => (int)$package->getLength(0),
                            'width_cm' => (int)$package->getWidth(0),
                            'height_cm' => (int)$package->getHeight(0),
                            'weight_kg' => (int)$package->getWeight(0),
                        ],
                        'parcel_contents' => [
                            [
                                'content_number' => 1,
                                'description' => 'Package Desc',
                                'quantity' => 1,
                                'weight_kg' => (int)$package->getWeight(0),
                                'value' => 1,
                            ],
                        ],
                    ];
                }, $shipment->getPackages()),
            ];
        }

        $request = new Request([
            'method' => 'POST',
            'endpoint' => 'parcellabel/v3/labels',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            return $this->_parseResponse($response, Failure::OPERATION_LABELS);
        });

        $consignmentId = (string)Arr::get($data, 'consignment_id', '');

        if ($consignmentId === '') {
            return new LabelResponse([
                'response' => $data,
            ]);
        }

        // NZ Post creates the labels after accepting the request, so they're ready once its status says so
        $data = $this->_getConsignmentStatus($consignmentId);
        $consignmentStatus = strtolower($this->_getString($data, 'consignment_status'));
        $labelResponses = Arr::get($data, 'labels');
        $labelResponses = is_array($labelResponses) ? array_values(array_filter($labelResponses, 'is_array')) : [];

        foreach ($labelResponses as $labelResponse) {
            $data = $this->_addCarrierErrors($data, Arr::get($labelResponse, 'errors'), Failure::OPERATION_LABELS, $this->_getLabelReference($labelResponse));
        }

        if (in_array($consignmentStatus, ['accepted', 'processing'], true)) {
            return new LabelResponse([
                'response' => $this->_addLabelError($data, "New Zealand Post is still creating the labels for consignment {$consignmentId}."),
            ]);
        }

        if (!str_starts_with($consignmentStatus, 'complete')) {
            // A failed consignment without its own errors still needs explaining
            if (empty($data['__errors'])) {
                $data = $this->_addLabelError($data, "New Zealand Post couldn’t create the labels for consignment {$consignmentId}.");
            }

            return new LabelResponse([
                'response' => $data,
            ]);
        }

        $labels = [];
        $statusResponse = Arr::except($data, ['__errors', '__failures']);

        // The PDF holds every label in the consignment, so it's downloaded once
        $consignmentFile = null;

        if ($labelFormat !== 'PNG') {
            $consignmentFile = $this->_downloadLabelFile($data, $this->_getString($data, 'consignment_url'), $consignmentId);

            if (!isset($consignmentFile['content'])) {
                return new LabelResponse([
                    'response' => $consignmentFile,
                ]);
            }
        }

        foreach ($labelResponses as $index => $label) {
            if (Arr::get($label, 'errors')) {
                continue;
            }

            $labelFile = $consignmentFile;

            if ($labelFormat === 'PNG') {
                $labelFile = $this->_downloadLabelFile($data, $this->_getString($data, "page_urls.$index"), $this->_getLabelReference($label));

                if (!isset($labelFile['content'])) {
                    $data = $labelFile;

                    continue;
                }
            }

            $labels[] = new Label([
                'carrier' => $this,
                'response' => $statusResponse,
                'rate' => $rate,
                'trackingNumber' => $this->_getString($label, 'tracking_reference') ?: null,
                'labelId' => $this->_getString($label, 'label_id') ?: null,
                'labelData' => base64_encode($labelFile['content']),
                'labelMime' => $this->getLabelMime($labelFormat),
            ]);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        if ($this->isProduction()) {
            $url = 'https://api.nzpost.co.nz/';
        } else {
            $url = 'https://api.uat.nzpost.co.nz/';
        }

        return $this->createHttpClient([
            'base_uri' => $url,
            'headers' => [
                'client_id' => $this->clientId,
                'Authorization' => 'Bearer ' . $this->getAccessToken(),
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    protected function getAccessToken(): string
    {
        $cacheKey = md5('nzpost|' . $this->clientId);
        $cachedToken = self::$accessTokenCache[$cacheKey] ?? null;

        if ($cachedToken !== null && ($cachedToken['expiresAt'] ?? 0) > time()) {
            return $cachedToken['token'];
        }

        $authResponse = Json::decode((string)($this->createHttpClient())
            ->request('POST', 'https://oauth.nzpost.co.nz/as/token.oauth2', [
                'query' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                ],
            ])->getBody());

        $accessToken = $authResponse['access_token'] ?? '';

        if (!is_string($accessToken) || $accessToken === '') {
            $reason = $authResponse['error_description'] ?? $authResponse['error'] ?? null;

            throw new Exception('New Zealand Post didn’t return an access token' . (is_string($reason) && $reason !== '' ? ": {$reason}" : '.'));
        }

        $ttl = max(60, (int)($authResponse['expires_in'] ?? 3600) - 60);
        self::$accessTokenCache[$cacheKey] = [
            'token' => $accessToken,
            'expiresAt' => time() + $ttl,
        ];

        return $accessToken;
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        return ['format' => strtoupper($format)];
    }

    /**
     * Waits before checking the label status again.
     */
    protected function waitForLabels(int $seconds): void
    {
        sleep($seconds);
    }


    // Private Methods
    // =========================================================================

    private function _getDomesticRateQuery(Shipment $shipment, Package $package): array
    {
        return [
            'pickup_city' => $shipment->getFrom()->getCity(),
            'pickup_postcode' => $shipment->getFrom()->getPostalCode(),
            'pickup_country' => $shipment->getFrom()->getCountryCode(),
            'delivery_city' => $shipment->getTo()->getCity(),
            'delivery_postcode' => $shipment->getTo()->getPostalCode(),
            'delivery_country' => $shipment->getTo()->getCountryCode(),
            'envelope_size' => 'ALL',
            // Whole centimetres, as NZ Post requires
            'length' => $package->getLength(0),
            'width' => $package->getWidth(0),
            'height' => $package->getHeight(0),
            'weight' => (float)$package->getWeight(3),
            // The account's own prices instead of list prices
            'account_number' => $this->accountNumber,
        ];
    }

    private function _getInternationalRateQuery(Shipment $shipment, Package $package): array
    {
        return [
            'country_code' => $shipment->getTo()->getCountryCode(),
            // The package's commercial value, or $100 when it doesn't have one
            'value' => (float)$package->getPrice() > 0 ? (float)$package->getPrice() : 100,
            'format' => 'json',
            'documents' => '',
            'account_number' => $this->accountNumber,
            // International rates measure parcels in millimetres
            'length' => $this->_toMillimetres($package->getLength(1)),
            'width' => $this->_toMillimetres($package->getWidth(1)),
            'height' => $this->_toMillimetres($package->getHeight(1)),
            'weight' => (float)$package->getWeight(3),
        ];
    }

    private function _toMillimetres(string $centimetres): int
    {
        return max(1, (int)round((float)$centimetres * 10));
    }

    private function _getServicePrice(array $service, bool $isDomestic): float
    {
        if (!$isDomestic) {
            return (float)Arr::get($service, 'price_including_gst', 0);
        }

        // The price Shippy has always read, which already includes surcharges when NZ Post returns it
        $price = Arr::get($service, 'price_including_surcharge_and_gst');

        if (is_numeric($price)) {
            return (float)$price;
        }

        $price = (float)Arr::get($service, 'price_including_gst', 0);

        // Mandatory add-ons, such as rural delivery, are charged with the service
        foreach (Arr::get($service, 'addons') ?? Arr::get($service, 'add_ons') ?? [] as $addon) {
            if (is_array($addon) && filter_var(Arr::get($addon, 'mandatory'), FILTER_VALIDATE_BOOLEAN)) {
                $price += (float)Arr::get($addon, 'price_including_gst', 0);
            }
        }

        return $price;
    }

    /**
     * Checks the consignment's status until NZ Post has finished creating its labels, for up to 30 seconds.
     */
    private function _getConsignmentStatus(string $consignmentId): array
    {
        $data = [];

        for ($attempt = 1; $attempt <= self::LABEL_STATUS_ATTEMPTS; $attempt++) {
            $this->waitForLabels(1);

            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'parcellabel/v3/labels/' . rawurlencode($consignmentId) . '/status',
            ]);

            $data = $this->fetchLabels($request, function(Response $response) {
                return $this->_parseResponse($response, Failure::OPERATION_LABELS);
            });

            // Stop at the first error, as NZ Post recommends
            if (!empty($data['__errors'])) {
                break;
            }

            if (!in_array(strtolower($this->_getString($data, 'consignment_status')), ['accepted', 'processing'], true)) {
                break;
            }
        }

        return $data;
    }

    /**
     * Downloads a label file through the carrier's authenticated client, reporting a failed download on the
     * response data instead of returning it as the label.
     */
    private function _downloadLabelFile(array $data, string $url, string $reference): array
    {
        if ($url === '') {
            return $this->_addLabelError($data, "New Zealand Post didn’t return a download link for {$reference}.", $reference);
        }

        $labelFile = $this->fetchLabelFile(new Request([
            'method' => 'GET',
            'endpoint' => $url,
        ]));

        if (isset($labelFile['content'])) {
            return $labelFile;
        }

        return $this->mergeResponseErrors($data, $labelFile, $reference);
    }

    private function _getLabelReference(array $label): string
    {
        return $this->_getString($label, 'tracking_reference') ?: $this->_getString($label, 'label_id');
    }

    /**
     * NZ Post explains failures with a list of errors, each with a code, message and details.
     */
    private function _parseResponse(Response $response, string $operation): array
    {
        $data = $response->json();

        return $this->_addCarrierErrors($data, Arr::get($data, 'errors'), $operation, null, $response->getResponse() ? $response->getStatusCode() : null);
    }

    private function _addCarrierErrors(array $data, mixed $errors, string $operation, ?string $reference = null, ?int $statusCode = null): array
    {
        if (!is_array($errors)) {
            return $data;
        }

        foreach ($errors as $error) {
            if (!is_array($error)) {
                continue;
            }

            $message = trim($this->_getString($error, 'details')) ?: trim($this->_getString($error, 'message'));

            if ($message === '') {
                continue;
            }

            $code = $this->_getString($error, 'code');

            $data['__errors'][] = $message;

            $data['__failures'][] = $this->createFailure($operation, [
                'category' => Failure::CATEGORY_CARRIER,
                'code' => $code !== '' ? $code : null,
                'message' => $message,
                'statusCode' => $statusCode,
                'reference' => $reference,
            ]);
        }

        return $data;
    }

    private function _addLabelError(array $data, string $message, ?string $reference = null): array
    {
        $data['__errors'][] = $message;

        $data['__failures'][] = $this->createFailure(Failure::OPERATION_LABELS, [
            'category' => Failure::CATEGORY_CARRIER,
            'message' => $message,
            'reference' => $reference,
        ]);

        return $data;
    }

    private function _createConfigurationError(string $operation, string $message): array
    {
        return [
            '__errors' => [$message],
            '__failures' => [
                $this->createFailure($operation, [
                    'category' => Failure::CATEGORY_CONFIGURATION,
                    'message' => $message,
                ]),
            ],
        ];
    }

    private function _getCarrierFailure(array $data): ?Failure
    {
        foreach ($data['__failures'] ?? [] as $failure) {
            if ($failure instanceof Failure && $failure->getCategory() === Failure::CATEGORY_CARRIER) {
                return $failure;
            }
        }

        return null;
    }

    private function _isNotFound(Failure $failure): bool
    {
        // NZ Post answers an unknown tracking number with a 400002 error saying no data was found
        return str_starts_with((string)$failure->getCode(), '404') || stripos($failure->getMessage(), 'no data found') !== false;
    }

    private function _getLatestEvent(array $events): ?array
    {
        return $this->_sortEventsByLatest($events)[0] ?? null;
    }

    /**
     * NZ Post doesn't document the order of tracking events, so they're sorted by date, latest first.
     */
    private function _sortEventsByLatest(array $events): array
    {
        $indexed = [];

        foreach (array_values($events) as $index => $event) {
            $indexed[] = [$this->_getString($event, 'event_datetime'), $index, $event];
        }

        // Events at the same time keep their order, with the later one in the list first
        usort($indexed, fn(array $a, array $b) => [$b[0], $b[1]] <=> [$a[0], $a[1]]);

        return array_column($indexed, 2);
    }

    private function _getTrackingStatus(array $events): string
    {
        foreach ($this->_sortEventsByLatest($events) as $event) {
            if ($status = $this->_mapTrackingStatus($this->_getString($event, 'event_edifact_code'))) {
                return $status;
            }
        }

        return $events ? Tracking::STATUS_IN_TRANSIT : Tracking::STATUS_UNKNOWN;
    }

    /**
     * Maps the EDIFACT codes on NZ Post's ParcelTrack Edifact Codes page.
     */
    private function _mapTrackingStatus(string $code): ?string
    {
        return match (trim($code)) {
            '997', '5303', '6021', '6039', '6040', '6908', '250' => Tracking::STATUS_PRE_TRANSIT,
            '22', '5022', '5207', '6033', '6911', '259' => Tracking::STATUS_DELIVERED,
            '32', '35', '142', '5045', '5322', '5323', '6032', '6035', '6046', '257' => Tracking::STATUS_OUT_FOR_DELIVERY,
            '141', '147', '149', '5046', '5328', '5351', '5352', '6003', '6042' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            '42', '50', '51', '52', '53', '62', '63', '544', '5021', '5312', '5313', '5314', '5315', '5316', '5317', '5318', '5319', '5320', '5337', '5348', '6019', '6048', '6900' => Tracking::STATUS_FAILURE,
            '67', '578', '5350', '5376', '6017', '6043' => Tracking::STATUS_RETURN_TO_SENDER,
            '6910' => Tracking::STATUS_CANCELLED,
            '8', '13', '14', '54', '55', '56', '57', '58', '59', '60', '61', '77', '78', '80', '85', '95', '143', '144', '145', '146', '148', '200', '201', '202', '203', '251', '252', '253', '254', '255', '256', '542', '546', '547', '548', '549', '550', '552', '553', '554', '555', '556', '558', '559', '560', '561', '562', '564', '571', '580', '584', '585', '586', '587', '588', '589', '590', '591', '595', '596', '597', '1013', '1014', '1054', '1060', '1080', '1081', '1146',
            '5000', '5001', '5002', '5004', '5007', '5015', '5016', '5017', '5018', '5019', '5020', '5023', '5024', '5028', '5040', '5041', '5042', '5043', '5044', '5057', '5064', '5186', '5187', '5188', '5192', '5193', '5194', '5195', '5196', '5199', '5200', '5201', '5202', '5203', '5204', '5205', '5206', '5278', '5279', '5280', '5281', '5282', '5283', '5284', '5285', '5286', '5288', '5290', '5291', '5292', '5294', '5295', '5297', '5299', '5300', '5301', '5304', '5305', '5306', '5307', '5308', '5309', '5310', '5311', '5321', '5324', '5325', '5326', '5327', '5330', '5331', '5334', '5336', '5340', '5341', '5346', '5347', '5349', '5353', '5355', '5356', '5357', '5359', '5360', '5361', '5362', '5363', '5364', '5365', '5366', '5367', '5369', '5370',
            '6001', '6002', '6005', '6006', '6007', '6008', '6009', '6011', '6012', '6014', '6016', '6018', '6020', '6022', '6023', '6024', '6025', '6026', '6028', '6029', '6030', '6031', '6034', '6036', '6037', '6038', '6041', '6044', '6047', '6049', '6050', '6051', '6052', '6053', '6054', '6055', '6056', '6057', '6058', '6059', '6060', '6061', '6062', '6063', '6064', '6065', '6066', '6067', '6068', '6069', '6070', '6071', '6125', '6162', '6163', '6168', '6169', '6170', '6171', '6901', '6902', '6903', '6905', '6906' => Tracking::STATUS_IN_TRANSIT,
            default => null,
        };
    }

    private function _getString(array $data, string $key): string
    {
        $value = Arr::get($data, $key);

        return is_scalar($value) ? (string)$value : '';
    }
}
