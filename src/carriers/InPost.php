<?php
namespace verbb\shippy\carriers;

use verbb\shippy\Shippy;
use verbb\shippy\helpers\Json;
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
use Exception;
use Throwable;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Query;
use Illuminate\Support\Arr;
use Psr\Http\Message\ResponseInterface;

/**
 * InPost through the InPost Global API, for InPost's lockers, partner points and couriers in Poland, the UK, Italy
 * and the rest of InPost's European network, including Mondial Relay's points in France, Belgium, the Netherlands and
 * Luxembourg. The Global API has no rates endpoint, so rates come from a price table set on the carrier.
 */
class InPost extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * How parcels reach InPost, sent as the shipment's origin. `ADDRESS` is a courier collection from the sender's
     * address, and the others are a drop-off at any InPost point, a parcel locker, a partner point or an InPost hub.
     */
    public const SENDING_METHOD_ADDRESS = 'ADDRESS';
    public const SENDING_METHOD_ANY_POINT = 'ANY_POINT';
    public const SENDING_METHOD_LOCKER = 'APM';
    public const SENDING_METHOD_PARTNER_POINT = 'PUDO';
    public const SENDING_METHOD_HUB = 'HUB';

    /**
     * The most tracking numbers the Tracking API accepts in one request.
     */
    public const TRACKING_NUMBERS_PER_REQUEST = 10;

    /**
     * The tracking event version Shippy's status mapping follows, sent as the `x-inpost-event-version` header. InPost
     * supports version 1 indefinitely, so new event codes don't change what Shippy reports.
     */
    public const TRACKING_EVENT_VERSION = 'V1';

    /**
     * The titles InPost gives its version 1 tracking events, keyed by event code.
     */
    public const TRACKING_EVENTS = [
        'CC.001' => 'Parcel at customs',
        'CC.002' => 'Parcel customs cleared',
        'CC.003' => 'Parcel held at customs',
        'CRE.1001' => 'Parcel created',
        'EOL.1001' => 'Delivered',
        'EOL.1002' => 'Parcel collected',
        'EOL.1003' => 'Delivered at safe place',
        'EOL.1004' => 'Delivered to neighbour',
        'EOL.1005' => 'Delivered with verified recipient',
        'EOL.9001' => 'Missing',
        'EOL.9002' => 'Damaged',
        'EOL.9003' => 'Destroyed',
        'EOL.9004' => 'Cancelled',
        'FMD.1001' => 'Ready for courier collection',
        'FMD.1002' => 'Collected by courier',
        'FMD.9001' => 'Parcel claimed',
        'FMD.9002' => 'Parcel oversized',
        'FUL.1001' => 'Picked',
        'FUL.1002' => 'Packed',
        'FUL.1003' => 'Dispatched',
        'HAN.1001' => 'Handover',
        'INF.1001' => 'Cash on delivery payment received',
        'INF.9001' => 'Delay in delivery',
        'LMD.1001' => 'In transit (last mile)',
        'LMD.1002' => 'Arrived at destination',
        'LMD.1003' => 'Ready to collect',
        'LMD.1004' => 'Ready to collect at the point',
        'LMD.1005' => 'Ready to collect at the locker',
        'LMD.3001' => 'Alternative collection point assigned',
        'LMD.3004' => 'Ready to collect at a branch',
        'LMD.3005' => 'Original collection point reassigned',
        'LMD.3006' => 'Delivery readdressed',
        'LMD.3007' => 'Ready to collect at a temporary point',
        'LMD.3009' => 'Expired at a temporary point',
        'LMD.3012' => 'Redirect cancelled',
        'LMD.3013' => 'Redirected to a point by the recipient',
        'LMD.3014' => 'Redirected to a locker by the recipient',
        'LMD.3015' => 'Permanently redirected to a point by InPost',
        'LMD.3016' => 'Permanently redirected to a locker by InPost',
        'LMD.9001' => 'Reminder to collect',
        'LMD.9002' => 'Expired',
        'LMD.9003' => 'Oversized',
        'LMD.9004' => 'Attempted delivery',
        'LMD.9005' => 'Undeliverable',
        'LMD.9006' => 'Undeliverable, rejected by recipient',
        'LMD.9007' => 'Undeliverable, incorrect delivery details',
        'LMD.9008' => 'Undeliverable, receiver unknown',
        'LMD.9009' => 'Undeliverable, cash on delivery conditions not met',
        'LMD.9010' => 'Undeliverable, no mailbox',
        'LMD.9012' => 'Ready to collect at a temporary locker',
        'LMD.9013' => 'Ready to collect at a point after a delivery attempt',
        'LMD.9014' => 'Uncollected, return to sender initiated',
        'LMD.9015' => 'Delivery attempt, incorrect delivery details',
        'LMD.9016' => 'Delivery attempt, no access to the location',
        'LMD.9017' => 'Delivery attempt, no answer',
        'LMD.9018' => 'Delivery attempt failed',
        'LMD.9019' => 'Parcel not collected',
        'LMD.9020' => 'Locker not available, access issue',
        'LMD.9022' => 'Point full',
        'LMD.9023' => 'Locker not available, login access issue',
        'LMD.9024' => 'Point closed',
        'MMD.1001' => 'Adopted at logistics centre',
        'MMD.1002' => 'Processed at logistics centre',
        'MMD.1003' => 'Dispatched from logistics centre',
        'MMD.1004' => 'Line haul',
        'RTS.1001' => 'Returning to sender',
        'RTS.1002' => 'Returned to sender',
    ];


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'InPost';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'cm';
    }

    /**
     * The Global API has no service code. Shippy's services are the delivery types InPost offers, sent as the
     * shipment's destination and value-added services. Which routes have which services depends on the merchant's
     * contract.
     */
    public static function getServiceCodes(): array
    {
        return [
            'pickup-point' => 'InPost Pickup Point',
            'courier' => 'InPost Courier',
            'courier-express' => 'InPost Courier Express',
            'courier-saturday' => 'InPost Courier Saturday Delivery',
        ];
    }

    public static function getPickupPointServiceCodes(): array
    {
        return ['pickup-point'];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF, Label::FORMAT_ZPL, Label::FORMAT_EPL2];
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return "https://inpost.pl/en/find-parcel?number={$trackingNumber}";
    }


    // Properties
    // =========================================================================

    protected ?string $clientId = null;
    protected ?string $clientSecret = null;
    protected ?string $organizationId = null;
    protected string $sendingMethod = self::SENDING_METHOD_ANY_POINT;
    protected ?string $senderRegion = null;

    private static array $accessTokenCache = [];


    // Public Methods
    // =========================================================================

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function setClientId(?string $clientId): InPost
    {
        $this->clientId = $clientId;

        return $this;
    }

    public function getClientSecret(): ?string
    {
        return $this->clientSecret;
    }

    public function setClientSecret(?string $clientSecret): InPost
    {
        $this->clientSecret = $clientSecret;

        return $this;
    }

    /**
     * The organization shipments are created for, from InPost's Merchant Portal. On brand markets such as Poland,
     * it's the brand ID from onboarding.
     */
    public function getOrganizationId(): ?string
    {
        return $this->organizationId;
    }

    public function setOrganizationId(?string $organizationId): InPost
    {
        $this->organizationId = $organizationId;

        return $this;
    }

    /**
     * One of the `SENDING_METHOD_*` constants.
     */
    public function getSendingMethod(): string
    {
        return $this->sendingMethod;
    }

    public function setSendingMethod(string $sendingMethod): InPost
    {
        $this->sendingMethod = strtoupper($sendingMethod);

        return $this;
    }

    /**
     * The sender's UK region as an ISO 3166-2 code (`GB-ENG`, `GB-SCT`, `GB-WLS`, `GB-GBN` or `GB-NIR`), which InPost
     * requires for drop-offs in the UK.
     */
    public function getSenderRegion(): ?string
    {
        return $this->senderRegion;
    }

    public function setSenderRegion(?string $senderRegion): InPost
    {
        $this->senderRegion = $senderRegion;

        return $this;
    }

    public function getHttpClient(): HttpClient
    {
        // Label requests ask for the shipments scope. Tracking and pickup points send their own clients.
        return $this->_createApiClient('api:shipments:write');
    }

    public function canFetchRates(): bool
    {
        return $this->getPriceTable() !== null;
    }

    /**
     * InPost publishes no rates API, and its business prices are contract prices, so rates always come from the
     * price table set on the carrier.
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        return $this->getPriceTableRateResponse($shipment, $this->_getCurrency($shipment->getFrom()->getCountryCode()));
    }

    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('clientId', 'clientSecret');

        $trackingNumbers = array_values(array_unique(array_filter(array_map(fn($number) => str_replace(' ', '', (string)$number), $trackingNumbers))));

        try {
            $httpClient = $this->_createApiClient('api:tracking:read');
        } catch (Throwable $exception) {
            return new TrackingResponse([
                'response' => $this->_getAccessFailureData(Failure::OPERATION_TRACKING, $exception),
            ]);
        }

        $responses = [];
        $parcels = [];

        foreach (array_chunk($trackingNumbers, self::TRACKING_NUMBERS_PER_REQUEST) as $chunk) {
            $request = new Request([
                'httpClient' => $httpClient,
                'method' => 'GET',
                'endpoint' => 'tracking/v1/parcels',
                'payload' => [
                    'headers' => [
                        'x-inpost-event-version' => self::TRACKING_EVENT_VERSION,
                    ],
                    // Repeated keys, rather than PHP's `trackingNumbers[0]` style
                    'query' => Query::build([
                        'trackingNumbers' => $chunk,
                    ]),
                ],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_parseResponse($response);
            });

            $responses[implode(',', $chunk)] = $data;

            foreach ($this->_getTrackedParcels($data) as $parcel) {
                $parcels[(string)Arr::get($parcel, 'trackingNumber', '')] = $parcel;
            }
        }

        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $parcel = $parcels[$trackingNumber] ?? null;

            // A number InPost doesn't know is left out of its response
            if ($parcel === null) {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'trackingNumber' => $trackingNumber,
                    'status' => Tracking::STATUS_NOT_FOUND,
                ]);

                continue;
            }

            $events = $this->_sortEventsNewestFirst(Arr::get($parcel, 'events', []));
            $status = Tracking::STATUS_PRE_TRANSIT;
            $statusDetail = null;

            // Informational events, such as a delay notice, don't change where the parcel is
            foreach ($events as $event) {
                $code = (string)Arr::get($event, 'eventCode', '');

                if ($eventStatus = $this->_mapTrackingStatus($code)) {
                    $status = $eventStatus;
                    $statusDetail = self::TRACKING_EVENTS[$code] ?? $code;

                    break;
                }
            }

            $tracking[] = new Tracking([
                'carrier' => $this,
                'response' => $parcel,
                'trackingNumber' => $trackingNumber,
                'status' => $status,
                'statusDetail' => $statusDetail,
                'details' => array_map(function($event) {
                    $code = (string)Arr::get($event, 'eventCode', '');

                    return new TrackingDetail([
                        'description' => self::TRACKING_EVENTS[$code] ?? $code,
                        'date' => $this->_parseDate(Arr::get($event, 'eventTimestamp')),
                        'location' => $this->_getEventLocation(Arr::get($event, 'location') ?? []),
                        'status' => $this->_mapTrackingStatus($code) ?? Tracking::STATUS_UNKNOWN,
                        'statusDetail' => $code,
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
     * Creates an InPost shipment for each package, because InPost allows one parcel per shipment to a pickup point
     * and in the UK. Each shipment has its own tracking number and label.
     *
     * Options other than the label format are merged into each shipment request, such as `references` or
     * `customsClearance`. `valueAddedServices` are added to the service's own, such as Express delivery. The chosen
     * point for the pickup point service is the `pickupPoint` option.
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('clientId', 'clientSecret', 'organizationId');

        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);
        $labelFormat = (string)(Arr::pull($options, 'labelFormat') ?: 'application/pdf+json;format=A6');
        $valueAddedServices = Arr::pull($options, 'valueAddedServices');
        $serviceCode = (string)$rate->getServiceCode();

        if ($this->isPickupPointService($serviceCode) && !$pickupPoint) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'InPost’s pickup point service needs the pickup point the customer chose, as the `pickupPoint` label option.'),
            ]);
        }

        try {
            $httpClient = $this->getHttpClient();
        } catch (Throwable $exception) {
            return new LabelResponse([
                'response' => $this->_getAccessFailureData(Failure::OPERATION_LABELS, $exception),
            ]);
        }

        $organizationId = rawurlencode((string)$this->organizationId);
        $data = [];
        $labels = [];

        foreach ($shipment->getPackagesForCarrier($this) as $package) {
            $payload = array_replace_recursive($this->_getShipmentPayload($shipment, $package, $serviceCode, $pickupPoint), $options);

            if (is_array($valueAddedServices) && $valueAddedServices) {
                $payload['valueAddedServices'] = $this->_mergeValueAddedServices($payload['valueAddedServices'] ?? [], $valueAddedServices);
            }

            $request = new Request([
                'httpClient' => $httpClient,
                'method' => 'POST',
                'endpoint' => "shipping/v2/organizations/{$organizationId}/shipments",
                'payload' => [
                    'json' => $payload,
                ],
            ]);

            $shipmentData = $this->fetchLabels($request, function(Response $response) {
                return $this->_parseResponse($response);
            });

            $data['shipments'][] = Arr::except($shipmentData, ['__errors', '__failures']);
            $trackingNumber = (string)Arr::get($shipmentData, 'trackingNumber', '');

            if ($trackingNumber === '') {
                if (!isset($shipmentData['__errors'])) {
                    $shipmentData['__errors'] = [static::getName() . ' didn’t return a tracking number for the shipment.'];
                }

                $data = $this->mergeResponseErrors($data, $shipmentData);

                continue;
            }

            // The shipment exists from here, so a failed download still reports its tracking number
            $labelRequest = new Request([
                'httpClient' => $httpClient,
                'method' => 'GET',
                'endpoint' => "shipping/v2/organizations/{$organizationId}/shipments/" . rawurlencode($trackingNumber) . '/label',
                'payload' => [
                    'headers' => [
                        'Accept' => $labelFormat,
                    ],
                ],
            ]);

            $labelData = $this->fetchLabels($labelRequest, function(Response $response) {
                $httpResponse = $response->getResponse();
                $contentType = $httpResponse instanceof ResponseInterface ? $httpResponse->getHeaderLine('Content-Type') : '';

                // The binary and plain text formats return the label itself, rather than base64 in JSON
                if (!$response->getErrorMessage() && $contentType !== '' && !str_contains($contentType, 'json')) {
                    return ['label' => ['content' => base64_encode($response->getContent())]];
                }

                return $this->_parseResponse($response);
            });

            $content = (string)Arr::get($labelData, 'label.content', '');

            if ($content === '') {
                if (!isset($labelData['__errors'])) {
                    $labelData['__errors'] = [static::getName() . " created shipment {$trackingNumber} without a label."];
                }

                $data = $this->mergeResponseErrors($data, $labelData, $trackingNumber);

                continue;
            }

            $labels[] = new Label([
                'carrier' => $this,
                'response' => $shipmentData,
                'rate' => $rate,
                'trackingNumber' => $trackingNumber,
                'labelId' => $trackingNumber,
                'labelData' => $content,
                'labelMime' => $this->getLabelMime(str_replace('+json', '', $labelFormat)),
            ]);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Looks up InPost lockers and partner points near an address, nearest first, from its postcode. Points in
     * France, Belgium, the Netherlands and Luxembourg are Mondial Relay's.
     *
     * Options are `limit` (10 by default), `type` (`APM` for lockers or `PUDO` for partner points), `maxDistance` in
     * metres (InPost's default is 10 km), `latitude` and `longitude` to search from in place of the postcode, and
     * `language` for point descriptions, such as `en-GB`.
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        $this->validate('clientId', 'clientSecret');

        $query = [
            'address.country' => strtoupper($address->getCountryCode()),
            'capabilities' => 'PARCEL_COLLECT',
            'perPage' => (string)max(1, min(1000, (int)($options['limit'] ?? 10))),
        ];

        if (isset($options['latitude'], $options['longitude'])) {
            $query['relativePoint'] = $options['latitude'] . ',' . $options['longitude'];
        } else {
            $query['relativePostCode'] = $address->getPostalCode();
        }

        if (!empty($options['type'])) {
            $query['type'] = strtoupper((string)$options['type']);
        }

        if (!empty($options['maxDistance'])) {
            $query['maxDistance'] = (string)(int)$options['maxDistance'];
        }

        try {
            $httpClient = $this->_createApiClient('api:points:read');
        } catch (Throwable $exception) {
            return new PickupPointResponse([
                'response' => $this->_getAccessFailureData(Failure::OPERATION_PICKUP_POINTS, $exception),
            ]);
        }

        $request = new Request([
            'httpClient' => $httpClient,
            'method' => 'GET',
            'endpoint' => 'location/v1/points/search-by-location',
            'payload' => array_filter([
                'headers' => !empty($options['language']) ? ['Accept-Language' => (string)$options['language']] : [],
                'query' => $query,
            ]),
        ]);

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            return $this->_parseResponse($response);
        });

        $pickupPoints = [];

        foreach (Arr::get($data, 'items', []) as $point) {
            $street = trim(Arr::get($point, 'address.street', '') . ' ' . Arr::get($point, 'address.buildingNumber', ''));

            $pickupPoints[] = new PickupPoint([
                'carrier' => $this,
                'response' => $point,
                'id' => (string)Arr::get($point, 'id', ''),
                'name' => Arr::get($point, 'displayName') ?: Arr::get($point, 'description.content'),
                'type' => match (Arr::get($point, 'type')) {
                    'APM' => PickupPoint::TYPE_LOCKER,
                    'PUDO' => PickupPoint::TYPE_SHOP,
                    default => null,
                },
                'address' => [
                    'street1' => $street,
                    'city' => (string)Arr::get($point, 'address.city', ''),
                    'postalCode' => (string)Arr::get($point, 'address.postalCode', ''),
                    'countryCode' => (string)(Arr::get($point, 'address.country') ?: Arr::get($point, 'country', '')),
                ],
                'latitude' => Arr::get($point, 'coordinates.latitude'),
                'longitude' => Arr::get($point, 'coordinates.longitude'),
                'distance' => Arr::get($point, 'distance'),
                'openingHours' => $this->_getOpeningHours($point),
            ]);
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => $pickupPoints,
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getAccessToken(string $url, string $scope): string
    {
        $cacheKey = md5($url . '|' . $this->clientId . '|' . $scope);
        $cachedToken = self::$accessTokenCache[$cacheKey] ?? null;

        if ($cachedToken !== null && ($cachedToken['expiresAt'] ?? 0) > time()) {
            return $cachedToken['token'];
        }

        // Each operation asks for its own scope, so credentials without tracking or points still create labels
        $authResponse = Json::decode((string)($this->createHttpClient())
            ->request('POST', $url . 'oauth2/token', [
                'form_params' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'scope' => $scope,
                ],
            ])->getBody());

        $accessToken = $authResponse['access_token'] ?? '';

        if (!is_string($accessToken) || $accessToken === '') {
            $reason = $authResponse['error_description'] ?? $authResponse['error'] ?? null;

            throw new Exception('InPost didn’t return an access token' . (is_string($reason) && $reason !== '' ? ": {$reason}" : '.'));
        }

        // InPost's tokens last about 10 minutes, so the cache keeps a short margin rather than a minute
        $expiresIn = (int)($authResponse['expires_in'] ?? 600);

        self::$accessTokenCache[$cacheKey] = [
            'token' => $accessToken,
            'expiresAt' => time() + max(30, $expiresIn - 30),
        ];

        return $accessToken;
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        // The JSON forms return the label as base64, so a failed download is reported like any other error
        return [
            'labelFormat' => match ($format) {
                Label::FORMAT_ZPL => 'text/zpl+json;dpi=' . ((string)($labelOptions['resolution'] ?? '') === '300' ? '300' : '203'),
                Label::FORMAT_EPL2 => 'text/epl2+json;dpi=203',
                default => 'application/pdf+json;format=' . (strtoupper((string)($labelOptions['size'] ?? '')) === 'A4' ? 'A4' : 'A6'),
            },
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['labelFormat'];
    }


    // Private Methods
    // =========================================================================

    private function _createApiClient(string $scope): HttpClient
    {
        if ($this->isProduction()) {
            $url = 'https://api.inpost-group.com/';
        } else {
            $url = 'https://stage-api.inpost-group.com/';
        }

        return $this->createHttpClient([
            'base_uri' => $url,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->getAccessToken($url, $scope),
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    /**
     * Adds the `valueAddedServices` label option to the services a shipment already has, such as Express delivery for
     * `courier-express`, so neither replaces the other. An option service with the same `id` replaces the service's.
     */
    private function _mergeValueAddedServices(array $services, array $extra): array
    {
        foreach ($extra as $service) {
            $id = is_array($service) ? ($service['id'] ?? null) : null;
            $existing = $id === null ? false : array_search($id, array_column($services, 'id'), true);

            if ($existing === false) {
                $services[] = $service;
            } else {
                $services[$existing] = $service;
            }
        }

        return array_values($services);
    }

    /**
     * Response data for an access token InPost refused or couldn't issue, so the operation reports it rather than
     * throwing.
     */
    private function _getAccessFailureData(string $operation, Throwable $exception): array
    {
        $statusCode = null;
        $message = $exception->getMessage();

        if ($exception instanceof RequestException && $exception->getResponse()) {
            $statusCode = $exception->getResponse()->getStatusCode();
            $body = Json::decode((string)$exception->getResponse()->getBody());
            $reason = $body['error_description'] ?? $body['error'] ?? null;
            $message = 'InPost refused the access token request' . (is_string($reason) && $reason !== '' ? ": {$reason}" : " ({$statusCode}).");
        }

        Shippy::error('{name}: {message}', [
            'name' => static::getName(),
            'message' => $message,
        ]);

        $failure = $this->createFailure($operation, [
            // A refused or empty token response is an authentication failure, and no response at all a transport one
            'category' => $exception instanceof TransferException && $statusCode === null ? Failure::CATEGORY_TRANSPORT : Failure::CATEGORY_AUTHENTICATION,
            'message' => $message,
            'statusCode' => $statusCode,
            'exception' => $exception,
        ]);

        return [
            '__errors' => [$message],
            '__failures' => [$failure],
        ];
    }

    private function _getShipmentPayload(Shipment $shipment, Package $package, string $serviceCode, ?PickupPoint $pickupPoint): array
    {
        $from = $shipment->getFrom();
        $to = $shipment->getTo();
        $toCountry = strtoupper($to->getCountryCode());

        if ($this->isPickupPointService($serviceCode) && $pickupPoint) {
            $destination = [
                'countryCode' => $toCountry,
                'pointId' => $this->_getPointId($pickupPoint->getId(), $toCountry),
            ];
        } else {
            $destination = $this->_getAddress($to);
        }

        $payload = [
            'sender' => $this->_getContact($from),
            'recipient' => $this->_getContact($to),
            'origin' => $this->_getOrigin($from),
            'destination' => $destination,
            'parcels' => [
                [
                    'type' => 'STANDARD',
                    'dimensions' => [
                        'length' => (float)$package->getLength(1),
                        'width' => (float)$package->getWidth(1),
                        'height' => (float)$package->getHeight(1),
                        'unit' => 'CM',
                    ],
                    'weight' => [
                        'amount' => (float)$package->getWeight(3),
                        'unit' => 'KG',
                    ],
                ],
            ],
        ];

        // Express and Saturday delivery are value-added services on a courier shipment
        $valueAddedServices = match ($serviceCode) {
            'courier-express' => [['id' => 'priority', 'value' => 'EXPRESS']],
            'courier-saturday' => [['id' => 'saturdayDelivery', 'value' => true]],
            default => [],
        };

        if ($valueAddedServices) {
            $payload['valueAddedServices'] = $valueAddedServices;
        }

        return $payload;
    }

    private function _getOrigin(Address $from): array
    {
        if ($this->sendingMethod === self::SENDING_METHOD_ADDRESS) {
            return $this->_getAddress($from);
        }

        $origin = [
            'countryCode' => strtoupper($from->getCountryCode()),
            'shippingMethod' => $this->sendingMethod,
        ];

        if ($this->senderRegion) {
            $origin['subdivisionCode'] = strtoupper($this->senderRegion);
        }

        return $origin;
    }

    private function _getContact(Address $address): array
    {
        $firstName = trim($address->getFirstName());
        $lastName = trim($address->getLastName());

        // InPost requires both names. A business address with only a company name is split into two parts.
        if ($firstName === '' && $lastName === '' && ($companyName = trim($address->getCompanyName())) !== '') {
            $parts = preg_split('/\s+/', $companyName, 2);
            $firstName = $parts[0];
            $lastName = $parts[1] ?? $parts[0];
        }

        return array_filter([
            'companyName' => $address->getCompanyName(),
            'firstName' => $firstName,
            'lastName' => $lastName,
            'email' => $address->getEmail(),
            'phone' => $address->getPhone(),
        ], fn($value) => $value !== '');
    }

    private function _getAddress(Address $address): array
    {
        [$street, $houseNumber, $flatNumber] = $this->_splitStreet($address->getStreet1());

        // A second address line is usually a flat or unit
        if ($flatNumber === null && $address->getStreet2() !== '') {
            $flatNumber = $address->getStreet2();
        }

        return array_filter([
            'countryCode' => strtoupper($address->getCountryCode()),
            'street' => $street,
            'houseNumber' => $houseNumber,
            'flatNumber' => $flatNumber,
            'city' => $address->getCity(),
            'postalCode' => $address->getPostalCode(),
        ], fn($value) => $value !== null && $value !== '');
    }

    /**
     * InPost wants the house and flat numbers apart from the street name. They're taken from the end of the line,
     * as in "Pana Tadeusza 4/10", or the start, as in "10 Downing Street". Anything else is sent as the street.
     */
    private function _splitStreet(string $street): array
    {
        $street = trim($street);

        if (preg_match('/^(.*\D)\s+(\d+[A-Za-z]?)(?:\s*\/\s*([0-9A-Za-z]+))?$/u', $street, $matches)) {
            return [trim($matches[1], " ,"), $matches[2], $matches[3] ?? null];
        }

        if (preg_match('/^(\d+[A-Za-z]?)(?:\s*\/\s*([0-9A-Za-z]+))?,?\s+(\D.*)$/u', $street, $matches)) {
            return [trim($matches[3]), $matches[1], ($matches[2] ?? '') !== '' ? $matches[2] : null];
        }

        return [$street, null, null];
    }

    /**
     * The Location API's point IDs are `{country}_{name}`, such as `PL_KRA02APP`, and shipments take the name with
     * the country sent beside it, as in InPost's `KRA02APP` examples.
     */
    private function _getPointId(string $pointId, string $countryCode): string
    {
        $prefix = $countryCode . '_';

        return str_starts_with(strtoupper($pointId), $prefix) ? substr($pointId, strlen($prefix)) : $pointId;
    }

    private function _getCurrency(string $countryCode): string
    {
        return match (strtoupper($countryCode)) {
            'PL' => 'PLN',
            'GB' => 'GBP',
            default => 'EUR',
        };
    }

    /**
     * Decodes a JSON response and adds InPost's problem details as errors, which name each rejected field.
     */
    private function _parseResponse(Response $response): array
    {
        $content = trim($response->getContent());

        if ($content === '') {
            return [];
        }

        $data = $response->json();

        if (!$response->getErrorMessage()) {
            return $data;
        }

        $title = (string)(Arr::get($data, 'title') ?: Arr::get($data, 'type', ''));
        $detail = (string)Arr::get($data, 'detail', '');
        $errors = [];

        foreach ((array)Arr::get($data, 'errors', []) as $field => $messages) {
            $errors[] = trim("{$title}: {$field}: " . implode(', ', (array)$messages), ': ');
        }

        if (!$errors && ($title !== '' || $detail !== '')) {
            $errors[] = implode(': ', array_filter([$title, $detail]));
        }

        if ($errors) {
            $data['__errors'] = $errors;
        }

        return $data;
    }

    /**
     * The spec documents a list of responses, while its example and other clients read one object with `parcels`,
     * so both are accepted.
     */
    private function _getTrackedParcels(array $data): array
    {
        if (isset($data['parcels'])) {
            return (array)$data['parcels'];
        }

        $parcels = [];

        foreach ($data as $key => $item) {
            if (is_int($key) && is_array($item)) {
                $parcels = array_merge($parcels, (array)($item['parcels'] ?? []));
            }
        }

        return $parcels;
    }

    private function _sortEventsNewestFirst(array $events): array
    {
        // InPost's example lists the newest event first, but the order isn't documented, so events are sorted by time
        usort($events, function($a, $b) {
            $first = $this->_parseDate(Arr::get($a, 'eventTimestamp'));
            $second = $this->_parseDate(Arr::get($b, 'eventTimestamp'));

            return ($second?->getTimestamp() ?? 0) <=> ($first?->getTimestamp() ?? 0);
        });

        return $events;
    }

    private function _parseDate(mixed $value): ?DateTime
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new DateTime($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function _getEventLocation(array $location): string
    {
        // Points carry their full address, and other locations only a country
        $parts = array_filter([
            Arr::get($location, 'description'),
            Arr::get($location, 'city'),
            Arr::get($location, 'country'),
        ]);

        return implode(', ', $parts);
    }

    private function _getOpeningHours(array $point): array
    {
        $days = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];
        $openingHours = [];

        foreach ($days as $name => $day) {
            foreach ((array)Arr::get($point, "operatingHours.customer.{$name}", []) as $range) {
                $open = substr((string)Arr::get($range, 'start', ''), 0, 5);
                $close = substr((string)Arr::get($range, 'end', ''), 0, 5);

                if ($open !== '' && $close !== '') {
                    $openingHours[] = ['day' => $day, 'open' => $open, 'close' => $close];
                }
            }
        }

        // A 24/7 locker without listed hours is open all day, every day
        if (!$openingHours && Arr::get($point, 'location247') === true) {
            foreach ($days as $day) {
                $openingHours[] = ['day' => $day, 'open' => '00:00', 'close' => '24:00'];
            }
        }

        return $openingHours;
    }

    /**
     * Maps an InPost tracking event code to a Shippy status, or `null` for informational events that don't say
     * where the parcel is. Codes follow InPost's published tracking events.
     */
    private function _mapTrackingStatus(string $code): ?string
    {
        return match ($code) {
            'CRE.1001', 'FUL.1001', 'FUL.1002', 'FUL.1003', 'FMD.1001', 'FMD.1008', 'FMD.1009', 'FMD.1011', 'FMD.1012', 'FMD.1013', 'FMD.1016', 'FMD.9003' => Tracking::STATUS_PRE_TRANSIT,
            'FMD.1002', 'FMD.1015', 'HAN.1001', 'HAN.1002', 'EOL.1009', 'CC.001', 'CC.002', 'MMD.1001', 'MMD.1002', 'MMD.1003', 'MMD.1004', 'MMD.1006', 'MMD.1008', 'LMD.1002', 'LMD.3001', 'LMD.3005', 'LMD.3006', 'LMD.3012', 'LMD.3013', 'LMD.3014', 'LMD.3015', 'LMD.3016', 'LMD.3017', 'LMD.3018', 'LMD.3019', 'LMD.9020', 'LMD.9022', 'LMD.9023', 'LMD.9024' => Tracking::STATUS_IN_TRANSIT,
            'LMD.1001', 'LMD.1009' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'LMD.1003', 'LMD.1004', 'LMD.1005', 'LMD.1010', 'LMD.3004', 'LMD.3007', 'LMD.9001', 'LMD.9012', 'LMD.9013', 'LMD.9032', 'LMD.9033', 'LMD.9035' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            'EOL.1001', 'EOL.1002', 'EOL.1003', 'EOL.1004', 'EOL.1005', 'EOL.1006', 'EOL.1007', 'EOL.1008' => Tracking::STATUS_DELIVERED,
            'LMD.9014', 'LMD.9019', 'RTS.1001', 'RTS.1002' => Tracking::STATUS_RETURN_TO_SENDER,
            'LMD.3009', 'LMD.9002', 'LMD.9003', 'LMD.9004', 'LMD.9005', 'LMD.9006', 'LMD.9007', 'LMD.9008', 'LMD.9009', 'LMD.9010', 'LMD.9015', 'LMD.9016', 'LMD.9017', 'LMD.9018', 'LMD.9027', 'LMD.9028', 'LMD.9030', 'FMD.1014' => Tracking::STATUS_FAILURE,
            'EOL.9004' => Tracking::STATUS_CANCELLED,
            'EOL.9001', 'EOL.9002', 'EOL.9003', 'FMD.9001', 'FMD.9002', 'CC.003' => Tracking::STATUS_ERROR,
            default => str_starts_with($code, 'INF.') || $code === '' ? null : Tracking::STATUS_UNKNOWN,
        };
    }
}
