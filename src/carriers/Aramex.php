<?php
namespace verbb\shippy\carriers;

use Exception;
use Illuminate\Support\Arr;
use verbb\shippy\helpers\Xml;
use verbb\shippy\models\Address;
use verbb\shippy\models\HttpClient;
use verbb\shippy\models\LabelResponse;
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Request;
use verbb\shippy\models\Response;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\models\TrackingDetail;
use verbb\shippy\models\TrackingResponse;

class Aramex extends AbstractCarrier
{
    // Constants
    // =========================================================================

    private const TRACKING_RESULTS_KEY = 'KeyValueOfstringArrayOfTrackingResultmFAkxlpY';


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Aramex';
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
        return "https://www.aramex.com/tools/track?l={$trackingNumber}";
    }

    public static function getServiceCodes(): array
    {
        return [
            'PPX' => 'Priority Parcel Express',
            'DPX' => 'Deferred Parcel Express',
            'GPX' => 'Ground Parcel Express',
        ];
    }

    public static function supportsLabels(): bool
    {
        return false;
    }


    // Properties
    // =========================================================================

    protected ?string $username = null;
    protected ?string $password = null;
    protected ?string $version = null;
    protected ?string $accountNumber = null;
    protected ?string $accountPin = null;
    protected ?string $accountEntity = null;
    protected ?string $accountCountryCode = null;
    protected ?string $source = null;
    protected string $productType = 'PPX';
    protected ?string $domesticProductType = null;


    // Public Methods
    // =========================================================================

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(?string $username): Aramex
    {
        $this->username = $username;
        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): Aramex
    {
        $this->password = $password;
        return $this;
    }

    public function getVersion(): ?string
    {
        return $this->version;
    }

    public function setVersion(?string $version): Aramex
    {
        $this->version = $version;
        return $this;
    }

    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): Aramex
    {
        $this->accountNumber = $accountNumber;
        return $this;
    }

    public function getAccountPin(): ?string
    {
        return $this->accountPin;
    }

    public function setAccountPin(?string $accountPin): Aramex
    {
        $this->accountPin = $accountPin;
        return $this;
    }

    public function getAccountEntity(): ?string
    {
        return $this->accountEntity;
    }

    public function setAccountEntity(?string $accountEntity): Aramex
    {
        $this->accountEntity = $accountEntity;
        return $this;
    }

    public function getAccountCountryCode(): ?string
    {
        return $this->accountCountryCode;
    }

    public function setAccountCountryCode(?string $accountCountryCode): Aramex
    {
        $this->accountCountryCode = $accountCountryCode;
        return $this;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(?string $source): Aramex
    {
        $this->source = $source;
        return $this;
    }

    public function getProductType(): string
    {
        return $this->productType;
    }

    public function setProductType(?string $productType): Aramex
    {
        $this->productType = trim((string)$productType) ?: 'PPX';
        return $this;
    }

    public function getDomesticProductType(): ?string
    {
        return $this->domesticProductType;
    }

    public function setDomesticProductType(?string $domesticProductType): Aramex
    {
        $this->domesticProductType = trim((string)$domesticProductType) ?: null;
        return $this;
    }

    public function getRates(Shipment $shipment): ?RateResponse
    {
        // Domestic shipments use a `DOM` product once one is set. Otherwise every shipment is quoted as an express product
        $isDomestic = $shipment->getFrom()->getCountryCode() === $shipment->getTo()->getCountryCode();
        $productGroup = $isDomestic && $this->domesticProductType ? 'DOM' : 'EXP';
        $productType = $productGroup === 'DOM' ? $this->domesticProductType : $this->productType;

        $payload = [
            'ClientInfo' => $this->getClientInfo(),
            'OriginAddress' => $this->getAddress($shipment->getFrom()),
            'DestinationAddress' => $this->getAddress($shipment->getTo()),
            'PreferredCurrencyCode' => $shipment->getCurrency(),
            'ShipmentDetails' => [
                'Dimensions' => null,
                'ActualWeight' => [
                    'Unit' => self::getWeightUnit($shipment),
                    'Value' => $shipment->getTotalWeight($this),
                ],
                'ChargeableWeight' => null,
                'DescriptionOfGoods' => null,
                'GoodsOriginCountry' => null,
                'NumberOfPieces' => count($shipment->getPackages()),
                'ProductGroup' => $productGroup,
                'ProductType' => $productType,
                'PaymentType' => 'P',
                'PaymentOptions' => '',
            ],
        ];

        $request = new Request([
            'endpoint' => 'ShippingAPI.V2/RateCalculator/Service_1_0.svc/json/CalculateRate',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchRates($request, function(Response $response) {
            $json = $response->json();

            // Parse errors, which aren't flagged via HTTP status codes
            foreach (Arr::get($json, 'Notifications', []) as $notification) {
                $errorCode = Arr::get($notification, 'Code');
                $errorMessage = Arr::get($notification, 'Message');

                if ($errorCode || $errorMessage) {
                    $json['__errors'][] = implode(': ', [$errorCode, $errorMessage]);
                }
            }

            return $json;
        });

        $rates = [];

        $currency = Arr::get($data, 'TotalAmount.CurrencyCode');
        $rate = Arr::get($data, 'TotalAmount.Value');

        if ($rate) {
            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $data,
                'serviceName' => self::getServiceCodes()[$productType] ?? $productType,
                'serviceCode' => $productType,
                'rate' => $rate,
                'currency' => $currency,
            ]);
        }

        return new RateResponse([
            'response' => $data,
            'rates' => $rates,
        ]);
    }

    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $trackingNumbers = array_values(array_unique(array_map(fn($trackingNumber) => str_replace(' ', '', (string)$trackingNumber), $trackingNumbers)));

        $payload = [
            'ClientInfo' => $this->getClientInfo(),
            // One list of numbers, as `<Shipments><arr:string>...</arr:string>...</Shipments>`
            'Shipments' => [
                'arr:string' => $trackingNumbers,
            ],
            'GetLastTrackingUpdateOnly' => 'false',
        ];

        $body = Xml::encode([
            '@xmlns' => 'http://ws.aramex.net/ShippingAPI/v1/',
            '@xmlns:arr' => 'http://schemas.microsoft.com/2003/10/Serialization/Arrays',
            '@xmlns:soap' => 'http://schemas.xmlsoap.org/soap/envelope/',
            'soap:Header' => '',
            'soap:Body' => [
                'ShipmentTrackingRequest' => $payload,
            ],

        ], [
            'xml_root_node_name' => 'soap:Envelope',
        ]);

        $request = new Request([
            'endpoint' => 'ShippingAPI.V2/Tracking/Service_1_0.svc',
            'payload' => [
                'headers' => [
                    'Content-Type' => 'text/xml',
                    'SOAPAction' => 'http://ws.aramex.net/ShippingAPI/v1/Service_1_0/TrackShipments',
                ],
                'body' => $body,
            ],
        ]);

        $data = $this->fetchTracking($request, function(Response $response) {
            $xml = $response->xml();
            $body = $this->_stripPrefixes(Arr::get($xml, 's:Body', []));

            // A SOAP fault, such as for a malformed request
            if ($fault = $this->_text(Arr::get($body, 'Fault.faultstring'))) {
                $xml['__errors'][] = $fault;
            }

            $result = Arr::get($body, 'ShipmentTrackingResponse', []);

            foreach ($this->_toList(Arr::get($result, 'Notifications.Notification')) as $notification) {
                if ($error = implode(': ', array_filter([$this->_text($notification['Code'] ?? null), $this->_text($notification['Message'] ?? null)]))) {
                    $xml['__errors'][] = $error;
                }
            }

            if ($this->_text(Arr::get($result, 'HasErrors')) === 'true' && empty($xml['__errors'])) {
                $xml['__errors'][] = 'Aramex reported an error without a message.';
            }

            return $xml;
        });

        $result = Arr::get($this->_stripPrefixes(Arr::get($data, 's:Body', [])), 'ShipmentTrackingResponse', []);
        $results = [];

        foreach ($this->_toList(Arr::get($result, 'TrackingResults.' . self::TRACKING_RESULTS_KEY)) as $item) {
            $key = str_replace(' ', '', $this->_text($item['Key'] ?? null));
            $results[$key] = $this->_toList(Arr::get($item, 'Value.TrackingResult'));
        }

        $missing = array_map(fn($number) => str_replace(' ', '', $this->_text($number)), $this->_toList(Arr::get($result, 'NonExistingWaybills.string')));
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $updates = $results[$trackingNumber] ?? [];

            // Updates are listed newest first, but sort them to be sure
            usort($updates, fn($a, $b) => $this->_timestamp($b) <=> $this->_timestamp($a));

            if (!$updates) {
                $failed = isset($data['__errors']) && !in_array($trackingNumber, $missing, true);

                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => [],
                    'trackingNumber' => $trackingNumber,
                    'status' => $failed ? Tracking::STATUS_UNKNOWN : Tracking::STATUS_NOT_FOUND,
                ]);

                continue;
            }

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => $updates,
                'trackingNumber' => $trackingNumber,
                'status' => $this->_mapTrackingStatus($this->_text($updates[0]['UpdateCode'] ?? null)),
                'statusDetail' => $this->_text($updates[0]['UpdateDescription'] ?? null) ?: null,
                'estimatedDelivery' => null,
                'details' => array_map(function($detail) {
                    return new TrackingDetail([
                        'location' => $this->_text($detail['UpdateLocation'] ?? null),
                        'description' => $this->_text($detail['UpdateDescription'] ?? null),
                        'status' => $this->_mapTrackingStatus($this->_text($detail['UpdateCode'] ?? null)),
                        'date' => $this->_text($detail['UpdateDateTime'] ?? null),
                    ]);
                }, $updates),
            ]);
        }

        return new TrackingResponse([
            'response' => $data,
            'tracking' => $tracking,
        ]);
    }

    /**
     * @throws Exception
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        throw new Exception('Not implemented.');
    }

    public function getHttpClient(): HttpClient
    {
        if ($this->isProduction()) {
            $url = 'https://ws.aramex.net/';
        } else {
            $url = 'https://ws.dev.aramex.net/';
        }

        return $this->createHttpClient([
            'base_uri' => $url,
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getClientInfo(): array
    {
        $clientInfo = [
            'UserName' => $this->username,
            'Password' => $this->password,
            'Version' => $this->version,
            'AccountNumber' => $this->accountNumber,
            'AccountPin' => $this->accountPin,
            'AccountEntity' => $this->accountEntity,
            'AccountCountryCode' => $this->accountCountryCode,
        ];

        // `Source` is an optional whole number, so it's left out rather than sent blank
        $source = trim((string)$this->source);

        if (preg_match('/^-?\d+$/', $source)) {
            $clientInfo['Source'] = (int)$source;
        }

        return $clientInfo;
    }

    protected function getAddress(Address $address): array
    {
        return [
            'Line1' => $address->getStreet1(),
            'Line2' => $address->getStreet2(),
            'Line3' => '',
            'City' => $address->getCity(),
            'StateOrProvinceCode' => $address->getStateProvince(),
            'PostCode' => $address->getPostalCode(),
            'CountryCode' => $address->getCountryCode(),
        ];
    }


    // Private Methods
    // =========================================================================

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
            return $value === null || $value === '' || $value === [] ? [] : [$value];
        }

        return array_values($value) === $value ? $value : [$value];
    }

    private function _text(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value['#'] ?? '';
        }

        return is_scalar($value) ? trim((string)$value) : '';
    }

    private function _timestamp(array $update): int
    {
        return (int)strtotime($this->_text($update['UpdateDateTime'] ?? null));
    }

    private function _mapTrackingStatus(string $status): string
    {
        return match ($status) {
            'SH001' => Tracking::STATUS_PRE_TRANSIT,
            'SH003', 'SH004' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'SH005' => Tracking::STATUS_DELIVERED,
            'SH308', 'SH312' => Tracking::STATUS_PENDING,
            default => Tracking::STATUS_UNKNOWN,
        };
    }
}
