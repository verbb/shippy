<?php
namespace verbb\shippy\carriers;

use DateTime;
use Illuminate\Support\Arr;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\helpers\Json;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\HttpClient;
use verbb\shippy\models\Label;
use verbb\shippy\models\LabelResponse;
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Request;
use verbb\shippy\models\Response;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\models\TrackingDetail;
use verbb\shippy\models\TrackingResponse;

class USPS extends AbstractCarrier
{
    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'USPS';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'lb';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'in';
    }

    public static function getSupportedLabelFormats(): array
    {
        return [
            Label::FORMAT_PDF,
            Label::FORMAT_TIFF,
            Label::FORMAT_JPG,
            Label::FORMAT_SVG,
            Label::FORMAT_ZPL,
        ];
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return "https://tools.usps.com/go/TrackConfirmAction_input?qtc_tLabels1={$trackingNumber}";
    }

    public static function getServiceCodes(): array
    {
        return [
            'US' => [
                'PRIORITY_MAIL__FE' => 'Priority Mail Flat Rate Envelope',
                'PRIORITY_MAIL__FP' => 'Priority Mail Padded Flat Rate Envelope',
                'PRIORITY_MAIL__FA' => 'Priority Mail Legal Flat Rate Envelope',
                'PRIORITY_MAIL__FS' => 'Priority Mail Small Flat Rate Box',
                'PRIORITY_MAIL__FB' => 'Priority Mail Medium Flat Rate Box',
                'PRIORITY_MAIL__PL' => 'Priority Mail Large Flat Rate Box',
                'PRIORITY_MAIL__PM' => 'Priority Mail Large Flat Rate Box APO/FPO/DPO',
                'PRIORITY_MAIL__SP' => 'Priority Mail Single-piece',
                'PRIORITY_MAIL__CP' => 'Priority Mail Cubic Non-Soft Pack Tier 1',
                'PRIORITY_MAIL__P5' => 'Priority Mail Cubic Soft Pack Tier 1',
                'PRIORITY_MAIL__P6' => 'Priority Mail Cubic Soft Pack Tier 2',
                'PRIORITY_MAIL__O1' => 'PMOD DSCF Full Tray Box',
                'PRIORITY_MAIL__O2' => 'PMOD DSCF Half Tray Box',
                'PRIORITY_MAIL__O3' => 'PMOD DSCF Extended Managed Mail Tray Box',
                'PRIORITY_MAIL__O4' => 'PMOD DSCF Flat Tub Tray Box',

                'PRIORITY_MAIL_EXPRESS__E4' => 'Priority Mail Express Flat Rate Envelope',
                'PRIORITY_MAIL_EXPRESS__FP' => 'Priority Mail Express Padded Flat Rate Envelope',
                'PRIORITY_MAIL_EXPRESS__E6' => 'Priority Mail Express Legal Flat Rate Envelope',
                'PRIORITY_MAIL_EXPRESS__E7' => 'Priority Mail Express Legal Flat Rate Envelope Holiday Delivery',
                'PRIORITY_MAIL_EXPRESS__PA' => 'Priority Mail Express Single-piece',

                'USPS_GROUND_ADVANTAGE__SP' => 'USPS Ground Advantage Single-piece',
                'USPS_GROUND_ADVANTAGE__CP' => 'USPS Ground Advantage Cubic Non-Soft Pack Tier 1',
                'USPS_GROUND_ADVANTAGE__P5' => 'USPS Ground Advantage Cubic Soft Pack Tier 1',
                'USPS_GROUND_ADVANTAGE__P6' => 'USPS Ground Advantage Cubic Soft Pack Tier 2',

                'MARKETING_MAIL_PARCELS__PR' => 'USPS Marketing Mail Heavy Printed Matter Commercial Presorted',
                'MARKETING_MAIL_PARCELS__NP' => 'USPS Marketing Mail Heavy Printed Matter Commercial Nonpresorted',
                'MARKETING_MAIL_PARCELS__PN' => 'USPS Marketing Mail Heavy Printed Matter Nonprofit Presorted',
                'MARKETING_MAIL_PARCELS__NN' => 'USPS Marketing Mail Heavy Printed Matter Nonprofit Nonpresorted',
                'MARKETING_MAIL_PARCELS__3D' => 'USPS Marketing Mail Parcels 3-Digit',

                'BOUND_PRINTED_MATTER__PR' => 'Bound Printed Matter DSCF Presorted',

                'LIBRARY_MAIL__SP' => 'Library Mail Single-piece',
                'LIBRARY_MAIL__BA' => 'Library Mail Basic',
                'LIBRARY_MAIL__5D' => 'Library Mail 5-digit',

                'MEDIA_MAIL__SP' => 'Media Mail Single-piece',
                'MEDIA_MAIL__BA' => 'Media Mail Basic',
                'MEDIA_MAIL__5D' => 'Media Mail 5-digit',
            ],
            'international' => [
                'FIRST-CLASS_PACKAGE_INTERNATIONAL_SERVICE__SP' => 'First-Class Package International Service ISC Single-piece',

                'PRIORITY_MAIL_INTERNATIONAL__FE' => 'Priority Mail International ISC Flat Rate Envelope',
                'PRIORITY_MAIL_INTERNATIONAL__FS' => 'Priority Mail International ISC Small Flat Rate Box',
                'PRIORITY_MAIL_INTERNATIONAL__FB' => 'Priority Mail International ISC Medium Flat Rate Box',
                'PRIORITY_MAIL_INTERNATIONAL__PL' => 'Priority Mail International ISC Large Flat Rate Box',
                'PRIORITY_MAIL_INTERNATIONAL__FP' => 'Priority Mail International ISC Padded Flat Rate Envelope',
                'PRIORITY_MAIL_INTERNATIONAL__SP' => 'Priority Mail International ISC Single-piece',
                'PRIORITY_MAIL_INTERNATIONAL__FA' => 'Priority Mail International ISC Legal Flat Rate Envelope',

                'PRIORITY_MAIL_EXPRESS_INTERNATIONAL__E4' => 'Priority Mail Express International ISC Flat Rate Envelope',
                'PRIORITY_MAIL_EXPRESS_INTERNATIONAL__E6' => 'Priority Mail Express International ISC Legal Flat Rate Envelope',
                'PRIORITY_MAIL_EXPRESS_INTERNATIONAL__PA' => 'Priority Mail Express International ISC Single-piece',
                'PRIORITY_MAIL_EXPRESS_INTERNATIONAL__FP' => 'Priority Mail Express International ISC Padded Flat Rate Envelope',
            ],
        ];
    }

    public static function isDomestic(string $countryCode): bool
    {
        $domestic = ['US', 'PR', 'VI', 'MH', 'FM', 'GU', 'MP', 'AS', 'UM'];

        return in_array($countryCode, $domestic);
    }


    // Properties
    // =========================================================================

    protected ?string $clientId = null;
    protected ?string $clientSecret = null;
    protected ?string $priceType = 'COMMERCIAL';
    protected ?string $accountNumber = null;
    protected ?string $customerRegistrationId = null;
    protected ?string $mailerId = null;
    protected bool $useLegacyApi = false;

    private static array $accessTokenCache = [];

    private bool $_useProductionHost = false;


    // Public Methods
    // =========================================================================

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function setClientId(?string $clientId): USPS
    {
        $this->clientId = $clientId;

        return $this;
    }

    public function getClientSecret(): ?string
    {
        return $this->clientSecret;
    }

    public function setClientSecret(?string $clientSecret): USPS
    {
        $this->clientSecret = $clientSecret;

        return $this;
    }

    public function getPriceType(): ?string
    {
        return $this->priceType;
    }

    public function setPriceType(?string $priceType): USPS
    {
        $this->priceType = $priceType;

        return $this;
    }

    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): USPS
    {
        $this->accountNumber = $accountNumber;

        return $this;
    }

    public function getCustomerRegistrationId(): ?string
    {
        return $this->customerRegistrationId;
    }

    public function setCustomerRegistrationId(?string $customerRegistrationId): USPS
    {
        $this->customerRegistrationId = $customerRegistrationId;

        return $this;
    }

    public function getMailerId(): ?string
    {
        return $this->mailerId;
    }

    public function setMailerId(?string $mailerId): USPS
    {
        $this->mailerId = $mailerId;

        return $this;
    }

    public function getUseLegacyApi(): bool
    {
        return $this->useLegacyApi;
    }

    public function setUseLegacyApi(bool $useLegacyApi): USPS
    {
        $this->useLegacyApi = $useLegacyApi;

        return $this;
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('clientId', 'clientSecret');

        if ($this->priceType === 'CONTRACT') {
            $this->validate('accountNumber');
        }

        $shipDate = (new DateTime())->modify('+1 day')->format('Y-m-d');

        $payload = [
            'originZIPCode' => $shipment->getFrom()->getPostalCode(),
            'mailingDate' => $shipDate,
            'priceType' => $this->priceType ?: 'COMMERCIAL',
        ];

        if (($this->priceType ?: 'COMMERCIAL') === 'CONTRACT') {
            $payload['accountType'] = 'EPS';
            $payload['accountNumber'] = $this->accountNumber;
        }

        if (self::isDomestic($shipment->getTo()->getCountryCode())) {
            $endpoint = 'prices/v3/base-rates-list/search';
            $payload['destinationZIPCode'] = $shipment->getTo()->getPostalCode();
        } else {
            $endpoint = 'international-prices/v3/base-rates-list/search';
            $payload['foreignPostalCode'] = $shipment->getTo()->getPostalCode();
            $payload['destinationCountryCode'] = $shipment->getTo()->getCountryCode();
        }

        $packages = $shipment->getPackages();
        $responses = [];
        $packageRates = [];

        // USPS prices a single package, so each package is quoted on its own. Packages with the same size and weight
        // have the same price, so they share a request.
        foreach ($packages as $package) {
            [$length, $width, $height] = $this->_getDimensions(
                max((float)$package->getLength(2), 0.1),
                max((float)$package->getWidth(2), 0.1),
                max((float)$package->getHeight(2), 0.1),
            );

            $packagePayload = array_merge($payload, [
                'length' => $length,
                'width' => $width,
                'height' => $height,
                'weight' => max((float)$package->getWeight(2), 0.1),
            ]);

            $key = implode('x', [$length, $width, $height, $packagePayload['weight']]);

            if (!isset($responses[$key])) {
                $request = new Request([
                    'endpoint' => $endpoint,
                    'payload' => [
                        'json' => $packagePayload,
                    ],
                ]);

                $responses[$key] = $this->fetchRates($request, function(Response $response) {
                    return $response->json();
                });
            }

            foreach ($this->_getPackageRates($responses[$key]) as $serviceCode => $rate) {
                // Rates without a price are dropped later, which adding them to another package's price would hide
                if (count($packages) > 1 && (float)$rate->getRate() <= 0) {
                    continue;
                }

                $packageRates[$serviceCode][] = $rate;
            }
        }

        // The first package's response, as a single-package shipment has always returned, with every package's errors
        $data = Arr::except(reset($responses) ?: [], ['__errors', '__failures']);

        foreach ($responses as $packageData) {
            $data = $this->mergeResponseErrors($data, $packageData);
        }

        $rates = [];

        foreach ($packageRates as $serviceRates) {
            // A service that can't carry every package can't carry the shipment
            if (count($serviceRates) < count($packages)) {
                continue;
            }

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $serviceRates[0]->getResponse(),
                'serviceName' => $serviceRates[0]->getServiceName(),
                'serviceCode' => $serviceRates[0]->getServiceCode(),
                'rate' => array_sum(array_map(fn(Rate $rate) => (float)$rate->getRate(), $serviceRates)),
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
        $this->validate('clientId', 'clientSecret');

        $trackingNumbers = array_map(fn($trackingNumber) => str_replace(' ', '', $trackingNumber), $trackingNumbers);

        // USPS has no test environment for tracking, so it always uses production
        $this->_useProductionHost = true;

        try {
            return $this->_getTrackingStatus($trackingNumbers);
        } finally {
            $this->_useProductionHost = false;
        }
    }

    /**
     * @throws InvalidRequestException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('clientId', 'clientSecret', 'accountNumber', 'customerRegistrationId', 'mailerId');
        $options = $this->resolveLabelOptions($options);

        $shipDate = (new DateTime())->modify('+1 day')->format('Y-m-d');
        $labelFormat = (string)Arr::get($options, 'labelFormat', 'PDF');

        // The service code holds the `mailClass` and `rateIndicator`. A rate from `getRates()` also holds the processing
        // category and destination entry facility it was quoted for, so the label matches the quote.
        $serviceCode = explode('__', (string)$rate->getServiceCode());
        $mailClass = $serviceCode[0] ?? '';
        $rateIndicator = $serviceCode[1] ?? 'SP';
        $processingCategory = Arr::get($rate->getResponse(), 'rates.0.processingCategory') ?: ($serviceCode[2] ?? 'MACHINABLE');
        $destinationEntryFacilityType = Arr::get($rate->getResponse(), 'rates.0.destinationEntryFacilityType') ?: 'NONE';

        // Every package goes on one label
        [$length, $width, $height] = $this->_getDimensions(
            (float)$shipment->getTotalLength($this),
            (float)$shipment->getTotalWidth($this),
            (float)$shipment->getTotalHeight($this),
        );

        $isDomestic = self::isDomestic($shipment->getTo()->getCountryCode());

        // International labels take fewer image options than domestic labels
        $imageInfo = $isDomestic ? [
            'imageType' => $labelFormat,
            'labelType' => Arr::get($options, 'labelType', '4X6LABEL'),
            'shipInfo' => true,
            'receiptOption' => 'NONE',
            'suppressPostage' => false,
            'suppressMailDate' => false,
            'returnLabel' => false,
        ] : [
            'imageType' => $labelFormat,
            'labelType' => Arr::get($options, 'labelType', '4X6LABEL'),
            'suppressPostage' => false,
        ];

        $payload = [
            'imageInfo' => $imageInfo,
            'toAddress' => $this->_getLabelAddress($shipment->getTo(), !$isDomestic),
            'fromAddress' => $this->_getLabelAddress($shipment->getFrom()),
            'packageDescription' => [
                'mailClass' => $mailClass,
                'rateIndicator' => $rateIndicator,
                'weightUOM' => self::getWeightUnit($shipment),
                'dimensionsUOM' => self::getDimensionUnit($shipment),
                'processingCategory' => $processingCategory,
                'mailingDate' => $shipDate,
                'destinationEntryFacilityType' => $destinationEntryFacilityType,
                'length' => $length,
                'width' => $width,
                'height' => $height,
                'weight' => (float)$shipment->getTotalWeight($this),
            ],
        ];

        $paymentRequest = new Request([
            'method' => 'POST',
            'endpoint' => 'payments/v3/payment-authorization',
            'payload' => [
                'json' => [
                    'roles' => [
                        [
                            'roleName' => 'PAYER',
                            'CRID' => $this->customerRegistrationId,
                            'MID' => $this->mailerId,
                            'manifestMID' => $this->mailerId,
                            'accountType' => 'EPS',
                            'accountNumber' => $this->accountNumber,
                        ],
                        [
                            'roleName' => 'LABEL_OWNER',
                            'CRID' => $this->customerRegistrationId,
                            'MID' => $this->mailerId,
                            'manifestMID' => $this->mailerId,
                            'accountType' => 'EPS',
                            'accountNumber' => $this->accountNumber,
                        ],
                    ],
                ],
            ],
        ]);

        // Create a payment request first to authorize label creation
        $paymentResponse = $this->request($paymentRequest);
        $paymentData = Json::decode($paymentResponse->getContent());
        $paymentAuthorizationToken = Arr::get($paymentData, 'paymentAuthorizationToken');

        // The label request can't succeed without a token, so report why the payment authorization failed
        if (!$paymentAuthorizationToken) {
            $errorMessage = $paymentResponse->getErrorMessage();
            $statusCode = $paymentResponse->getResponse() ? $paymentResponse->getStatusCode() : null;

            $failure = $this->createFailure(Failure::OPERATION_LABELS, [
                'category' => match (true) {
                    !$errorMessage => Failure::CATEGORY_CARRIER,
                    $statusCode === null => Failure::CATEGORY_TRANSPORT,
                    in_array($statusCode, [401, 403], true) => Failure::CATEGORY_AUTHENTICATION,
                    default => Failure::CATEGORY_HTTP,
                },
                'message' => $errorMessage ?? 'USPS didn’t return a payment authorization token.',
                'statusCode' => $statusCode,
            ]);

            return new LabelResponse([
                'response' => array_merge($paymentData, [
                    '__errors' => [(string)$failure],
                    '__failures' => [$failure],
                ]),
            ]);
        }

        if ($isDomestic) {
            $endpoint = 'labels/v3/label';
        } else {
            $endpoint = 'international-labels/v3/international-label';
        }

        $request = new Request([
            'method' => 'POST',
            'endpoint' => $endpoint,
            'payload' => [
                'headers' => [
                    'X-Payment-Authorization-Token' => $paymentAuthorizationToken,
                ],
                'json' => $payload,
            ],
        ]);

        // Custom parsing for multipart response
        $data = $this->fetchLabels($request, function(Response $response) {
            $responseData = [];
            $contentType = $response->getResponse()->getHeader('Content-Type')[0] ?? null;
            preg_match('/boundary="?([^";]+)"?/', (string)$contentType, $matches);
            $boundary = $matches[1] ?? '';

            $multipart = $this->_parseMultipartResponse($response->getContent(), $boundary);

            foreach ($multipart as $multi) {
                $partContentType = (string)Arr::get($multi, 'headers.content-type');

                if (str_starts_with(strtolower($partContentType), 'application/json')) {
                    $responseData['data'] = Json::decode(Arr::get($multi, 'content'));
                } elseif (Arr::has($multi, 'content')) {
                    $responseData['label'] = Arr::get($multi, 'content');

                    if ($partContentType) {
                        $responseData['labelMime'] = $partContentType;
                    }
                }
            }

            return $responseData;
        });

        $labels = [];

        // Failed requests have no label to build, and their errors are already in the response. International label
        // responses name the tracking number `internationalTrackingNumber`.
        if ($trackingNumber = Arr::get($data, 'data.trackingNumber') ?: Arr::get($data, 'data.internationalTrackingNumber')) {
            $labels[] = new Label([
                'carrier' => $this,
                'response' => $data,
                'rate' => $rate,
                'trackingNumber' => $trackingNumber,
                // USPS's `SKU` identifies the price, not the label, so the tracking number is the label's ID
                'labelId' => $trackingNumber,
                'labelData' => Arr::get($data, 'label'),
                'labelMime' => $this->getLabelMime((string)Arr::get($data, 'labelMime', $labelFormat)),
            ]);
        } elseif (empty($data['__errors'])) {
            $data['__errors'][] = 'USPS returned a label response without a tracking number.';
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * @throws InvalidRequestException
     */
    public function beforeFetchLabels(Request $request): void
    {
        parent::beforeFetchLabels($request);

        // USPS refuses international labels without a customs form. Shippy doesn't build one yet, but it can be added
        // to the request in the `beforeFetchLabels` event, so this is only checked after the event.
        if (str_starts_with($request->getEndpoint(), 'international-labels/') && !Arr::get($request->getPayload(), 'json.customsForm')) {
            throw new InvalidRequestException('USPS international labels need a customs form, which Shippy doesn’t send yet. Add one to the label request in the `beforeFetchLabels` event.');
        }
    }

    public function getHttpClient(): HttpClient
    {
        $domain = $this->_getDomain();

        return $this->createHttpClient([
            'base_uri' => "https://$domain/",
            'headers' => [
                'Authorization' => 'Bearer ' . $this->getAccessToken($domain),
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    protected function getAccessToken(string $domain): string
    {
        $cacheKey = md5($domain . '|' . $this->clientId);
        $cachedToken = self::$accessTokenCache[$cacheKey] ?? null;

        if ($cachedToken !== null && ($cachedToken['expiresAt'] ?? 0) > time()) {
            return $cachedToken['token'];
        }

        $authResponse = Json::decode((string)($this->createHttpClient())
            ->request('POST', "https://$domain/oauth2/v3/token", [
                'json' => [
                    'grant_type' => 'client_credentials',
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


    // Protected Methods
    // =========================================================================

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        if ($format === Label::FORMAT_ZPL) {
            $resolution = (int)Arr::get($labelOptions, 'resolution', 203);

            if (!in_array($resolution, [203, 300], true)) {
                throw new InvalidRequestException('USPS supports ZPL labels at 203 or 300 DPI.');
            }

            return ['labelFormat' => $resolution === 300 ? 'ZPL300DPI' : 'ZPL203DPI'];
        }

        return ['labelFormat' => strtoupper($format)];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['labelFormat'];
    }


    // Private Methods
    // =========================================================================

    private function _getDomain(): string
    {
        // USPS's Testing Environment for Mailers (TEM) takes the same credentials as production
        if (!$this->isProduction() && !$this->_useProductionHost) {
            return 'apis-tem.usps.com';
        }

        return $this->getUseLegacyApi() ? 'api.usps.com' : 'apis.usps.com';
    }

    private function _getTrackingStatus(array $trackingNumbers): TrackingResponse
    {
        $responses = [];
        $legacyResponses = [];
        $tracking = [];

        // Tracking 3.2 isn't offered on the legacy API
        if ($this->getUseLegacyApi()) {
            $this->_fetchLegacyTracking($trackingNumbers, $legacyResponses, $tracking);

            return new TrackingResponse([
                'response' => $this->combineTrackingResponses($legacyResponses),
                'tracking' => $tracking,
            ]);
        }

        $trackingNumbersChunks = array_chunk($trackingNumbers, 35);

        // Tracking 3.2 accepts up to 35 tracking numbers per request
        foreach ($trackingNumbersChunks as $chunkIndex => $trackingNumbersChunk) {
            $request = new Request([
                'method' => 'POST',
                'endpoint' => 'tracking/v3r2/tracking',
                'payload' => [
                    'json' => array_map(fn($trackingNumber) => ['trackingNumber' => $trackingNumber], $trackingNumbersChunk),
                ],
            ]);

            $statusCode = null;

            $data = $this->fetchTracking($request, function(Response $response) use (&$statusCode) {
                $statusCode = $response->getStatusCode();

                return $response->json();
            });

            // A failed request covers every number in the chunk
            $chunkKey = implode(', ', $trackingNumbersChunk);
            $responses[$chunkKey] = $data;

            // Apps not yet enabled for Tracking 3.2 can keep using Tracking 3.0 until it's retired in July 2027. Earlier
            // chunks keep their results, and this chunk and the rest are looked up on Tracking 3.0.
            if (in_array($statusCode, [401, 403], true)) {
                $this->_fetchLegacyTracking(array_merge(...array_slice($trackingNumbersChunks, $chunkIndex)), $legacyResponses, $tracking);

                // When Tracking 3.0 fails too, the Tracking 3.2 error is the likelier cause, such as a Mailer ID the app
                // isn't authorized to track
                if (!$this->_hasErrors($legacyResponses)) {
                    $responses[$chunkKey] = Arr::except($data, ['__errors', '__failures']);
                }

                break;
            }

            // Successful responses are a list of tracking results, one for each tracking number. USPS's examples also
            // show a single result on its own.
            if (Arr::has($data, 'trackingNumber')) {
                $trackingResults = [Arr::except($data, ['__errors', '__failures'])];
            } else {
                $trackingResults = array_filter($data, fn($trackingResult, $key) => is_int($key) && is_array($trackingResult), ARRAY_FILTER_USE_BOTH);
            }

            foreach ($trackingResults as $trackingResult) {
                // Multi-status responses include failures for individual tracking numbers
                if (Arr::has($trackingResult, 'error')) {
                    $tracking[] = new Tracking([
                        'carrier' => $this,
                        'response' => $trackingResult,
                        'trackingNumber' => Arr::get($trackingResult, 'trackingNumber', ''),
                        'status' => (string)Arr::get($trackingResult, 'statusCode') === '404' ? Tracking::STATUS_NOT_FOUND : Tracking::STATUS_ERROR,
                        'errors' => [Arr::get($trackingResult, 'error.message', 'Unknown error')],
                    ]);

                    continue;
                }

                $tracking[] = $this->_parseTracking($trackingResult);
            }
        }

        $response = $this->combineTrackingResponses($responses);

        if ($legacyResponses) {
            $response = $this->mergeResponseErrors($response, $this->combineTrackingResponses($legacyResponses));
        }

        return new TrackingResponse([
            'response' => $response,
            'tracking' => $tracking,
        ]);
    }

    private function _fetchLegacyTracking(array $trackingNumbers, array &$responses, array &$tracking): void
    {
        foreach ($trackingNumbers as $trackingNumber) {
            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'tracking/v3/tracking/' . $trackingNumber,
                'payload' => [
                    'query' => [
                        'expand' => 'DETAIL',
                    ],
                ],
            ]);

            $statusCode = null;

            $data = $this->fetchTracking($request, function(Response $response) use (&$statusCode) {
                $statusCode = $response->getStatusCode();

                return $response->json();
            });

            $responses[$trackingNumber] = $data;

            // A failed lookup is still reported against its tracking number
            if (!empty($data['__errors'])) {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => $data,
                    'trackingNumber' => (string)$trackingNumber,
                    'status' => $statusCode === 404 ? Tracking::STATUS_NOT_FOUND : Tracking::STATUS_ERROR,
                    'errors' => $data['__errors'],
                ]);

                continue;
            }

            $tracking[] = $this->_parseTracking($data);
        }
    }

    private function _hasErrors(array $responses): bool
    {
        foreach ($responses as $response) {
            if (!empty($response['__errors'])) {
                return true;
            }
        }

        return false;
    }

    private function _parseTracking(array $data): Tracking
    {
        // Tracking 3.2 gives an expected delivery date, or a predicted one when there's no expectation
        $estimatedDelivery = Arr::get($data, 'deliveryDateExpectation.expectedDeliveryDate') ?: Arr::get($data, 'deliveryDateExpectation.predictedDeliveryDate');

        return new Tracking([
            'carrier' => $this,
            'response' => $data,
            'trackingNumber' => Arr::get($data, 'trackingNumber', ''),
            'status' => $this->_mapTrackingStatus((string)Arr::get($data, 'statusCategory', ''), (string)Arr::get($data, 'status', '')),
            'estimatedDelivery' => $estimatedDelivery ?: null,
            'details' => array_map(function($detail) {
                $location = array_filter([
                    Arr::get($detail, 'eventCity', ''),
                    Arr::get($detail, 'eventState', ''),
                    // Tracking 3.2 renamed `eventZIP` to `eventZIPCode`
                    Arr::get($detail, 'eventZIPCode', Arr::get($detail, 'eventZIP', '')),
                    Arr::get($detail, 'eventCountry', ''),
                ]);

                return new TrackingDetail([
                    'location' => implode(' ', $location),
                    'description' => Arr::get($detail, 'eventType', ''),
                    'date' => Arr::get($detail, 'eventTimestamp', ''),
                ]);
            }, Arr::get($data, 'trackingEvents') ?? []),
        ]);
    }

    private function _mapTrackingStatus(string $statusCategory, string $status = ''): string
    {
        // Status categories group the scan events in `status`, which are still matched when the category isn't known
        foreach ([$statusCategory, $status] as $value) {
            $mappedStatus = match (strtolower(trim($value))) {
                'delivered' => Tracking::STATUS_DELIVERED,
                'out for delivery' => Tracking::STATUS_OUT_FOR_DELIVERY,
                'pre-shipment', 'pre shipment' => Tracking::STATUS_PRE_TRANSIT,
                'available for pickup' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
                'return to sender' => Tracking::STATUS_RETURN_TO_SENDER,
                'delivery attempt', 'alert' => Tracking::STATUS_FAILURE,
                'accepted', 'in transit', 'in-transit', 'usps in possession of item', 'arrived at usps regional facility', 'departed usps regional facility', 'sorting complete', 'acceptance', 'origin post is preparing shipment', 'processed through facility', 'processed through sort facility', 'arrived at usps facility', 'departed usps facility', 'arrived at unit', 'notice left' => Tracking::STATUS_IN_TRANSIT,
                default => null,
            };

            if ($mappedStatus) {
                return $mappedStatus;
            }
        }

        return Tracking::STATUS_UNKNOWN;
    }

    /**
     * The rates for one package, with one for each service code.
     *
     * @return array<string, Rate>
     */
    private function _getPackageRates(array $data): array
    {
        $rates = [];

        foreach (Arr::get($data, 'rateOptions', []) as $shippingRate) {
            // Store a few things as the "service code" to give more options for services and handle labels
            $serviceCode = implode('__', [
                Arr::get($shippingRate, 'rates.0.mailClass', ''),
                Arr::get($shippingRate, 'rates.0.rateIndicator', ''),
            ]);

            $rates[$serviceCode][] = new Rate([
                'carrier' => $this,
                'response' => $shippingRate,
                'serviceName' => Arr::get($shippingRate, 'rates.0.description', ''),
                'serviceCode' => $serviceCode,
                'rate' => $this->_getRateOptionPrice($shippingRate),
            ]);
        }

        // USPS returns several options for each service code, such as machinable and nonstandard, or dropped off at a
        // destination facility. Return one for each, preferring options that don't need a destination entry drop-off.
        return array_map(function(array $serviceRates) {
            usort($serviceRates, function(Rate $a, Rate $b) {
                return [$this->_isDestinationEntryRate($a), (float)$a->getRate()] <=> [$this->_isDestinationEntryRate($b), (float)$b->getRate()];
            });

            return $serviceRates[0];
        }, $rates);
    }

    private function _getRateOptionPrice(array $rateOption): float
    {
        // `totalBasePrice` is what USPS charges: the postage, fees such as nonstandard length or volume, and pound
        // postage, which USPS lists as a separate per-pound entry in `rates`.
        $totalBasePrice = Arr::get($rateOption, 'totalBasePrice');

        if (is_numeric($totalBasePrice)) {
            return (float)$totalBasePrice;
        }

        // Without a total, add the listed fees to the postage. Pound postage can't be worked out from the response.
        $price = (float)Arr::get($rateOption, 'rates.0.price', 0);

        foreach ((array)Arr::get($rateOption, 'rates.0.fees') as $fee) {
            $price += (float)Arr::get($fee, 'price', 0);
        }

        return $price;
    }

    private function _isDestinationEntryRate(Rate $rate): bool
    {
        $entryFacilityType = Arr::get($rate->getResponse(), 'rates.0.destinationEntryFacilityType');

        return $entryFacilityType && $entryFacilityType !== 'NONE';
    }

    private function _getDimensions(float $length, float $width, float $height): array
    {
        // USPS measures the longest side as the length and the next longest as the width
        $dimensions = [$length, $width, $height];
        rsort($dimensions);

        return $dimensions;
    }

    private function _getLabelAddress(Address $address, bool $international = false): array
    {
        $labelAddress = [
            // USPS takes up to 50 characters for each name
            'firstName' => trim(mb_substr($address->getFirstName(), 0, 50)),
            'lastName' => trim(mb_substr($address->getLastName(), 0, 50)),
            'streetAddress' => $address->getStreet1(),
            'secondaryAddress' => $address->getStreet2(),
            'city' => $address->getCity(),
        ];

        // International addresses have a province, postal code and country, rather than a state and ZIP code
        if ($international) {
            $labelAddress['province'] = $address->getStateProvince();
            $labelAddress['postalCode'] = $address->getPostalCode();
            $labelAddress['country'] = $address->getCountryName();
            $labelAddress['countryISOAlpha2Code'] = $address->getCountryCode();
        } else {
            $labelAddress['state'] = $address->getStateProvince();
            $labelAddress['ZIPCode'] = $address->getPostalCode();
        }

        // USPS takes a business name of up to 50 characters, which addresses it when there's no person's name
        if ($companyName = trim($address->getCompanyName())) {
            $labelAddress['firm'] = mb_substr($companyName, 0, 50);
        }

        return $labelAddress;
    }
    private function _parseMultipartResponse(string $data, string $boundary): array
    {
        $parsed = [];

        if (!$boundary) {
            return $parsed;
        }

        foreach (explode('--' . $boundary, $data) as $body) {
            $body = ltrim($body, "\r\n");

            if (!$body || str_starts_with($body, '--')) {
                continue;
            }

            $parts = preg_split('/\r?\n\r?\n/', $body, 2);

            if (count($parts) !== 2) {
                continue;
            }

            [$headerBlock, $content] = $parts;
            $part = [
                'headers' => [],
                'content' => preg_replace('/\r?\n$/', '', $content),
            ];

            foreach (preg_split('/\r?\n/', $headerBlock) as $line) {
                $header = explode(':', $line, 2);

                if (count($header) === 2) {
                    $part['headers'][strtolower(trim($header[0]))] = trim($header[1]);
                }
            }

            $parsed[] = $part;
        }

        return $parsed;
    }
}
