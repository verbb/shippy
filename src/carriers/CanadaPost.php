<?php
namespace verbb\shippy\carriers;

use DateTime;
use Illuminate\Support\Arr;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\helpers\Xml;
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

class CanadaPost extends AbstractCarrier
{
    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Canada Post';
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
        return "https://www.canadapost.ca/cpotools/apps/track/personal/findByTrackNumber?trackingNumber={$trackingNumber}";
    }

    public static function getServiceCodes(): array
    {
        return [
            'CA' => [ // Domestic
                'DOM.RP' => 'Regular Parcel',
                'DOM.EP' => 'Expedited Parcel',
                'DOM.XP' => 'Xpresspost',
                'DOM.XP.CERT' => 'Xpresspost Certified',
                'DOM.PC' => 'Priority',
                'DOM.LIB' => 'Library Materials',
            ],

            'US' => [ // USA
                'USA.EP' => 'Expedited Parcel USA',
                'USA.TP' => 'Tracked Packet - USA',
                'USA.TP.LVM' => 'Tracked Packet - USA (LVM)',
                'USA.SP.AIR' => 'Small Packet USA Air',
                'USA.XP' => 'Xpresspost USA',
            ],

            'international' => [ // International
                'INT.XP' => 'Xpresspost International',
                'INT.TP' => 'Tracked Packet - International',
                'INT.IP.AIR' => 'International Parcel Air',
                'INT.IP.SURF' => 'International Parcel Surface',
                'INT.SP.AIR' => 'Small Packet International Air',
                'INT.SP.SURF' => 'Small Packet International Surface',
            ],
        ];
    }


    // Properties
    // =========================================================================

    protected ?string $customerNumber = null;
    protected ?string $contractId = null;
    protected ?string $username = null;
    protected ?string $password = null;
    protected array $additionalOptions = [];


    // Public Methods
    // =========================================================================

    public function getCustomerNumber(): ?string
    {
        return $this->customerNumber;
    }

    public function setCustomerNumber(?string $customerNumber): CanadaPost
    {
        $this->customerNumber = $customerNumber;

        return $this;
    }

    public function getContractId(): ?string
    {
        return $this->contractId;
    }

    public function setContractId(?string $contractId): CanadaPost
    {
        $this->contractId = $contractId;

        return $this;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(?string $username): CanadaPost
    {
        $this->username = $username;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): CanadaPost
    {
        $this->password = $password;

        return $this;
    }

    public function getAdditionalOptions(): array
    {
        return $this->additionalOptions;
    }

    public function setAdditionalOptions(array $additionalOptions): CanadaPost
    {
        $this->additionalOptions = $additionalOptions;

        return $this;
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('username', 'password', 'customerNumber');

        $packages = $shipment->getPackagesForCarrier($this);

        if ($error = $this->_validatePackages($packages, Failure::OPERATION_RATES)) {
            return new RateResponse([
                'response' => $error,
            ]);
        }

        $responses = [];
        $quotes = [];

        // Canada Post rates a single parcel, so each package is rated on its own
        foreach ($packages as $package) {
            $payload = [
                'customer-number' => $this->customerNumber,
            ];

            // Contract customers are quoted their contract prices, which their labels are billed at
            if ($this->contractId) {
                $payload['contract-id'] = $this->contractId;
            }

            $payload['parcel-characteristics'] = $this->_getParcelCharacteristics($package);

            foreach ($this->additionalOptions as $option) {
                $item = ['option-code' => $option];

                // Coverage is bought for the package's value, or $100 when it doesn't have one
                if ($option === 'COV') {
                    $item['option-amount'] = (float)$package->getPrice() > 0 ? $package->getPrice() : 100;
                }

                $payload['options']['option'][] = $item;
            }

            // Canada Post only accepts uppercase postal codes
            $payload['origin-postal-code'] = strtoupper($shipment->getFrom()->getPostalCode());

            if ($shipment->getTo()->getCountryCode() === 'CA') {
                $payload['destination']['domestic']['postal-code'] = strtoupper($shipment->getTo()->getPostalCode());
            } elseif ($shipment->getTo()->getCountryCode() === 'US') {
                $payload['destination']['united-states']['zip-code'] = $shipment->getTo()->getPostalCode();
            } else {
                $payload['destination']['international']['country-code'] = $shipment->getTo()->getCountryCode();
            }

            $body = Xml::encode([
                '@xmlns' => 'http://www.canadapost.ca/ws/ship/rate-v4',
                '#' => $payload,
            ], [
                'xml_root_node_name' => 'mailing-scenario',
            ]);

            $request = new Request([
                'endpoint' => 'rs/ship/price',
                'payload' => [
                    'headers' => [
                        'Content-Type' => 'application/vnd.cpc.ship.rate-v4+xml',
                        'Accept' => 'application/vnd.cpc.ship.rate-v4+xml',
                    ],
                    'body' => $body,
                ],
            ]);

            $packageData = $this->fetchRates($request, function(Response $response) {
                return $this->_addCarrierErrors($response, Failure::OPERATION_RATES);
            });

            $responses[] = $packageData;

            foreach ($this->_toList(Arr::get($packageData, 'price-quote', [])) as $quote) {
                $quotes[$this->_getString($quote, 'service-code')][] = $quote;
            }
        }

        // The first package's response, as a single-package shipment has always returned, with every package's errors
        $data = Arr::except($responses[0], ['__errors', '__failures']);

        foreach ($responses as $packageData) {
            $data = $this->mergeResponseErrors($data, $packageData);
        }

        $rates = [];

        foreach ($quotes as $serviceCode => $serviceQuotes) {
            // A service that can't carry every package can't carry the shipment
            if (count($serviceQuotes) < count($packages)) {
                continue;
            }

            $service = $serviceQuotes[0];
            $rate = Arr::get($service, 'price-details.due', 0);

            if (count($serviceQuotes) > 1) {
                $rate = array_sum(array_map(fn($quote) => (float)Arr::get($quote, 'price-details.due', 0), $serviceQuotes));
                $rate = number_format($rate, 2, '.', '');
            }

            // The shipment arrives with its last package
            $deliveryDates = array_filter(array_map(fn($quote) => $this->_getString($quote, 'service-standard.expected-delivery-date'), $serviceQuotes));

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $service,
                'serviceName' => $this->_getString($service, 'service-name'),
                'serviceCode' => (string)$serviceCode,
                'rate' => $rate,
                'currency' => 'CAD',
                'deliveryDate' => $deliveryDates ? max($deliveryDates) : '',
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
        $this->validate('username', 'password');

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', $trackingNumber);

            $request = new Request([
                'method' => 'GET',
                'endpoint' => "vis/track/pin/{$trackingNumber}/detail",
                'payload' => [
                    'headers' => [
                        'Content-Type' => 'application/vnd.cpc.track-v2+xml',
                        'Accept' => 'application/vnd.cpc.track-v2+xml',
                    ],
                ],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_addCarrierErrors($response, Failure::OPERATION_TRACKING);
            });

            $responses[$trackingNumber] = $data;

            // Canada Post answers a tracking number it doesn't know with a 004 message
            if ($notFound = $this->_getCarrierFailure($data, '004')) {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => $data,
                    'trackingNumber' => $trackingNumber,
                    'status' => Tracking::STATUS_NOT_FOUND,
                    'statusDetail' => $notFound->getMessage(),
                    'details' => [],
                ]);

                continue;
            }

            $occurrences = $this->_toList(Arr::get($data, 'significant-events.occurrence', []));

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => $data,
                'trackingNumber' => $trackingNumber,
                'status' => $this->_getTrackingStatus($occurrences),
                'estimatedDelivery' => null,
                'details' => array_map(function($detail) {
                    $location = array_filter([
                        $this->_getString($detail, 'event-retail-name'),
                        $this->_getString($detail, 'event-site'),
                        $this->_getString($detail, 'event-province'),
                    ]);

                    return new TrackingDetail([
                        'location' => implode(' ', $location),
                        'description' => $this->_getString($detail, 'event-description'),
                        'date' => $this->_getEventDate($detail),
                        'status' => $this->_mapTrackingStatus($this->_getString($detail, 'event-identifier')),
                    ]);
                }, $occurrences),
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
        $this->validate('username', 'password', 'customerNumber', 'contractId');
        $options = $this->resolveLabelOptions($options);

        $packages = $shipment->getPackagesForCarrier($this);

        if ($error = $this->_validatePackages($packages, Failure::OPERATION_LABELS) ?? $this->_validateRecipientPhone($shipment)) {
            return new LabelResponse([
                'response' => $error,
            ]);
        }

        $labelFormat = (string)Arr::get($options, 'encoding', 'PDF');

        $responses = [];
        $labels = [];

        // A Canada Post shipment is a single parcel, so each package is its own shipment with its own label
        foreach ($packages as $package) {
            $body = Xml::encode([
                '@xmlns' => 'http://www.canadapost.ca/ws/shipment-v8',
                '#' => $this->_getShipmentPayload($shipment, $rate, $package, $options),
            ], [
                'xml_root_node_name' => 'shipment',
            ]);

            $request = new Request([
                'method' => 'POST',
                'endpoint' => 'rs/' . $this->customerNumber . '/' . $this->customerNumber . '/shipment',
                'payload' => [
                    'headers' => [
                        'Content-Type' => 'application/vnd.cpc.shipment-v8+xml',
                        'Accept' => 'application/vnd.cpc.shipment-v8+xml',
                    ],
                    'body' => $body,
                ],
            ]);

            $data = $this->fetchLabels($request, function(Response $response) {
                return $this->_addCarrierErrors($response, Failure::OPERATION_LABELS);
            });

            $labelUrl = '';
            $labelMime = $this->getLabelMime($labelFormat);

            foreach ($this->_toList(Arr::get($data, 'links.link', [])) as $link) {
                if (Arr::get($link, '@rel') === 'label') {
                    $labelUrl = (string)Arr::get($link, '@href');
                    $labelMime = $this->getLabelMime((string)Arr::get($link, '@media-type', $labelFormat));
                }
            }

            // A failed request has no label link, so keep its errors rather than downloading nothing
            if ($labelUrl) {
                $labelFile = $this->_fetchLabelFile($labelUrl, $labelMime);

                // A failed download is reported rather than returned as the label
                if (!isset($labelFile['content'])) {
                    $data = $this->mergeResponseErrors($data, $labelFile, $this->_getString($data, 'tracking-pin') ?: null);
                } else {
                    $labels[] = new Label([
                        'carrier' => $this,
                        'response' => $data,
                        'rate' => $rate,
                        'trackingNumber' => $this->_getString($data, 'tracking-pin'),
                        'labelId' => $this->_getString($data, 'shipment-id'),
                        'labelData' => base64_encode($labelFile['content']),
                        'labelMime' => $labelMime,
                    ]);
                }
            }

            $responses[] = $data;

            // Later packages would most likely fail the same way, and a shipment is billed once it's created
            if (!$labelUrl) {
                break;
            }
        }

        // The first package's response, as a single-package shipment has always returned, with every package's errors
        $data = Arr::except($responses[0], ['__errors', '__failures']);

        foreach ($responses as $packageData) {
            $data = $this->mergeResponseErrors($data, $packageData);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        if ($this->isProduction()) {
            $url = 'https://soa-gw.canadapost.ca/';
        } else {
            $url = 'https://ct.soa-gw.canadapost.ca/';
        }

        return $this->createHttpClient([
            'base_uri' => $url,
            'auth' => [
                $this->username, $this->password,
            ],
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        $options = ['encoding' => strtoupper($format)];

        if ($format === Label::FORMAT_ZPL) {
            $options['outputFormat'] = '4x6';
        }

        return $options;
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['encoding'];
    }


    // Private Methods
    // =========================================================================

    /**
     * Canada Post lists events newest first. Some, such as a recorded signature, don't change the status, so the
     * newest event with a status is used.
     */
    private function _getTrackingStatus(array $occurrences): string
    {
        foreach ($occurrences as $occurrence) {
            if ($status = $this->_mapTrackingStatus($this->_getString($occurrence, 'event-identifier'))) {
                return $status;
            }
        }

        return $occurrences ? Tracking::STATUS_IN_TRANSIT : Tracking::STATUS_UNKNOWN;
    }

    private function _mapTrackingStatus(string $eventIdentifier): ?string
    {
        // Event identifiers can have leading zeros, such as 0174
        return match (ltrim($eventIdentifier, '0')) {
            // Every DELIVERED event in Canada Post's tracking scan events table, plus 1497 and 1499
            '1405', '1406', '1408', '1409', '1421', '1422', '1423', '1424', '1425', '1426', '1427', '1428', '1429', '1430', '1431', '1432', '1433', '1434', '1441', '1442', '1461', '1462', '1463', '1465', '1466', '1467', '1468', '1469', '1471', '1472', '1475', '1476', '1496', '1497', '1498', '1499' => Tracking::STATUS_DELIVERED,
            '174', '500' => Tracking::STATUS_OUT_FOR_DELIVERY,
            '1407', '1435', '1436', '1437', '1438', '1479', '1488', '1701' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            '1420', '2600', '3001' => Tracking::STATUS_RETURN_TO_SENDER,
            '1415', '1416', '1417', '1418', '1419', '1481', '1482', '1483', '1491', '1492', '1493', '4650' => Tracking::STATUS_FAILURE,
            '3000' => Tracking::STATUS_PRE_TRANSIT,
            '100', '101', '102', '103', '104', '105', '106', '107', '170', '175' => Tracking::STATUS_IN_TRANSIT,
            default => null,
        };
    }

    private function _getEventDate(array $occurrence): ?string
    {
        $date = $this->_getString($occurrence, 'event-date');

        // An event without a date would otherwise be dated now
        if ($date === '') {
            return null;
        }

        $date = trim($date . ' ' . $this->_getString($occurrence, 'event-time'));
        $timeZone = $this->_getString($occurrence, 'event-time-zone');

        // International events may not have a time zone, and one PHP doesn't recognise is left off
        if ($timeZone !== '' && date_create("{$date} {$timeZone}")) {
            return "{$date} {$timeZone}";
        }

        return $date;
    }

    /**
     * Canada Post explains a failed request with a list of messages, each with a code and description.
     */
    private function _addCarrierErrors(Response $response, string $operation): array
    {
        $data = $response->xml();

        foreach ($this->_toList(Arr::get($data, 'message', [])) as $message) {
            $description = trim((string)preg_replace('/\s+/', ' ', $this->_getString($message, 'description')));

            if ($description === '') {
                continue;
            }

            $code = $this->_getString($message, 'code');
            $error = implode(': ', array_filter([$code, $description]));

            $data['__errors'][] = $error;

            $data['__failures'][] = $this->createFailure($operation, [
                'category' => Failure::CATEGORY_CARRIER,
                'code' => $code !== '' ? $code : null,
                'message' => $error,
                'statusCode' => $response->getResponse() ? $response->getStatusCode() : null,
            ]);
        }

        return $data;
    }

    private function _getCarrierFailure(array $data, string $code): ?Failure
    {
        foreach ($data['__failures'] ?? [] as $failure) {
            if ($failure instanceof Failure && $failure->getCategory() === Failure::CATEGORY_CARRIER && $failure->getCode() === $code) {
                return $failure;
            }
        }

        return null;
    }

    /**
     * Canada Post rates and ships one parcel at a time, so a shipment without packages has nothing to send.
     */
    private function _validatePackages(array $packages, string $operation): ?array
    {
        if ($packages) {
            return null;
        }

        return $this->_getConfigurationError($operation, 'Canada Post needs at least one package.');
    }

    /**
     * Canada Post requires the recipient's phone number on US and international labels, so a label without one isn't
     * sent rather than sent with a placeholder number.
     */
    private function _validateRecipientPhone(Shipment $shipment): ?array
    {
        $to = $shipment->getTo();

        if ($to->getCountryCode() === 'CA' || trim($to->getPhone()) !== '') {
            return null;
        }

        return $this->_getConfigurationError(Failure::OPERATION_LABELS, 'Canada Post needs the recipient’s phone number for labels sent outside Canada.');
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

    private function _getParcelCharacteristics(Package $package): array
    {
        $characteristics = [
            'weight' => $package->getWeight(3),
        ];

        // Packages report a missing dimension as the smallest value, so a package without any is sent by weight alone
        if (max((float)$package->getLength(), (float)$package->getWidth(), (float)$package->getHeight()) <= 0.01) {
            return $characteristics;
        }

        // Canada Post takes one decimal place, with the longest side as the length
        $dimensions = [$package->getLength(1), $package->getWidth(1), $package->getHeight(1)];
        rsort($dimensions, SORT_NUMERIC);

        $characteristics['dimensions'] = [
            'length' => $dimensions[0],
            'width' => $dimensions[1],
            'height' => $dimensions[2],
        ];

        return $characteristics;
    }


    private function _getShipmentPayload(Shipment $shipment, Rate $rate, Package $package, array $options): array
    {
        $from = $shipment->getFrom();
        $to = $shipment->getTo();

        $labelFormat = (string)Arr::get($options, 'encoding', 'PDF');
        $outputFormat = Arr::get($options, 'outputFormat');

        if (strtoupper($labelFormat) === 'ZPL' && !$outputFormat) {
            $outputFormat = '4x6';
        }

        // Canada Post only accepts uppercase Canadian postal codes
        $fromPostalCode = strtoupper($from->getPostalCode());
        $toPostalCode = $to->getPostalCode();

        if ($to->getCountryCode() === 'CA') {
            $toPostalCode = strtoupper($toPostalCode);
        }

        $payload = [];

        // A transmitted shipment is billed straight away and can't be voided, while a grouped one waits for Transmit Shipments
        // Booleans are sent as `true` and `false`, as the encoder would write `1` and `0`, and the schema fixes some
        // elements to the literal `true`
        if (Arr::get($options, 'transmitShipment')) {
            $payload['transmit-shipment'] = 'true';
        } else {
            $payload['group-id'] = Arr::get($options, 'groupId', '4326432');
        }

        // Canada Post prices the shipment from where it picks it up
        $payload['requested-shipping-point'] = Arr::get($options, 'requestedShippingPoint') ?: $fromPostalCode;
        $payload['cpc-pickup-indicator'] = 'true';
        $payload['expected-mailing-date'] = (new DateTime())->modify('+1 day')->format('Y-m-d');

        $payload['delivery-spec'] = [
            'service-code' => $rate->getServiceCode(),
            // Canada Post requires the sender's company and contact phone
            'sender' => [
                'name' => $this->_truncate($from->getFullName(), 44),
                'company' => $this->_truncate($from->getCompanyName() ?: $from->getFullName() ?: 'Sender', 44),
                'contact-phone' => $this->_truncate($from->getPhone(), 25),
                'address-details' => $this->_getAddressDetails($from, $fromPostalCode),
            ],
            'destination' => array_filter([
                'name' => $this->_truncate($to->getFullName(), 44),
                'company' => $this->_truncate($to->getCompanyName(), 44),
                'client-voice-number' => $this->_truncate($to->getPhone(), 25),
                'address-details' => $this->_getAddressDetails($to, $toPostalCode),
            ], fn($value) => $value !== ''),
            'print-preferences' => array_filter([
                'output-format' => $outputFormat,
                'encoding' => $labelFormat,
            ]),
            'preferences' => [
                'show-packing-instructions' => 'true',
                'show-postage-rate' => 'false',
                'show-insured-value' => 'true',
            ],
            'settlement-info' => [
                'contract-id' => $this->contractId,
                'intended-method-of-payment' => 'Account',
            ],
            'parcel-characteristics' => $this->_getParcelCharacteristics($package),
        ];

        return $payload;
    }

    private function _getAddressDetails(Address $address, string $postalCode): array
    {
        return array_filter([
            'address-line-1' => $this->_truncate($address->getStreet1(), 44),
            'address-line-2' => $this->_truncate($address->getStreet2(), 44),
            'city' => $this->_truncate($address->getCity(), 40),
            'prov-state' => $this->_truncate($address->getStateProvince(), 20),
            'postal-zip-code' => $postalCode,
            'country-code' => $address->getCountryCode(),
        ], fn($value) => $value !== '');
    }

    private function _truncate(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length);
    }

    /**
     * Reads a text value from decoded XML, where an element with attributes decodes to an array.
     */
    private function _getString(array $data, string $key): string
    {
        $value = Arr::get($data, $key, '');

        return is_scalar($value) ? trim((string)$value) : '';
    }

    private function _toList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        // XML with a single repeated element decodes to that element rather than a list of one
        return Arr::isAssoc($value) ? [$value] : $value;
    }

    private function _fetchLabelFile(string $url, string $labelMime): array
    {
        return $this->fetchLabelFile(new Request([
            'method' => 'GET',
            'endpoint' => $url,
            'httpClient' => $this->createHttpClient(),
            'payload' => [
                'auth' => [
                    $this->username, $this->password,
                ],
                'headers' => [
                    'Content-Type' => $labelMime,
                    'Accept' => $labelMime,
                ],
            ],
        ]));
    }
}
