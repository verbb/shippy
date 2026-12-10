<?php
namespace verbb\shippy\carriers;

use Exception;
use Illuminate\Support\Arr;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Failure;
use verbb\shippy\models\HttpClient;
use verbb\shippy\models\LabelResponse;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Request;
use verbb\shippy\models\Response;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\TrackingResponse;

class CouriersPlease extends AbstractCarrier
{
    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Couriers Please';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'cm';
    }

    public static function supportsTrackingStatus(): bool
    {
        return false;
    }

    public static function supportsLabels(): bool
    {
        return false;
    }


    // Properties
    // =========================================================================

    protected ?string $accountNumber = null;
    protected ?string $apiKey = null;


    // Public Methods
    // =========================================================================

    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): CouriersPlease
    {
        $this->accountNumber = $accountNumber;
        return $this;
    }

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): CouriersPlease
    {
        $this->apiKey = $apiKey;
        return $this;
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('accountNumber', 'apiKey');

        $payload = [
            'fromSuburb' => (string)$shipment->getFrom()->getCity(),
            'fromPostcode' => (string)$shipment->getFrom()->getPostalCode(),
            'toSuburb' => (string)$shipment->getTo()->getCity(),
            'toPostcode' => (string)$shipment->getTo()->getPostalCode(),

            // Dimensions are whole centimetres, rounded up, and weight is in kilograms to 2 decimal places
            'items' => array_map(function(Package $package) {
                return [
                    'quantity' => 1,
                    'length' => $this->_getDimension($package->getLength(2)),
                    'height' => $this->_getDimension($package->getHeight(2)),
                    'width' => $this->_getDimension($package->getWidth(2)),
                    'physicalWeight' => (float)$package->getWeight(2),
                ];
            }, $shipment->getPackages()),
        ];

        $request = new Request([
            'endpoint' => 'domestic/quote',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchRates($request, function(Response $response) {
            return $this->_addCarrierErrors($response);
        });

        $rates = [];
        $services = Arr::get($data, 'data');

        foreach (is_array($services) ? $services : [] as $service) {
            if (!is_array($service) || !isset($service['RateCardCode'])) {
                continue;
            }

            // Quotes exclude GST, which is 10% of the freight and fuel charges
            $freight = (float)Arr::get($service, 'CalculatedFreightCharge', 0);
            $fuel = (float)Arr::get($service, 'CalculatedFuelCharge', 0);

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $service,
                'serviceName' => trim((string)Arr::get($service, 'RateCardDescription', '')),
                'serviceCode' => (string)$service['RateCardCode'],
                'rate' => round(($freight + $fuel) * 1.1, 2),
            ]);
        }

        return new RateResponse([
            'response' => $data,
            'rates' => $rates,
        ]);
    }

    /**
     * @throws Exception
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        throw new Exception('Not implemented.');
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
            $url = 'https://api.couriersplease.com.au/v2/';
        } else {
            $url = 'https://api-test.couriersplease.com.au/v2/';
        }

        return $this->createHttpClient([
            'base_uri' => $url,
            'auth' => [$this->accountNumber, $this->apiKey],
            'headers' => [
                // Without it, responses may be XML
                'Accept' => 'application/json',
            ],
        ]);
    }


    // Private Methods
    // =========================================================================

    private function _getDimension(string $value): int
    {
        return max(1, (int)ceil((float)$value));
    }

    /**
     * Every response has a `responseCode`, and a failed one explains itself in `msg` and any `data.errors`.
     */
    private function _addCarrierErrors(Response $response): array
    {
        $data = $response->json();
        $responseCode = trim((string)Arr::get($data, 'responseCode', ''));

        if ($responseCode === '' || $responseCode === 'SUCCESS') {
            return $data;
        }

        $messages = [];
        $errors = Arr::get($data, 'data.errors');

        foreach (is_array($errors) ? $errors : [] as $error) {
            $description = trim((string)Arr::get($error, 'description', ''));

            if ($description !== '') {
                $messages[] = $description;
            }
        }

        if (!$messages) {
            $messages[] = trim((string)Arr::get($data, 'msg', '')) ?: $responseCode;
        }

        foreach ($messages as $message) {
            $data['__errors'][] = $message;

            $data['__failures'][] = $this->createFailure(Failure::OPERATION_RATES, [
                'category' => Failure::CATEGORY_CARRIER,
                'code' => $responseCode,
                'message' => $message,
                'statusCode' => $response->getResponse() ? $response->getStatusCode() : null,
            ]);
        }

        return $data;
    }
}
