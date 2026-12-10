<?php
namespace verbb\shippy\carriers;

use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Arr;
use verbb\shippy\helpers\Json;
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

class AramexAustralia extends AbstractCarrier
{
    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Aramex Australia';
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
        return "https://www.aramex.com.au/tools/track?l={$trackingNumber}";
    }


    // Properties
    // =========================================================================

    protected ?string $clientId = null;
    protected ?string $clientSecret = null;

    private static array $accessTokenCache = [];


    // Public Methods
    // =========================================================================

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function setClientId(?string $clientId): AramexAustralia
    {
        $this->clientId = $clientId;

        return $this;
    }

    public function getClientSecret(): ?string
    {
        return $this->clientSecret;
    }

    public function setClientSecret(?string $clientSecret): AramexAustralia
    {
        $this->clientSecret = $clientSecret;

        return $this;
    }

    public function getRates(Shipment $shipment): ?RateResponse
    {
        $payload = [
            'To' => $this->getContact($shipment->getTo()),
            'Items' => $this->getPackages($shipment),
        ];

        $request = new Request([
            'endpoint' => 'api/consignments/quote',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchRates($request, function(Response $response) {
            return $this->_addCarrierErrors($response, Failure::OPERATION_RATES);
        });

        $rates = [];

        if ($rate = Arr::get($data, 'data.total')) {
            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $data,
                'serviceName' => 'Postage',
                'serviceCode' => 'Postage',
                'rate' => round($rate, 2),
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
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', $trackingNumber);

            $request = new Request([
                'method' => 'GET',
                'endpoint' => "api/track/label/{$trackingNumber}",
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_addCarrierErrors($response, Failure::OPERATION_TRACKING);
            });

            $responses[$trackingNumber] = $data;

            // Scans are listed oldest first
            $trackingData = Arr::get($data, 'data', []);
            $trackingData = is_array($trackingData) ? array_reverse(array_values($trackingData)) : [];

            $statusCode = (string)Arr::get($trackingData, '0.scanType', '');
            $status = $this->_mapTrackingStatus($statusCode);

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => $trackingData,
                'trackingNumber' => $trackingNumber,
                'status' => $status,
                'statusDetail' => Arr::get($trackingData, '0.description') ?: null,
                'estimatedDelivery' => null,
                'details' => array_map(function($detail) {
                    return new TrackingDetail([
                        'description' => Arr::get($detail, 'description', ''),
                        'location' => Arr::get($detail, 'franchiseName') ?: null,
                        'status' => $this->_mapTrackingStatus((string)Arr::get($detail, 'scanType', '')),
                        'date' => Arr::get($detail, 'scannedDateTime', ''),
                    ]);
                }, $trackingData),
            ]);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $options = $this->resolveLabelOptions($options);

        $payload = [
            'To' => $this->getContact($shipment->getTo()),
            'Items' => $this->getPackages($shipment),
        ];

        $request = new Request([
            'endpoint' => 'api/consignments',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            return $this->_addCarrierErrors($response, Failure::OPERATION_LABELS);
        });

        // The consignment endpoint returns the consignment as `conId`, and the API docs describe a `consignmentId`
        $consignmentId = Arr::get($data, 'data.conId') ?: Arr::get($data, 'data.consignmentId', '');

        $labels = [];

        if ($consignmentId) {
            $request = new Request([
                'method' => 'GET',
                'endpoint' => "api/consignments/{$consignmentId}/labels",
            ]);

            $labelFile = $this->fetchLabelFile($request);
            $trackingNumber = (string)Arr::get($data, 'data.items.0.label', '');

            // A failed download returns an error body, not a PDF
            if (!isset($labelFile['content'])) {
                $data = $this->mergeResponseErrors($data, $labelFile, $trackingNumber ?: (string)$consignmentId);
            } else {
                // A response with only the consignment's ID has no label number, so look the consignment up
                if ($trackingNumber === '') {
                    $request = new Request([
                        'method' => 'GET',
                        'endpoint' => "api/consignments/{$consignmentId}",
                    ]);

                    $consignment = $this->fetchLabels($request, function(Response $response) {
                        return $this->_addCarrierErrors($response, Failure::OPERATION_LABELS);
                    });

                    $trackingNumber = (string)Arr::get($consignment, 'data.items.0.label', '');
                    $data = $this->mergeResponseErrors($data, $consignment, (string)$consignmentId);
                }

                $labels[] = new Label([
                    'carrier' => $this,
                    'response' => $data,
                    'rate' => $rate,
                    'trackingNumber' => $trackingNumber,
                    'labelId' => $consignmentId,
                    'labelData' => base64_encode($labelFile['content']),
                    'labelMime' => 'application/pdf',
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
        return $this->createHttpClient([
            'base_uri' => 'https://api.aramexconnect.com.au',
            'headers' => [
                'client_id' => $this->clientId,
                'Authorization' => 'Bearer ' . $this->getAccessToken(),
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    protected function getAccessToken(): string
    {
        $cacheKey = md5('aramex-au|' . $this->clientId);
        $cachedToken = self::$accessTokenCache[$cacheKey] ?? null;

        if ($cachedToken !== null && ($cachedToken['expiresAt'] ?? 0) > time()) {
            return $cachedToken['token'];
        }

        try {
            $authResponse = $this->_requestAccessToken('ac-api-au');
        } catch (ClientException $e) {
            // Clients set up under myFastway may only be allowed the scope Fastway used, so fall back to it
            $error = Json::decode((string)$e->getResponse()->getBody())['error'] ?? null;

            if ($error !== 'invalid_scope') {
                throw $e;
            }

            $authResponse = $this->_requestAccessToken('fw-fl2-api-au');
        }

        $accessToken = $authResponse['access_token'] ?? '';

        if ($accessToken !== '') {
            $ttl = max(60, (int)($authResponse['expires_in'] ?? 3600) - 60);
            self::$accessTokenCache[$cacheKey] = [
                'token' => $accessToken,
                'expiresAt' => time() + $ttl,
            ];
        }

        return $accessToken;
    }


    // Protected Methods
    // =========================================================================

    protected function getAddress(Address $address): array
    {
        return [
            'StreetAddress' => $address->getStreet1(),
            'Locality' => $address->getCity(),
            'StateOrProvince' => $address->getStateProvince(),
            'PostalCode' => $address->getPostalCode(),
            'Country' => $address->getCountryCode(),
        ];
    }

    protected function getContact(Address $address): array
    {
        $contact = [
            'ContactName' => $address->getFullName(),
            'PhoneNumber' => $address->getPhone(),
        ];

        if ($email = $address->getEmail()) {
            $contact['Email'] = $email;
        }

        $contact['Address'] = $this->getAddress($address);

        return $contact;
    }

    protected function getPackages(Shipment $shipment): array
    {
        return array_map(function(Package $package) {
            return [
                'Quantity' => 1,
                'Reference' => '',
                'PackageType' => 'P',
                // The API takes numbers, in kilograms and centimetres
                'WeightDead' => (float)$package->getWeight(),
                'Height' => (float)$package->getHeight(),
                'Length' => (float)$package->getLength(),
                'Width' => (float)$package->getWidth(),
            ];
        }, $shipment->getPackages());
    }


    // Private Methods
    // =========================================================================

    private function _requestAccessToken(string $scope): array
    {
        return Json::decode((string)($this->createHttpClient())
            ->request('POST', 'https://identity.aramexconnect.com.au/connect/token', [
                'form_params' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'scope' => $scope,
                ],
            ])->getBody());
    }

    private function _mapTrackingStatus(string $status): string
    {
        // Scan types are Pick Up (by the courier), Transit and Delivery
        return match ($status) {
            'D' => Tracking::STATUS_DELIVERED,
            'P', 'T' => Tracking::STATUS_IN_TRANSIT,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    /**
     * A failed request is explained by an `errors` list, each with a code, a message and any suggested values.
     */
    private function _addCarrierErrors(Response $response, string $operation): array
    {
        $data = $response->json();

        $errors = Arr::get($data, 'errors');

        if (!is_array($errors)) {
            return $data;
        }

        foreach ($errors as $error) {
            if (!is_array($error)) {
                continue;
            }

            $code = trim((string)($error['code'] ?? ''));
            $message = trim((string)($error['message'] ?? ''));

            if ($code === '' && $message === '') {
                continue;
            }

            $text = implode(': ', array_filter([$code, $message], fn($value) => $value !== ''));
            $suggestions = array_filter(array_map('strval', (array)($error['suggestedValues'] ?? [])), fn($value) => trim($value) !== '');

            if ($suggestions) {
                $text .= ' (suggested: ' . implode(', ', $suggestions) . ')';
            }

            $data['__errors'][] = $text;

            $data['__failures'][] = $this->createFailure($operation, [
                'category' => Failure::CATEGORY_CARRIER,
                'code' => $code !== '' ? $code : null,
                'message' => $text,
                'statusCode' => $response->getResponse() ? $response->getStatusCode() : null,
            ]);
        }

        return $data;
    }
}
