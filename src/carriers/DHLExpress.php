<?php
namespace verbb\shippy\carriers;

use DateTime;
use DateTimeInterface;
use GuzzleHttp\Psr7\Query;
use Illuminate\Support\Arr;
use Throwable;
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

class DHLExpress extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * The MyDHL API interface version Shippy's requests and parsing follow, sent as the `x-version` header.
     */
    public const MYDHL_API_VERSION = '3.4.1';

    /**
     * The most tracking numbers MyDHL tracking accepts in one request.
     */
    public const MYDHL_TRACKING_LIMIT = 200;


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'DHL Express';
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
        return [Label::FORMAT_PDF, Label::FORMAT_ZPL, Label::FORMAT_LP2, Label::FORMAT_EPL2];
    }
    
    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return "https://www.dhl.com/content/g0/en/express/tracking.shtml?brand=DHL&AWB={$trackingNumber}";
    }

    public static function getServiceCodes(): array
    {
        return [
            // Documents
            '2' => 'Easy Shop',
            '5' => 'Sprintline',
            '6' => 'Secureline',
            '7' => 'Express Easy',
            '9' => 'Parcel Product',
            'B' => 'Break Bulk Express',
            'C' => 'Medical Express',
            'D' => 'Express Worldwide',
            'U' => 'Express Worldwide',
            'K' => 'Express 9:00',
            'L' => 'Express 10:30',
            'G' => 'Domestic Economy Select',
            'W' => 'Economy Select',
            'I' => 'Express Domestic 9:00',
            'N' => 'Domestic Express',
            'O' => 'Express Domestic 10:30',
            'R' => 'Globalmail',
            'S' => 'Same Day',
            'T' => 'Express 12:00',
            'X' => 'Express Envelope',
            'A' => 'Economy Breakbulk',

            // Non-documents
            '1' => 'Express Domestic 12:00',
            '3' => 'Easy Shop',
            '4' => 'Jetline',
            '8' => 'Express Easy',
            'P' => 'Express Worldwide',
            'Q' => 'Medical Express',
            'E' => 'Express 9:00',
            'F' => 'Freight Worldwide',
            'H' => 'Economy Select',
            'J' => 'Jumbo Box',
            'M' => 'Express 10:30',
            'V' => 'Europack',
            'Y' => 'Express 12:00',
        ];
    }


    // Properties
    // =========================================================================

    protected ?string $clientId = null;
    protected ?string $username = null;
    protected ?string $password = null;
    protected ?string $accountNumber = null;
    protected ?DateTime $shipDateTime = null;


    // Public Methods
    // =========================================================================

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function setClientId(?string $clientId): DHLExpress
    {
        $this->clientId = $clientId;
        return $this;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(?string $username): DHLExpress
    {
        $this->username = $username;
        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): DHLExpress
    {
        $this->password = $password;
        return $this;
    }

    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): DHLExpress
    {
        $this->accountNumber = $accountNumber;
        return $this;
    }

    public function getShipDateTime(): ?DateTime
    {
        return $this->shipDateTime;
    }

    public function setShipDateTime(?DateTime $shipDateTime): DHLExpress
    {
        $this->shipDateTime = $shipDateTime;
        return $this;
    }

    public function __set($name, $value)
    {
        // Accept blank values, date strings and immutable dates for the ship date, such as a blank ship time
        // from Postie, rather than letting the typed setter throw while the carrier is created
        if ($name === 'shipDateTime') {
            $value = $this->_normalizeShipDateTime($value);
        }

        parent::__set($name, $value);
    }

    public function canFetchTrackingStatus(): bool
    {
        return parent::canFetchTrackingStatus() && ($this->clientId || ($this->username && $this->password));
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('username', 'password', 'accountNumber');

        $payload = [
            'customerDetails' => [
                'shipperDetails' => $this->getAddress($shipment->getFrom()),
                'receiverDetails' => $this->getAddress($shipment->getTo()),
            ],
            'accounts' => [
                [
                    'typeCode' => 'shipper',
                    'number' => $this->accountNumber,
                ],
            ],
            'payerCountryCode' => $shipment->getFrom()->getCountryCode(),
            'plannedShippingDateAndTime' => ($this->shipDateTime ?? new DateTime())->format('Y-m-d\TH:i:s \G\M\TP'),
            'unitOfMeasurement' => 'metric',
            'isCustomsDeclarable' => false,
            'estimatedDeliveryDate' => [
                'isRequested' => true,
                'typeCode' => 'QDDC',
            ],
            'returnStandardProductsOnly' => false,
            'nextBusinessDay' => true,
            'productTypeCode' => 'all',
            'packages' => $this->getPackages($shipment),
        ];

        $request = new Request([
            'endpoint' => 'rates',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchRates($request, function(Response $response) {
            return $response->json();
        });

        $rates = [];

        foreach (Arr::get($data, 'products', []) as $service) {
            $serviceCode = Arr::get($service, 'productCode');
            $serviceName = Arr::get($service, 'productName');
            $totalPrice = $this->_getBillingPrice(Arr::get($service, 'totalPrice', []));
            $rate = Arr::get($totalPrice, 'price', 0);
            $currency = Arr::get($totalPrice, 'priceCurrency', Arr::get($totalPrice, 'currency'));

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $service,
                'serviceName' => $serviceName,
                'serviceCode' => $serviceCode,
                'rate' => $rate,
                'currency' => $currency,
            ]);
        }

        return new RateResponse([
            'response' => $data,
            'rates' => $rates,
        ]);
    }

    /**
     * Tracking uses the Shipment Tracking - Unified API when `clientId` is set, and otherwise the MyDHL API with
     * the `username` and `password` used for rates and labels.
     *
     * @throws InvalidRequestException
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        if (!$this->clientId && $this->username && $this->password) {
            return $this->getMyDhlTrackingStatus($trackingNumbers);
        }

        $this->validate('clientId');

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', $trackingNumber);

            $request = new Request([
                'httpClient' => $this->getTrackingHttpClient(),
                'method' => 'GET',
                'endpoint' => 'track/shipments',
                'payload' => [
                    'query' => [
                        'trackingNumber' => $trackingNumber,
                    ],
                ],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $response->json();
            });

            $responses[$trackingNumber] = $data;

            $statusCode = Arr::get($data, 'shipments.0.status.statusCode', '');
            $status = $this->_mapTrackingStatus($statusCode);

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => $data,
                'trackingNumber' => $trackingNumber,
                'status' => $status,
                'statusDetail' => Arr::get($data, 'shipments.0.status.description') ?: Arr::get($data, 'shipments.0.status.status'),
                'estimatedDelivery' => null,
                'details' => array_map(function($detail) {
                    $location = array_filter([
                        Arr::get($detail, 'location.address.addressLocality', ''),
                        Arr::get($detail, 'location.address.postalCode', ''),
                        Arr::get($detail, 'location.address.countryCode', ''),
                    ]);

                    // Most events only have a short `status`, and no `description`
                    return new TrackingDetail([
                        'location' => implode(' ', $location),
                        'description' => (string)(Arr::get($detail, 'description') ?: Arr::get($detail, 'status', '')),
                        'date' => Arr::get($detail, 'timestamp', ''),
                        'status' => $this->_mapTrackingStatus((string)Arr::get($detail, 'statusCode', '')),
                    ]);
                }, Arr::get($data, 'shipments.0.events', [])),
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
        $this->validate('username', 'password', 'accountNumber');
        $options = $this->resolveLabelOptions($options);

        $payload = array_replace_recursive([
            'customerDetails' => [
                'shipperDetails' => [
                    'postalAddress' => $this->getAddress($shipment->getFrom()),
                    'contactInformation' => $this->getContact($shipment->getFrom()),
                ],
                'receiverDetails' => [
                    'postalAddress' => $this->getAddress($shipment->getTo()),
                    'contactInformation' => $this->getContact($shipment->getTo()),
                ],
            ],
            'accounts' => [
                [
                    'typeCode' => 'shipper',
                    'number' => $this->accountNumber,
                ],
            ],
            'plannedShippingDateAndTime' => ($this->shipDateTime ?? new DateTime())->format('Y-m-d\TH:i:s \G\M\TP'),
            'estimatedDeliveryDate' => [
                'isRequested' => true,
                'typeCode' => 'QDDC',
            ],
            'content' => [
                'isCustomsDeclarable' => false,
                'description' => 'Shipment Description',
                'incoterm' => 'DAP',
                'unitOfMeasurement' => 'metric',
                'packages' => $this->getPackages($shipment),
            ],
            'productCode' => $rate->getServiceCode(),
            'getRateEstimates' => false,
            'getTransliteratedResponse' => false,
            'outputImageProperties' => [
                'printerDPI' => 300,
                'encodingFormat' => 'pdf',
                'imageOptions' => [
                    [
                        'typeCode' => 'label',
                        'templateName' => 'ECOM26_84_001',
                        'isRequested' => true,
                    ],
                ],
                'splitTransportAndWaybillDocLabels' => true,
                'allDocumentsInOneImage' => false,
                'splitDocumentsByPages' => true,
                'splitInvoiceAndReceipt' => true,
                'receiptAndLabelsInOneImage' => false,
            ],
            'pickup' => [
                'isRequested' => false,
            ],
        ], $options);

        $request = new Request([
            'endpoint' => 'shipments',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        // Custom parsing for multipart response
        $data = $this->fetchLabels($request, function(Response $response) {
            return $response->json();
        });

        $labels = [];

        $documents = Arr::get($data, 'documents', []);

        // With `splitDocumentsByPages`, DHL returns one label document per page, so a shipment with several pieces
        // has several. Other requested documents can remain PDFs when the shipping label uses a thermal format.
        $labelDocuments = array_values(array_filter($documents, function($document) {
            return strtolower((string)Arr::get($document, 'typeCode')) === 'label';
        }));

        if (!$labelDocuments) {
            $labelDocuments = [Arr::get($documents, '0', [])];
        }

        // A failed request has no tracking number, so keep DHL's errors rather than building a label
        if ($trackingNumber = Arr::get($data, 'shipmentTrackingNumber')) {
            foreach ($labelDocuments as $document) {
                $imageFormat = (string)Arr::get($document, 'imageFormat', Arr::get($payload, 'outputImageProperties.encodingFormat', 'pdf'));

                $labels[] = new Label([
                    'carrier' => $this,
                    'response' => $data,
                    'rate' => $rate,
                    'trackingNumber' => (string)$trackingNumber,
                    'labelData' => Arr::get($document, 'content', ''),
                    'labelMime' => $this->getLabelMime($imageFormat),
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
            $url = 'https://express.api.dhl.com/mydhlapi/';
        } else {
            $url = 'https://express.api.dhl.com/mydhlapi/test/';
        }

        return $this->createHttpClient([
            'base_uri' => $url,
            'auth' => [$this->username, $this->password],
            'headers' => [
                'x-version' => self::MYDHL_API_VERSION,
            ],
        ]);
    }

    public function getTrackingHttpClient(): HttpClient
    {
        return $this->createHttpClient([
            'base_uri' => 'https://api-eu.dhl.com/',
            'headers' => [
                'DHL-API-Key' => $this->clientId,
                'Accept' => 'application/json',
            ],
        ]);
    }


    // Protected Methods
    // =========================================================================

    /**
     * Track shipments with the MyDHL API, up to 200 numbers per request.
     */
    protected function getMyDhlTrackingStatus(array $trackingNumbers): TrackingResponse
    {
        $trackingNumbers = array_values(array_unique(array_map(fn($number) => str_replace(' ', '', (string)$number), $trackingNumbers)));
        $responses = [];
        $shipments = [];

        foreach (array_chunk($trackingNumbers, self::MYDHL_TRACKING_LIMIT) as $chunk) {
            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'tracking',
                'payload' => [
                    // Repeated keys, rather than PHP's `shipmentTrackingNumber[0]` style
                    'query' => Query::build([
                        'shipmentTrackingNumber' => $chunk,
                        'trackingView' => 'all-checkpoints',
                        'levelOfDetail' => 'shipment',
                        // Without it, events have no time zone
                        'requestGMTOffsetPerEvent' => 'true',
                    ]),
                ],
            ]);

            // A 404 means none of the numbers were found. Its error is kept, and each number is reported as not found
            $data = $this->fetchTracking($request, function(Response $response) {
                return $response->json();
            });

            $responses[implode(',', $chunk)] = $data;

            foreach (Arr::get($data, 'shipments', []) as $shipment) {
                $shipments[(string)Arr::get($shipment, 'shipmentTrackingNumber', '')] = $shipment;
            }
        }

        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $shipment = $shipments[$trackingNumber] ?? null;

            if ($shipment === null) {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'trackingNumber' => $trackingNumber,
                    'status' => Tracking::STATUS_NOT_FOUND,
                ]);

                continue;
            }

            // DHL's examples list events oldest first, but other MyDHL clients read them newest first, so they're
            // sorted by date rather than trusting the order
            $events = $this->_sortMyDhlEventsNewestFirst(Arr::get($shipment, 'events', []));
            $lastEvent = $events[0] ?? [];

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => $shipment,
                'trackingNumber' => $trackingNumber,
                'status' => $events ? $this->_mapMyDhlEventStatus((string)Arr::get($lastEvent, 'typeCode', '')) : Tracking::STATUS_PRE_TRANSIT,
                'statusDetail' => Arr::get($lastEvent, 'description'),
                'estimatedDelivery' => Arr::get($shipment, 'estimatedDeliveryDate') ?: null,
                'details' => array_map(function($event) {
                    return new TrackingDetail([
                        'location' => (string)Arr::get($event, 'serviceArea.0.description', ''),
                        'description' => (string)Arr::get($event, 'description', ''),
                        'date' => trim(implode(' ', [Arr::get($event, 'date', ''), Arr::get($event, 'time', ''), Arr::get($event, 'GMTOffset', '')])),
                        'status' => $this->_mapMyDhlEventStatus((string)Arr::get($event, 'typeCode', '')),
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
     * An address for rates or labels. DHL requires `postalCode`, which can be empty for places without postcodes,
     * and rejects other empty fields.
     */
    protected function getAddress(Address $address): array
    {
        return array_merge([
            'postalCode' => $this->_truncate((string)$address->getPostalCode(), 12),
        ], array_filter([
            'cityName' => $this->_truncate((string)$address->getCity(), 45),
            'countryCode' => $address->getCountryCode(),
            'addressLine1' => $this->_truncate((string)$address->getStreet1(), 45),
            'addressLine2' => $this->_truncate((string)$address->getStreet2(), 45),
            'addressLine3' => $this->_truncate((string)$address->getStreet3(), 45),
        ], fn($value) => $value !== null && $value !== ''));
    }

    /**
     * Contact details for labels. DHL requires a company name and a full name, so each falls back to the other,
     * and it rejects empty optional fields.
     */
    protected function getContact(Address $address): array
    {
        $fullName = trim((string)$address->getFullName());
        $companyName = trim((string)$address->getCompanyName());

        return array_filter([
            'email' => $this->_truncate((string)$address->getEmail(), 70),
            'phone' => $this->_truncate((string)$address->getPhone(), 70),
            'companyName' => $this->_truncate($companyName !== '' ? $companyName : $fullName, 100),
            'fullName' => $this->_truncate($fullName !== '' ? $fullName : $companyName, 255),
        ], fn($value) => $value !== '');
    }

    /**
     * Packages in kilograms and centimetres, to the 0.001 precision DHL accepts.
     */
    protected function getPackages(Shipment $shipment): array
    {
        return array_map(function(Package $package) {
            return [
                'weight' => (float)$package->getWeight(3),
                'dimensions' => [
                    'length' => (float)$package->getLength(3),
                    'width' => (float)$package->getWidth(3),
                    'height' => (float)$package->getHeight(3),
                ],
            ];
        }, $shipment->getPackages());
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        if ($format === Label::FORMAT_EPL2) {
            $format = 'epl';
        }

        return [
            'outputImageProperties' => [
                'encodingFormat' => $format,
            ],
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['outputImageProperties.encodingFormat'];
    }


    // Private Methods
    // =========================================================================

    private function _mapTrackingStatus(string $status): string
    {
        return match ($status) {
            'pre-transit' => Tracking::STATUS_PRE_TRANSIT,
            'transit' => Tracking::STATUS_IN_TRANSIT,
            'delivered' => Tracking::STATUS_DELIVERED,
            'failure' => Tracking::STATUS_FAILURE,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    /**
     * Map a DHL Express checkpoint code from MyDHL tracking.
     */
    private function _mapMyDhlEventStatus(string $code): string
    {
        return match (strtoupper($code)) {
            'DUMMY_PU' => Tracking::STATUS_PRE_TRANSIT,
            'OK', 'DD' => Tracking::STATUS_DELIVERED,
            'WC' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'CC' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            'RT' => Tracking::STATUS_RETURN_TO_SENDER,
            'BA', 'CA', 'CM', 'NH', 'RD', 'ND', 'MD', 'SS', 'DS' => Tracking::STATUS_FAILURE,
            'PU', 'PL', 'DF', 'AF', 'AR', 'RR', 'CR', 'CI', 'TP', 'MS', 'OH', 'HP', 'PD', 'SA',
            'IC', 'BR', 'CD', 'UD', 'BN', 'FD', 'TR', 'SC', 'MC', 'AD' => Tracking::STATUS_IN_TRANSIT,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    /**
     * MyDHL events, newest first. DHL's examples list them oldest first, while other MyDHL clients read them newest
     * first, so the order isn't trusted. With a GMT offset on every event they're sorted by time. Without one, local
     * times from different countries can't be compared closely, so the list is only reversed when its first event is
     * older than its last.
     */
    private function _sortMyDhlEventsNewestFirst(array $events): array
    {
        $events = array_values(array_filter($events, 'is_array'));
        $timestamps = [];
        $hasOffsets = true;

        foreach ($events as $event) {
            $date = trim(Arr::get($event, 'date', '') . ' ' . Arr::get($event, 'time', ''));
            $offset = trim((string)Arr::get($event, 'GMTOffset', ''));
            $hasOffsets = $hasOffsets && $offset !== '';

            try {
                $timestamps[] = $date !== '' ? (new DateTime(trim($date . ' ' . $offset)))->getTimestamp() : null;
            } catch (Throwable) {
                $timestamps[] = null;
            }
        }

        if (count($events) < 2 || in_array(null, $timestamps, true)) {
            return array_reverse($events);
        }

        if ($hasOffsets) {
            $keys = array_keys($events);

            // Events at the same time keep their order, read as oldest first
            usort($keys, fn($a, $b) => [$timestamps[$b], $b] <=> [$timestamps[$a], $a]);

            return array_map(fn($key) => $events[$key], $keys);
        }

        return $timestamps[0] > $timestamps[count($timestamps) - 1] ? $events : array_reverse($events);
    }

    /**
     * The `totalPrice` entry in the account's billing currency (`BILLC`), or the first entry if there's none.
     */
    private function _getBillingPrice(array $prices): array
    {
        foreach ($prices as $price) {
            if (Arr::get($price, 'currencyType') === 'BILLC') {
                return $price;
            }
        }

        return Arr::get($prices, '0', []);
    }

    private function _normalizeShipDateTime(mixed $value): ?DateTime
    {
        if ($value instanceof DateTime) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTime::createFromInterface($value);
        }

        if (is_string($value) && trim($value) !== '') {
            try {
                return new DateTime($value);
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function _truncate(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length);
    }
}
