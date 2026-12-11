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
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Request;
use verbb\shippy\models\Response;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\models\TrackingDetail;
use verbb\shippy\models\TrackingResponse;

use DateTime;
use Throwable;

use Illuminate\Support\Arr;

/**
 * Deutsche Post International packets and business mail for business customers, through the Deutsche Post
 * International (Post & Parcel Germany) API on DHL's developer portal. Deutsche Post prices are set by each customer's
 * contract, so rates come from a price table.
 */
class DeutschePostInternational extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * The heaviest item Deutsche Post International takes, in grams.
     */
    public const MAX_WEIGHT = 2000;


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Deutsche Post International';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'g';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'cm';
    }

    public static function getServiceCodes(): array
    {
        return [
            'GPT' => 'Packet Tracked',
            'GMP' => 'Packet Priority',
            'GMM' => 'Business Mail Priority',
            'GMR' => 'Business Mail Registered',
        ];
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF, Label::FORMAT_ZPL, Label::FORMAT_PNG];
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return "https://www.dhl.de/de/privatkunden/pakete-empfangen/verfolgen.html?piececode={$trackingNumber}";
    }


    // Properties
    // =========================================================================

    protected ?string $apiKey = null;
    protected ?string $apiSecret = null;
    protected ?string $accountNumber = null;
    protected ?string $contactName = null;
    protected ?string $telephone = null;

    private static array $accessTokenCache = [];


    // Public Methods
    // =========================================================================

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): DeutschePostInternational
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    public function getApiSecret(): ?string
    {
        return $this->apiSecret;
    }

    public function setApiSecret(?string $apiSecret): DeutschePostInternational
    {
        $this->apiSecret = $apiSecret;

        return $this;
    }

    /**
     * The customer's Deutsche Post customer number (EKP).
     */
    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): DeutschePostInternational
    {
        $this->accountNumber = $accountNumber;

        return $this;
    }

    /**
     * The name on each order's paperwork, for Deutsche Post's questions about it.
     */
    public function getContactName(): ?string
    {
        return $this->contactName;
    }

    public function setContactName(?string $contactName): DeutschePostInternational
    {
        $this->contactName = $contactName;

        return $this;
    }

    public function getTelephone(): ?string
    {
        return $this->telephone;
    }

    public function setTelephone(?string $telephone): DeutschePostInternational
    {
        $this->telephone = $telephone;

        return $this;
    }

    public function canFetchRates(): bool
    {
        return parent::canFetchRates() && $this->getPriceTable() !== null;
    }

    public function canFetchTrackingStatus(): bool
    {
        return parent::canFetchTrackingStatus() && $this->_hasApiCredentials();
    }

    public function canCreateLabels(): bool
    {
        return parent::canCreateLabels() && $this->_hasApiCredentials() && $this->accountNumber && $this->contactName;
    }

    /**
     * Deutsche Post publishes no prices for business customers, so rates come only from the price table.
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        return $this->getPriceTableRateResponse($shipment, 'EUR');
    }

    /**
     * Tracks each item or AWB barcode. Deutsche Post allows one tracking request for each barcode an hour, and answers
     * more often with HTTP 429.
     *
     * @throws InvalidRequestException
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('apiKey', 'apiSecret');

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', (string)$trackingNumber);

            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'dpi/tracking/v3/trackings/' . rawurlencode($trackingNumber),
                'payload' => [
                    'query' => [
                        'language' => (string)($options['language'] ?? 'en'),
                    ],
                ],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_addMessages($response->json());
            });

            $responses[$trackingNumber] = $data;
            $tracking[] = $this->_createTracking($trackingNumber, $data);
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates a finalised order with an item for each package, then downloads each item's label and the order's AWB
     * document. Options are:
     *
     * - `item`, fields merged into every item, such as `contents`, `shipmentNaturetype`, `shipmentAmount` and
     *   `shipmentCurrency` for customs
     * - `paperwork`, fields merged into the order's paperwork, such as `awbCopyCount` or `jobReference`
     * - `accept`, Deutsche Post's own label type, such as `application/pdf+singlepage+6x4`
     * - `awbLabel`, `false` to skip downloading the AWB document
     *
     * @throws InvalidRequestException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('apiKey', 'apiSecret');

        $options = $this->resolveLabelOptions($options);
        $product = (string)$rate->getServiceCode();
        $accept = (string)(Arr::pull($options, 'accept') ?: 'application/pdf');
        $awbLabel = filter_var(Arr::pull($options, 'awbLabel', true), FILTER_VALIDATE_BOOLEAN);
        $itemOptions = (array)Arr::pull($options, 'item', []);
        $paperworkOptions = (array)Arr::pull($options, 'paperwork', []);

        if (!$this->accountNumber) {
            return $this->_labelConfigurationError('Deutsche Post International labels need your customer number (EKP) as the `accountNumber`.');
        }

        if (!$this->contactName) {
            return $this->_labelConfigurationError('Deutsche Post International labels need a `contactName` for the order’s paperwork.');
        }

        $items = [];

        foreach ($shipment->getPackages() as $index => $package) {
            $weight = $this->getItemWeight($package, $shipment);

            if ($weight > self::MAX_WEIGHT) {
                return $this->_labelConfigurationError(sprintf('Package %d weighs %d g, and Deutsche Post International items can weigh up to %d g.', $index + 1, $weight, self::MAX_WEIGHT));
            }

            $items[] = array_replace_recursive($this->getItem($shipment->getTo(), $package, $product, $weight), $itemOptions);
        }

        $paperwork = array_replace_recursive($this->_filter([
            'contactName' => $this->_truncate((string)$this->contactName, 255),
            'awbCopyCount' => 1,
            'pickupType' => 'CUSTOMER_DROP_OFF',
            'telephoneNumber' => $this->telephone ? $this->_truncate($this->telephone, 40) : null,
        ]), $paperworkOptions);

        $request = new Request([
            'endpoint' => 'dpi/shipping/v1/orders',
            'payload' => [
                'json' => array_replace_recursive([
                    'customerEkp' => (string)$this->accountNumber,
                    'orderStatus' => 'FINALIZE',
                    'paperwork' => $paperwork,
                    'items' => $items,
                ], $options),
            ],
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            return $this->_addMessages($response->json());
        });

        $labels = [];

        foreach ($this->_list(Arr::get($data, 'shipments', [])) as $orderShipment) {
            $awb = (string)Arr::get($orderShipment, 'awb', '');

            foreach ($this->_list(Arr::get($orderShipment, 'items', [])) as $item) {
                $itemId = (string)Arr::get($item, 'id', '');

                if ($itemId === '') {
                    continue;
                }

                $file = $this->fetchLabelFile(new Request([
                    'method' => 'GET',
                    'endpoint' => 'dpi/shipping/v1/items/' . rawurlencode($itemId) . '/label',
                    'payload' => [
                        'headers' => [
                            'Accept' => $accept,
                        ],
                    ],
                ]));

                if (!isset($file['content'])) {
                    $data = $this->mergeResponseErrors($data, $file, (string)(Arr::get($item, 'barcode') ?: $itemId));

                    continue;
                }

                $labels[] = new Label([
                    'carrier' => $this,
                    'response' => array_merge($item, ['awb' => $awb]),
                    'rate' => $rate,
                    'trackingNumber' => (string)(Arr::get($item, 'barcode') ?: $itemId),
                    'labelId' => $itemId,
                    'labelData' => base64_encode($file['content']),
                    'labelMime' => $this->getLabelMime($this->_getAcceptFormat($accept)),
                ]);
            }

            // The AWB document goes with the items when they're handed to Deutsche Post
            if ($awbLabel && $awb !== '' && $labels) {
                $file = $this->fetchLabelFile(new Request([
                    'method' => 'GET',
                    'endpoint' => 'dpi/shipping/v1/shipments/' . rawurlencode($awb) . '/awblabels',
                    'payload' => [
                        'headers' => [
                            'Accept' => 'application/pdf',
                        ],
                    ],
                ]));

                if (isset($file['content'])) {
                    $data['awbLabels'][$awb] = base64_encode($file['content']);
                } else {
                    $data = $this->mergeResponseErrors($data, $file, $awb);
                }
            }
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        $baseUrl = $this->_getBaseUrl();

        return $this->createHttpClient([
            'base_uri' => $baseUrl,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->getAccessToken($baseUrl),
                'Accept' => 'application/json',
            ],
        ]);
    }


    // Protected Methods
    // =========================================================================

    /**
     * An access token from Deutsche Post International's token endpoint, which takes the consumer key and secret as
     * HTTP Basic authentication. It's cached until shortly before it expires.
     */
    protected function getAccessToken(string $baseUrl): string
    {
        $cacheKey = md5($baseUrl . '|' . $this->apiKey);
        $cachedToken = self::$accessTokenCache[$cacheKey] ?? null;

        if ($cachedToken !== null && ($cachedToken['expiresAt'] ?? 0) > time()) {
            return $cachedToken['token'];
        }

        // A failed token request throws, and is reported as the operation's failure
        $authResponse = Json::decode((string)$this->createHttpClient()
            ->request('GET', $baseUrl . 'dpi/v1/auth/accesstoken', [
                'auth' => [(string)$this->apiKey, (string)$this->apiSecret],
                'headers' => [
                    'Accept' => 'application/json',
                ],
            ])->getBody());

        $accessToken = (string)($authResponse['access_token'] ?? '');

        if ($accessToken !== '') {
            // Tokens last five hours
            $ttl = max(60, (int)($authResponse['expires_in'] ?? 18000) - 60);

            self::$accessTokenCache[$cacheKey] = [
                'token' => $accessToken,
                'expiresAt' => time() + $ttl,
            ];
        }

        return $accessToken;
    }

    /**
     * An item for a package. Deutsche Post takes the recipient's name and up to three address lines.
     */
    protected function getItem(Address $address, Package $package, string $product, int $weight): array
    {
        $name = trim($address->getFullName());
        $company = trim($address->getCompanyName());
        $lines = array_values(array_filter(array_map('trim', [$address->getStreet1(), $address->getStreet2(), $address->getStreet3()])));

        // A company that isn't the recipient's name goes on its own line, when there's room
        if ($name !== '' && $company !== '' && count($lines) < 3) {
            $lines[] = $company;
        }

        $state = trim($address->getStateProvince());
        $postalCode = trim($address->getPostalCode());
        $reference = trim($package->getReference());

        return $this->_filter([
            'product' => $product,
            'serviceLevel' => $product === 'GMR' ? 'REGISTERED' : 'PRIORITY',
            'recipient' => $this->_truncate($name !== '' ? $name : $company, 35),
            'addressLine1' => $this->_truncate($lines[0] ?? '', 40),
            'addressLine2' => isset($lines[1]) ? $this->_truncate($lines[1], 40) : null,
            'addressLine3' => isset($lines[2]) ? $this->_truncate($lines[2], 40) : null,
            'city' => $this->_truncate($address->getCity(), 30),
            'state' => mb_strlen($state) >= 2 ? $this->_truncate($state, 20) : null,
            'postalCode' => mb_strlen($postalCode) >= 3 ? $this->_truncate($postalCode, 10) : null,
            'destinationCountry' => strtoupper($address->getCountryCode()),
            'recipientPhone' => $address->getPhone() ? $this->_truncate($address->getPhone(), 25) : null,
            'recipientEmail' => $address->getEmail() ? $this->_truncate($address->getEmail(), 50) : null,
            'custRef' => $reference !== '' ? $this->_truncate($reference, 28) : null,
            'shipmentGrossWeight' => $weight,
        ]);
    }

    /**
     * A package's weight in whole grams, at least 1.
     */
    protected function getItemWeight(Package $package, Shipment $shipment): int
    {
        $package = $package->convertTo(static::getWeightUnit($shipment), static::getDimensionUnit($shipment));

        return max(1, (int)ceil((float)$package->getWeight(2)));
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        return [
            'accept' => match ($format) {
                Label::FORMAT_ZPL => 'application/zpl',
                Label::FORMAT_PNG => 'image/png',
                default => 'application/pdf',
            },
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['accept'];
    }


    // Private Methods
    // =========================================================================

    private function _getBaseUrl(): string
    {
        return $this->isProduction() ? 'https://api.dhl.com/' : 'https://api-sandbox.dhl.com/';
    }

    private function _hasApiCredentials(): bool
    {
        return $this->apiKey && $this->apiSecret;
    }

    /**
     * The label format for one of Deutsche Post's label types, such as `application/zpl+rotated+6x4`.
     */
    private function _getAcceptFormat(string $accept): string
    {
        return match (true) {
            str_contains($accept, 'zpl') => 'zpl',
            str_starts_with($accept, 'image/png') => 'png',
            default => 'pdf',
        };
    }

    /**
     * Adds Deutsche Post's error messages to `__errors`.
     */
    private function _addMessages(array $json): array
    {
        foreach ((array)Arr::get($json, 'messages', []) as $message) {
            if (is_string($message) && trim($message) !== '') {
                $json['__errors'][] = trim($message);
            }
        }

        return $json;
    }

    private function _createTracking(string $trackingNumber, array $data): Tracking
    {
        $events = array_values(array_filter((array)Arr::get($data, 'events', []), 'is_array'));

        if (!$events && !Arr::get($data, 'barcode') && !Arr::get($data, 'awb')) {
            return new Tracking([
                'carrier' => $this,
                'response' => $data,
                'trackingNumber' => $trackingNumber,
                'status' => Tracking::STATUS_NOT_FOUND,
            ]);
        }

        $details = [];

        foreach ($events as $event) {
            $description = trim((string)(Arr::get($event, 'statusMessage') ?: Arr::get($event, 'status', '')));

            $details[] = new TrackingDetail([
                'description' => $description,
                'statusDetail' => (string)Arr::get($event, 'status', ''),
                'date' => $this->_parseDate(Arr::get($event, 'timestamp')),
                'status' => $this->_mapTrackingStatus((string)Arr::get($event, 'status', '') . ' ' . $description),
            ]);
        }

        // Events can arrive out of order, so they're sorted newest first
        usort($details, function(TrackingDetail $a, TrackingDetail $b) {
            return ($b->getDate()?->getTimestamp() ?? 0) <=> ($a->getDate()?->getTimestamp() ?? 0);
        });

        $latest = $details[0] ?? null;
        $status = $latest ? (string)$latest->getStatus() : Tracking::STATUS_PRE_TRANSIT;

        return new Tracking([
            'carrier' => $this,
            'response' => $data,
            'trackingNumber' => (string)(Arr::get($data, 'barcode') ?: $trackingNumber),
            'status' => $status,
            'statusDetail' => $latest?->getDescription(),
            'details' => $details,
        ]);
    }

    /**
     * Deutsche Post doesn't publish its tracking statuses, so they're read from the English or German status text.
     */
    private function _mapTrackingStatus(string $text): string
    {
        $text = strtolower($text);

        return match (true) {
            str_contains($text, 'not delivered'), str_contains($text, 'could not be delivered'), str_contains($text, 'nicht zugestellt') => Tracking::STATUS_FAILURE,
            str_contains($text, 'return'), str_contains($text, 'rücksendung'), str_contains($text, 'zurück') => Tracking::STATUS_RETURN_TO_SENDER,
            str_contains($text, 'out for delivery'), str_contains($text, 'in zustellung') => Tracking::STATUS_OUT_FOR_DELIVERY,
            str_contains($text, 'ready for pick'), str_contains($text, 'available for pick'), str_contains($text, 'abholbereit') => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            str_contains($text, 'delivered'), str_contains($text, 'zugestellt') => Tracking::STATUS_DELIVERED,
            str_contains($text, 'information uploaded'), str_contains($text, 'electronic'), str_contains($text, 'elektronisch') => Tracking::STATUS_PRE_TRANSIT,
            default => Tracking::STATUS_IN_TRANSIT,
        };
    }

    private function _parseDate(mixed $timestamp): ?DateTime
    {
        if (!is_string($timestamp) || trim($timestamp) === '') {
            return null;
        }

        try {
            return new DateTime($timestamp);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A list of shipments or items, also when Deutsche Post returns a single one as an object.
     */
    private function _list(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return isset($value[0]) || $value === [] ? array_values(array_filter($value, 'is_array')) : [$value];
    }

    private function _labelConfigurationError(string $message): LabelResponse
    {
        return new LabelResponse([
            'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, $message),
        ]);
    }

    private function _filter(array $values): array
    {
        return array_filter($values, fn($value) => $value !== null && $value !== '');
    }

    private function _truncate(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length);
    }
}
