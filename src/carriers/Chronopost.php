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
use DateTimeZone;
use Throwable;

use Illuminate\Support\Arr;

/**
 * Chronopost, La Poste's express parcel service. Rates come from Chronopost's QuickCost web service with your
 * contract's prices, or from a price table set on the carrier. Labels are created with its Shipping web service and
 * pickup points found with its relay point web service. All three need a Chronopost account number and password.
 * Tracking uses its Tracking web service, which needs no credentials.
 *
 * Chronopost has no test host, so labels are always created on its live service.
 */
class Chronopost extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * Chronopost's product code for each service.
     */
    public const PRODUCT_CODES = [
        'chrono-10' => '02',
        'chrono-13' => '01',
        'chrono-13-bal' => '58',
        'chrono-18' => '16',
        'chrono-relais' => '86',
        'chrono-express' => '17',
        'chrono-classic' => '44',
    ];


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Chronopost';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'cm';
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return 'https://www.chronopost.fr/tracking-no-cms/suivi-page?listeNumerosLT=' . rawurlencode($trackingNumber);
    }

    public static function getServiceCodes(): array
    {
        return [
            'chrono-10' => 'Chrono 10',
            'chrono-13' => 'Chrono 13',
            'chrono-13-bal' => 'Chrono 13 BAL',
            'chrono-18' => 'Chrono 18',
            'chrono-relais' => 'Chrono Relais',
            'chrono-express' => 'Chrono Express',
            'chrono-classic' => 'Chrono Classic',
        ];
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['chrono-relais'];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF, Label::FORMAT_ZPL];
    }


    // Properties
    // =========================================================================

    protected ?string $accountNumber = null;
    protected ?string $password = null;
    protected ?string $subAccount = null;
    protected bool $includeTax = true;
    protected string $trackingLanguage = 'fr_FR';


    // Public Methods
    // =========================================================================

    /**
     * Your Chronopost account number, which Chronopost calls the contract number.
     */
    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): Chronopost
    {
        $this->accountNumber = $accountNumber;

        return $this;
    }

    /**
     * The password for your account's web services.
     */
    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): Chronopost
    {
        $this->password = $password;

        return $this;
    }

    /**
     * A sub-account to bill labels to, when your account has them.
     */
    public function getSubAccount(): ?string
    {
        return $this->subAccount;
    }

    public function setSubAccount(?string $subAccount): Chronopost
    {
        $this->subAccount = $subAccount;

        return $this;
    }

    /**
     * Whether QuickCost rates include French VAT, which they do by default.
     */
    public function getIncludeTax(): bool
    {
        return $this->includeTax;
    }

    public function setIncludeTax(bool $includeTax): Chronopost
    {
        $this->includeTax = $includeTax;

        return $this;
    }

    /**
     * The language for tracking events, `fr_FR` (the default) or `en_GB`.
     */
    public function getTrackingLanguage(): string
    {
        return $this->trackingLanguage;
    }

    public function setTrackingLanguage(string $trackingLanguage): Chronopost
    {
        $this->trackingLanguage = $trackingLanguage;

        return $this;
    }

    public function canFetchRates(): bool
    {
        return $this->priceTable !== null || $this->_hasCredentials();
    }

    public function canCreateLabels(): bool
    {
        return $this->_hasCredentials();
    }

    public function canFetchPickupPoints(): bool
    {
        return $this->_hasCredentials();
    }

    /**
     * Quotes each package with QuickCost's `calculateProducts`, which returns a price for every product your contract
     * offers on the route. A service is quoted when every package has a price for it, and its rate is the sum. A price
     * table set on the carrier is used in place of QuickCost.
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        if ($this->priceTable) {
            return $this->getPriceTableRateResponse($shipment, 'EUR');
        }

        if (!$this->_hasCredentials()) {
            return new RateResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_RATES, 'Chronopost rates need a Chronopost account number and password, or a price table.'),
            ]);
        }

        $from = $shipment->getFrom();
        $to = $shipment->getTo();
        $httpClient = $this->_createClient();
        $data = [];
        $totals = null;

        foreach ($shipment->getPackagesForCarrier($this) as $package) {
            $body = $this->_soapEnvelope('http://cxf.quickcost.soap.chronopost.fr/', 'calculateProducts', [
                'accountNumber' => (string)$this->accountNumber,
                'password' => (string)$this->password,
                'depCountryCode' => strtoupper($from->getCountryCode()),
                'depZipCode' => $from->getPostalCode(),
                'arrCountryCode' => strtoupper($to->getCountryCode()),
                'arrZipCode' => $to->getPostalCode(),
                'arrCity' => $to->getCity(),
                // `M` quotes goods, and `D` documents
                'type' => 'M',
                'weight' => $this->_decimal(max(0.01, (float)$package->getWeight(3))),
                'height' => $this->_decimal((float)$package->getHeight(1)),
                'length' => $this->_decimal((float)$package->getLength(1)),
                'width' => $this->_decimal((float)$package->getWidth(1)),
                'shippingDate' => (new DateTime('now', new DateTimeZone('Europe/Paris')))->format('d/m/Y'),
            ]);

            $request = new Request([
                'httpClient' => $httpClient,
                'method' => 'POST',
                'endpoint' => 'quickcost-cxf/QuickcostServiceWS',
                'payload' => $this->_soapPayload($body),
            ]);

            $packageData = $this->fetchRates($request, function(Response $response) {
                return $this->_getSoapResult($response, 'calculateProductsResponse');
            });

            $data['packages'][] = Arr::except($packageData, ['__errors', '__failures']);
            $data = $this->mergeResponseErrors($data, $packageData);

            $prices = [];

            foreach ($this->_toList(Arr::get($packageData, 'productList')) as $product) {
                $productCode = $this->_normalizeProductCode($this->_text($product['productCode'] ?? null));
                $amount = $this->_text($product[$this->includeTax ? 'amountTTC' : 'amount'] ?? null);

                // A product the contract doesn't offer on the route comes back with no price
                if ($productCode !== '' && is_numeric($amount) && (float)$amount > 0) {
                    $prices[$productCode] = (float)$amount;
                }
            }

            if ($totals === null) {
                $totals = $prices;

                continue;
            }

            $totals = array_intersect_key($totals, $prices);

            foreach ($totals as $productCode => $total) {
                $totals[$productCode] = $total + $prices[$productCode];
            }
        }

        $rates = [];

        foreach (self::PRODUCT_CODES as $serviceCode => $productCode) {
            $total = $totals[$this->_normalizeProductCode($productCode)] ?? null;

            if ($total === null) {
                continue;
            }

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $data,
                'serviceName' => self::getServiceCodes()[$serviceCode],
                'serviceCode' => $serviceCode,
                'rate' => number_format($total, 2, '.', ''),
                'currency' => 'EUR',
            ]);
        }

        return new RateResponse([
            'response' => $data,
            'rates' => $rates,
        ]);
    }

    /**
     * Tracks parcels with the Tracking web service's `trackSkybillV2`, one number per request.
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $trackingNumbers = array_values(array_unique(array_filter(array_map(fn($number) => str_replace(' ', '', (string)$number), $trackingNumbers))));

        $httpClient = $this->_createClient();
        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $body = $this->_soapEnvelope('http://cxf.tracking.soap.chronopost.fr/', 'trackSkybillV2', [
                'language' => $this->trackingLanguage,
                'skybillNumber' => $trackingNumber,
            ]);

            $request = new Request([
                'httpClient' => $httpClient,
                'method' => 'POST',
                'endpoint' => 'tracking-cxf/TrackingServiceWS',
                'payload' => $this->_soapPayload($body),
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_getSoapResult($response, 'trackSkybillV2Response');
            });

            $responses[$trackingNumber] = $data;
            $events = $this->_toList(Arr::get($data, 'listEventInfoComp.events'));

            if (isset($data['__errors']) || !$events) {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => Arr::except($data, ['__errors', '__failures']),
                    'trackingNumber' => $trackingNumber,
                    'status' => isset($data['__errors']) ? Tracking::STATUS_ERROR : Tracking::STATUS_NOT_FOUND,
                ]);

                continue;
            }

            $tracking[] = $this->_getTracking($trackingNumber, $data, $events);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates a Chronopost label for each package with the Shipping web service's `shippingMultiParcelV5`.
     *
     * The rate's service picks the Chronopost product. Chrono Relais needs the customer's chosen point as the
     * `pickupPoint` option. Other options are merged into each request, such as
     * `['skybillValue' => ['service' => '6']]` for Saturday delivery.
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        if (!$this->canCreateLabels()) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'Chronopost labels need a Chronopost account number and password.'),
            ]);
        }

        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);
        $serviceCode = (string)$rate->getServiceCode();

        if ($this->isPickupPointService($serviceCode) && !$pickupPoint) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'Chrono Relais needs the pickup point the customer chose, as the `pickupPoint` label option.'),
            ]);
        }

        $httpClient = $this->_createClient();
        $data = [];
        $labels = [];

        foreach ($shipment->getPackagesForCarrier($this) as $package) {
            $payload = array_replace_recursive($this->_getLabelPayload($shipment, $package, $serviceCode, $pickupPoint), $options);
            $mode = (string)Arr::get($payload, 'skybillParamsValue.mode', '');

            $request = new Request([
                'httpClient' => $httpClient,
                'method' => 'POST',
                'endpoint' => 'shipping-cxf/ShippingServiceWS',
                'payload' => $this->_soapPayload($this->_soapEnvelope('http://cxf.shipping.soap.chronopost.fr/', 'shippingMultiParcelV5', $payload)),
            ]);

            $labelData = $this->fetchLabels($request, function(Response $response) {
                return $this->_getSoapResult($response, 'shippingMultiParcelV5Response');
            });

            $parcel = $this->_toList(Arr::get($labelData, 'resultMultiParcelValue'))[0] ?? [];
            $trackingNumber = $this->_text($parcel['skybillNumber'] ?? null);
            $content = preg_replace('/\s+/', '', $this->_text($parcel['pdfEtiquette'] ?? null));

            // The label is kept on its own, not in the response
            unset($labelData['resultMultiParcelValue']);

            $data['labels'][] = Arr::except($labelData, ['__errors', '__failures']);

            if ($trackingNumber === '' || $content === '') {
                if (!isset($labelData['__errors'])) {
                    $labelData['__errors'] = [$trackingNumber === '' ? 'Chronopost didn’t return a skybill number for the label.' : "Chronopost created skybill {$trackingNumber} without a label."];
                }

                $data = $this->mergeResponseErrors($data, $labelData, $trackingNumber !== '' ? $trackingNumber : null);

                continue;
            }

            $labels[] = new Label([
                'carrier' => $this,
                'response' => array_merge($labelData, ['parcel' => Arr::except($parcel, ['pdfEtiquette'])]),
                'rate' => $rate,
                'trackingNumber' => $trackingNumber,
                'labelId' => $trackingNumber,
                'labelData' => $content,
                'labelMime' => $this->getLabelMime(in_array($mode, ['Z2D', 'ZPL300', 'ZPLPSG'], true) ? Label::FORMAT_ZPL : Label::FORMAT_PDF),
            ]);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Looks up Chrono Relais pickup points near an address with the relay point web service's
     * `recherchePointChronopostInter`, nearest first.
     *
     * Options are `limit` (10 by default), `maxDistance` in kilometres (10 by default), `weight` for points that
     * accept it, `shippingDate` as a `DateTime` or `d/m/Y` (tomorrow by default, for points open then) and `language`
     * for the response (`FR` by default).
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        if (!$this->canFetchPickupPoints()) {
            return new PickupPointResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_PICKUP_POINTS, 'Chronopost pickup points need a Chronopost account number and password.'),
            ]);
        }

        $countryCode = strtoupper($address->getCountryCode());
        $shippingDate = $options['shippingDate'] ?? new DateTime('tomorrow', new DateTimeZone('Europe/Paris'));
        $limit = max(1, (int)($options['limit'] ?? 10));

        $body = $this->_soapEnvelope('http://cxf.rechercheBt.soap.chronopost.fr/', 'recherchePointChronopostInter', array_filter([
            'accountNumber' => (string)$this->accountNumber,
            'password' => (string)$this->password,
            'address' => $address->getStreet1(),
            'zipCode' => $address->getPostalCode(),
            'city' => $address->getCity(),
            'countryCode' => $countryCode,
            // `T` searches every type of point
            'type' => 'T',
            'productCode' => self::PRODUCT_CODES['chrono-relais'],
            'service' => 'T',
            'weight' => isset($options['weight']) ? (string)$options['weight'] : null,
            'shippingDate' => $shippingDate instanceof DateTime ? $shippingDate->format('d/m/Y') : (string)$shippingDate,
            'maxPointChronopost' => (string)$limit,
            'maxDistanceSearch' => (string)($options['maxDistance'] ?? 10),
            // Points closed for a holiday on the date are still returned
            'holidayTolerant' => '1',
            'language' => (string)($options['language'] ?? 'FR'),
            'version' => '2.0',
        ], fn($value) => $value !== null));

        $request = new Request([
            'httpClient' => $this->_createClient(),
            'method' => 'POST',
            'endpoint' => 'recherchebt-ws-cxf/PointRelaisServiceWS',
            'payload' => $this->_soapPayload($body),
        ]);

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            return $this->_getSoapResult($response, 'recherchePointChronopostInterResponse');
        });

        $pickupPoints = [];

        foreach ($this->_toList(Arr::get($data, 'listePointRelais')) as $point) {
            // Inactive points can't take parcels
            if ($this->_text($point['actif'] ?? null) === 'false') {
                continue;
            }

            $pickupPoints[] = new PickupPoint([
                'carrier' => $this,
                'response' => $point,
                'id' => $this->_text($point['identifiant'] ?? null),
                'name' => $this->_text($point['nom'] ?? null) ?: null,
                'type' => PickupPoint::TYPE_SHOP,
                'address' => [
                    'street1' => $this->_text($point['adresse1'] ?? null),
                    'street2' => $this->_text($point['adresse2'] ?? null),
                    'street3' => $this->_text($point['adresse3'] ?? null),
                    'city' => $this->_text($point['localite'] ?? null),
                    'postalCode' => $this->_text($point['codePostal'] ?? null),
                    'countryCode' => $this->_text($point['codePays'] ?? null) ?: $countryCode,
                ],
                'latitude' => $this->_coordinate($point['coordGeolocalisationLatitude'] ?? null),
                'longitude' => $this->_coordinate($point['coordGeolocalisationLongitude'] ?? null),
                'distance' => is_numeric($point['distanceEnMetre'] ?? null) ? (int)$point['distanceEnMetre'] : null,
                'openingHours' => $this->_getOpeningHours($point),
            ]);
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => array_slice($pickupPoints, 0, $limit),
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        return $this->createHttpClient();
    }


    // Protected Methods
    // =========================================================================

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        $highResolution = (string)($labelOptions['resolution'] ?? '') === '300';

        return [
            'skybillParamsValue' => [
                // `THE` is a 10 x 15 cm PDF for thermal printers, and `PDF` an A4 page with a proof of deposit
                'mode' => match ($format) {
                    Label::FORMAT_ZPL => $highResolution ? 'ZPL300' : 'Z2D',
                    default => strtoupper((string)($labelOptions['size'] ?? '')) === 'A4' ? 'PDF' : 'THE',
                },
            ],
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['skybillParamsValue.mode'];
    }


    // Private Methods
    // =========================================================================

    private function _hasCredentials(): bool
    {
        return (string)$this->accountNumber !== '' && (string)$this->password !== '';
    }

    private function _createClient(): HttpClient
    {
        return $this->createHttpClient([
            'base_uri' => 'https://ws.chronopost.fr/',
        ]);
    }

    private function _soapPayload(string $body): array
    {
        return [
            'headers' => [
                'Content-Type' => 'text/xml; charset=utf-8',
                'SOAPAction' => '',
            ],
            'body' => $body,
        ];
    }

    /**
     * Builds the request for one package. The elements are in the order the schema's sequences require.
     */
    private function _getLabelPayload(Shipment $shipment, Package $package, string $serviceCode, ?PickupPoint $pickupPoint): array
    {
        $from = $shipment->getFrom();
        $to = $shipment->getTo();
        $now = new DateTime('now', new DateTimeZone('Europe/Paris'));
        $productCode = self::PRODUCT_CODES[$serviceCode] ?? $serviceCode;
        $reference = $package->getReference() ?: null;

        $isPickupPoint = $this->isPickupPointService($serviceCode) && $pickupPoint;
        $recipientOverrides = [];

        // A Chrono Relais parcel is addressed to the point, for the customer to collect
        if ($isPickupPoint && ($pointAddress = $pickupPoint->getAddress())) {
            $recipientOverrides = [
                'Adress1' => $pointAddress->getStreet1(),
                'Adress2' => trim($pointAddress->getStreet2() . ' ' . $pointAddress->getStreet3()),
                'City' => $pointAddress->getCity(),
                'Country' => strtoupper($pointAddress->getCountryCode()),
                'ZipCode' => $pointAddress->getPostalCode(),
            ];
        }

        if ($isPickupPoint && $pickupPoint->getName()) {
            $recipientOverrides['Name'] = $pickupPoint->getName();
            $recipientOverrides['Name2'] = $this->_getFullName($to) ?: $to->getCompanyName();
        }

        return [
            'headerValue' => [
                'accountNumber' => (string)(int)$this->accountNumber,
                'idEmit' => 'CHRFR',
                'subAccount' => (string)(int)$this->subAccount,
            ],
            'shipperValue' => $this->_getContact($from, 'shipper'),
            'customerValue' => array_merge($this->_getContact($from, 'customer'), [
                'printAsSender' => 'N',
            ]),
            'recipientValue' => $this->_getContact($to, 'recipient', $recipientOverrides),
            'refValue' => array_filter([
                'recipientRef' => $isPickupPoint ? $pickupPoint->getId() : $reference,
                'shipperRef' => $reference,
                'idRelais' => $isPickupPoint ? $pickupPoint->getId() : null,
            ], fn($value) => $value !== null && $value !== ''),
            'skybillValue' => [
                'bulkNumber' => '1',
                // `DC` declares the parcel as ready for collection
                'evtCode' => 'DC',
                'objectType' => 'MAR',
                'productCode' => $productCode,
                'service' => '0',
                'shipDate' => $now->format('Y-m-d\TH:i:sP'),
                'shipHour' => $now->format('G'),
                'skybillRank' => '1',
                'weight' => $this->_decimal(max(0.01, (float)$package->getWeight(3))),
                'weightUnit' => 'KGM',
                'height' => $this->_decimal((float)$package->getHeight(1)),
                'length' => $this->_decimal((float)$package->getLength(1)),
                'width' => $this->_decimal((float)$package->getWidth(1)),
            ],
            'skybillParamsValue' => [
                'duplicata' => 'N',
                'mode' => 'THE',
                'withReservation' => '0',
            ],
            'password' => (string)$this->password,
            'numberOfParcel' => '1',
            'version' => '2.0',
            'multiParcel' => 'N',
        ];
    }

    /**
     * A shipper, customer or recipient block, with the fields prefixed and in the schema's order.
     */
    private function _getContact(Address $address, string $prefix, array $overrides = []): array
    {
        $fullName = $this->_getFullName($address);
        $companyName = (string)$address->getCompanyName();

        $values = [
            'Adress1' => $address->getStreet1(),
            'Adress2' => trim($address->getStreet2() . ' ' . $address->getStreet3()),
            'City' => $address->getCity(),
            'ContactName' => $fullName ?: $companyName,
            'Country' => strtoupper($address->getCountryCode()),
            'Email' => $address->getEmail(),
            'MobilePhone' => $prefix === 'recipient' ? $address->getPhone() : null,
            'Name' => $companyName ?: $fullName,
            'Name2' => $companyName !== '' ? $fullName : null,
            'Phone' => $address->getPhone(),
            'PreAlert' => '0',
            'ZipCode' => $address->getPostalCode(),
        ];

        // Overrides replace values in place, so the order stays the schema's
        $values = array_replace($values, array_intersect_key($overrides, $values));
        $contact = [];

        foreach ($values as $name => $value) {
            if ($value !== null && $value !== '') {
                $contact[$prefix . $name] = (string)$value;
            }
        }

        return $contact;
    }

    private function _getFullName(Address $address): string
    {
        return trim($address->getFirstName() . ' ' . $address->getLastName());
    }

    private function _getTracking(string $trackingNumber, array $data, array $events): Tracking
    {
        // Events are sorted newest first
        usort($events, function($a, $b) {
            return ($this->_parseDate($b['eventDate'] ?? null)?->getTimestamp() ?? 0) <=> ($this->_parseDate($a['eventDate'] ?? null)?->getTimestamp() ?? 0);
        });

        $latest = $events[0];

        return new Tracking([
            'carrier' => $this,
            'response' => $data,
            'trackingNumber' => $trackingNumber,
            'status' => $this->_mapTrackingStatus($this->_text($latest['code'] ?? null)),
            'statusDetail' => $this->_text($latest['eventLabel'] ?? null) ?: null,
            'details' => array_map(function($event) {
                $code = $this->_text($event['code'] ?? null);
                $location = trim($this->_text($event['officeLabel'] ?? null) . ' ' . $this->_text($event['zipCode'] ?? null));

                return new TrackingDetail([
                    'description' => $this->_text($event['eventLabel'] ?? null) ?: null,
                    'date' => $this->_parseDate($event['eventDate'] ?? null),
                    'location' => $location !== '' ? $location : null,
                    'status' => $this->_mapTrackingStatus($code),
                    'statusDetail' => $code !== '' ? $code : null,
                ]);
            }, $events),
        ]);
    }

    /**
     * Maps a Chronopost event code to a Shippy status. Only `D`, delivered, is documented, so every other event is
     * treated as the parcel moving through the network.
     */
    private function _mapTrackingStatus(string $code): string
    {
        return match ($code) {
            'D' => Tracking::STATUS_DELIVERED,
            default => Tracking::STATUS_IN_TRANSIT,
        };
    }

    /**
     * Product codes come back with or without a leading zero, so `01` and `1` are the same product.
     */
    private function _normalizeProductCode(string $code): string
    {
        $code = strtoupper(trim($code));

        return ltrim($code, '0') ?: $code;
    }

    private function _decimal(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * Writes a SOAP request. Nested arrays become nested elements, and lists repeat their element.
     */
    private function _soapEnvelope(string $namespace, string $operation, array $values): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns="' . $namespace . '">'
            . '<soapenv:Header/><soapenv:Body>'
            . "<ns:{$operation}>" . $this->_toXml($values) . "</ns:{$operation}>"
            . '</soapenv:Body></soapenv:Envelope>';
    }

    private function _toXml(array $values): string
    {
        $xml = '';

        foreach ($values as $name => $value) {
            if ($value === null) {
                continue;
            }

            $items = is_array($value) && $value !== [] && array_values($value) === $value ? $value : [$value];

            foreach ($items as $item) {
                if (is_array($item)) {
                    $xml .= "<{$name}>" . $this->_toXml($item) . "</{$name}>";
                } else {
                    if (is_bool($item)) {
                        $item = $item ? 'true' : 'false';
                    }

                    $xml .= "<{$name}>" . htmlspecialchars((string)$item, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</{$name}>";
                }
            }
        }

        return $xml;
    }

    /**
     * The `return` element of a SOAP response, with a fault or a non-zero `errorCode` added as an error.
     */
    private function _getSoapResult(Response $response, string $responseElement): array
    {
        if (trim($response->getContent()) === '') {
            return [];
        }

        $body = Arr::get($this->_stripPrefixes($response->xml()), 'Body', []);

        if (!is_array($body)) {
            return [];
        }

        $result = Arr::get($body, "{$responseElement}.return", []);
        $result = is_array($result) ? $result : [];

        if ($fault = $this->_text(Arr::get($body, 'Fault.faultstring'))) {
            $result['__errors'][] = $fault;
        }

        $errorCode = $this->_text($result['errorCode'] ?? null);

        if ($errorCode !== '' && $errorCode !== '0') {
            $result['__errors'][] = trim($errorCode . ': ' . $this->_text($result['errorMessage'] ?? null), ': ');
        }

        return $result;
    }

    /**
     * Element names keep the prefix the response used for their namespace, which isn't fixed.
     */
    private function _stripPrefixes(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $stripped = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && !str_starts_with($key, '@') && str_contains($key, ':')) {
                $key = substr($key, strpos($key, ':') + 1);
            }

            $stripped[$key] = $this->_stripPrefixes($item);
        }

        return $stripped;
    }

    /**
     * A repeated element decodes as a list, and a single one as the element itself.
     */
    private function _toList(mixed $value): array
    {
        if (!is_array($value) || $value === []) {
            return [];
        }

        return array_values($value) === $value ? array_values(array_filter($value, 'is_array')) : [$value];
    }

    private function _text(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value['#'] ?? '';
        }

        return is_scalar($value) ? trim((string)$value) : '';
    }

    private function _coordinate(mixed $value): ?float
    {
        $value = str_replace(',', '.', $this->_text($value));

        return is_numeric($value) ? (float)$value : null;
    }

    /**
     * Opening hours are given per day, numbered from 1 for Monday, as a list of opening and closing times, with
     * `00:00` to `00:00` for a closed day.
     */
    private function _getOpeningHours(array $point): array
    {
        $openingHours = [];

        foreach ($this->_toList($point['listeHoraireOuverture'] ?? null) as $day) {
            $dayNumber = (int)$this->_text($day['jour'] ?? null);

            if ($dayNumber < 1 || $dayNumber > 7) {
                continue;
            }

            foreach ($this->_toList($day['listeHoraireOuverture'] ?? null) as $range) {
                $open = $this->_time($range['debut'] ?? null);
                $close = $this->_time($range['fin'] ?? null);

                if ($open !== null && $close !== null && $open !== $close) {
                    $openingHours[] = ['day' => $dayNumber, 'open' => $open, 'close' => $close];
                }
            }
        }

        return $openingHours;
    }

    private function _time(mixed $value): ?string
    {
        return preg_match('/^(\d{1,2}):(\d{2})/', $this->_text($value), $matches) ? str_pad($matches[1], 2, '0', STR_PAD_LEFT) . ':' . $matches[2] : null;
    }

    private function _parseDate(mixed $value): ?DateTime
    {
        $value = $this->_text($value);

        if ($value === '') {
            return null;
        }

        try {
            return new DateTime($value);
        } catch (Throwable) {
            return null;
        }
    }
}
