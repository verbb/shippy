<?php
namespace verbb\shippy\tests\Support;

use RuntimeException;
use verbb\shippy\carriers\AbstractCarrier;
use verbb\shippy\models\Address;
use verbb\shippy\models\HttpClient;
use verbb\shippy\models\Label;
use verbb\shippy\models\LabelResponse;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\PickupPointResponse;
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Request;
use verbb\shippy\models\Response;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\TrackingResponse;

/**
 * A minimal JSON carrier for exercising the shared request pipeline.
 */
class TestCarrier extends AbstractCarrier
{
    public static function getName(): string
    {
        return 'Test Carrier';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'cm';
    }

    public static function getServiceCodes(): array
    {
        return [
            'standard' => 'Standard',
            'locker' => 'Locker',
        ];
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['locker'];
    }

    public bool $pickupPoints = false;

    public function canFetchPickupPoints(): bool
    {
        return $this->pickupPoints;
    }

    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        if (!$this->pickupPoints) {
            return parent::getPickupPoints($address, $options);
        }

        $request = new Request([
            'method' => 'GET',
            'endpoint' => 'points',
            'payload' => [
                'query' => [
                    'postcode' => $address->getPostalCode(),
                    'country' => $address->getCountryCode(),
                ],
            ],
        ]);

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            return $response->json();
        });

        $pickupPoints = [];

        foreach ($data['points'] ?? [] as $point) {
            $pickupPoints[] = new PickupPoint([
                'carrier' => $this,
                'response' => $point,
                'id' => $point['id'],
                'name' => $point['name'],
                'type' => PickupPoint::TYPE_LOCKER,
                'address' => [
                    'street1' => $point['street'],
                    'city' => $point['city'],
                    'postalCode' => $point['postcode'],
                    'countryCode' => $point['country'],
                ],
                'latitude' => $point['lat'],
                'longitude' => $point['lng'],
                'distance' => $point['distance'],
            ]);
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => $pickupPoints,
        ]);
    }

    public function pickupPointOption(array $options): ?PickupPoint
    {
        return $this->getPickupPointOption($options);
    }

    public function labelOptions(array $options): array
    {
        return $this->resolveLabelOptions($options);
    }

    public function priceTableRates(Shipment $shipment, ?string $currency = null): RateResponse
    {
        return $this->getPriceTableRateResponse($shipment, $currency);
    }

    public ?int $lastStatusCode = null;
    public ?string $apiPassword = null;
    public array $ratePayload = [];

    public function setApiPassword(?string $apiPassword): void
    {
        $this->apiPassword = $apiPassword;
    }

    public function setRatePayload(array $ratePayload): void
    {
        $this->ratePayload = $ratePayload;
    }
    public bool $throwWhileParsing = false;
    public bool $returnNothing = false;
    public array $errorsAfterFetch = [];

    public function getRates(Shipment $shipment): ?RateResponse
    {
        $request = new Request([
            'method' => 'GET',
            'endpoint' => 'rates',
            'payload' => $this->ratePayload,
        ]);

        $data = $this->fetchRates($request, function(Response $response) {
            $this->lastStatusCode = $response->getStatusCode();

            if ($this->throwWhileParsing) {
                throw new RuntimeException('Unexpected rate structure.');
            }

            if ($this->returnNothing) {
                return null;
            }

            $json = $response->json();

            foreach ($json['errors'] ?? [] as $error) {
                $json['__errors'][] = $error;
            }

            return $json;
        });

        foreach ($this->errorsAfterFetch as $error) {
            $data['__errors'][] = $error;
        }

        $rates = [];

        foreach ($data['rates'] ?? [] as $rate) {
            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $rate,
                'serviceCode' => $rate['code'],
                'serviceName' => $rate['name'],
                'rate' => $rate['amount'],
            ]);
        }

        return new RateResponse([
            'response' => $data,
            'rates' => $rates,
        ]);
    }

    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $responses = [];

        // Fetched one number at a time, like most carriers
        foreach ($trackingNumbers as $trackingNumber) {
            $request = new Request([
                'method' => 'GET',
                'endpoint' => "tracking/{$trackingNumber}",
            ]);

            $responses[$trackingNumber] = $this->fetchTracking($request, function(Response $response) {
                return $response->json();
            });
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
        ]);
    }

    public function downloadLabelFile(string $url): array
    {
        return $this->fetchLabelFile(new Request([
            'method' => 'GET',
            'endpoint' => $url,
        ]));
    }

    public function mergeErrors(array $data, array $from, ?string $reference = null): array
    {
        return $this->mergeResponseErrors($data, $from, $reference);
    }

    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $request = new Request([
            'endpoint' => 'labels',
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            return $response->json();
        });

        $labels = [];

        foreach ($data['labels'] ?? [] as $label) {
            $labels[] = new Label([
                'carrier' => $this,
                'rate' => $rate,
                'trackingNumber' => $label['trackingNumber'],
                'labelData' => $label['data'],
            ]);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        return $this->createHttpClient([
            'base_uri' => 'https://carrier.test/',
        ]);
    }
}
