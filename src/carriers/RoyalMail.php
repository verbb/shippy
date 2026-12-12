<?php
namespace verbb\shippy\carriers;

use DateTime;
use Exception;
use Illuminate\Support\Arr;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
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

class RoyalMail extends AbstractCarrier
{
    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Royal Mail';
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
        return [Label::FORMAT_PDF];
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return "https://www.royalmail.com/portal/rm/track?trackNumber={$trackingNumber}";
    }

    public static function getServiceCodes(): array
    {
        return [
            // Domestic
            'first-class' => 'Royal Mail 1st Class',
            'first-class-signed' => 'Royal Mail Signed For® 1st Class',
            'second-class' => 'Royal Mail 2nd Class',
            'second-class-signed' => 'Royal Mail Signed For® 2nd Class',

            'special-delivery-9am' => 'Royal Mail Special Delivery Guaranteed by 9am®',
            'special-delivery-1pm' => 'Royal Mail Special Delivery Guaranteed by 1pm®',

            'parcelforce-express-9' => 'Parcelforce Worldwide Express 9',
            'parcelforce-express-10' => 'Parcelforce Worldwide Express 10',
            'parcelforce-express-am' => 'Parcelforce Worldwide Express AM',
            'parcelforce-express-24' => 'Parcelforce Worldwide Express 24',
            'parcelforce-express-48' => 'Parcelforce Worldwide Express 48',
            'parcelforce-express-48-large' => 'Parcelforce Worldwide Express 48 Large',

            'tracked-24' => 'Royal Mail Tracked 24',
            'tracked-48' => 'Royal Mail Tracked 48',
            'tracked-24-signature' => 'Royal Mail Tracked 24 with Signature',
            'tracked-48-signature' => 'Royal Mail Tracked 48 with Signature',

            // International
            'international-standard' => 'Royal Mail International Standard',
            'international-tracked-signed' => 'Royal Mail International Tracked & Signed',
            'international-tracked' => 'Royal Mail International Tracked',
            'international-signed' => 'Royal Mail International Signed',
            'international-economy' => 'Royal Mail International Economy',

            'parcelforce-europriority' => 'Parcelforce Worldwide Global Priority Europe',
            'parcelforce-irelandexpress' => 'Parcelforce Worldwide Ireland Express',
            'parcelforce-globaleconomy' => 'Parcelforce Worldwide Global Economy',
            'parcelforce-globalexpress' => 'Parcelforce Worldwide Global Express',
            'parcelforce-globalpriority' => 'Parcelforce Worldwide Global Priority Rest of World',
            'parcelforce-globalvalue' => 'Parcelforce Worldwide Global Value',
        ];
    }

    /**
     * The Parcelforce Worldwide services. Their Click & Drop orders are booked on the Parcelforce shipping account
     * when `parcelforceShippingAccountName` is set.
     */
    public static function getParcelforceServiceCodes(): array
    {
        return array_filter(self::getServiceCodes(), fn($serviceCode) => str_starts_with($serviceCode, 'parcelforce-'), ARRAY_FILTER_USE_KEY);
    }


    // Properties
    // =========================================================================

    protected ?string $clientId = null;
    protected ?string $clientSecret = null;
    protected ?string $clickAndDropApiKey = null;
    protected ?string $ratesType = 'online';
    protected bool $acceptTerms = true;
    protected bool $checkCompensation = true;
    protected bool $includeVat = true;
    protected bool $useClickAndDropLabels = false;
    protected array $clickAndDropServiceCodes = [];
    protected bool $includeReturnsLabel = true;
    protected ?string $clickAndDropShippingAccountName = null;
    protected ?string $parcelforceShippingAccountName = null;


    // Public Methods
    // =========================================================================

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function setClientId(?string $clientId): RoyalMail
    {
        $this->clientId = $clientId;

        return $this;
    }

    public function getClientSecret(): ?string
    {
        return $this->clientSecret;
    }

    public function setClientSecret(?string $clientSecret): RoyalMail
    {
        $this->clientSecret = $clientSecret;

        return $this;
    }

    public function getRatesType(): ?string
    {
        return $this->ratesType;
    }

    public function setRatesType(?string $ratesType): RoyalMail
    {
        $this->ratesType = $ratesType;

        return $this;
    }

    public function getClickAndDropApiKey(): ?string
    {
        return $this->clickAndDropApiKey;
    }

    public function setClickAndDropApiKey(?string $clickAndDropApiKey): RoyalMail
    {
        $this->clickAndDropApiKey = $clickAndDropApiKey;

        return $this;
    }

    public function isAcceptTerms(): bool
    {
        return $this->acceptTerms;
    }

    public function setAcceptTerms(bool $acceptTerms): RoyalMail
    {
        $this->acceptTerms = $acceptTerms;

        return $this;
    }

    public function isCheckCompensation(): bool
    {
        return $this->checkCompensation;
    }

    public function setCheckCompensation(bool $checkCompensation): RoyalMail
    {
        $this->checkCompensation = $checkCompensation;

        return $this;
    }

    public function isIncludeVat(): bool
    {
        return $this->includeVat;
    }

    public function setIncludeVat(bool $includeVat): RoyalMail
    {
        $this->includeVat = $includeVat;

        return $this;
    }

    public function isUseClickAndDropLabels(): bool
    {
        return $this->useClickAndDropLabels;
    }

    public function setUseClickAndDropLabels(bool $useClickAndDropLabels): RoyalMail
    {
        $this->useClickAndDropLabels = $useClickAndDropLabels;

        return $this;
    }

    public function getClickAndDropServiceCodes(): array
    {
        return $this->clickAndDropServiceCodes;
    }

    /**
     * @param array $clickAndDropServiceCodes Your Click & Drop account's service codes, keyed by Shippy service code
     */
    public function setClickAndDropServiceCodes(array $clickAndDropServiceCodes): RoyalMail
    {
        $this->clickAndDropServiceCodes = $clickAndDropServiceCodes;

        return $this;
    }

    public function isIncludeReturnsLabel(): bool
    {
        return $this->includeReturnsLabel;
    }

    public function setIncludeReturnsLabel(bool $includeReturnsLabel): RoyalMail
    {
        $this->includeReturnsLabel = $includeReturnsLabel;

        return $this;
    }

    public function getClickAndDropShippingAccountName(): ?string
    {
        return $this->clickAndDropShippingAccountName;
    }

    public function setClickAndDropShippingAccountName(?string $clickAndDropShippingAccountName): RoyalMail
    {
        $this->clickAndDropShippingAccountName = $clickAndDropShippingAccountName;

        return $this;
    }

    public function getParcelforceShippingAccountName(): ?string
    {
        return $this->parcelforceShippingAccountName;
    }

    public function setParcelforceShippingAccountName(?string $parcelforceShippingAccountName): RoyalMail
    {
        $this->parcelforceShippingAccountName = $parcelforceShippingAccountName;

        return $this;
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        // A merchant's own prices replace the list prices, whichever rates type is set
        if ($this->getPriceTable()) {
            return $this->getPriceTableRateResponse($shipment, 'GBP');
        }

        if (!in_array(strtolower($this->ratesType ?? 'online'), ['online', 'postoffice'], true)) {
            throw new InvalidRequestException('The ratesType parameter must be “online” or “postOffice”.');
        }

        $rates = [];

        foreach (self::getServiceCodes() as $serviceCode => $serviceName) {
            if ($rate = RoyalMailRates::getRate($serviceCode, $this, $shipment)) {
                $rates[] = $rate;
            }
        }

        return new RateResponse([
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
                'endpoint' => "mailpieces/v2/{$trackingNumber}/events",
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                $json = $response->json();

                // Errors come with an HTTP error status, and describe what went wrong
                if (!Arr::get($json, 'mailPieces')) {
                    foreach (Arr::get($json, 'errors', []) ?? [] as $error) {
                        if (is_array($error) && ($message = Arr::get($error, 'errorDescription'))) {
                            $json['__errors'][] = implode(': ', array_filter([Arr::get($error, 'errorCode'), $message]));
                        }
                    }

                    if (empty($json['__errors']) && ($message = Arr::get($json, 'moreInformation'))) {
                        $json['__errors'][] = (string)$message;
                    }
                }

                return $json;
            });

            $responses[$trackingNumber] = $data;

            if (Arr::get($data, 'mailPieces', '')) {
                $statusCode = (string)Arr::get($data, 'mailPieces.summary.statusCategory', '');
                $status = $this->_mapTrackingStatus($statusCode);

                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => $data,
                    'trackingNumber' => $trackingNumber,
                    'status' => $status,
                    'estimatedDelivery' => Arr::get($data, 'mailPieces.estimatedDelivery.date', ''),
                    'details' => array_map(function($detail) {
                        return new TrackingDetail([
                            'location' => Arr::get($detail, 'locationName', ''),
                            'description' => Arr::get($detail, 'eventName', ''),
                            'date' => Arr::get($detail, 'eventDateTime', ''),
                        ]);
                    }, Arr::get($data, 'mailPieces.events', [])),
                ]);
            }
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * @throws InvalidRequestException
     * @throws Exception
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $options = $this->resolveLabelOptions($options);

        if ($this->useClickAndDropLabels) {
            // An empty key would only be rejected by Click & Drop
            if (!$this->clickAndDropApiKey) {
                throw new InvalidRequestException('The clickAndDropApiKey parameter is required');
            }

            $countryCode = $shipment->getTo()->getCountryCode();

            // Billing details are only needed for address book recipients, so they're left to the label options
            $order = [
                'recipient' => [
                    'address' => [
                        'fullName' => $shipment->getTo()->getFullName(),
                        'companyName' => $shipment->getTo()->getCompanyName(),
                        'addressLine1' => $shipment->getTo()->getStreet1(),
                        'addressLine2' => $shipment->getTo()->getStreet2(),
                        'addressLine3' => $shipment->getTo()->getStreet3(),
                        'city' => $shipment->getTo()->getCity(),
                        'county' => $shipment->getTo()->getStateProvince(),
                        'postcode' => $this->_formatPostcode($shipment->getTo()->getPostalCode(), $countryCode),
                        'countryCode' => $countryCode,
                    ],
                    'phoneNumber' => $this->_getClickAndDropPhone($shipment->getTo()),
                    'emailAddress' => $shipment->getTo()->getEmail(),
                ],
                'sender' => [
                    'tradingName' => $shipment->getFrom()->getCompanyName(),
                    'phoneNumber' => $this->_getClickAndDropPhone($shipment->getFrom()),
                    'emailAddress' => $shipment->getFrom()->getEmail(),
                ],
                'packages' => array_map(function($package) use ($rate, $countryCode) {
                    return [
                        'weightInGrams' => (int)$package->getWeight(0),
                        'packageFormatIdentifier' => $this->_getPackageFormat($package, $rate->getServiceCode(), $countryCode),
                        'dimensions' => [
                            'heightInMms' => (int)$package->getHeight(0),
                            'widthInMms' => (int)$package->getWidth(0),
                            'depthInMms' => (int)$package->getLength(0),
                        ],
                    ];
                }, array_values($shipment->getPackages())),
                'orderDate' => (new DateTime())->format('c'),
                'subtotal' => 0,
                'shippingCostCharged' => 0,
                'total' => 0,
                'label' => [
                    'includeLabelInResponse' => true,
                    'includeCN' => true,
                    'includeReturnsLabel' => $this->includeReturnsLabel,
                ],
            ];

            // Click & Drop service codes depend on the account, so they're only sent when mapped
            if ($serviceCode = $this->clickAndDropServiceCodes[$rate->getServiceCode()] ?? null) {
                $order['postageDetails']['serviceCode'] = (string)$serviceCode;
            }

            // Accounts with more than one shipping account, such as Royal Mail and Parcelforce, must name the one
            // each order is booked on. It's only sent when set, as single-account orders don't need it.
            if ($shippingAccountName = $this->_getShippingAccountName($rate->getServiceCode())) {
                $order['postageDetails']['shippingAccountName'] = $shippingAccountName;
            }

            // Label options are Click & Drop order fields, and replace the order's own
            $payload = [
                'items' => [array_replace_recursive($order, $options)],
            ];

            $request = new Request([
                'httpClient' => $this->getClickDropClient(),
                'endpoint' => 'orders',
                'payload' => [
                    'json' => $payload,
                ],
            ]);

            $data = $this->fetchLabels($request, function(Response $response) {
                $json = $response->json();

                // A request Click & Drop can't process at all returns an error message
                if (is_string($message = Arr::get($json, 'message')) && $message !== '') {
                    $json['__errors'][] = implode(': ', array_filter([Arr::get($json, 'code'), $message, Arr::get($json, 'details')]));
                }

                // Click & Drop returns orders it couldn't create, and labels it couldn't generate, with a successful response
                foreach (Arr::get($json, 'failedOrders', []) ?? [] as $failedOrder) {
                    foreach (Arr::get($failedOrder, 'errors', []) ?? [] as $error) {
                        $json['__errors'][] = implode(': ', array_filter([Arr::get($error, 'errorCode'), Arr::get($error, 'errorMessage')]));
                    }
                }

                foreach (Arr::get($json, 'createdOrders', []) ?? [] as $createdOrder) {
                    foreach (Arr::get($createdOrder, 'labelErrors', []) ?? [] as $error) {
                        $json['__errors'][] = implode(': ', array_filter([Arr::get($error, 'code'), Arr::get($error, 'message')]));
                    }
                }

                return $json;
            });

            $labels = [];

            foreach (Arr::get($data, 'createdOrders', []) ?? [] as $order) {
                // Orders can be created without a label, such as when generating it fails, or for
                // accounts that can't generate labels through the API
                if (!Arr::get($order, 'label')) {
                    if (!Arr::get($order, 'labelErrors')) {
                        $data['__errors'][] = 'Click & Drop created order ' . Arr::get($order, 'orderIdentifier') . ' without a label.';
                    }

                    continue;
                }

                // Each package has its own tracking number, but the order has one label file for all of them, so
                // they're kept on the label's response, with the order's number first
                $trackingNumbers = array_values(array_unique(array_filter(array_map('strval', array_merge(
                    [Arr::get($order, 'trackingNumber')],
                    array_column(Arr::get($order, 'packages', []) ?? [], 'trackingNumber'),
                )))));

                $order['trackingNumbers'] = $trackingNumbers;

                $labels[] = new Label([
                    'carrier' => $this,
                    'response' => $order,
                    'rate' => $rate,
                    'trackingNumber' => $trackingNumbers[0] ?? '',
                    'labelId' => Arr::get($order, 'orderIdentifier'),
                    'labelData' => Arr::get($order, 'label'),
                    'labelMime' => 'application/pdf',
                ]);
            }

            return new LabelResponse([
                'response' => $data,
                'labels' => $labels,
            ]);
        }

        throw new Exception('Not implemented.');
    }

    public function canFetchTrackingStatus(): bool
    {
        // Tracking uses the Royal Mail API, which needs its own credentials
        return parent::canFetchTrackingStatus() && $this->clientId && $this->clientSecret;
    }

    public function canCreateLabels(): bool
    {
        // Labels are only created through a Click & Drop account
        return $this->useClickAndDropLabels && $this->clickAndDropApiKey;
    }

    public function getHttpClient(): HttpClient
    {
        return $this->createHttpClient([
            'base_uri' => 'https://api.royalmail.net/',
            'headers' => [
                'X-Accept-RMG-Terms' => $this->acceptTerms ? 'yes' : 'no',
                'X-IBM-Client-Id' => $this->clientId,
                'X-IBM-Client-Secret' => $this->clientSecret,
                'Accept' => 'application/json',
            ],
        ]);
    }

    public function getClickDropClient(): HttpClient
    {
        return $this->createHttpClient([
            'base_uri' => 'https://api.parcel.royalmail.com/api/v1/',
            'headers' => [
                'Authorization' => $this->_getClickAndDropAuthorization(),
                'Accept' => 'application/json',
            ],
        ]);
    }


    // Private Methods
    // =========================================================================

    private function _getClickAndDropAuthorization(): string
    {
        $key = trim((string)$this->clickAndDropApiKey);

        // Click & Drop uses the Bearer scheme. Keys already entered with the prefix are sent as they are.
        if ($key === '' || preg_match('/^Bearer\s/i', $key)) {
            return $key;
        }

        return 'Bearer ' . $key;
    }

    /**
     * The Click & Drop shipping account an order for a service is booked on. Parcelforce services use the
     * Parcelforce account when one is set, and every other service uses the main account.
     */
    private function _getShippingAccountName(string $serviceCode): ?string
    {
        $names = [$this->clickAndDropShippingAccountName];

        if (array_key_exists($serviceCode, self::getParcelforceServiceCodes())) {
            array_unshift($names, $this->parcelforceShippingAccountName);
        }

        foreach ($names as $name) {
            if (($name = trim((string)$name)) !== '') {
                return $name;
            }
        }

        return null;
    }

    /**
     * Click & Drop takes phone numbers of up to 25 characters. A longer one fails the label, so it's left out.
     */
    private function _getClickAndDropPhone(Address $address): string
    {
        $phone = trim($address->getPhone());

        return mb_strlen($phone) <= 25 ? $phone : '';
    }

    /**
     * Formats a UK, Channel Islands or Isle of Man postcode with its usual space, which Shippy's addresses remove.
     */
    private function _formatPostcode(string $postcode, string $countryCode): string
    {
        $compact = strtoupper(str_replace(' ', '', $postcode));

        if (in_array($countryCode, ['GB', 'JE', 'GG', 'IM'], true) && preg_match('/^[A-Z]{1,2}[0-9][A-Z0-9]?[0-9][A-Z]{2}$/', $compact)) {
            return substr($compact, 0, -3) . ' ' . substr($compact, -3);
        }

        return $postcode;
    }

    /**
     * The Click & Drop package format for a package, from Royal Mail's size and weight limits for each format.
     */
    private function _getPackageFormat(Package $package, string $serviceCode, string $countryCode): string
    {
        $formats = ['undefined', 'letter', 'largeLetter', 'smallParcel', 'mediumParcel', 'largeParcel', 'parcel', 'documents'];

        // A package can name its Click & Drop format
        if (in_array($package->getPackageType(), $formats, true)) {
            return $package->getPackageType();
        }

        // Parcelforce services only take parcels
        if (str_starts_with($serviceCode, 'parcelforce-')) {
            return 'parcel';
        }

        $dimensions = [(float)$package->getLength(), (float)$package->getWidth(), (float)$package->getHeight()];
        rsort($dimensions);
        $weight = (float)$package->getWeight();

        $fits = function(array $limits, int $maxWeight) use ($dimensions, $weight): bool {
            return $weight <= $maxWeight && $dimensions[0] <= $limits[0] && $dimensions[1] <= $limits[1] && $dimensions[2] <= $limits[2];
        };

        if ($fits([240, 165, 5], 100)) {
            return 'letter';
        }

        if ($fits([353, 250, 25], 750)) {
            return 'largeLetter';
        }

        // Small and medium parcels are UK formats. Bigger parcels, and parcels sent abroad, are booked as parcels.
        if (in_array($countryCode, ['GB', 'JE', 'GG', 'IM'], true)) {
            if ($fits([450, 350, 160], 2000)) {
                return 'smallParcel';
            }

            if ($fits([610, 460, 460], 20000)) {
                return 'mediumParcel';
            }
        }

        return 'parcel';
    }

    private function _mapTrackingStatus(string $status): string
    {
        return match ($status) {
            'IN TRANSIT' => Tracking::STATUS_IN_TRANSIT,
            'DELIVERED' => Tracking::STATUS_DELIVERED,
            default => Tracking::STATUS_UNKNOWN,
        };
    }
}
