<?php
namespace verbb\shippy\carriers;

use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\exceptions\UnsupportedLabelFormatException;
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

use Illuminate\Support\Arr;
use RuntimeException;

/**
 * Purolator's courier services through its REST shipping API. Each request carries an access token from Purolator's
 * authentication API and the application's API key.
 */
class Purolator extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * The most tracking numbers Shippy sends in one tracking request.
     */
    public const TRACKING_BATCH_SIZE = 25;


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Purolator';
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
        return [Label::FORMAT_PDF];
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return 'https://www.purolator.com/en/shipping/tracker?pin=' . rawurlencode($trackingNumber);
    }

    /**
     * Purolator's courier services. Freight services use another request shape, so they aren't listed.
     */
    public static function getServiceCodes(): array
    {
        return [
            'PurolatorExpress9AM' => 'Purolator Express 9AM',
            'PurolatorExpress10:30AM' => 'Purolator Express 10:30AM',
            'PurolatorExpress12PM' => 'Purolator Express 12PM',
            'PurolatorExpress' => 'Purolator Express',
            'PurolatorExpressEvening' => 'Purolator Express Evening',
            'PurolatorExpressEnvelope9AM' => 'Purolator Express Envelope 9AM',
            'PurolatorExpressEnvelope10:30AM' => 'Purolator Express Envelope 10:30AM',
            'PurolatorExpressEnvelope12PM' => 'Purolator Express Envelope 12PM',
            'PurolatorExpressEnvelope' => 'Purolator Express Envelope',
            'PurolatorExpressEnvelopeEvening' => 'Purolator Express Envelope Evening',
            'PurolatorExpressPack9AM' => 'Purolator Express Pack 9AM',
            'PurolatorExpressPack10:30AM' => 'Purolator Express Pack 10:30AM',
            'PurolatorExpressPack12PM' => 'Purolator Express Pack 12PM',
            'PurolatorExpressPack' => 'Purolator Express Pack',
            'PurolatorExpressPackEvening' => 'Purolator Express Pack Evening',
            'PurolatorExpressBox9AM' => 'Purolator Express Box 9AM',
            'PurolatorExpressBox10:30AM' => 'Purolator Express Box 10:30AM',
            'PurolatorExpressBox12PM' => 'Purolator Express Box 12PM',
            'PurolatorExpressBox' => 'Purolator Express Box',
            'PurolatorExpressBoxEvening' => 'Purolator Express Box Evening',
            'PurolatorGround9AM' => 'Purolator Ground 9AM',
            'PurolatorGround10:30AM' => 'Purolator Ground 10:30AM',
            'PurolatorGround' => 'Purolator Ground',
            'PurolatorGroundEvening' => 'Purolator Ground Evening',
            'PurolatorQuickShip' => 'Purolator Quick Ship',
            'PurolatorExpressU.S.9AM' => 'Purolator Express U.S. 9AM',
            'PurolatorExpressU.S.10:30AM' => 'Purolator Express U.S. 10:30AM',
            'PurolatorExpressU.S.12:00' => 'Purolator Express U.S. 12:00',
            'PurolatorExpressU.S.' => 'Purolator Express U.S.',
            'PurolatorExpressU.S.Envelope9AM' => 'Purolator Express U.S. Envelope 9AM',
            'PurolatorExpressU.S.Envelope10:30AM' => 'Purolator Express U.S. Envelope 10:30AM',
            'PurolatorExpressU.S.Envelope12:00' => 'Purolator Express U.S. Envelope 12:00',
            'PurolatorExpressEnvelopeU.S.' => 'Purolator Express Envelope U.S.',
            'PurolatorExpressU.S.Pack9AM' => 'Purolator Express U.S. Pack 9AM',
            'PurolatorExpressU.S.Pack10:30AM' => 'Purolator Express U.S. Pack 10:30AM',
            'PurolatorExpressU.S.Pack12:00' => 'Purolator Express U.S. Pack 12:00',
            'PurolatorExpressPackU.S.' => 'Purolator Express Pack U.S.',
            'PurolatorExpressU.S.Box9AM' => 'Purolator Express U.S. Box 9AM',
            'PurolatorExpressU.S.Box10:30AM' => 'Purolator Express U.S. Box 10:30AM',
            'PurolatorExpressU.S.Box12:00' => 'Purolator Express U.S. Box 12:00',
            'PurolatorExpressBoxU.S.' => 'Purolator Express Box U.S.',
            'PurolatorGroundU.S.' => 'Purolator Ground U.S.',
            'PurolatorExpressInternational9AM' => 'Purolator Express International 9AM',
            'PurolatorExpressInternational10:30AM' => 'Purolator Express International 10:30AM',
            'PurolatorExpressInternational12:00' => 'Purolator Express International 12:00',
            'PurolatorExpressInternational' => 'Purolator Express International',
            'PurolatorExpressInternationalEnvelope9AM' => 'Purolator Express International Envelope 9AM',
            'PurolatorExpressInternationalEnvelope10:30AM' => 'Purolator Express International Envelope 10:30AM',
            'PurolatorExpressInternationalEnvelope12:00' => 'Purolator Express International Envelope 12:00',
            'PurolatorExpressEnvelopeInternational' => 'Purolator Express Envelope International',
            'PurolatorExpressInternationalPack9AM' => 'Purolator Express International Pack 9AM',
            'PurolatorExpressInternationalPack10:30AM' => 'Purolator Express International Pack 10:30AM',
            'PurolatorExpressInternationalPack12:00' => 'Purolator Express International Pack 12:00',
            'PurolatorExpressPackInternational' => 'Purolator Express Pack International',
            'PurolatorExpressInternationalBox9AM' => 'Purolator Express International Box 9AM',
            'PurolatorExpressInternationalBox10:30AM' => 'Purolator Express International Box 10:30AM',
            'PurolatorExpressInternationalBox12:00' => 'Purolator Express International Box 12:00',
            'PurolatorExpressBoxInternational' => 'Purolator Express Box International',
        ];
    }


    // Properties
    // =========================================================================

    protected ?string $clientId = null;
    protected ?string $clientSecret = null;
    protected ?string $apiKey = null;
    protected ?string $accountNumber = null;

    private static array $accessTokenCache = [];


    // Public Methods
    // =========================================================================

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function setClientId(?string $clientId): Purolator
    {
        $this->clientId = $clientId;

        return $this;
    }

    public function getClientSecret(): ?string
    {
        return $this->clientSecret;
    }

    public function setClientSecret(?string $clientSecret): Purolator
    {
        $this->clientSecret = $clientSecret;

        return $this;
    }

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): Purolator
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): Purolator
    {
        $this->accountNumber = $accountNumber;

        return $this;
    }

    /**
     * One estimate request, which returns every service Purolator offers for the shipment at the account's prices.
     * Shipments leave from Canada.
     *
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('clientId', 'clientSecret', 'apiKey', 'accountNumber');

        if ($error = $this->_validateShipment($shipment, Failure::OPERATION_RATES)) {
            return new RateResponse([
                'response' => $error,
            ]);
        }

        $payload = [
            'lineOfBusiness' => 'Courier',
            'outboundShipment' => [
                'billingInformation' => [
                    'billingAccountNumber' => $this->_getAccountNumber(),
                ],
                'senderInformation' => $this->_getRateAddress($shipment->getFrom()),
                'receiverInformation' => $this->_getRateAddress($shipment->getTo()),
                'shipmentInformation' => array_replace($this->_getShipmentInformation($shipment, $this->_getDefaultServiceCode($shipment)), [
                    'showAlternativeServicesIndicator' => true,
                ]),
            ],
        ];

        $request = new Request([
            'endpoint' => 'rate/v1/shipment',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchRates($request, function(Response $response) {
            return $this->_addCarrierErrors($response, Failure::OPERATION_RATES);
        });

        $rates = [];

        foreach ($this->_getEstimates($data) as $estimate) {
            if ($rate = $this->_createRate($estimate)) {
                $rates[] = $rate;
            }
        }

        return new RateResponse([
            'response' => $data,
            'rates' => $rates,
        ]);
    }

    /**
     * Tracks up to 25 numbers in each request. Purolator tracks shipment and package numbers.
     *
     * @throws InvalidRequestException
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('clientId', 'clientSecret', 'apiKey');

        $trackingNumbers = array_values(array_unique(array_filter(array_map(fn($trackingNumber) => str_replace(' ', '', (string)$trackingNumber), $trackingNumbers), fn($trackingNumber) => $trackingNumber !== '')));
        $responses = [];
        $tracking = [];

        foreach (array_chunk($trackingNumbers, self::TRACKING_BATCH_SIZE) as $batch) {
            $request = new Request([
                'endpoint' => 'track/v1/shipment',
                'payload' => [
                    'json' => [
                        'language' => 'en',
                        'search' => array_map(fn($trackingNumber) => ['trackingId' => $trackingNumber], $batch),
                    ],
                ],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_addCarrierErrors($response, Failure::OPERATION_TRACKING);
            });

            $failed = isset($data['__errors']) || isset($data['__failures']);

            foreach ($batch as $trackingNumber) {
                $responses[$trackingNumber] = $data;
                $tracking[] = $this->_createTracking($trackingNumber, $data, $failed);
            }
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates one shipment holding every package, then fetches its label. The PDF has a label for each package, and
     * the shipment's tracking number covers them all.
     *
     * Label options: `printerFormat` (`Regular` for letter-size paper, or `Thermal` for 4x6 labels, which is also
     * chosen by the `size` option `4x6`), `shipmentOptions` (Purolator option IDs and their values, such as
     * `['SaturdayDelivery' => 'true']`), and any other option is merged into the request, such as `shipmentDate` or
     * `outboundShipment.customerReferenceInformation`.
     *
     * @throws InvalidRequestException
     * @throws UnsupportedLabelFormatException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('clientId', 'clientSecret', 'apiKey', 'accountNumber');

        $options = $this->resolveLabelOptions($options);

        if ($error = $this->_validateShipment($shipment, Failure::OPERATION_LABELS)) {
            return new LabelResponse([
                'response' => $error,
            ]);
        }

        // Shippy doesn't send the customs details Purolator needs for shipments that leave Canada
        if ($this->_getCountryCode($shipment->getTo()) !== 'CA') {
            return new LabelResponse([
                'response' => $this->_getConfigurationError(Failure::OPERATION_LABELS, 'Purolator labels are only available for shipments within Canada.'),
            ]);
        }

        $printerFormat = strcasecmp((string)Arr::pull($options, 'printerFormat', 'Regular'), 'Thermal') === 0 ? 'Thermal' : 'Regular';
        $documentType = $printerFormat === 'Thermal' ? 'DomesticBillOfLadingThermal' : 'DomesticBillOfLading';
        $shipmentOptions = Arr::pull($options, 'shipmentOptions', []);

        $shipmentInformation = $this->_getShipmentInformation($shipment, (string)$rate->getServiceCode(), true);

        foreach (is_array($shipmentOptions) ? $shipmentOptions : [] as $optionId => $value) {
            $shipmentInformation['shipmentOptionsInformation'][] = [
                'optionId' => (string)$optionId,
                'optionIdValue' => is_bool($value) ? ($value ? 'true' : 'false') : (string)$value,
            ];
        }

        $accountNumber = $this->_getAccountNumber();

        $payload = [
            'lineOfBusiness' => 'Courier',
            'shipmentDocuments' => [
                'label' => [
                    'outputType' => 'PDF',
                    'printerFormat' => $printerFormat,
                    'responseType' => 'BASE64',
                ],
            ],
            'outboundShipment' => [
                'paymentInformation' => [
                    'registeredAccountNumber' => $accountNumber,
                    'billingAccountNumber' => $accountNumber,
                    'paymentType' => 'SENDER',
                ],
                'pickupType' => 'DROPOFF',
                'senderInformation' => $this->_getAddress($shipment->getFrom()),
                'receiverInformation' => $this->_getAddress($shipment->getTo()),
                'shipmentInformation' => $shipmentInformation,
            ],
        ];

        $payload = array_replace_recursive($payload, $options);

        $request = new Request([
            'endpoint' => 'ship/v1/shipment',
            'payload' => [
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            return $this->_addCarrierErrors($response, Failure::OPERATION_LABELS);
        });

        $trackingNumber = $this->_getPin(Arr::get($data, 'shipmentDetails.shipmentPIN'));

        if ($trackingNumber === '') {
            return new LabelResponse([
                'response' => $data,
            ]);
        }

        // Purolator documents the label in the shipment response, but its sandbox leaves it out, so it's fetched
        // from the documents API when it's missing
        $document = $this->_findDocument($data, $trackingNumber, $documentType);

        if (!$document || !$this->_hasDocumentFile($document)) {
            $request = new Request([
                'endpoint' => 'ship/v1/documents',
                'payload' => [
                    'json' => [
                        'lineOfBusiness' => 'Courier',
                        'documentCriteria' => [
                            [
                                'shipmentPIN' => $trackingNumber,
                                'documentType' => [$documentType],
                            ],
                        ],
                    ],
                ],
            ]);

            $documents = $this->fetchLabels($request, function(Response $response) {
                return $this->_addCarrierErrors($response, Failure::OPERATION_LABELS);
            });

            $data['documents'] = Arr::except($documents, ['__errors', '__failures']);
            $data = $this->mergeResponseErrors($data, $documents, $trackingNumber);
            $document = $this->_findDocument($documents, $trackingNumber, $documentType);
        }

        $labelData = $document ? $this->_getDocumentData($document) : [];

        // The shipment exists even when its label can't be fetched, so its tracking number is kept with the failure
        if (!isset($labelData['content'])) {
            // Without another error to explain it, the document may still be pending
            if (!isset($labelData['__errors']) && !isset($data['__errors'])) {
                $status = trim((string)($document['documentStatus'] ?? ''));
                $labelData = $this->_getCarrierError(Failure::OPERATION_LABELS, 'Purolator has no label for shipment ' . $trackingNumber . ($status !== '' ? ' (' . $status . ').' : '.'));
            }

            return new LabelResponse([
                'response' => $this->mergeResponseErrors($data, $labelData, $trackingNumber),
            ]);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => [
                new Label([
                    'carrier' => $this,
                    'response' => $data,
                    'rate' => $rate,
                    'trackingNumber' => $trackingNumber,
                    'labelId' => $trackingNumber,
                    'labelData' => base64_encode($labelData['content']),
                    'labelMime' => $this->getLabelMime($labelData['contentType'] ?: 'pdf'),
                ]),
            ],
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        $baseUrl = $this->_getBaseUrl();

        return $this->createHttpClient([
            'base_uri' => $baseUrl,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->getAccessToken($baseUrl),
                'x-api-key' => (string)$this->apiKey,
                'Accept' => 'application/json',
            ],
        ]);
    }


    // Protected Methods
    // =========================================================================

    /**
     * Thermal printers take 4x6 labels.
     */
    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        $size = strtolower(str_replace(' ', '', (string)($labelOptions['size'] ?? '')));

        return in_array($size, ['4x6', '4x6in', '6x4', 'thermal'], true) ? ['printerFormat' => 'Thermal'] : [];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['printerFormat'];
    }

    /**
     * An access token from Purolator's authentication API (OAuth2 client credentials), cached until shortly before it
     * expires. Tokens last an hour.
     */
    protected function getAccessToken(string $baseUrl): string
    {
        $cacheKey = md5($baseUrl . '|' . $this->clientId . '|' . $this->apiKey);
        $cachedToken = self::$accessTokenCache[$cacheKey] ?? null;

        if ($cachedToken !== null && ($cachedToken['expiresAt'] ?? 0) > time()) {
            return $cachedToken['token'];
        }

        // A failed token request throws, and is reported as the operation's failure
        $authResponse = Json::decode((string)$this->createHttpClient()
            ->request('POST', $baseUrl . 'auth/v1/token', [
                'auth' => [(string)$this->clientId, (string)$this->clientSecret],
                'headers' => [
                    'x-api-key' => (string)$this->apiKey,
                    'Accept' => 'application/json',
                ],
                'json' => [
                    'grant_type' => 'client_credentials',
                ],
            ])->getBody());

        $accessToken = is_array($authResponse) ? trim((string)($authResponse['access_token'] ?? '')) : '';

        if ($accessToken === '') {
            throw new RuntimeException('Purolator didn’t return an access token.');
        }

        $ttl = max(60, (int)($authResponse['expires_in'] ?? 3600) - 60);

        self::$accessTokenCache[$cacheKey] = [
            'token' => $accessToken,
            'expiresAt' => time() + $ttl,
        ];

        return $accessToken;
    }


    // Private Methods
    // =========================================================================

    private function _getBaseUrl(): string
    {
        return $this->isProduction() ? 'https://shipapi.purolator.com/' : 'https://shipapi-sandbox.purolator.com/';
    }

    /**
     * Purolator ships from Canada, and Shippy needs at least one package.
     */
    private function _validateShipment(Shipment $shipment, string $operation): ?array
    {
        if ($this->_getCountryCode($shipment->getFrom()) !== 'CA') {
            return $this->_getConfigurationError($operation, 'Purolator only ships from addresses in Canada.');
        }

        if ($this->_getCountryCode($shipment->getTo()) === '') {
            return $this->_getConfigurationError($operation, 'Purolator needs the destination country.');
        }

        if (!$shipment->getPackages()) {
            return $this->_getConfigurationError($operation, 'Purolator needs at least one package.');
        }

        return null;
    }

    private function _getConfigurationError(string $operation, string $message): array
    {
        return [
            '__errors' => [$message],
            '__failures' => [
                $this->createFailure($operation, [
                    'category' => Failure::CATEGORY_CONFIGURATION,
                    'message' => $message,
                ]),
            ],
        ];
    }

    private function _getCarrierError(string $operation, string $message): array
    {
        return [
            '__errors' => [$message],
            '__failures' => [
                $this->createFailure($operation, [
                    'category' => Failure::CATEGORY_CARRIER,
                    'message' => $message,
                ]),
            ],
        ];
    }

    /**
     * Account numbers are digits only.
     */
    private function _getAccountNumber(): string
    {
        return preg_replace('/\s+/', '', (string)$this->accountNumber);
    }

    /**
     * An estimate names one service and returns the others as alternatives. Express reaches every destination in
     * its region, so it's asked for unless the allowed services name another.
     */
    private function _getDefaultServiceCode(Shipment $shipment): string
    {
        $countryCode = $this->_getCountryCode($shipment->getTo());

        $serviceCode = match ($countryCode) {
            'CA' => 'PurolatorExpress',
            'US' => 'PurolatorExpressU.S.',
            default => 'PurolatorExpressInternational',
        };

        $allowedServiceCodes = array_map('strval', $this->getAllowedServiceCodes());

        if (!$allowedServiceCodes || in_array($serviceCode, $allowedServiceCodes, true)) {
            return $serviceCode;
        }

        $region = static fn(string $code): string => match (true) {
            str_contains($code, 'U.S.') => 'US',
            str_contains($code, 'International') => 'INTL',
            default => 'CA',
        };

        $destinationRegion = match ($countryCode) {
            'CA' => 'CA',
            'US' => 'US',
            default => 'INTL',
        };

        foreach ($allowedServiceCodes as $allowedServiceCode) {
            if (array_key_exists($allowedServiceCode, self::getServiceCodes()) && $region($allowedServiceCode) === $destinationRegion) {
                return $allowedServiceCode;
            }
        }

        return $serviceCode;
    }

    /**
     * The estimate's address. It takes no contact name or phone number.
     */
    private function _getRateAddress(Address $address): array
    {
        $companyName = trim($address->getCompanyName()) ?: trim($address->getFullName());

        return array_filter([
            'companyName' => $companyName,
            'streetAddress' => $this->_getStreetLines($address),
            'city' => trim($address->getCity()),
            'provinceStateCode' => strtoupper(trim($address->getStateProvince())),
            'country' => $this->_getCountryCode($address),
            'postalZipCode' => $this->_getPostalCode($address),
        ], fn($value) => $value !== '' && $value !== []);
    }

    /**
     * A shipping address. The company is printed first, with the person as the attention line.
     */
    private function _getAddress(Address $address): array
    {
        $fullName = trim($address->getFullName());
        $companyName = trim($address->getCompanyName());

        return array_filter([
            'companyName' => $companyName ?: $fullName,
            'attentionTo' => $companyName !== '' ? $fullName : '',
            'streetAddress' => $this->_getStreetLines($address),
            'city' => trim($address->getCity()),
            'provinceStateCode' => strtoupper(trim($address->getStateProvince())),
            'country' => $this->_getCountryCode($address),
            'postalZipCode' => $this->_getPostalCode($address),
            'phoneNumber' => $this->_getPhone($address->getPhone()),
        ], fn($value) => $value !== '' && $value !== []);
    }

    /**
     * Street lines as plain strings. Purolator's estimate schema shows them as objects, but its API takes strings.
     */
    private function _getStreetLines(Address $address): array
    {
        return array_values(array_filter([
            trim($address->getStreet1()),
            trim($address->getStreet2()),
            trim($address->getStreet3()),
        ], fn($line) => $line !== ''));
    }

    /**
     * Canadian postal codes are sent in capitals without their space.
     */
    private function _getPostalCode(Address $address): string
    {
        $postalCode = strtoupper(trim($address->getPostalCode()));

        if ($this->_getCountryCode($address) === 'CA') {
            return preg_replace('/[^A-Z0-9]/', '', $postalCode);
        }

        return $postalCode;
    }

    private function _getCountryCode(Address $address): string
    {
        return strtoupper(trim($address->getCountryCode()));
    }

    /**
     * Phone numbers are sent as digits, without the North American country code.
     */
    private function _getPhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            return substr($digits, 1);
        }

        return $digits;
    }

    /**
     * The shipment's packages in pounds and inches. Purolator bills decimal weights and dimensions rounded up to the
     * next whole unit, so they're sent rounded up, and the total weight is the sum of the package weights.
     */
    private function _getShipmentInformation(Shipment $shipment, string $serviceCode, bool $forLabel = false): array
    {
        $packages = array_values($shipment->getPackagesForCarrier($this));

        $packageInformation = array_map(function(Package $package) use ($forLabel) {
            $information = array_filter([
                'packageWeight' => max(1, (int)ceil(round((float)$package->getWeight(4), 2))),
                'packageLength' => (int)ceil(round((float)$package->getLength(4), 2)),
                'packageWidth' => (int)ceil(round((float)$package->getWidth(4), 2)),
                'packageHeight' => (int)ceil(round((float)$package->getHeight(4), 2)),
            ]);

            // References are printed on the label, and Purolator rejects a slash in them
            $reference = trim(str_replace('/', '-', $package->getReference()));

            if ($forLabel && $reference !== '') {
                $information['packageReference1'] = $reference;
            }

            return $information;
        }, $packages);

        $information = [
            'serviceId' => $serviceCode,
            'unitOfMeasurement' => 'IMPERIAL',
            'totalWeight' => array_sum(array_column($packageInformation, 'packageWeight')),
            'totalPackages' => count($packageInformation),
            'packageInformation' => $packageInformation,
        ];

        if ($forLabel) {
            $description = trim(implode(', ', array_unique(array_filter(array_map(fn(Package $package) => trim($package->getDescription()), $packages)))));

            if ($description !== '') {
                $information = array_merge(['descriptionOfGoods' => $description], $information);
            }
        }

        return $information;
    }

    /**
     * Each estimate, unwrapped. Purolator's API wraps each estimate in a `shipmentEstimate` object.
     */
    private function _getEstimates(array $data): array
    {
        $estimates = [];
        $items = Arr::get($data, 'outboundShipmentEstimates', []);

        foreach (is_array($items) ? $items : [] as $item) {
            $estimate = is_array($item) ? ($item['shipmentEstimate'] ?? $item) : null;

            if (is_array($estimate)) {
                $estimates[] = $estimate;
            }
        }

        return $estimates;
    }

    /**
     * A rate from an estimate. Totals include fuel, options and Canadian sales taxes, in Canadian dollars.
     */
    private function _createRate(array $estimate): ?Rate
    {
        $serviceCode = trim((string)Arr::get($estimate, 'serviceId', ''));
        $total = Arr::get($estimate, 'totalPrice');

        if ($serviceCode === '' || !is_numeric($total)) {
            return null;
        }

        $allowedServiceCodes = array_map('strval', $this->getAllowedServiceCodes());

        if ($allowedServiceCodes && !in_array($serviceCode, $allowedServiceCodes, true)) {
            return null;
        }

        $transitDays = (int)Arr::get($estimate, 'estimatedTransitDays', 0);
        $deliveryDate = trim((string)Arr::get($estimate, 'expectedDeliveryDate', ''));

        return new Rate([
            'carrier' => $this,
            'response' => $estimate,
            'serviceName' => self::getServiceCodes()[$serviceCode] ?? $serviceCode,
            'serviceCode' => $serviceCode,
            'rate' => round((float)$total, 2),
            'currency' => 'CAD',
            'deliveryDays' => $transitDays > 0 ? $transitDays : null,
            'deliveryDate' => $deliveryDate !== '' ? $deliveryDate : null,
        ]);
    }

    /**
     * A tracking number as a string. Purolator documents it as a string, and its API also sends it as a number or a
     * `{value}` object.
     */
    private function _getPin(mixed $pin): string
    {
        if (is_array($pin)) {
            $pin = $pin['value'] ?? $pin['Value'] ?? Arr::get($pin, 'PIN.value') ?? '';
        }

        if (is_float($pin)) {
            $pin = number_format($pin, 0, '.', '');
        }

        return is_scalar($pin) ? trim((string)$pin) : '';
    }

    /**
     * The document of a type for a shipment, from a shipment or documents response.
     */
    private function _findDocument(array $data, string $trackingNumber, string $documentType): ?array
    {
        $shipments = Arr::get($data, 'shipmentDocuments', []);

        foreach (is_array($shipments) ? $shipments : [] as $shipmentDocuments) {
            if (!is_array($shipmentDocuments)) {
                continue;
            }

            $pin = $this->_getPin($shipmentDocuments['shipmentPIN'] ?? '');

            if ($pin !== '' && $pin !== $trackingNumber) {
                continue;
            }

            foreach ((array)($shipmentDocuments['documents'] ?? []) as $document) {
                if (is_array($document) && strcasecmp((string)($document['documentType'] ?? ''), $documentType) === 0) {
                    return $document;
                }
            }
        }

        return null;
    }

    /**
     * A document without its data or URL isn't ready yet.
     */
    private function _hasDocumentFile(array $document): bool
    {
        return trim((string)($document['data'] ?? '')) !== '' || trim((string)($document['url'] ?? '')) !== '';
    }

    /**
     * The label file from a document, which Purolator sends as Base64 data or a URL.
     *
     * @return array The file's `content` and `contentType`, or its `__errors` and `__failures`
     */
    private function _getDocumentData(array $document): array
    {
        $data = trim((string)($document['data'] ?? ''));

        if ($data !== '') {
            $content = base64_decode($data, true);

            if ($content === false || $content === '') {
                return $this->_getCarrierError(Failure::OPERATION_LABELS, 'Purolator returned a label that isn’t valid Base64.');
            }

            return [
                'content' => $content,
                'contentType' => 'application/pdf',
            ];
        }

        $url = trim((string)($document['url'] ?? ''));

        if ($url === '') {
            return [];
        }

        // The URL is a download link, so it's fetched without the API's credentials
        return $this->fetchLabelFile(new Request([
            'method' => 'GET',
            'endpoint' => $url,
            'httpClient' => $this->createHttpClient(),
        ]));
    }

    /**
     * A tracking result for one number. Purolator lists each number it found in `searchResult`, pointing at a
     * shipment and package, and sends each shipment's packages with their events.
     */
    private function _createTracking(string $trackingNumber, array $data, bool $failed): Tracking
    {
        $result = null;

        foreach ((array)Arr::get($data, 'searchResult', []) as $item) {
            if (is_array($item) && str_replace(' ', '', $this->_getPin($item['trackingId'] ?? Arr::get($item, 'pin.trackingId') ?? '')) === $trackingNumber) {
                $result = $item;

                break;
            }
        }

        [$shipmentData, $package] = $this->_findTrackedShipment($trackingNumber, $data, $result);

        if (!$shipmentData) {
            $resultStatus = strtoupper(trim((string)Arr::get($result ?? [], 'status', '')));

            $status = match (true) {
                $failed && !$result => Tracking::STATUS_UNKNOWN,
                $resultStatus === 'FOUND' => Tracking::STATUS_PRE_TRANSIT,
                default => Tracking::STATUS_NOT_FOUND,
            };

            $errors = $this->_getErrorMessages((array)Arr::get($result ?? [], 'errors', []));

            return new Tracking([
                'carrier' => $this,
                'response' => $result ?? [],
                'trackingNumber' => $trackingNumber,
                'status' => $status,
                'statusDetail' => $errors ? implode(' ', $errors) : ($status === Tracking::STATUS_NOT_FOUND ? 'No tracking information found.' : null),
                'details' => [],
            ]);
        }

        $events = $this->_sortEventsNewestFirst($package ? ($package['events'] ?? []) : array_merge(...array_map(fn($item) => is_array($item) ? (array)($item['events'] ?? []) : [], (array)($shipmentData['package'] ?? []))));
        $statusSource = $package['status'] ?? $shipmentData['status'] ?? [];
        $delivery = $this->_getDeliveryDetails($shipmentData, $package);

        $statusDescription = trim((string)Arr::get(is_array($statusSource) ? $statusSource : [], 'description', ''));
        $statusCode = strtoupper(trim((string)Arr::get(is_array($statusSource) ? $statusSource : [], 'code', '')));

        $status = $this->_mapTrackingStatus($statusCode, $statusDescription, $events, $delivery);

        return new Tracking([
            'carrier' => $this,
            'response' => $shipmentData,
            'trackingNumber' => $trackingNumber,
            'status' => $status,
            'statusDetail' => $statusDescription ?: (isset($events[0]) ? trim((string)($events[0]['description'] ?? '')) : null) ?: null,
            'estimatedDelivery' => trim((string)Arr::get($package ?? [], 'estimatedDeliveryDate', '')) ?: null,
            'signedBy' => trim((string)Arr::get($delivery, 'name', '')) ?: null,
            'details' => array_map(function(array $event) {
                $description = trim((string)($event['description'] ?? ''));

                return new TrackingDetail([
                    'description' => $description,
                    'location' => $this->_getEventLocation($event) ?: null,
                    'status' => $this->_mapTrackingStatus('', $description, [$event], []),
                    'date' => trim((string)($event['dateTime'] ?? '')) ?: null,
                ]);
            }, $events),
        ]);
    }

    /**
     * The shipment, and the package when the number is a package's, that a tracking number points at.
     */
    private function _findTrackedShipment(string $trackingNumber, array $data, ?array $result): array
    {
        $shipments = array_values(array_filter((array)Arr::get($data, 'shipment', []), 'is_array'));

        // The spec nests the shipment inside each search result instead
        if (!$shipments && is_array(Arr::get($result ?? [], 'pin.shipment'))) {
            $shipments = [Arr::get($result, 'pin.shipment')];
        }

        $shipment = null;
        $index = Arr::get($result ?? [], 'shipmentIndex');

        foreach ($shipments as $position => $candidate) {
            if ($this->_getPin($candidate['shipmentPin'] ?? '') === $trackingNumber) {
                $shipment = $candidate;

                break;
            }

            foreach ((array)($candidate['package'] ?? []) as $package) {
                if (is_array($package) && $this->_getPin($package['pin'] ?? '') === $trackingNumber) {
                    return [$candidate, $package];
                }
            }

            if ($shipment === null && is_numeric($index) && ((int)$index === (int)($candidate['id'] ?? $position))) {
                $shipment = $candidate;
            }
        }

        if (!$shipment) {
            return [null, null];
        }

        $packages = array_values(array_filter((array)($shipment['package'] ?? []), 'is_array'));

        // A shipment number tracks the whole shipment, which is its only package when it has one
        return [$shipment, count($packages) === 1 ? $packages[0] : null];
    }

    /**
     * The delivery details, which are set once a package is delivered. A shipment is delivered when all its packages
     * are.
     */
    private function _getDeliveryDetails(array $shipment, ?array $package): array
    {
        $packages = $package ? [$package] : array_values(array_filter((array)($shipment['package'] ?? []), 'is_array'));
        $details = [];

        foreach ($packages as $item) {
            $delivery = Arr::get($item, 'details.deliveryDetails', []);

            if (!is_array($delivery) || trim((string)($delivery['deliveryDateTime'] ?? '')) === '') {
                return [];
            }

            $details = $details ?: $delivery;
        }

        return $details;
    }

    private function _sortEventsNewestFirst(mixed $events): array
    {
        $events = array_values(array_filter(is_array($events) ? $events : [], 'is_array'));
        $timestamps = array_map(fn(array $event) => strtotime((string)($event['dateTime'] ?? '')) ?: 0, $events);
        $keys = array_keys($events);

        usort($keys, fn($a, $b) => [$timestamps[$b], $a] <=> [$timestamps[$a], $b]);

        return array_map(fn($key) => $events[$key], $keys);
    }

    private function _getEventLocation(array $event): string
    {
        $location = $event['location'] ?? [];

        if (!is_array($location)) {
            return '';
        }

        return trim(implode(' ', array_filter([
            trim((string)($location['city'] ?? '')),
            trim((string)($location['provinceState'] ?? '')),
        ])));
    }

    /**
     * Purolator's status codes aren't documented apart from `OFD` (out for delivery), so the status also comes from
     * its description and the delivery details.
     */
    private function _mapTrackingStatus(string $code, string $description, array $events, array $delivery): string
    {
        $text = strtolower($description);

        return match (true) {
            $delivery !== [] => Tracking::STATUS_DELIVERED,
            $code === 'OFD' || str_contains($text, 'out for delivery') || str_contains($text, 'on vehicle for delivery') => Tracking::STATUS_OUT_FOR_DELIVERY,
            str_contains($text, 'return') && str_contains($text, 'sender') => Tracking::STATUS_RETURN_TO_SENDER,
            str_contains($text, 'ready for pickup') || str_contains($text, 'available for pickup') || str_contains($text, 'held for pickup') => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            str_starts_with($text, 'delivered') || $code === 'DEL' => Tracking::STATUS_DELIVERED,
            str_contains($text, 'attempt') || str_contains($text, 'unable to deliver') || str_contains($text, 'exception') => Tracking::STATUS_FAILURE,
            str_contains($text, 'cancel') || str_contains($text, 'void') => Tracking::STATUS_CANCELLED,
            str_contains($text, 'created') || str_contains($text, 'information received') || str_contains($text, 'new tracking number') => Tracking::STATUS_PRE_TRANSIT,
            $events !== [] => Tracking::STATUS_IN_TRANSIT,
            default => Tracking::STATUS_PRE_TRANSIT,
        };
    }

    /**
     * Purolator wraps each error in an `error` object, though some of its APIs send them unwrapped. API gateway
     * errors, such as a refused key, are a `message`.
     */
    private function _addCarrierErrors(Response $response, string $operation): array
    {
        $data = $response->json();
        $messages = $this->_getErrorMessages((array)Arr::get($data, 'errors', []));

        // An unsuccessful request without Purolator's errors may still say why
        if (!$messages && $response->getErrorMessage()) {
            $message = Arr::get($data, 'message', Arr::get($data, 'Message', Arr::get($data, 'error_description')));

            if (is_string($message) && trim($message) !== '') {
                $messages[] = trim($message);
            }
        }

        foreach ($messages as $message) {
            $data['__errors'][] = $message;

            $data['__failures'][] = $this->createFailure($operation, [
                'category' => Failure::CATEGORY_CARRIER,
                'message' => $message,
                'statusCode' => $response->getResponse() ? $response->getStatusCode() : null,
            ]);
        }

        return $data;
    }

    private function _getErrorMessages(array $errors): array
    {
        $messages = [];

        foreach ($errors as $error) {
            if (!is_array($error)) {
                continue;
            }

            $error = is_array($error['error'] ?? null) ? $error['error'] : $error;
            $code = trim((string)($error['code'] ?? ''));
            $description = trim((string)($error['description'] ?? ''));

            if ($description !== '' || $code !== '') {
                $messages[] = $code !== '' && $description !== '' ? $code . ': ' . $description : ($description ?: $code);
            }
        }

        return $messages;
    }
}
