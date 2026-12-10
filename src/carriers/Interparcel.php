<?php
namespace verbb\shippy\carriers;

use Exception;
use Illuminate\Support\Arr;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Address;
use verbb\shippy\models\HttpClient;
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

class Interparcel extends AbstractCarrier
{
    // Constants
    // =========================================================================

    // Each Interparcel endpoint has its own API version
    public const QUOTE_API_VERSION = '3';
    public const TRACKING_API_VERSION = '1';


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Interparcel';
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
        return "https://www.interparcel.com.au/tracking.php?action=dotrack&trackno={$trackingNumber}";
    }

    public static function supportsLabels(): bool
    {
        return false;
    }


    // Properties
    // =========================================================================

    protected ?string $apiKey = null;
    protected array $carriers = [];
    protected array $serviceLevels = [];
    protected array $pickupTypes = [];


    // Public Methods
    // =========================================================================

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): Interparcel
    {
        $this->apiKey = $apiKey;
        return $this;
    }

    public function getCarriers(): array
    {
        return $this->carriers;
    }

    public function setCarriers(array $carriers): Interparcel
    {
        $this->carriers = $carriers;
        return $this;
    }

    public function getServiceLevels(): array
    {
        return $this->serviceLevels;
    }

    public function setServiceLevels(array $serviceLevels): Interparcel
    {
        $this->serviceLevels = $serviceLevels;
        return $this;
    }

    public function getPickupTypes(): array
    {
        return $this->pickupTypes;
    }

    public function setPickupTypes(array $pickupTypes): Interparcel
    {
        $this->pickupTypes = $pickupTypes;
        return $this;
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('apiKey');

        $payload = [
            'collection' => $this->getAddress($shipment->getFrom()),
            'delivery' => $this->getAddress($shipment->getTo()),
            'parcels' => array_map(function(Package $package) {
                // Interparcel takes the weight in kilograms and whole centimetres, so dimensions are rounded up
                return [
                    'weight' => (float)$package->getWeight(),
                    'length' => (int)ceil((float)$package->getLength()),
                    'width' => (int)ceil((float)$package->getWidth()),
                    'height' => (int)ceil((float)$package->getHeight()),
                ];
            }, $shipment->getPackages()),
        ];

        $filter = array_filter([
            'carriers' => $this->_getFilterValues($this->carriers),
            'serviceLevel' => array_map('strtolower', $this->_getFilterValues($this->serviceLevels)),
            'pickupType' => array_map('strtolower', $this->_getFilterValues($this->pickupTypes)),
        ]);

        if ($filter) {
            $payload['filter'] = $filter;
        }

        $request = new Request([
            'endpoint' => 'quote',
            'payload' => [
                'headers' => ['X-Interparcel-API-Version' => self::QUOTE_API_VERSION],
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchRates($request, function(Response $response) {
            return $this->_getResponseData($response);
        });

        $rates = [];

        foreach (Arr::get($data, 'services', []) as $service) {
            $serviceCode = (string)Arr::get($service, 'id', '');

            if ($serviceCode === '') {
                continue;
            }

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $service,
                'serviceName' => (string)Arr::get($service, 'service', ''),
                'serviceCode' => $serviceCode,
                'rate' => Arr::get($service, 'price', 0),
                'currency' => Arr::get($service, 'currency'),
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
        $this->validate('apiKey');

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', $trackingNumber);

            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'tracking/' . rawurlencode($trackingNumber),
                'payload' => [
                    'headers' => ['X-Interparcel-API-Version' => self::TRACKING_API_VERSION],
                ],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_getResponseData($response);
            });

            $responses[$trackingNumber] = $data;

            // Interparcel reports an unknown or invalid tracking number as an error in the response
            if ((int)Arr::get($data, 'status', 0) !== 0) {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => $data,
                    'trackingNumber' => $trackingNumber,
                    'status' => Tracking::STATUS_NOT_FOUND,
                    'statusDetail' => (string)Arr::get($data, 'errorMessage', ''),
                    'details' => [],
                ]);

                continue;
            }

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => $data,
                'trackingNumber' => $trackingNumber,
                'status' => $this->_mapTrackingStatus((string)Arr::get($data, 'currentStatus', '')),
                'signedBy' => Arr::get($data, 'signedForName') ?: null,
                'details' => array_map(function($detail) {
                    return new TrackingDetail([
                        'location' => (string)Arr::get($detail, 'location', ''),
                        'description' => (string)Arr::get($detail, 'event', ''),
                        'status' => $this->_mapTrackingStatus((string)Arr::get($detail, 'status', '')),
                        'date' => trim(Arr::get($detail, 'date', '') . ' ' . Arr::get($detail, 'time', '')),
                    ]);
                }, Arr::get($data, 'events', [])),
            ]);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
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
        return $this->createHttpClient([
            'base_uri' => 'https://api.interparcel.com/',
            'headers' => [
                'X-Interparcel-Auth' => $this->apiKey,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getAddress(Address $address): array
    {
        return [
            'city' => $address->getCity(),
            'postcode' => $address->getPostalCode(),
            'state' => $address->getStateProvince(),
            'country' => $address->getCountryCode(),
        ];
    }


    // Private Methods
    // =========================================================================

    private function _getResponseData(Response $response): array
    {
        $data = $response->json();

        // Interparcel reports errors in the response body, with `status` set to 1
        if ((int)Arr::get($data, 'status', 0) !== 0) {
            $message = trim((string)Arr::get($data, 'errorMessage', ''));
            $code = trim((string)Arr::get($data, 'errorCode', ''));

            $data['__errors'][] = $message ?: trim('Interparcel returned error ' . $code) . '.';
        }

        return $data;
    }

    /**
     * Filters are optional, and leaving one out returns every option. An "all" option (`*`) or blank values
     * mean no filter.
     */
    private function _getFilterValues(array $values): array
    {
        $values = array_values(array_filter(array_map(fn($value) => trim((string)$value), $values), 'strlen'));

        if (in_array('*', $values, true)) {
            return [];
        }

        return $values;
    }

    private function _mapTrackingStatus(string $status): string
    {
        return match ($status) {
            'B' => Tracking::STATUS_PRE_TRANSIT,
            'C', 'I', 'T' => Tracking::STATUS_IN_TRANSIT,
            'O' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'D' => Tracking::STATUS_DELIVERED,
            default => Tracking::STATUS_UNKNOWN,
        };
    }
}
