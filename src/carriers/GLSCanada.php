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
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Request;
use verbb\shippy\models\Response;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\models\TrackingDetail;
use verbb\shippy\models\TrackingResponse;

use Illuminate\Support\Arr;
use Psr\Http\Message\ResponseInterface;

/**
 * GLS Canada's parcel service through its Smart4Integration API. GLS Canada was Dicom, and its API is separate from
 * the GLS Group API used in Europe.
 */
class GLSCanada extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * The most parcels Smart4Integration accepts in one shipment.
     */
    public const MAX_PARCELS = 99;


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'GLS Canada';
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
        return [Label::FORMAT_PDF];
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return 'https://gls-group.com/CA/en/send-and-receive/track-a-shipment/?match=' . rawurlencode($trackingNumber);
    }

    /**
     * Smart4Integration's delivery types for the Parcel category.
     */
    public static function getServiceCodes(): array
    {
        return [
            'GRD' => 'Ground',
            'AIR' => 'Air',
        ];
    }


    // Properties
    // =========================================================================

    protected ?string $username = null;
    protected ?string $password = null;
    protected ?string $billingAccount = null;


    // Public Methods
    // =========================================================================

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(?string $username): GLSCanada
    {
        $this->username = $username;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): GLSCanada
    {
        $this->password = $password;

        return $this;
    }

    public function getBillingAccount(): ?string
    {
        return $this->billingAccount;
    }

    public function setBillingAccount(?string $billingAccount): GLSCanada
    {
        $this->billingAccount = $billingAccount;

        return $this;
    }

    /**
     * Quick rates for each delivery type, one request each, because a rate request names a single delivery type.
     * The billing account is optional for parcels, and with it GLS Canada quotes the account's negotiated prices.
     *
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('username', 'password');

        if ($error = $this->_validateShipment($shipment, Failure::OPERATION_RATES)) {
            return new RateResponse([
                'response' => $error,
            ]);
        }

        $responses = [];
        $rates = [];

        foreach ($this->_getRequestedServiceCodes() as $serviceCode) {
            $payload = [
                'category' => 'Parcel',
                'paymentType' => 'Prepaid',
                'deliveryType' => $serviceCode,
                'unitOfMeasurement' => 'KC',
                'sender' => $this->_getRateAddress($shipment->getFrom()),
                'consignee' => $this->_getRateAddress($shipment->getTo()),
                'parcels' => $this->_getParcels($shipment),
            ];

            if ($billingAccount = $this->_getBillingAccount()) {
                $payload['billing'] = $billingAccount;
            }

            if ($surcharges = $this->_getSurcharges($shipment)) {
                $payload['surcharges'] = $surcharges;
            }

            $request = new Request([
                'endpoint' => 'rate',
                'payload' => [
                    'json' => $payload,
                ],
            ]);

            $data = $this->fetchRates($request, function(Response $response) {
                $data = $this->_addCarrierErrors($response, Failure::OPERATION_RATES);

                // A rate request GLS Canada can't price may come back without rates and with a warning saying why
                $warning = trim((string)Arr::get($data, 'warning', ''));

                if (!$response->getErrorMessage() && $warning !== '' && !Arr::get($data, 'rates')) {
                    $data['__errors'][] = $warning;

                    $data['__failures'][] = $this->createFailure(Failure::OPERATION_RATES, [
                        'category' => Failure::CATEGORY_CARRIER,
                        'message' => $warning,
                        'statusCode' => $response->getStatusCode(),
                    ]);
                }

                return $data;
            });

            $responses[$serviceCode] = $data;

            if ($rate = $this->_createRate($serviceCode, $data)) {
                $rates[] = $rate;
            }
        }

        return new RateResponse([
            'response' => $this->_combineResponses($responses),
            'rates' => $rates,
        ]);
    }

    /**
     * Tracks each number with its own request. Set the `property` option to the shipment's billing account, or its
     * pickup or delivery postal code, to see every detail of a shipment from another account. It defaults to the
     * carrier's billing account.
     *
     * @throws InvalidRequestException
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('username', 'password');

        $property = trim((string)($options['property'] ?? $this->_getBillingAccount() ?? ''));
        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', (string)$trackingNumber);

            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'tracking/' . rawurlencode($trackingNumber),
                'payload' => $property !== '' ? ['query' => ['property' => $property]] : [],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_addCarrierErrors($response, Failure::OPERATION_TRACKING);
            });

            $responses[$trackingNumber] = $data;
            $activities = $this->_sortActivitiesNewestFirst(Arr::get($data, 'activities', []));
            $failed = isset($data['__errors']) || isset($data['__failures']);

            if (!$activities) {
                // A 204 means GLS Canada has no activity for the number, which includes numbers it doesn't know. A
                // shipment it returns without activity has been created but not yet scanned.
                $status = match (true) {
                    $failed => Tracking::STATUS_UNKNOWN,
                    Arr::get($data, 'trackingNumber') !== null || Arr::get($data, 'id') !== null => Tracking::STATUS_PRE_TRANSIT,
                    default => Tracking::STATUS_NOT_FOUND,
                };

                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => $data,
                    'trackingNumber' => $trackingNumber,
                    'status' => $status,
                    'statusDetail' => $status === Tracking::STATUS_NOT_FOUND ? 'No tracking activity found.' : null,
                    'details' => [],
                ]);

                continue;
            }

            $latest = $activities[0];

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => $data,
                'trackingNumber' => $trackingNumber,
                'status' => $this->_mapTrackingStatus($latest),
                'statusDetail' => $this->_getActivityDescription($latest) ?: null,
                'signedBy' => $this->_getSignedBy($data),
                'details' => array_map(function(array $activity) {
                    return new TrackingDetail([
                        'description' => $this->_getActivityDescription($activity),
                        'statusDetail' => trim((string)Arr::get($activity, 'statusDetail', '')) ?: trim((string)Arr::get($activity, 'additionalInformation', '')) ?: null,
                        'location' => trim((string)Arr::get($activity, 'terminal', '')) ?: null,
                        'status' => $this->_mapTrackingStatus($activity),
                        'date' => Arr::get($activity, 'activityDate') ?: null,
                    ]);
                }, $activities),
            ]);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates one shipment holding every package, then downloads its label. The PDF has a label for each parcel,
     * and the shipment's tracking number covers them all.
     *
     * Label options: `labelType` (`FourByFive`, `FourByFivePeel` or `EightFiveByEleven`) and `rotation` are sent
     * with the label download, `surcharges` are added to the residential delivery surcharge Shippy sets, and any
     * other option is merged into the shipment, such as `note`, `references` or `pickupDate`.
     *
     * @throws InvalidRequestException
     * @throws UnsupportedLabelFormatException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('username', 'password', 'billingAccount');

        $options = $this->resolveLabelOptions($options);

        if ($error = $this->_validateShipment($shipment, Failure::OPERATION_LABELS)) {
            return new LabelResponse([
                'response' => $error,
            ]);
        }

        // Shippy doesn't send the customs details GLS Canada needs for shipments that cross the border
        if ($this->_getCountryCode($shipment->getFrom()) !== 'CA' || $this->_getCountryCode($shipment->getTo()) !== 'CA') {
            return new LabelResponse([
                'response' => $this->_getConfigurationError(Failure::OPERATION_LABELS, 'GLS Canada labels are only available for shipments within Canada.'),
            ]);
        }

        $labelQuery = array_filter([
            'labelType' => Arr::pull($options, 'labelType'),
            'rotation' => Arr::pull($options, 'rotation'),
        ]);

        $optionSurcharges = Arr::pull($options, 'surcharges', []);

        $payload = [
            'category' => 'Parcel',
            'paymentType' => 'Prepaid',
            'billingAccount' => $this->_getBillingAccount(),
            'deliveryType' => (string)$rate->getServiceCode(),
            'unitOfMeasurement' => 'KC',
            'sender' => $this->_getAddress($shipment->getFrom()),
            'consignee' => $this->_getAddress($shipment->getTo()),
            'parcels' => $this->_getParcels($shipment),
        ];

        if ($surcharges = $this->_getSurcharges($shipment, is_array($optionSurcharges) ? $optionSurcharges : [])) {
            $payload['surcharges'] = $surcharges;
        }

        $payload = array_replace_recursive($payload, $options);

        $request = new Request([
            'endpoint' => 'shipment',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            $data = $this->_addCarrierErrors($response, Failure::OPERATION_LABELS);
            $httpResponse = $response->getResponse();

            // The shipment's ID is also in the `Location` header, so use it when the body leaves it out
            if (!$response->getErrorMessage() && !Arr::get($data, 'ID') && $httpResponse instanceof ResponseInterface) {
                $location = rtrim(parse_url($httpResponse->getHeaderLine('Location'), PHP_URL_PATH) ?: '', '/');

                if ($location !== '') {
                    $data['ID'] = basename($location);
                }
            }

            return $data;
        });

        $shipmentId = (string)(Arr::get($data, 'ID') ?: Arr::get($data, 'id', ''));
        $trackingNumber = (string)Arr::get($data, 'trackingNumber', '');
        $labels = [];

        if ($shipmentId !== '') {
            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'shipment/label/' . rawurlencode($shipmentId),
                'payload' => array_filter([
                    'query' => $labelQuery,
                    'headers' => [
                        'Accept' => 'application/pdf',
                        'Content-Type' => 'application/pdf',
                    ],
                ]),
            ]);

            $labelFile = $this->fetchLabelFile($request);

            // The shipment exists even when its label can't be downloaded, so its ID is kept with the failure
            if (!isset($labelFile['content'])) {
                $data = $this->mergeResponseErrors($data, $labelFile, $trackingNumber ?: $shipmentId);
            } else {
                $labels[] = new Label([
                    'carrier' => $this,
                    'response' => $data,
                    'rate' => $rate,
                    'trackingNumber' => $trackingNumber,
                    'labelId' => $shipmentId,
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

    public function getHttpClient(): HttpClient
    {
        if ($this->isProduction()) {
            $url = 'https://smart4i.gls-canada.com/v1/';
        } else {
            $url = 'https://sandbox-smart4i.gls-canada.com/v1/';
        }

        return $this->createHttpClient([
            'base_uri' => $url,
            'auth' => [$this->username, $this->password],
            'headers' => [
                // Smart4Integration also answers in XML
                'Accept' => 'application/json',
            ],
        ]);
    }


    // Private Methods
    // =========================================================================

    /**
     * The delivery types to quote, which are the allowed services when they're restricted.
     */
    private function _getRequestedServiceCodes(): array
    {
        $serviceCodes = array_map('strval', array_keys(self::getServiceCodes()));

        if (!$this->getAllowedServiceCodes()) {
            return $serviceCodes;
        }

        $allowedServiceCodes = array_map('strval', $this->getAllowedServiceCodes());

        return array_values(array_intersect($serviceCodes, $allowedServiceCodes));
    }

    /**
     * Smart4Integration only takes Canadian and US addresses, and up to 99 parcels in a shipment.
     */
    private function _validateShipment(Shipment $shipment, string $operation): ?array
    {
        foreach ([$shipment->getFrom(), $shipment->getTo()] as $address) {
            if (!in_array($this->_getCountryCode($address), ['CA', 'US'], true)) {
                return $this->_getConfigurationError($operation, 'GLS Canada only ships between addresses in Canada and the United States.');
            }
        }

        $count = count($shipment->getPackages());

        if ($count === 0) {
            return $this->_getConfigurationError($operation, 'GLS Canada needs at least one package.');
        }

        if ($count > self::MAX_PARCELS) {
            return $this->_getConfigurationError($operation, 'GLS Canada accepts up to ' . self::MAX_PARCELS . ' packages in a shipment.');
        }

        return null;
    }

    private function _getConfigurationError(string $operation, string $message): array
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

    /**
     * Billing accounts are numbers only, and parcel accounts have six digits.
     */
    private function _getBillingAccount(): ?string
    {
        $billingAccount = preg_replace('/\s+/', '', (string)$this->billingAccount);

        return $billingAccount !== '' ? $billingAccount : null;
    }

    /**
     * Rates only need the postal code, province and country of each address.
     */
    private function _getRateAddress(Address $address): array
    {
        return array_filter([
            'postalCode' => $this->_getPostalCode($address),
            'provinceCode' => strtoupper(trim($address->getStateProvince())),
            'countryCode' => $this->_getCountryCode($address),
        ], fn($value) => $value !== '');
    }

    /**
     * A full address, using the free-form address lines rather than Smart4Integration's split street fields.
     */
    private function _getAddress(Address $address): array
    {
        $fullName = trim($address->getFullName());
        $companyName = trim($address->getCompanyName());
        $street2 = trim(implode(' ', array_filter([trim($address->getStreet2()), trim($address->getStreet3())])));

        $contact = array_filter([
            'fullName' => $this->_truncate($fullName ?: $companyName, 80),
            'email' => trim($address->getEmail()),
            'telephone' => $this->_getPhone($address->getPhone()),
        ], fn($value) => $value !== '');

        return array_filter([
            'customerName' => $this->_truncate($companyName ?: $fullName, 100),
            'addressLine1' => $this->_truncate(trim($address->getStreet1()), 128),
            'addressLine2' => $this->_truncate($street2, 64),
            'city' => $this->_truncate(trim($address->getCity()), 30),
            'provinceCode' => strtoupper(trim($address->getStateProvince())),
            'postalCode' => $this->_getPostalCode($address),
            'countryCode' => $this->_getCountryCode($address),
            'contact' => $contact,
        ], fn($value) => $value !== '' && $value !== []);
    }

    /**
     * Canadian postal codes are sent without their space, and US ZIP codes as their first five digits.
     */
    private function _getPostalCode(Address $address): string
    {
        $postalCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $address->getPostalCode()));

        if ($this->_getCountryCode($address) === 'US') {
            return substr($postalCode, 0, 5);
        }

        return $postalCode;
    }

    private function _getCountryCode(Address $address): string
    {
        return strtoupper(trim($address->getCountryCode()));
    }

    /**
     * Smart4Integration wants a 10-digit North American phone number, without formatting or the country code. Any other
     * number is left out, as it fails the label.
     */
    private function _getPhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            $digits = substr($digits, 1);
        }

        return strlen($digits) === 10 ? $digits : '';
    }

    /**
     * Each package is its own parcel, in kilograms and centimetres. Smart4Integration calls the height `depth`.
     */
    private function _getParcels(Shipment $shipment): array
    {
        return array_map(function(Package $package) {
            return [
                'parcelType' => 'Box',
                'quantity' => 1,
                'weight' => (float)$package->getWeight(2),
                'length' => (float)$package->getLength(1),
                'width' => (float)$package->getWidth(1),
                'depth' => (float)$package->getHeight(1),
            ];
        }, $shipment->getPackages());
    }

    /**
     * GLS Canada treats every address as a business unless the residential delivery surcharge (`PHD`) is sent, so
     * it's added for residential addresses. Extra surcharges replace one of the same type.
     */
    private function _getSurcharges(Shipment $shipment, array $extra = []): array
    {
        $surcharges = [];

        if ($shipment->getTo()->isResidential()) {
            $surcharges['PHD'] = ['type' => 'PHD'];
        }

        foreach ($extra as $surcharge) {
            if (is_string($surcharge)) {
                $surcharge = ['type' => $surcharge];
            }

            $type = strtoupper(trim((string)Arr::get($surcharge, 'type', '')));

            if ($type !== '') {
                $surcharges[$type] = array_replace($surcharge, ['type' => $type]);
            }
        }

        return array_values($surcharges);
    }

    /**
     * A rate from one delivery type's quotes. An account can be quoted at several prices, such as general and
     * negotiated ones, and its negotiated price is the one it pays. Totals include fuel and Canadian sales taxes.
     */
    private function _createRate(string $serviceCode, array $data): ?Rate
    {
        $quotes = Arr::get($data, 'rates', []);
        $quotes = array_values(array_filter(is_array($quotes) ? $quotes : [], function($quote) use ($serviceCode) {
            if (!is_array($quote) || !is_numeric(Arr::get($quote, 'total'))) {
                return false;
            }

            $rateType = strtoupper(trim((string)Arr::get($quote, 'rateType', '')));

            return $rateType === '' || $rateType === $serviceCode;
        }));

        if (!$quotes) {
            return null;
        }

        $quote = $quotes[0];

        foreach ($quotes as $candidate) {
            if (strtoupper((string)Arr::get($candidate, 'accountType', '')) === 'NEG') {
                $quote = $candidate;

                break;
            }
        }

        $transitDays = (int)Arr::get($quote, 'transitDays', 0) ?: (int)Arr::get($data, 'delay', 0);

        return new Rate([
            'carrier' => $this,
            'response' => $quote,
            'serviceName' => self::getServiceCodes()[$serviceCode] ?? $serviceCode,
            'serviceCode' => $serviceCode,
            'rate' => round((float)$quote['total'], 2),
            'currency' => 'CAD',
            'deliveryDays' => $transitDays > 0 ? $transitDays : null,
        ]);
    }

    /**
     * The response data for every delivery type quoted, keyed by service code, with all their errors.
     */
    private function _combineResponses(array $responses): array
    {
        $data = [];

        foreach ($responses as $serviceCode => $response) {
            $data[$serviceCode] = Arr::except($response, ['__errors', '__failures']);
            $data = $this->mergeResponseErrors($data, $response, (string)$serviceCode);
        }

        return $data;
    }

    /**
     * Smart4Integration reports invalid fields as field names with a list of messages, and other errors, such as a
     * refused login, as a `Message`.
     */
    private function _addCarrierErrors(Response $response, string $operation): array
    {
        $data = $response->json();

        if (!$response->getErrorMessage()) {
            return $data;
        }

        $messages = [];
        $fields = Arr::get($data, 'ModelState');
        $fields = is_array($fields) ? $fields : $data;

        foreach ($fields as $field => $fieldMessages) {
            if (!is_array($fieldMessages)) {
                continue;
            }

            foreach ($fieldMessages as $message) {
                $message = is_string($message) ? trim($message) : '';

                if ($message !== '') {
                    $messages[] = is_string($field) && trim($field) !== '' ? trim($field) . ': ' . $message : $message;
                }
            }
        }

        if (!$messages) {
            $message = Arr::get($data, 'Message', Arr::get($data, 'message'));

            if (is_string($message) && trim($message) !== '') {
                $messages[] = trim($message);
            }
        }

        foreach ($messages as $message) {
            $data['__errors'][] = $message;

            $data['__failures'][] = $this->createFailure($operation, [
                'category' => Failure::CATEGORY_CARRIER,
                'message' => $message,
                'statusCode' => $response->getResponse() ? $response->getStatusCode() : null,
            ]);
        }

        return $data;
    }

    /**
     * Activities, newest first. Their order isn't documented, so they're sorted by date, and activities at the same
     * time keep their order.
     */
    private function _sortActivitiesNewestFirst(mixed $activities): array
    {
        $activities = array_values(array_filter(is_array($activities) ? $activities : [], 'is_array'));
        $timestamps = array_map(fn(array $activity) => strtotime((string)Arr::get($activity, 'activityDate', '')) ?: 0, $activities);
        $keys = array_keys($activities);

        usort($keys, fn($a, $b) => [$timestamps[$b], $a] <=> [$timestamps[$a], $b]);

        return array_map(fn($key) => $activities[$key], $keys);
    }

    private function _getActivityDescription(array $activity): string
    {
        return trim((string)Arr::get($activity, 'status', '')) ?: trim((string)Arr::get($activity, 'statusDetail', ''));
    }

    /**
     * An activity's status from its group: pickup (`PU`), transit (`TR`), delivery (`DL`) or exception (`EX`).
     */
    private function _mapTrackingStatus(array $activity): string
    {
        $group = strtoupper(trim((string)Arr::get($activity, 'group', '')));
        $status = strtolower((string)Arr::get($activity, 'status', ''));

        return match (true) {
            $group === 'DL' && str_contains($status, 'out for delivery') => Tracking::STATUS_OUT_FOR_DELIVERY,
            $group === 'DL' => Tracking::STATUS_DELIVERED,
            $group === 'EX' => Tracking::STATUS_FAILURE,
            in_array($group, ['PU', 'TR'], true) => Tracking::STATUS_IN_TRANSIT,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    /**
     * The name on the proof of delivery, when there is one.
     */
    private function _getSignedBy(array $data): ?string
    {
        $images = Arr::get($data, 'activityImages', []);

        foreach (is_array($images) ? $images : [] as $image) {
            if (is_array($image) && strtoupper((string)Arr::get($image, 'imageType', '')) === 'POD') {
                $name = trim((string)Arr::get($image, 'clientName', ''));

                if ($name !== '') {
                    return $name;
                }
            }
        }

        return null;
    }

    private function _truncate(string $value, int $length): string
    {
        return mb_substr($value, 0, $length);
    }
}
