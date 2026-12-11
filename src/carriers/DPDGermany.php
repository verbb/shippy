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
use DateTimeZone;

use Illuminate\Support\Arr;

/**
 * DPD Germany through the DPD Cloud Service, a REST API for shipping software. Each request carries the software
 * partner's credentials and the DPD customer's Cloud user credentials as headers.
 *
 * DPD has no rates API and charges each business its own contract prices, so rates come from a price table.
 */
class DPDGermany extends AbstractCarrier
{
    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'DPD Germany';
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
        return 'https://tracking.dpd.de/status/en_US/parcel/' . rawurlencode($trackingNumber);
    }

    /**
     * The Cloud Service's shipping products. Its cash on delivery products are left out, because DPD discontinued
     * cash on delivery in 2020, and so are its returns products, which aren't outbound services.
     */
    public static function getServiceCodes(): array
    {
        return [
            'Classic' => 'DPD Classic',
            'Classic_Predict' => 'DPD Predict',
            'Shop_Delivery' => 'DPD Shop Delivery',
            'Express_830' => 'DPD Express 8:30',
            'Express_10' => 'DPD Express 10:00',
            'Express_12' => 'DPD Express 12:00',
            'Express_18' => 'DPD Express 18:00',
            'Express_12_Saturday' => 'DPD Express 12:00 Saturday',
            'Express_International' => 'DPD Express International',
        ];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['Shop_Delivery'];
    }


    // Constants
    // =========================================================================

    public const API_VERSION = '100';
    public const MAX_ORDERS = 30;

    // Cloud Service errors for credentials it doesn't accept
    private const AUTHENTICATION_ERRORS = [2000, 2001, 2002, 2021];


    // Properties
    // =========================================================================

    protected ?string $partnerName = null;
    protected ?string $partnerToken = null;
    protected ?string $cloudUserId = null;
    protected ?string $userToken = null;
    protected string $language = 'en_EN';
    protected string $labelSize = 'PDF_A6';
    protected string $labelStartPosition = 'UpperLeft';


    // Public Methods
    // =========================================================================

    public function getPartnerName(): ?string
    {
        return $this->partnerName;
    }

    public function setPartnerName(?string $partnerName): DPDGermany
    {
        $this->partnerName = $partnerName;

        return $this;
    }

    public function getPartnerToken(): ?string
    {
        return $this->partnerToken;
    }

    public function setPartnerToken(?string $partnerToken): DPDGermany
    {
        $this->partnerToken = $partnerToken;

        return $this;
    }

    public function getCloudUserId(): ?string
    {
        return $this->cloudUserId;
    }

    public function setCloudUserId(string|int|null $cloudUserId): DPDGermany
    {
        $this->cloudUserId = $cloudUserId === null ? null : (string)$cloudUserId;

        return $this;
    }

    public function getUserToken(): ?string
    {
        return $this->userToken;
    }

    public function setUserToken(?string $userToken): DPDGermany
    {
        $this->userToken = $userToken;

        return $this;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    /**
     * The language of DPD's messages, `en_EN` or `de_DE`.
     */
    public function setLanguage(string $language): DPDGermany
    {
        $this->language = $language;

        return $this;
    }

    public function getLabelSize(): string
    {
        return $this->labelSize;
    }

    /**
     * `PDF_A6` for one label per page, or `PDF_A4` for four labels on each A4 page.
     */
    public function setLabelSize(string $labelSize): DPDGermany
    {
        $this->labelSize = $labelSize;

        return $this;
    }

    public function getLabelStartPosition(): string
    {
        return $this->labelStartPosition;
    }

    /**
     * Where the first label goes on an A4 page: `UpperLeft`, `UpperRight`, `LowerLeft` or `LowerRight`.
     */
    public function setLabelStartPosition(string $labelStartPosition): DPDGermany
    {
        $this->labelStartPosition = $labelStartPosition;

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
     * Tracks each parcel number with the Cloud Service's `getOrderStatus`. DPD only returns the recipient's details
     * and the full history when it's sent the recipient's postcode, which the `postalCode` option gives, either as a
     * string for every number or as an array keyed by tracking number.
     *
     * @throws InvalidRequestException
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('partnerName', 'partnerToken', 'cloudUserId', 'userToken');

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', (string)$trackingNumber);
            $postalCode = $options['postalCode'] ?? null;

            if (is_array($postalCode)) {
                $postalCode = $postalCode[$trackingNumber] ?? null;
            }

            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'getOrderStatus' . $this->_getPath([$trackingNumber, str_replace(' ', '', (string)$postalCode)]),
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_processResponse($response, Failure::OPERATION_TRACKING);
            });

            $responses[$trackingNumber] = $data;

            // The status is under `OrderStatus`, though DPD's older examples show it at the top level
            $status = Arr::get($data, 'OrderStatus');
            $status = is_array($status) ? $status : $data;

            if (!Arr::get($status, 'ParcelNo') && !Arr::get($status, 'LastStatusInfo')) {
                continue;
            }

            $details = $this->_getTrackingDetails($status);
            $weight = Arr::get($status, 'OrderInformation.Weight');

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => $data,
                'trackingNumber' => (string)(Arr::get($status, 'ParcelNo') ?: $trackingNumber),
                'status' => $this->_mapTrackingStatus((string)Arr::get($status, 'LastStatusInfo.StatusID', '')),
                'statusDetail' => Arr::get($status, 'LastStatusInfo.Description') ?: Arr::get($status, 'LastStatusInfo.Headline'),
                'estimatedDelivery' => Arr::get($status, 'OrderInformation.EstimatedDeliveryTime') ?: null,
                'weight' => is_scalar($weight) && $weight !== '' ? (string)$weight : null,
                'weightUnit' => is_scalar($weight) && $weight !== '' ? 'kg' : null,
                'details' => $details,
            ]);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates one DPD order for each package, all in one request, as the Cloud Service has no multi-parcel
     * shipments. DPD returns one PDF with every package's label, so the response has one label, whose tracking
     * number is the first parcel's and whose `trackingNumbers` lists every parcel's.
     *
     * @throws InvalidRequestException
     * @throws UnsupportedLabelFormatException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('partnerName', 'partnerToken', 'cloudUserId', 'userToken');

        // The pickup point is read before the options are resolved, which removes it
        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);

        $serviceCode = (string)$rate->getServiceCode();
        $parcelShopId = 0;

        if ($this->isPickupPointService($serviceCode)) {
            if (!$pickupPoint) {
                return new LabelResponse([
                    'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'DPD Shop Delivery labels need the customer’s chosen DPD Pickup parcel shop as the `pickupPoint` label option.'),
                ]);
            }

            if (!ctype_digit($pickupPoint->getId())) {
                return new LabelResponse([
                    'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'DPD parcel shop IDs are numbers, but the `pickupPoint` label option is “' . $pickupPoint->getId() . '”.'),
                ]);
            }

            $parcelShopId = (int)$pickupPoint->getId();
        }

        $packages = array_values($shipment->getPackagesForCarrier($this));

        if (count($packages) > self::MAX_ORDERS) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'DPD creates labels for at most ' . self::MAX_ORDERS . ' packages at a time.'),
            ]);
        }

        // Label options are Cloud Service fields. `ShipAddress` and `ParcelData` apply to every package's order.
        $shipAddress = array_replace($this->_getShipAddress($shipment->getTo()), Arr::pull($options, 'ShipAddress', []) ?? []);
        $parcelData = Arr::pull($options, 'ParcelData', []) ?? [];

        $orderDataList = [];

        foreach ($packages as $index => $package) {
            $orderDataList[] = [
                'ShipAddress' => $shipAddress,
                'ParcelShopID' => $parcelShopId,
                'ParcelData' => array_replace($this->_getParcelData($package, $serviceCode, $index), $parcelData),
            ];
        }

        $payload = array_replace_recursive([
            'OrderAction' => 'startOrder',
            'OrderSettings' => [
                'ShipDate' => (new DateTime())->format('Y-m-d'),
                'LabelSize' => $this->labelSize,
                'LabelStartPosition' => $this->labelStartPosition,
            ],
        ], $options);

        $payload['OrderSettings']['ShipDate'] = $this->_formatShipDate($payload['OrderSettings']['ShipDate'] ?? null);
        $payload['OrderDataList'] = $orderDataList;

        $request = new Request([
            'endpoint' => 'setOrder',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            return $this->_processResponse($response, Failure::OPERATION_LABELS);
        });

        $labels = [];
        $labelPdf = (string)Arr::get($data, 'LabelResponse.LabelPDF', '');

        $trackingNumbers = array_values(array_filter(array_map(function($labelData) {
            return is_array($labelData) ? (string)Arr::get($labelData, 'ParcelNo', '') : '';
        }, Arr::get($data, 'LabelResponse.LabelDataList', []) ?? [])));

        if ($labelPdf !== '') {
            $labels[] = new Label([
                'carrier' => $this,
                'response' => array_replace(Arr::get($data, 'LabelResponse', []), ['trackingNumbers' => $trackingNumbers]),
                'rate' => $rate,
                'trackingNumber' => $trackingNumbers[0] ?? '',
                'labelId' => $trackingNumbers[0] ?? '',
                'labelData' => $labelPdf,
                'labelMime' => 'application/pdf',
            ]);
        } elseif (Arr::get($data, 'Ack') === true && Arr::get($payload, 'OrderAction') === 'startOrder') {
            $data['__errors'][] = 'DPD accepted the order without returning a label.';
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Finds DPD Pickup parcel shops and lockers near an address with the Cloud Service's Parcel Shop Finder. It
     * searches by the address's street, postcode, city and country, or by coordinates when the `latitude` and
     * `longitude` options are set. The `service` option is the service the shops must offer, `ConsigneePickup` by
     * default, and `hideOnClosedAt` leaves out shops that are closed at that time.
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        if (!$this->_hasCredentials()) {
            return new PickupPointResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_PICKUP_POINTS, 'DPD pickup points need the partner name and token, and the Cloud user ID and token.'),
            ]);
        }

        // DPD returns at most 100 shops
        $limit = max(1, min(100, (int)($options['limit'] ?? 10)));
        $service = (string)($options['service'] ?? 'ConsigneePickup');
        $hideOnClosedAt = $options['hideOnClosedAt'] ?? null;

        if ($hideOnClosedAt instanceof DateTimeInterface) {
            $hideOnClosedAt = (clone $hideOnClosedAt)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s');
        }

        if (isset($options['latitude'], $options['longitude'])) {
            $segments = [
                (string)$limit,
                $this->_formatCoordinate((float)$options['longitude']),
                $this->_formatCoordinate((float)$options['latitude']),
                $service,
                (string)$hideOnClosedAt,
            ];
        } else {
            [$street, $houseNo] = $this->_splitStreet($address->getStreet1(), $address->getStreet2());

            $segments = [
                (string)$limit,
                $street,
                $houseNo,
                $address->getPostalCode(),
                $address->getCity(),
                $address->getCountryCode(),
                $service,
                (string)$hideOnClosedAt,
            ];
        }

        $request = new Request([
            'method' => 'GET',
            'endpoint' => 'ParcelShopFinder' . $this->_getPath($segments),
        ]);

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            return $this->_processResponse($response, Failure::OPERATION_PICKUP_POINTS);
        });

        $pickupPoints = [];

        foreach (Arr::get($data, 'ParcelShopList', []) ?? [] as $shop) {
            if (!is_array($shop) || !Arr::get($shop, 'ParcelShopID')) {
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
        $host = $this->isProduction() ? 'cloud.dpd.com' : 'cloud-stage.dpd.com';

        return $this->createHttpClient([
            'base_uri' => "https://{$host}/api/v1/",
            'headers' => [
                // Credentials are sent as headers with hyphens. DPD rejects the dotted names its SOAP fields use.
                'Version' => self::API_VERSION,
                'Language' => $this->language,
                'PartnerCredentials-Name' => (string)$this->partnerName,
                'PartnerCredentials-Token' => (string)$this->partnerToken,
                'UserCredentials-cloudUserID' => (string)$this->cloudUserId,
                'UserCredentials-Token' => (string)$this->userToken,
                'Accept' => 'application/json',
            ],
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        $size = strtoupper(trim((string)($labelOptions['size'] ?? '')));

        if (!in_array($size, ['A4', 'A6'], true)) {
            return [];
        }

        return [
            'OrderSettings' => [
                'LabelSize' => 'PDF_' . $size,
            ],
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['OrderSettings.LabelSize'];
    }


    // Private Methods
    // =========================================================================

    private function _hasCredentials(): bool
    {
        return $this->partnerName && $this->partnerToken && $this->cloudUserId && $this->userToken;
    }

    /**
     * Adds the errors DPD lists in `ErrorDataList`, which it returns with `Ack` set to false.
     */
    private function _processResponse(Response $response, string $operation): array
    {
        $json = $response->json();
        $statusCode = $response->getResponse() ? $response->getStatusCode() : null;

        foreach (Arr::get($json, 'ErrorDataList', []) ?? [] as $error) {
            if (!is_array($error)) {
                continue;
            }

            $code = Arr::get($error, 'ErrorCode');
            $message = implode(': ', array_filter([$code, Arr::get($error, 'ErrorMsgLong') ?: Arr::get($error, 'ErrorMsgShort')]));

            if ($message === '') {
                continue;
            }

            $json['__errors'][] = $message;

            $json['__failures'][] = $this->createFailure($operation, [
                'category' => in_array((int)Arr::get($error, 'ErrorID'), self::AUTHENTICATION_ERRORS, true) ? Failure::CATEGORY_AUTHENTICATION : Failure::CATEGORY_CARRIER,
                'code' => $code !== null ? (string)$code : null,
                'message' => $message,
                'statusCode' => $statusCode,
            ]);
        }

        // Errors outside the Cloud Service, such as an unknown URL, come from the web server as a message
        if (empty($json['__errors']) && is_string($message = Arr::get($json, 'Message')) && $message !== '') {
            $json['__errors'][] = $message;
        }

        if (empty($json['__errors']) && Arr::get($json, 'Ack') === false && !$response->getErrorMessage()) {
            $json['__errors'][] = 'DPD didn’t accept the request, and gave no reason.';
        }

        return $json;
    }

    /**
     * The REST URL path for a list of parameters. DPD takes `null` for an empty parameter, and doesn't allow a `.`
     * before a `/`, so a trailing full stop, such as in `Musterstr.`, is removed.
     */
    private function _getPath(array $segments): string
    {
        $segments = array_map(function($segment) {
            $segment = rtrim(trim((string)$segment), '.');

            return $segment === '' ? 'null' : rawurlencode($segment);
        }, $segments);

        return '/' . implode('/', $segments);
    }

    private function _formatCoordinate(float $value): string
    {
        return rtrim(rtrim(number_format($value, 8, '.', ''), '0'), '.') ?: '0';
    }

    private function _formatShipDate(mixed $shipDate): string
    {
        if ($shipDate instanceof DateTimeInterface) {
            return $shipDate->format('Y-m-d');
        }

        return (string)($shipDate ?: (new DateTime())->format('Y-m-d'));
    }

    private function _getShipAddress(Address $address): array
    {
        [$street, $houseNo] = $this->_splitStreet($address->getStreet1(), $address->getStreet2());
        $countryCode = $address->getCountryCode();

        $shipAddress = [
            'Company' => $address->getCompanyName(),
            'Street' => $street,
            'HouseNo' => $houseNo,
            'Country' => $countryCode,
            // DPD takes `0` for countries without postcodes
            'ZipCode' => $address->getPostalCode() !== '' ? $address->getPostalCode() : '0',
            'City' => $address->getCity(),
            'Phone' => $address->getPhone(),
            'Mail' => $address->getEmail(),
        ];

        // DPD prefers a first and last name, and takes a single name otherwise
        if ($address->getFirstName() !== '' && $address->getLastName() !== '') {
            $shipAddress['FirstName'] = $address->getFirstName();
            $shipAddress['LastName'] = $address->getLastName();
        } else {
            $shipAddress['Name'] = trim($address->getFullName());
        }

        // DPD only takes a state for the US and Canada, where it's required
        if (in_array($countryCode, ['US', 'CA'], true)) {
            $shipAddress['State'] = $address->getStateProvince();
        }

        return array_filter($shipAddress, fn($value) => trim((string)$value) !== '');
    }

    private function _getParcelData(Package $package, string $serviceCode, int $index): array
    {
        // DPD rejects orders without content, an internal ID or a first reference, though its docs say they're optional
        $reference = $this->_truncate($package->getReference() ?: (string)($index + 1));
        $content = $this->_truncate($package->getDescription() ?: $package->getContent() ?: 'Goods');

        return [
            'ShipService' => $serviceCode,
            'Weight' => round((float)$package->getWeight(3), 2),
            'Content' => $content,
            'YourInternalID' => $reference,
            'Reference1' => $reference,
        ];
    }

    /**
     * Splits a street line into the street and house number DPD takes separately, such as "Pariser Platz 1" or
     * "5 Rue de Lobau". When the first line has no number, a short second line with a digit is used as the house
     * number, as many German checkouts ask for it separately.
     */
    private function _splitStreet(string $street1, string $street2): array
    {
        $street = trim($street1);
        $number = '\d+\s*[a-zA-Z]?(?:\s*[-\/]\s*\d+\s*[a-zA-Z]?)?';

        if (preg_match('/^(.+?)[\s,]+(' . $number . ')$/u', $street, $matches)) {
            return [trim($matches[1], ' ,'), preg_replace('/\s+/', '', $matches[2])];
        }

        if (preg_match('/^(' . $number . ')[\s,]+(.+)$/u', $street, $matches)) {
            return [trim($matches[2], ' ,'), preg_replace('/\s+/', '', $matches[1])];
        }

        $line2 = trim($street2);

        if ($line2 !== '' && mb_strlen($line2) <= 8 && preg_match('/\d/', $line2)) {
            return [$street, $line2];
        }

        return [$street, ''];
    }

    private function _truncate(string $value, int $length = 35): string
    {
        return mb_substr(trim($value), 0, $length);
    }

    private function _getPickupPoint(array $shop, string $searchCountryCode): PickupPoint
    {
        $countryCode = strtoupper((string)Arr::get($shop, 'ShopAddress.Country', ''));

        // Shops are in the searched country, which fills in a country DPD gives as a name or three-letter code
        if (strlen($countryCode) !== 2) {
            $countryCode = $searchCountryCode;
        }

        $street = trim(implode(' ', array_filter([Arr::get($shop, 'ShopAddress.Street'), Arr::get($shop, 'ShopAddress.HouseNo')])));
        $distance = Arr::get($shop, 'GeoData.Distance');

        return new PickupPoint([
            'carrier' => $this,
            'response' => $shop,
            'id' => (string)Arr::get($shop, 'ParcelShopID'),
            'name' => Arr::get($shop, 'ShopAddress.Company') ?: Arr::get($shop, 'ShopAddress.Name'),
            'type' => in_array(Arr::get($shop, 'ParcelStation'), ['parcelstation', 'myflexbox'], true) ? PickupPoint::TYPE_LOCKER : PickupPoint::TYPE_SHOP,
            'address' => [
                'companyName' => (string)Arr::get($shop, 'ShopAddress.Company', ''),
                'street1' => $street,
                'city' => (string)Arr::get($shop, 'ShopAddress.City', ''),
                'postalCode' => (string)Arr::get($shop, 'ShopAddress.ZipCode', ''),
                'countryCode' => $countryCode,
                'phone' => (string)Arr::get($shop, 'ShopAddress.Phone', ''),
                'email' => (string)Arr::get($shop, 'ShopAddress.Mail', ''),
            ],
            'latitude' => Arr::get($shop, 'GeoData.Latitude'),
            'longitude' => Arr::get($shop, 'GeoData.Longitude'),
            // DPD gives the distance in kilometres
            'distance' => is_numeric($distance) ? (float)$distance * 1000 : null,
            'openingHours' => $this->_getOpeningHours(Arr::get($shop, 'OpeningHoursList', []) ?? []),
        ]);
    }

    private function _getOpeningHours(array $openingHoursList): array
    {
        $openingHours = [];

        foreach ($openingHoursList as $day) {
            if (!is_array($day) || !($isoDay = $this->_getIsoDay((string)Arr::get($day, 'WeekDay', '')))) {
                continue;
            }

            foreach (Arr::get($day, 'OpenTimeList', []) ?? [] as $period) {
                if (!is_array($period)) {
                    continue;
                }

                // The schema names the closing time `TimeEnd`, and the PDF docs `TimeTo`
                $open = $this->_formatTime((string)Arr::get($period, 'TimeFrom', ''));
                $close = $this->_formatTime((string)(Arr::get($period, 'TimeEnd') ?? Arr::get($period, 'TimeTo', '')));

                if ($open && $close) {
                    $openingHours[] = [
                        'day' => $isoDay,
                        'open' => $open,
                        'close' => $close,
                    ];
                }
            }
        }

        return $openingHours;
    }

    /**
     * The ISO-8601 day for a weekday name, in English or German depending on the language setting.
     */
    private function _getIsoDay(string $weekDay): ?int
    {
        return match (mb_strtolower(mb_substr(trim($weekDay), 0, 2))) {
            'mo' => 1,
            'tu', 'di' => 2,
            'we', 'mi' => 3,
            'th', 'do' => 4,
            'fr' => 5,
            'sa' => 6,
            'su', 'so' => 7,
            default => null,
        };
    }

    private function _formatTime(string $time): ?string
    {
        if (!preg_match('/^(\d{1,2}):?(\d{2})/', trim($time), $matches)) {
            return null;
        }

        return sprintf('%02d:%s', $matches[1], $matches[2]);
    }

    /**
     * The milestones the parcel has reached, newest first. DPD reports five milestones, and the latest status when
     * it's another one, such as a parcel waiting at a parcel shop.
     */
    private function _getTrackingDetails(array $status): array
    {
        $statusInfos = [];

        foreach (['Start', 'OnTheRoad', 'DeliveryDepot', 'CarLoad', 'Delivered'] as $milestone) {
            $statusInfo = Arr::get($status, 'StatusInfoContainer.' . $milestone);

            if (is_array($statusInfo) && Arr::get($statusInfo, 'StatusReached')) {
                $statusInfos[] = $statusInfo;
            }
        }

        $lastStatusInfo = Arr::get($status, 'LastStatusInfo');

        if (is_array($lastStatusInfo) && Arr::get($lastStatusInfo, 'StatusID') && !in_array(Arr::get($lastStatusInfo, 'StatusID'), array_column($statusInfos, 'StatusID'), true)) {
            $statusInfos[] = $lastStatusInfo;
        }

        return array_reverse(array_map(function(array $statusInfo) {
            return new TrackingDetail([
                'description' => Arr::get($statusInfo, 'Description') ?: Arr::get($statusInfo, 'Headline'),
                'date' => $this->_parseDate((string)Arr::get($statusInfo, 'StatusDate', '')),
                'location' => Arr::get($statusInfo, 'DepotData.Address.City') ?: null,
                'status' => $this->_mapTrackingStatus((string)Arr::get($statusInfo, 'StatusID', '')),
                'statusDetail' => Arr::get($statusInfo, 'Headline'),
            ]);
        }, $statusInfos));
    }

    /**
     * DPD's documented date format is `dd.MM.yyyy HH:mm:ss`. Other formats are left to `DateTime` to read.
     */
    private function _parseDate(string $date): DateTime|string|null
    {
        if ($date === '') {
            return null;
        }

        return DateTime::createFromFormat('d.m.Y H:i:s', $date) ?: $date;
    }

    private function _mapTrackingStatus(string $status): string
    {
        return match (strtoupper($status)) {
            'SHIPMENT', 'DATA_TRANSMITTED' => Tracking::STATUS_PRE_TRANSIT,
            'ACCEPTED', 'AT_SENDING_DEPOT', 'ON_THE_ROAD', 'AT_DELIVERY_DEPOT', 'HANDOVER_CONSIGNOR_TO_PARCELSHOP', 'PICKUP_FROM_PARCELSHOP_BY_DRIVER' => Tracking::STATUS_IN_TRANSIT,
            'OUT_FOR_DELIVERY' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'HANDOVER_TO_PARCELSHOP', 'NEW_DELIVERY_TO_PARCELSHOP' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            'DELIVERED', 'PICKUP_FROM_PARCELSHOP_BY_CONSIGNEE' => Tracking::STATUS_DELIVERED,
            default => Tracking::STATUS_UNKNOWN,
        };
    }
}
