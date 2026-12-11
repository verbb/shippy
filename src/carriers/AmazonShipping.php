<?php
namespace verbb\shippy\carriers;

use verbb\shippy\exceptions\InvalidRequestException;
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

use Illuminate\Support\Arr;

/**
 * Amazon Shipping through the Selling Partner API's Shipping API v2, for shippers who don't sell on Amazon.
 *
 * Amazon rates and labels one package at a time, so a shipment with several packages is rated and booked as one
 * Amazon shipment for each package.
 */
class AmazonShipping extends AbstractCarrier
{
    // Constants
    // =========================================================================

    public const BUSINESS_US = 'AmazonShipping_US';
    public const BUSINESS_UK = 'AmazonShipping_UK';
    public const BUSINESS_FR = 'AmazonShipping_FR';
    public const BUSINESS_IT = 'AmazonShipping_IT';
    public const BUSINESS_ES = 'AmazonShipping_ES';

    // Login with Amazon issues the access tokens for every Selling Partner API region and its sandboxes
    public const TOKEN_URL = 'https://api.amazon.com/auth/o2/token';

    // Amazon's limits for address fields
    public const NAME_LENGTH = 50;
    public const ADDRESS_LINE_LENGTH = 60;
    public const EMAIL_LENGTH = 64;
    public const PHONE_LENGTH = 20;

    // Amazon's access point types, of which counters (`HELIX`) are the ones Amazon delivers shipments to
    public const ACCESS_POINT_TYPES = ['HELIX', 'CAMPUS_LOCKER', 'OMNI_LOCKER', 'ODIN_LOCKER', 'DOBBY_LOCKER', 'CORE_LOCKER', '3P', 'CAMPUS_ROOM'];


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Amazon Shipping';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return ($shipment->getFrom()->getCountryCode() === 'US') ? 'lb' : 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return ($shipment->getFrom()->getCountryCode() === 'US') ? 'in' : 'cm';
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF, Label::FORMAT_PNG, Label::FORMAT_ZPL];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return 'https://track.amazon.com/tracking/' . rawurlencode($trackingNumber);
    }

    /**
     * Amazon's services for shippers who don't sell on Amazon, keyed by shipping business. Rates use the names Amazon
     * returns, and the sandbox can return other service IDs.
     */
    public static function getServiceCodes(): array
    {
        return [
            self::BUSINESS_US => [
                'std-us-swa-mfn' => 'Amazon Shipping Ground',
            ],
            self::BUSINESS_UK => [
                'SWA-UK-PREM' => 'Amazon Shipping One Day',
                'SWA-UK-2D' => 'Amazon Shipping Two Day',
            ],
            self::BUSINESS_FR => [
                'SWA-FR-PRIME-PREM' => 'Amazon Shipping One Day',
            ],
            self::BUSINESS_IT => [
                'SWA-IT-PRIME-PREM' => 'Spedizione nazionale express',
            ],
            self::BUSINESS_ES => [
                'SWA-ES-PRIME-PREM' => 'Amazon Shipping express',
            ],
        ];
    }

    /**
     * The shipping businesses Shippy supports, which also choose the Selling Partner API region.
     */
    public static function getShippingBusinesses(): array
    {
        return [
            self::BUSINESS_US => 'United States',
            self::BUSINESS_UK => 'United Kingdom',
            self::BUSINESS_FR => 'France',
            self::BUSINESS_IT => 'Italy',
            self::BUSINESS_ES => 'Spain',
        ];
    }


    // Properties
    // =========================================================================

    protected ?string $clientId = null;
    protected ?string $clientSecret = null;
    protected ?string $refreshToken = null;
    protected ?string $shippingBusinessId = null;
    protected ?string $carrierId = null;

    private static array $accessTokenCache = [];


    // Public Methods
    // =========================================================================

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function setClientId(?string $clientId): AmazonShipping
    {
        $this->clientId = $clientId;

        return $this;
    }

    public function getClientSecret(): ?string
    {
        return $this->clientSecret;
    }

    public function setClientSecret(?string $clientSecret): AmazonShipping
    {
        $this->clientSecret = $clientSecret;

        return $this;
    }

    public function getRefreshToken(): ?string
    {
        return $this->refreshToken;
    }

    public function setRefreshToken(?string $refreshToken): AmazonShipping
    {
        $this->refreshToken = $refreshToken;

        return $this;
    }

    public function getShippingBusinessId(): ?string
    {
        return $this->shippingBusinessId;
    }

    public function setShippingBusinessId(?string $shippingBusinessId): AmazonShipping
    {
        $this->shippingBusinessId = $shippingBusinessId;

        return $this;
    }

    /**
     * The carrier ID tracking sends, which defaults to Amazon's own carrier for the shipping business.
     */
    public function getCarrierId(): ?string
    {
        return $this->carrierId ?? match ($this->shippingBusinessId) {
            self::BUSINESS_US => 'AMZN_US',
            self::BUSINESS_UK => 'AMZN_UK',
            self::BUSINESS_FR => 'AMZN_FR',
            self::BUSINESS_IT => 'AMZN_IT',
            self::BUSINESS_ES => 'AMZN_ES',
            default => null,
        };
    }

    public function setCarrierId(?string $carrierId): AmazonShipping
    {
        $this->carrierId = $carrierId;

        return $this;
    }

    /**
     * The Selling Partner API host for the shipping business: North America for the US, Far East for Japan, and Europe
     * for the rest, including the UK. Each has its own sandbox host.
     */
    public function getApiUrl(): string
    {
        $region = match ($this->shippingBusinessId) {
            self::BUSINESS_US => 'na',
            'AmazonShipping_JP' => 'fe',
            default => 'eu',
        };

        if ($this->isProduction()) {
            return "https://sellingpartnerapi-{$region}.amazon.com/";
        }

        return "https://sandbox.sellingpartnerapi-{$region}.amazon.com/";
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('clientId', 'clientSecret', 'refreshToken', 'shippingBusinessId');

        $packageRates = [];
        $responses = [];

        // Amazon rates one package in each request
        foreach (array_values($shipment->getPackages()) as $index => $package) {
            $data = $this->fetchRates($this->getRateRequest($shipment, $package, $index), function(Response $response) {
                return $this->parseResponse($response, Failure::OPERATION_RATES);
            });

            $responses[] = $data;
            $packageRates[] = $this->getPackageRates($data);

            // Without rates for one package, the shipment can't be rated, so the rest aren't requested
            if (!$packageRates[$index]) {
                break;
            }
        }

        $data = $this->combineResponses($responses);
        $rates = [];

        // A service is offered for the shipment only when Amazon offers it for every package
        $serviceIds = $packageRates ? array_keys($packageRates[0]) : [];

        foreach ($packageRates as $offers) {
            $serviceIds = array_values(array_intersect($serviceIds, array_keys($offers)));
        }

        if (count($packageRates) !== count($shipment->getPackages())) {
            $serviceIds = [];
        }

        foreach ($serviceIds as $serviceId) {
            $offers = array_column($packageRates, $serviceId);
            $first = $offers[0];
            $total = 0.0;
            $deliveryDate = null;

            foreach ($offers as $offer) {
                $total += (float)Arr::get($offer, 'totalCharge.value', 0);

                // The shipment arrives with its last package
                $end = Arr::get($offer, 'promise.deliveryWindow.end');

                if ($end && ($deliveryDate === null || strtotime($end) > strtotime($deliveryDate))) {
                    $deliveryDate = $end;
                }
            }

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => [
                    'carrierId' => Arr::get($first, 'carrierId'),
                    'packages' => $offers,
                ],
                'serviceName' => (string)(Arr::get($first, 'serviceName') ?: $this->getServiceName((string)$serviceId)),
                'serviceCode' => (string)$serviceId,
                'rate' => number_format($total, 2, '.', ''),
                'currency' => Arr::get($first, 'totalCharge.unit'),
                'deliveryDate' => $deliveryDate,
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
        $this->validate('clientId', 'clientSecret', 'refreshToken', 'shippingBusinessId');

        $carrierId = Arr::get($options, 'carrierId') ?? $this->getCarrierId();

        if (!$carrierId) {
            return new TrackingResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_TRACKING, static::getName() . ' needs a carrierId to track shipments for the ' . $this->shippingBusinessId . ' shipping business.'),
            ]);
        }

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', (string)$trackingNumber);

            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'shipping/v2/tracking',
                'payload' => [
                    'query' => [
                        'trackingId' => $trackingNumber,
                        'carrierId' => $carrierId,
                    ],
                ],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->parseResponse($response, Failure::OPERATION_TRACKING);
            });

            $responses[$trackingNumber] = $data;
            $result = $this->getPayload($data);

            if (!Arr::get($result, 'trackingId') && !Arr::get($result, 'summary')) {
                $errors = $data['__errors'] ?? [];

                // Amazon's own message describes the problem better than the HTTP status
                $carrierErrors = array_values(array_map('strval', array_filter($data['__failures'] ?? [], fn($failure) => $failure instanceof Failure && $failure->getCategory() === Failure::CATEGORY_CARRIER)));

                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => $data,
                    'trackingNumber' => $trackingNumber,
                    'status' => $this->hasErrorCode($data, 'NotFound') ? Tracking::STATUS_NOT_FOUND : Tracking::STATUS_ERROR,
                    'statusDetail' => ($carrierErrors ?: $errors)[0] ?? null,
                    'errors' => $errors,
                    'details' => [],
                ]);

                continue;
            }

            $tracking[] = $this->getTracking($trackingNumber, $result);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Amazon's rate offers expire ten minutes after they're made, so each package is rated again for the chosen
     * service before it's bought. The label can cost a little more or less than the original rate if Amazon's price
     * changed in between.
     *
     * @throws InvalidRequestException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('clientId', 'clientSecret', 'refreshToken', 'shippingBusinessId');

        // The chosen counter is read before the options are resolved, which removes it
        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);

        $labels = [];
        $responses = [];

        foreach (array_values($shipment->getPackages()) as $index => $package) {
            // Rated as part of booking the label, so a failure here is a label failure
            $data = $this->fetchLabels($this->getRateRequest($shipment, $package, $index, $pickupPoint), function(Response $response) {
                return $this->parseResponse($response, Failure::OPERATION_LABELS);
            });

            $offer = $this->getPackageRates($data)[(string)$rate->getServiceCode()] ?? null;

            if (!$offer) {
                if (empty($data['__errors'])) {
                    $data = $this->mergeResponseErrors($data, $this->createLabelError($this->getUnavailableServiceMessage($data, $rate, $index)));
                }

                $responses[] = $data;

                // Packages already booked keep their labels, and nothing more is booked
                break;
            }

            $documentSpecification = $this->getDocumentSpecification($offer, $options);

            if (is_string($documentSpecification)) {
                $responses[] = $this->mergeResponseErrors($data, $this->createLabelError($documentSpecification, Failure::CATEGORY_CONFIGURATION));

                break;
            }

            $payload = array_filter([
                'requestToken' => Arr::get($offer, 'requestToken'),
                'rateId' => Arr::get($offer, 'rateId'),
                'requestedDocumentSpecification' => $documentSpecification,
                'requestedValueAddedServices' => Arr::get($options, 'requestedValueAddedServices'),
                'additionalInputs' => Arr::get($options, 'additionalInputs'),
            ], fn($value) => $value !== null);

            $request = new Request([
                'endpoint' => 'shipping/v2/shipments',
                'payload' => [
                    'json' => $payload,
                ],
            ]);

            $data = $this->fetchLabels($request, function(Response $response) {
                return $this->parseResponse($response, Failure::OPERATION_LABELS);
            });

            $packageLabels = $this->getLabelsFromResponse($data, $rate);
            $responses[] = $data;

            if (!$packageLabels) {
                break;
            }

            $labels = array_merge($labels, $packageLabels);
        }

        return new LabelResponse([
            'response' => $this->combineResponses($responses),
            'labels' => $labels,
        ]);
    }

    /**
     * Looks up Amazon's counters near a postcode. Amazon delivers to counters in the UK, Italy and Spain. The
     * `accessPointTypes` option looks up other access point types, which Amazon doesn't deliver shipments to.
     *
     * @throws InvalidRequestException
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        $this->validate('clientId', 'clientSecret', 'refreshToken', 'shippingBusinessId');

        $types = (array)(Arr::get($options, 'accessPointTypes') ?? ['HELIX']);

        $request = new Request([
            'method' => 'GET',
            'endpoint' => 'shipping/v2/accessPoints',
            'payload' => [
                'query' => [
                    // Lists are sent comma-separated, the Selling Partner API's default for array parameters
                    'accessPointTypes' => implode(',', $types),
                    'countryCode' => $address->getCountryCode(),
                    // Amazon looks up postcodes without spaces, which `Address` already removes
                    'postalCode' => $address->getPostalCode(),
                ],
            ],
        ]);

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            return $this->parseResponse($response, Failure::OPERATION_PICKUP_POINTS);
        });

        $result = $this->getPayload($data);
        $accessPoints = [];

        // Points are grouped by type. Amazon's own example leaves out the `accessPointsMap` around them
        $accessPointsMap = Arr::get($result, 'accessPointsMap') ?? array_intersect_key($result, array_flip(self::ACCESS_POINT_TYPES));

        foreach ((array)$accessPointsMap as $list) {
            if (!is_array($list)) {
                continue;
            }

            // Each type holds a list, though Amazon's own example gives a single point
            foreach (isset($list['accessPointId']) ? [$list] : $list as $accessPoint) {
                if (is_array($accessPoint) && Arr::get($accessPoint, 'accessPointId')) {
                    $accessPoints[] = $accessPoint;
                }
            }
        }

        // Amazon's recommended order is by score, highest first
        usort($accessPoints, fn($a, $b) => (float)Arr::get($b, 'score', 0) <=> (float)Arr::get($a, 'score', 0));

        if ($limit = (int)Arr::get($options, 'limit', 0)) {
            $accessPoints = array_slice($accessPoints, 0, $limit);
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => array_map(fn(array $accessPoint) => $this->getPickupPoint($accessPoint), $accessPoints),
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        return $this->createHttpClient([
            'base_uri' => $this->getApiUrl(),
            'headers' => [
                'x-amz-access-token' => $this->getAccessToken(),
                'x-amzn-shipping-business-id' => (string)$this->shippingBusinessId,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ]);
    }


    // Protected Methods
    // =========================================================================

    /**
     * Exchanges the refresh token for an access token, which lasts an hour and is cached until shortly before then.
     */
    protected function getAccessToken(): string
    {
        $cacheKey = md5(self::TOKEN_URL . '|' . $this->clientId . '|' . $this->refreshToken);
        $cachedToken = self::$accessTokenCache[$cacheKey] ?? null;

        if ($cachedToken !== null && ($cachedToken['expiresAt'] ?? 0) > time()) {
            return $cachedToken['token'];
        }

        $authResponse = Json::decode((string)($this->createHttpClient())
            ->request('POST', self::TOKEN_URL, [
                'headers' => [
                    'Content-Type' => 'application/x-www-form-urlencoded;charset=UTF-8',
                ],
                'form_params' => [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $this->refreshToken,
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                ],
            ])->getBody());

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

    protected function getRateRequest(Shipment $shipment, Package $package, int $index, ?PickupPoint $pickupPoint = null): Request
    {
        $payload = [
            'shipTo' => $this->getAddress($shipment->getTo()),
            'shipFrom' => $this->getAddress($shipment->getFrom()),
            'packages' => [
                $this->getPackage($shipment, $package, $index),
            ],
            'channelDetails' => [
                'channelType' => 'EXTERNAL',
            ],
        ];

        // Delivers to the customer's chosen counter, where they collect it
        if ($pickupPoint) {
            $payload['destinationAccessPointDetails'] = [
                'accessPointId' => $pickupPoint->getId(),
            ];
        }

        return new Request([
            'endpoint' => 'shipping/v2/shipments/rates',
            'payload' => [
                'json' => $payload,
            ],
        ]);
    }

    protected function getAddress(Address $address): array
    {
        $values = [
            'name' => trim($address->getFullName()) ?: $address->getCompanyName(),
            'addressLine1' => $address->getStreet1(),
            'addressLine2' => $address->getStreet2(),
            'addressLine3' => $address->getStreet3(),
            'companyName' => $address->getCompanyName(),
            'city' => $address->getCity(),
            'postalCode' => $address->getPostalCode(),
            'countryCode' => $address->getCountryCode(),
            'email' => $address->getEmail(),
            'phoneNumber' => $address->getPhone(),
        ];

        $limits = [
            'name' => self::NAME_LENGTH,
            'addressLine1' => self::ADDRESS_LINE_LENGTH,
            'addressLine2' => self::ADDRESS_LINE_LENGTH,
            'addressLine3' => self::ADDRESS_LINE_LENGTH,
            'email' => self::EMAIL_LENGTH,
            'phoneNumber' => self::PHONE_LENGTH,
        ];

        foreach ($limits as $key => $limit) {
            $values[$key] = mb_substr(trim((string)$values[$key]), 0, $limit);
        }

        // Amazon rejects empty optional fields, so they're left out
        $values = array_filter($values, fn($value) => trim((string)$value) !== '');

        // Amazon requires a state or region, and its own examples send an empty one for addresses without
        $values['stateOrRegion'] = $address->getStateProvince();

        return $values;
    }

    protected function getPackage(Shipment $shipment, Package $package, int $index): array
    {
        $weight = [
            'unit' => self::getWeightUnit($shipment) === 'lb' ? 'POUND' : 'KILOGRAM',
            'value' => (float)$package->getWeight(),
        ];

        // Amazon requires a value for each item, so a package without a price is sent as worth nothing
        $value = [
            'unit' => $this->getCurrency($shipment),
            'value' => (float)$package->getPrice(),
        ];

        $description = trim($package->getDescription()) ?: trim($package->getContent());

        return [
            'dimensions' => [
                'length' => (float)$package->getLength(),
                'width' => (float)$package->getWidth(),
                'height' => (float)$package->getHeight(),
                'unit' => self::getDimensionUnit($shipment) === 'in' ? 'INCH' : 'CENTIMETER',
            ],
            'weight' => $weight,
            'insuredValue' => $value,
            'packageClientReferenceId' => trim($package->getReference()) ?: 'package-' . ($index + 1),
            // Each package is sent as one item, as Shippy doesn't know the items inside it
            'items' => [
                array_filter([
                    'quantity' => 1,
                    'description' => $description !== '' ? $description : null,
                    'itemValue' => $value,
                    'weight' => $weight,
                ], fn($item) => $item !== null),
            ],
        ];
    }

    /**
     * The currency for package values, which is the shipment's, or the shipping business's own when it has none.
     */
    protected function getCurrency(Shipment $shipment): string
    {
        if ($currency = $shipment->getCurrency()) {
            return $currency;
        }

        return match ($this->shippingBusinessId) {
            self::BUSINESS_US => 'USD',
            self::BUSINESS_UK => 'GBP',
            default => 'EUR',
        };
    }

    /**
     * Builds the label document request from what Amazon offers for the rate. The format, page layout and resolution
     * must be ones the rate supports, and any document Amazon marks as mandatory, such as a customs form, is requested
     * with the label. The `requestedDocumentSpecification` label option overrides any of it.
     *
     * @return array|string The document specification, or an error message
     */
    protected function getDocumentSpecification(array $offer, array $options): array|string
    {
        $requested = (array)Arr::get($options, 'requestedDocumentSpecification', []);
        $format = isset($requested['format']) ? strtoupper((string)$requested['format']) : null;
        $supported = array_values(array_filter((array)Arr::get($offer, 'supportedDocumentSpecifications', []), 'is_array'));

        // PDF is the default, as for other carriers, when Amazon offers it for the rate
        $specification = Arr::first($supported, fn($item) => strtoupper((string)Arr::get($item, 'format')) === ($format ?? 'PDF'));

        if (!$specification && $format === null) {
            $specification = $supported[0] ?? null;
        }

        if (!$specification && $supported) {
            $formats = implode(', ', array_unique(array_map(fn($item) => (string)Arr::get($item, 'format'), $supported)));

            return static::getName() . " doesn’t offer {$format} labels for this service. Formats offered: {$formats}.";
        }

        $printOption = Arr::get($specification ?? [], 'printOptions.0', []) ?? [];
        $documentTypes = ['LABEL'];

        foreach (Arr::get($printOption, 'supportedDocumentDetails', []) ?? [] as $detail) {
            if (Arr::get($detail, 'isMandatory') && ($name = Arr::get($detail, 'name'))) {
                $documentTypes[] = $name;
            }
        }

        $documentSpecification = [
            'format' => strtoupper((string)Arr::get($specification ?? [], 'format', $format ?? 'PDF')),
            'size' => Arr::get($specification ?? [], 'size') ?: ['width' => 4, 'length' => 6, 'unit' => 'INCH'],
            'pageLayout' => Arr::first(Arr::get($printOption, 'supportedPageLayouts', []) ?? []) ?? 'DEFAULT',
            'needFileJoining' => false,
            'requestedDocumentTypes' => array_values(array_unique($documentTypes)),
        ];

        // A requested resolution is used when the rate offers it, otherwise the first one it does
        $dpis = array_map('intval', Arr::get($printOption, 'supportedDPIs', []) ?? []);

        if ($dpis) {
            $dpi = (int)Arr::get($requested, 'dpi', 0);
            $documentSpecification['dpi'] = in_array($dpi, $dpis, true) ? $dpi : $dpis[0];
        }

        unset($requested['format'], $requested['dpi']);

        return array_replace($documentSpecification, $requested);
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        $options = [
            'requestedDocumentSpecification' => [
                'format' => strtoupper($format),
            ],
        ];

        if (is_numeric($resolution = Arr::get($labelOptions, 'resolution'))) {
            $options['requestedDocumentSpecification']['dpi'] = (int)$resolution;
        }

        return $options;
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['requestedDocumentSpecification.format'];
    }

    /**
     * Returns a label for each package in a purchased shipment. A shipment Amazon bought without a label is reported
     * as an error on the response data.
     */
    protected function getLabelsFromResponse(array &$data, Rate $rate): array
    {
        $result = $this->getPayload($data);
        $shipmentId = (string)Arr::get($result, 'shipmentId', '');
        $labels = [];

        foreach (Arr::get($result, 'packageDocumentDetails', []) ?? [] as $detail) {
            foreach (Arr::get($detail, 'packageDocuments', []) ?? [] as $document) {
                if (Arr::get($document, 'type') !== 'LABEL') {
                    continue;
                }

                $labels[] = new Label([
                    'carrier' => $this,
                    'response' => $result,
                    'rate' => $rate,
                    'trackingNumber' => (string)Arr::get($detail, 'trackingId', ''),
                    'labelId' => $shipmentId,
                    'labelData' => (string)Arr::get($document, 'contents', ''),
                    'labelMime' => $this->getLabelMime((string)Arr::get($document, 'format', 'PDF')),
                ]);
            }
        }

        if (!$labels && $shipmentId !== '') {
            $data = $this->mergeResponseErrors($data, $this->createLabelError(static::getName() . " bought shipment {$shipmentId} without a label."));
        }

        return $labels;
    }

    protected function getTracking(string $trackingNumber, array $result): Tracking
    {
        $events = Arr::get($result, 'eventHistory', []) ?? [];

        // Show the newest event first
        usort($events, fn($a, $b) => strtotime((string)Arr::get($b, 'eventTime')) <=> strtotime((string)Arr::get($a, 'eventTime')));

        $summaryStatus = (string)Arr::get($result, 'summary.status', '');
        $status = $this->mapTrackingStatus($summaryStatus);

        // The summary follows a return once it starts, so a delivered return is a return to the sender
        if (Arr::get($events, '0.shipmentType') === 'RETURNS' && $status !== Tracking::STATUS_UNKNOWN) {
            $status = Tracking::STATUS_RETURN_TO_SENDER;
        }

        return new Tracking([
            'carrier' => $this,
            'response' => $result,
            'trackingNumber' => (string)(Arr::get($result, 'trackingId') ?: $trackingNumber),
            'status' => $status,
            'statusDetail' => $this->humanize($summaryStatus),
            'estimatedDelivery' => Arr::get($result, 'promisedDeliveryDate'),
            'signedBy' => is_string($signedBy = Arr::get($result, 'summary.proofOfDelivery.receivedBy')) ? $signedBy : null,
            'details' => array_map(function($event) {
                $location = array_filter([
                    Arr::get($event, 'location.city'),
                    Arr::get($event, 'location.stateOrRegion'),
                    Arr::get($event, 'location.postalCode'),
                    Arr::get($event, 'location.countryCode'),
                ]);

                $eventCode = (string)Arr::get($event, 'eventCode', '');

                return new TrackingDetail([
                    'location' => implode(' ', $location),
                    'description' => $this->humanize($eventCode),
                    'date' => Arr::get($event, 'eventTime'),
                    'status' => $this->mapTrackingStatus($eventCode),
                    'statusDetail' => $eventCode,
                ]);
            }, $events),
        ]);
    }

    protected function mapTrackingStatus(string $status): string
    {
        // Amazon's summary statuses and event codes, from its Shipping API v2 model
        return match ($status) {
            'PreTransit', 'ReadyForReceive' => Tracking::STATUS_PRE_TRANSIT,
            'InTransit', 'PickupDone', 'Departed', 'ArrivedAtCarrierFacility', 'DeliveryAttempted', 'RecipientRequestedAlternateDeliveryTiming' => Tracking::STATUS_IN_TRANSIT,
            'OutForDelivery' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'AwaitingCustomerPickup', 'AvailableForPickup' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            'Delivered' => Tracking::STATUS_DELIVERED,
            'ReturnInitiated' => Tracking::STATUS_RETURN_TO_SENDER,
            'Lost', 'Rejected', 'Undeliverable' => Tracking::STATUS_FAILURE,
            'PickupCancelled' => Tracking::STATUS_CANCELLED,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    protected function getPickupPoint(array $accessPoint): PickupPoint
    {
        // Amazon's address for a point, with its location inside it
        $address = Arr::get($accessPoint, 'address', []) ?? [];
        $address = Arr::get($address, 'addressObject', $address) ?? [];
        $geocode = Arr::get($accessPoint, 'address.geocode') ?? Arr::get($accessPoint, 'geocode') ?? [];

        $type = (string)Arr::get($accessPoint, 'type', '');

        return new PickupPoint([
            'carrier' => $this,
            'response' => $accessPoint,
            'id' => (string)Arr::get($accessPoint, 'accessPointId'),
            'name' => Arr::get($accessPoint, 'name'),
            'type' => match (true) {
                $type === 'HELIX', $type === '3P' => PickupPoint::TYPE_SHOP,
                str_ends_with($type, '_LOCKER') => PickupPoint::TYPE_LOCKER,
                default => null,
            },
            'address' => new Address([
                'companyName' => (string)(Arr::get($address, 'name') ?: Arr::get($accessPoint, 'name', '')),
                'street1' => (string)Arr::get($address, 'addressLine1', ''),
                'street2' => (string)Arr::get($address, 'addressLine2', ''),
                'street3' => (string)Arr::get($address, 'addressLine3', ''),
                'city' => (string)Arr::get($address, 'city', ''),
                'postalCode' => (string)(Arr::get($address, 'postalCode') ?? Arr::get($address, 'zipOrPostalCode', '')),
                'countryCode' => (string)Arr::get($address, 'countryCode', ''),
                'stateProvince' => (string)Arr::get($address, 'stateOrRegion', ''),
                'phone' => (string)Arr::get($address, 'phoneNumber', ''),
            ]),
            'latitude' => Arr::get($geocode, 'latitude'),
            'longitude' => Arr::get($geocode, 'longitude'),
            // Amazon gives the distance in metres from the postcode
            'distance' => Arr::get($accessPoint, 'accessibilityAttributes.distance'),
            'openingHours' => $this->getOpeningHours(Arr::get($accessPoint, 'standardOperatingHours', []) ?? []),
        ]);
    }

    /**
     * Converts Amazon's opening hours, keyed by day name, to Shippy's periods. A day with two mid-day closure times is
     * read as closed between them. A day that opens and closes at the same time is closed.
     */
    protected function getOpeningHours(array $standardOperatingHours): array
    {
        $days = ['MONDAY' => 1, 'TUESDAY' => 2, 'WEDNESDAY' => 3, 'THURSDAY' => 4, 'FRIDAY' => 5, 'SATURDAY' => 6, 'SUNDAY' => 7];
        $openingHours = [];

        foreach ($standardOperatingHours as $dayName => $hours) {
            $day = $days[strtoupper((string)$dayName)] ?? null;

            if (!$day || !is_array($hours)) {
                continue;
            }

            $open = $this->formatTimeOfDay(Arr::get($hours, 'openingTime'));
            $close = $this->formatTimeOfDay(Arr::get($hours, 'closingTime'));

            if ($open === null || $close === null || $open === $close) {
                continue;
            }

            $closures = array_values(array_filter(array_map(fn($time) => $this->formatTimeOfDay($time), Arr::get($hours, 'midDayClosures', []) ?? [])));

            if (count($closures) === 2) {
                $openingHours[] = ['day' => $day, 'open' => $open, 'close' => $closures[0]];
                $openingHours[] = ['day' => $day, 'open' => $closures[1], 'close' => $close];
            } else {
                $openingHours[] = ['day' => $day, 'open' => $open, 'close' => $close];
            }
        }

        usort($openingHours, fn($a, $b) => [$a['day'], $a['open']] <=> [$b['day'], $b['open']]);

        return $openingHours;
    }

    protected function formatTimeOfDay(mixed $time): ?string
    {
        if (!is_array($time) || !isset($time['hourOfDay'])) {
            return null;
        }

        return sprintf('%02d:%02d', (int)$time['hourOfDay'], (int)($time['minuteOfHour'] ?? 0));
    }

    /**
     * Decodes a response and adds the errors Amazon reports, from the Selling Partner API's `errors` list or a Login
     * with Amazon token error, which come with an HTTP error status.
     */
    protected function parseResponse(Response $response, string $operation): array
    {
        $json = $response->json();

        foreach (Arr::get($json, 'errors', []) ?? [] as $error) {
            if (!is_array($error)) {
                continue;
            }

            $code = (string)Arr::get($error, 'code', '');
            $message = implode(': ', array_filter([$code, Arr::get($error, 'message'), Arr::get($error, 'details')]));

            if ($message === '') {
                continue;
            }

            $json['__errors'][] = $message;
            $json['__failures'][] = $this->createFailure($operation, [
                'category' => Failure::CATEGORY_CARRIER,
                'message' => $message,
                'code' => $code ?: null,
            ]);
        }

        if (is_string($error = Arr::get($json, 'error')) && $error !== '') {
            $message = implode(': ', array_filter([$error, Arr::get($json, 'error_description')]));

            $json['__errors'][] = $message;
            $json['__failures'][] = $this->createFailure($operation, [
                'category' => Failure::CATEGORY_AUTHENTICATION,
                'message' => $message,
                'code' => $error,
            ]);
        }

        return $json;
    }

    /**
     * The result of a response, which the Selling Partner API wraps in `payload`.
     */
    protected function getPayload(array $data): array
    {
        $payload = Arr::get($data, 'payload');

        return is_array($payload) ? $payload : $data;
    }

    /**
     * A package's rate offers keyed by service ID, each with the request token it was offered under.
     */
    protected function getPackageRates(array $data): array
    {
        $result = $this->getPayload($data);
        $requestToken = Arr::get($result, 'requestToken');
        $offers = [];

        foreach (Arr::get($result, 'rates', []) ?? [] as $offer) {
            $serviceId = (string)Arr::get($offer, 'serviceId', '');

            if ($serviceId !== '' && !isset($offers[$serviceId])) {
                $offers[$serviceId] = array_merge($offer, ['requestToken' => $requestToken]);
            }
        }

        return $offers;
    }

    protected function getUnavailableServiceMessage(array $data, Rate $rate, int $index): string
    {
        $serviceCode = (string)$rate->getServiceCode();
        $service = $rate->getServiceName() ?: $serviceCode;
        $message = static::getName() . " no longer offers {$service} for package " . ($index + 1) . '.';

        // Amazon says why a service it knows of can't take the package, such as its size or weight
        foreach (Arr::get($this->getPayload($data), 'ineligibleRates', []) ?? [] as $ineligibleRate) {
            if ((string)Arr::get($ineligibleRate, 'serviceId') !== $serviceCode) {
                continue;
            }

            $reasons = array_filter(array_map(fn($reason) => Arr::get($reason, 'message') ?: Arr::get($reason, 'code'), Arr::get($ineligibleRate, 'ineligibilityReasons', []) ?? []));

            if ($reasons) {
                $message .= ' ' . implode(' ', $reasons);
            }
        }

        return $message;
    }

    /**
     * Response data for a problem found while booking a label, ready for `mergeResponseErrors()`.
     */
    protected function createLabelError(string $message, string $category = Failure::CATEGORY_CARRIER): array
    {
        return [
            '__errors' => [$message],
            '__failures' => [
                $this->createFailure(Failure::OPERATION_LABELS, [
                    'category' => $category,
                    'message' => $message,
                ]),
            ],
        ];
    }

    protected function getServiceName(string $serviceId): string
    {
        foreach (static::getServiceCodes() as $services) {
            if (isset($services[$serviceId])) {
                return $services[$serviceId];
            }
        }

        return $serviceId;
    }

    protected function hasErrorCode(array $data, string $code): bool
    {
        foreach ($data['__failures'] ?? [] as $failure) {
            if ($failure instanceof Failure && $failure->getCode() === $code) {
                return true;
            }
        }

        return false;
    }

    /**
     * Combines the response data from requests made one package at a time. The result is the last request's data,
     * with every request's errors and failures.
     */
    protected function combineResponses(array $responses): array
    {
        $data = Arr::except($responses ? end($responses) : [], ['__errors', '__failures']);

        foreach ($responses as $response) {
            $data = $this->mergeResponseErrors($data, $response);
        }

        return $data;
    }

    /**
     * Turns Amazon's codes, such as `ArrivedAtCarrierFacility`, into words.
     */
    protected function humanize(string $code): string
    {
        return trim((string)preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $code));
    }
}
