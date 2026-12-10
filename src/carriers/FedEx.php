<?php
namespace verbb\shippy\carriers;

use Illuminate\Support\Arr;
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

class FedEx extends AbstractCarrier
{
    // Constants
    // =========================================================================

    public const RATE_TYPE_ACCOUNT = 'ACCOUNT';
    public const RATE_TYPE_LIST = 'LIST';

    // FedEx tracks at most 30 numbers in each request
    public const TRACKING_NUMBERS_PER_REQUEST = 30;

    // FedEx's limit for a commodity description
    public const COMMODITY_DESCRIPTION_LENGTH = 450;


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'FedEx';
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
        return [Label::FORMAT_PDF, Label::FORMAT_PNG, Label::FORMAT_ZPL, Label::FORMAT_EPL2];
    }

    public static function isDomestic(Shipment $shipment): bool
    {
        return $shipment->getTo()->getCountryCode() === $shipment->getFrom()->getCountryCode();
    }
    
    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return "https://www.fedex.com/fedextrack/?trknbr={$trackingNumber}";
    }

    public static function getServiceCodes(): array
    {
        return [
            'US' => [
                'FEDEX_1_DAY_FREIGHT' => 'FedEx 1 Day Freight',
                'FEDEX_2_DAY' => 'FedEx 2 Day',
                'FEDEX_2_DAY_AM' => 'FedEx 2 Day AM',
                'FEDEX_2_DAY_FREIGHT' => 'FedEx 2 DAY Freight',
                'FEDEX_3_DAY_FREIGHT' => 'FedEx 3 Day Freight',
                'FEDEX_EXPRESS_SAVER' => 'FedEx Express Saver',
                'FEDEX_FIRST_FREIGHT' => 'FedEx First Freight',
                'FEDEX_FREIGHT_ECONOMY' => 'FedEx Freight Economy',
                'FEDEX_FREIGHT_PRIORITY' => 'FedEx Freight Priority',
                'FEDEX_GROUND' => 'FedEx Ground',
                'FEDEX_GROUND_ECONOMY' => 'FedEx Ground Economy',
                'FIRST_OVERNIGHT' => 'FedEx First Overnight',
                'FEDEX_FIRST_OVERNIGHT' => 'FedEx First Overnight',
                'PRIORITY_OVERNIGHT' => 'FedEx Priority Overnight',
                'FEDEX_PRIORITY_OVERNIGHT' => 'FedEx Priority Overnight',
                'STANDARD_OVERNIGHT' => 'FedEx Standard Overnight',
                'FEDEX_STANDARD_OVERNIGHT' => 'FedEx Standard Overnight',
                'GROUND_HOME_DELIVERY' => 'FedEx Ground Home Delivery',
                'FEDEX_GROUND_HOME_DELIVERY' => 'FedEx Ground Home Delivery',
                'FEDEX_HOME_DELIVERY' => 'FedEx Home Delivery',
                'SAME_DAY' => 'FedEx Same Day',
                'FEDEX_SAME_DAY' => 'FedEx Same Day',
                'SAME_DAY_CITY' => 'FedEx Same Day City',
                'FEDEX_SAME_DAY_CITY' => 'FedEx Same Day City',
                'SMART_POST' => 'FedEx Smart Post',
                'FEDEX_SMART_POST' => 'FedEx Smart Post',
                'FEDEX_FIRST' => 'FedEx First',
                'FEDEX_PRIORITY' => 'FedEx Priority',
                'FEDEX_PRIORITY_EXPRESS' => 'FedEx Priority Express',
                'FEDEX_ECONOMY_SELECT' => 'FedEx Economy',
                'FEDEX_REGIONAL_ECONOMY' => 'FedEx Regional Economy',
                'FEDEX_FIRST_OVERNIGHT_EXTRA_HOURS' => 'First Overnight EH',
                'FEDEX_PRIORITY_OVERNIGHT_EXTRA_HOURS' => 'Priority Overnight EH',
                'FEDEX_STANDARD_OVERNIGHT_EXTRA_HOURS' => 'Standard Overnight EH',
            ],
            'UK' => [
                'FEDEX_DISTANCE_DEFERRED' => 'FedEx Distance Deferred',
                'FEDEX_NEXT_DAY_EARLY_MORNING' => 'FedEx Next Day Early Morning',
                'FEDEX_NEXT_DAY_MID_MORNING' => 'FedEx Next Day Mid Morning',
                'FEDEX_NEXT_DAY_AFTERNOON' => 'FedEx Next Day Afternoon',
                'FEDEX_NEXT_DAY_END_OF_DAY' => 'FedEx Next Day End of Day',
                'FEDEX_NEXT_DAY_FREIGHT' => 'FedEx Next Day Freight',
            ],
            'international' => [ // International
                'INTERNATIONAL_ECONOMY' => 'FedEx International Economy',
                'FEDEX_INTERNATIONAL_ECONOMY' => 'FedEx International Economy',
                'INTERNATIONAL_ECONOMY_FREIGHT' => 'FedEx International Economy Freight',
                'FEDEX_INTERNATIONAL_ECONOMY_FREIGHT' => 'FedEx International Economy Freight',
                'INTERNATIONAL_ECONOMY_DISTRIBUTION' => 'FedEx International Economy Distribution',
                'FEDEX_INTERNATIONAL_ECONOMY_DISTRIBUTION' => 'FedEx International Economy Distribution',
                'INTERNATIONAL_FIRST' => 'FedEx International First',
                'FEDEX_INTERNATIONAL_FIRST' => 'FedEx International First',
                'INTERNATIONAL_PRIORITY' => 'FedEx International Priority',
                'FEDEX_INTERNATIONAL_PRIORITY' => 'FedEx International Priority',
                'INTERNATIONAL_PRIORITY_FREIGHT' => 'FedEx International Priority Freight',
                'FEDEX_INTERNATIONAL_PRIORITY_FREIGHT' => 'FedEx International Priority Freight',
                'INTERNATIONAL_PRIORITY_DISTRIBUTION' => 'FedEx International Priority Distribution',
                'FEDEX_INTERNATIONAL_PRIORITY_DISTRIBUTION' => 'FedEx International Priority Distribution',
                'INTERNATIONAL_PRIORITY_EXPRESS' => 'FedEx International Priority Express',
                'FEDEX_INTERNATIONAL_PRIORITY_EXPRESS' => 'FedEx International Priority Express',
                'EUROPE_FIRST_INTERNATIONAL_PRIORITY' => 'FedEx Europe First International Priority',
                'FEDEX_EUROPE_FIRST_INTERNATIONAL_PRIORITY' => 'FedEx Europe First International Priority',
                'INTERNATIONAL_DISTRIBUTION_FREIGHT' => 'FedEx International Distribution',
                'FEDEX_INTERNATIONAL_DISTRIBUTION_FREIGHT' => 'FedEx International Distribution',
                'FEDEX_INTERNATIONAL_CONNECT_PLUS' => 'FedEx International Connect Plus',
            ],
        ];
    }


    // Properties
    // =========================================================================

    protected ?string $clientId = null;
    protected ?string $clientSecret = null;
    protected ?string $accountNumber = null;
    protected ?string $pickupType = 'DROPOFF_AT_FEDEX_LOCATION';
    protected ?string $packagingType = 'YOUR_PACKAGING';
    protected ?int $insuranceAmount = null;
    protected string $rateType = self::RATE_TYPE_ACCOUNT;
    protected ?string $trackingClientId = null;
    protected ?string $trackingClientSecret = null;

    private static array $accessTokenCache = [];


    // Public Methods
    // =========================================================================

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function setClientId(?string $clientId): FedEx
    {
        $this->clientId = $clientId;
        return $this;
    }

    public function getClientSecret(): ?string
    {
        return $this->clientSecret;
    }

    public function setClientSecret(?string $clientSecret): FedEx
    {
        $this->clientSecret = $clientSecret;
        return $this;
    }

    public function getAccountNumber(): ?string
    {
        return $this->accountNumber;
    }

    public function setAccountNumber(?string $accountNumber): FedEx
    {
        $this->accountNumber = $accountNumber;
        return $this;
    }

    public function getPickupType(): ?string
    {
        return $this->pickupType;
    }

    public function setPickupType(?string $pickupType): FedEx
    {
        $this->pickupType = $pickupType;
        return $this;
    }

    public function getPackagingType(): ?string
    {
        return $this->packagingType;
    }

    public function setPackagingType(?string $packagingType): FedEx
    {
        $this->packagingType = $packagingType;
        return $this;
    }

    public function getInsuranceAmount(): ?int
    {
        return $this->insuranceAmount;
    }

    public function setInsuranceAmount(?int $insuranceAmount): FedEx
    {
        $this->insuranceAmount = $insuranceAmount;
        return $this;
    }

    public function getRateType(): string
    {
        return $this->rateType;
    }

    public function setRateType(?string $rateType): FedEx
    {
        $this->rateType = strtoupper((string)$rateType) === self::RATE_TYPE_LIST ? self::RATE_TYPE_LIST : self::RATE_TYPE_ACCOUNT;
        return $this;
    }

    public function getTrackingClientId(): ?string
    {
        return $this->trackingClientId;
    }

    public function setTrackingClientId(?string $trackingClientId): FedEx
    {
        $this->trackingClientId = $trackingClientId;
        return $this;
    }

    public function getTrackingClientSecret(): ?string
    {
        return $this->trackingClientSecret;
    }

    public function setTrackingClientSecret(?string $trackingClientSecret): FedEx
    {
        $this->trackingClientSecret = $trackingClientSecret;
        return $this;
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('clientId', 'clientSecret', 'accountNumber');

        $request = $this->getRequest($shipment);

        $data = $this->fetchRates($request, function(Response $response) {
            return $response->json();
        });

        $rates = [];

        foreach (Arr::get($data, 'output.rateReplyDetails', []) as $shippingRate) {
            $ratedShipmentDetail = $this->_getRatedShipmentDetail(Arr::get($shippingRate, 'ratedShipmentDetails', []));
            $rate = Arr::get($ratedShipmentDetail, 'totalNetCharge');
            $currency = Arr::get($ratedShipmentDetail, 'shipmentRateDetail.currency');

            $serviceCode = Arr::get($shippingRate, 'serviceType');
            $serviceRegion = Arr::get(self::getServiceCodes(), $shipment->getFrom()->getCountryCode(), Arr::get(self::getServiceCodes(), 'international'));
            $serviceName = Arr::get($serviceRegion, $serviceCode) ?: Arr::get($shippingRate, 'serviceName', '');

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $shippingRate,
                'serviceName' => $serviceName,
                'serviceCode' => $serviceCode,
                'rate' => $rate,
                'currency' => $currency,
                'deliveryDate' => Arr::get($shippingRate, 'commit.dateDetail.dayFormat'),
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
        // Tracking can use the keys of a separate FedEx project, as FedEx only offers its Track API in its own project
        if ($this->trackingClientId !== null) {
            $this->validate('trackingClientId', 'trackingClientSecret');
        } else {
            $this->validate('clientId', 'clientSecret');
        }

        $tracking = [];
        $responses = [];

        $trackingNumbers = array_map(fn($trackingNumber) => str_replace(' ', '', (string)$trackingNumber), $trackingNumbers);

        foreach (array_chunk($trackingNumbers, self::TRACKING_NUMBERS_PER_REQUEST) as $chunk) {
            $request = new Request([
                'endpoint' => 'track/v1/trackingnumbers',
                'payload' => [
                    'json' => [
                        'includeDetailedScans' => true,
                        'trackingInfo' => array_map(function($trackingNumber) {
                            return [
                                'trackingNumberInfo' => [
                                    'trackingNumber' => $trackingNumber,
                                ],
                            ];
                        }, $chunk),
                    ],
                ],
            ]);

            if ($this->trackingClientId !== null) {
                $request->setHttpClient($this->_createApiClient($this->trackingClientId, (string)$this->trackingClientSecret));
            }

            $data = $this->fetchTracking($request, function(Response $response) {
                return $response->json();
            });

            foreach (Arr::get($data, 'output.completeTrackResults', []) as $result) {
                $trackingNumber = (string)Arr::get($result, 'trackingNumber', '');

                // Unknown or invalid numbers are reported on their result, not as a failed request
                if ($error = Arr::get($result, 'trackResults.0.error')) {
                    $code = (string)Arr::get($error, 'code', '');
                    $message = implode(': ', array_filter([$trackingNumber, $code, Arr::get($error, 'message')]));

                    $data = $this->mergeResponseErrors($data, [
                        '__errors' => [$message],
                        '__failures' => [
                            $this->createFailure(Failure::OPERATION_TRACKING, [
                                'category' => Failure::CATEGORY_CARRIER,
                                'message' => $message,
                                'code' => $code ?: null,
                            ]),
                        ],
                    ], $trackingNumber);

                    $tracking[] = new Tracking([
                        'carrier' => $this,
                        'response' => $result,
                        'trackingNumber' => $trackingNumber,
                        'status' => str_contains($code, 'NOTFOUND') ? Tracking::STATUS_NOT_FOUND : Tracking::STATUS_ERROR,
                        'statusDetail' => implode(': ', array_filter([$code, Arr::get($error, 'message')])),
                        'errors' => [$message],
                        'details' => [],
                    ]);

                    continue;
                }

                $statusDetail = Arr::get($result, 'trackResults.0.latestStatusDetail.description', '');

                // The derived code is FedEx's simplified status, for codes that aren't mapped
                $status = $this->_mapTrackingStatus((string)Arr::get($result, 'trackResults.0.latestStatusDetail.code', ''));

                if ($status === Tracking::STATUS_UNKNOWN) {
                    $status = $this->_mapTrackingStatus((string)Arr::get($result, 'trackResults.0.latestStatusDetail.derivedCode', ''));
                }

                // Extract estimated delivery date from dateAndTimes array
                $estimatedDelivery = null;
                $dateAndTimes = Arr::get($result, 'trackResults.0.dateAndTimes', []);
                foreach ($dateAndTimes as $dateTime) {
                    if (Arr::get($dateTime, 'type') === 'ESTIMATED_DELIVERY') {
                        $estimatedDelivery = Arr::get($dateTime, 'dateTime');
                        break;
                    }
                }

                $signedBy = Arr::get($result, 'trackResults.0.deliveryDetails.receivedByName', null);

                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => $result,
                    'trackingNumber' => $trackingNumber,
                    'status' => $status,
                    'statusDetail' => $statusDetail,
                    'estimatedDelivery' => $estimatedDelivery,
                    'signedBy' => $signedBy,
                    'details' => array_map(function($detail) {
                        $location = array_filter([
                            Arr::get($detail, 'scanLocation.city', ''),
                            Arr::get($detail, 'scanLocation.postalCode', ''),
                            Arr::get($detail, 'scanLocation.stateOrProvinceCode', ''),
                            Arr::get($detail, 'scanLocation.countryName', ''),
                        ]);

                        return new TrackingDetail([
                            'location' => implode(' ', $location),
                            'description' => Arr::get($detail, 'eventDescription', ''),
                            'date' => Arr::get($detail, 'date', ''),
                            'status' => $this->_mapTrackingStatus((string)Arr::get($detail, 'eventType', '')),
                        ]);
                    }, Arr::get($result, 'trackResults.0.scanEvents', [])),
                ]);
            }

            $responses[] = $data;
        }

        // The response is the last request's, as it has always been, with every request's errors
        $data = Arr::except($responses ? end($responses) : [], ['__errors', '__failures']);

        foreach ($responses as $response) {
            $data = $this->mergeResponseErrors($data, $response);
        }

        return new TrackingResponse([
            'response' => $data,
            'tracking' => $tracking,
        ]);
    }

    /**
     * @throws InvalidRequestException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('clientId', 'clientSecret', 'accountNumber');
        $options = $this->resolveLabelOptions($options);

        $labelRequest = $this->getLabelRequest($shipment, $rate, $options);

        $data = $this->fetchLabels($labelRequest, function(Response $response) {
            return $response->json();
        });

        // Labels come first, as they can add errors to the response
        $labels = $this->getLabelsFromResponse($data, $rate, $options);

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        return $this->_createApiClient((string)$this->clientId, (string)$this->clientSecret);
    }

    protected function getAccessToken(string $url): string
    {
        return $this->_getAccessToken($url, (string)$this->clientId, (string)$this->clientSecret);
    }


    // Protected Methods
    // =========================================================================

    /**
     * Returns a label for each package in a Ship API response, from parcel and freight shipments alike. A shipment
     * FedEx created without a label, or is still processing, is reported as an error on the response data.
     */
    protected function getLabelsFromResponse(array &$data, Rate $rate, array $options = []): array
    {
        $labels = [];

        // FedEx processes large shipments in the background when they're allowed to be, which Shippy can't wait for
        if (($jobId = Arr::get($data, 'output.jobId')) && !Arr::get($data, 'output.transactionShipments')) {
            $data = $this->mergeResponseErrors($data, ['__errors' => [static::getName() . " is processing the shipment in the background (job {$jobId}), so no labels were returned."]]);
        }

        foreach (Arr::get($data, 'output.transactionShipments', []) as $shipmentObject) {
            $masterTrackingNumber = (string)Arr::get($shipmentObject, 'masterTrackingNumber', '');
            $count = count($labels);

            // Each package has its own tracking number and label
            foreach (Arr::get($shipmentObject, 'pieceResponses', []) as $piece) {
                $documents = Arr::get($piece, 'packageDocuments', []);
                $document = Arr::first($documents, fn($document) => Arr::get($document, 'contentType') === 'LABEL') ?? Arr::first($documents) ?? [];

                if (!$document) {
                    continue;
                }

                $labelFormat = (string)Arr::get($document, 'docType', Arr::get($options, 'imageType', 'PDF'));

                $labels[] = new Label([
                    'carrier' => $this,
                    'response' => $shipmentObject,
                    'rate' => $rate,
                    'trackingNumber' => (string)(Arr::get($piece, 'trackingNumber') ?: $masterTrackingNumber),
                    'labelData' => (string)Arr::get($document, 'encodedLabel', ''),
                    'labelMime' => $this->getLabelMime($labelFormat),
                ]);
            }

            if (count($labels) === $count) {
                $data = $this->mergeResponseErrors($data, ['__errors' => [static::getName() . " created shipment {$masterTrackingNumber} without a label."]]);
            }
        }

        return $labels;
    }

    protected function getRequest(Shipment $shipment): Request
    {
        $payload = [
            'accountNumber' => [
                'value' => $this->accountNumber,
            ],
            'rateRequestControlParameters' => [
                'returnTransitTimes' => true,
                'servicesNeededOnRateFailure' => true,
            ],
            'requestedShipment' => [
                'shipper' => [
                    'address' => $this->getAddress($shipment->getFrom()),
                ],
                'recipient' => [
                    'address' => $this->getAddress($shipment->getTo()),
                ],
                'preferredCurrency' => $shipment->getCurrency(),
                'rateRequestType' => [
                    'LIST',
                    'ACCOUNT',
                ],
                'pickupType' => $this->pickupType,
                'packagingType' => $this->packagingType,
                'shippingChargesPayment' => [
                    'paymentType' => 'SENDER',
                    'payor' => [
                        'responsibleParty' => [
                            'accountNumber' => [
                                'value' => $this->accountNumber,
                            ],
                        ],
                    ],
                ],
                'totalPackageCount' => count($shipment->getPackages()),
                'requestedPackageLineItems' => $this->getPackages($shipment),
            ],
        ];

        if (!self::isDomestic($shipment)) {
            $payload['requestedShipment']['customsClearanceDetail'] = [
                'commodities' => array_map(function(Package $package) use ($shipment) {
                    return [
                        'description' => $this->getCommodityDescription($package),
                        'quantity' => 1,
                        'quantityUnits' => 'PCS',
                        'weight' => [
                            'units' => strtoupper(self::getWeightUnit($shipment)),
                            'value' => (float)$package->getWeight(),
                        ],
                        'unitPrice' => [
                            'amount' => (float)$package->getPrice(),
                            'currency' => $shipment->getCurrency(),
                        ],
                        'customsValue' => [
                            'amount' => (float)$package->getPrice(),
                            'currency' => $shipment->getCurrency(),
                        ],
                    ];
                }, $shipment->getPackages()),
            ];
        }

        if ($this->insuranceAmount > 0) {
            $payload['requestedShipment']['totalInsuredValue'] = [
                'amount' => $this->insuranceAmount,
                'currency' => $shipment->getCurrency(),
            ];
        }

        return new Request([
            'endpoint' => 'rate/v1/rates/quotes',
            'payload' => [
                'json' => $payload,
            ],
        ]);
    }

    protected function getLabelRequest(Shipment $shipment, Rate $rate, array $options = []): Request
    {
        $payload = [
            'requestedShipment' => [
                'shipper' => [
                    'address' => $this->getAddress($shipment->getFrom()),
                    'contact' => $this->getContact($shipment->getFrom()),
                ],
                'recipients' => [
                    [
                        'address' => $this->getAddress($shipment->getTo()),
                        'contact' => $this->getContact($shipment->getTo()),
                    ],
                ],
                'pickupType' => $this->pickupType,
                'serviceType' => $rate->getServiceCode(),
                'packagingType' => $this->packagingType,
                'shippingChargesPayment' => [
                    'paymentType' => 'SENDER',
                    'payor' => [
                        'responsibleParty' => [
                            'accountNumber' => [
                                'value' => $this->accountNumber,
                            ],
                        ],
                    ],
                ],
                'labelSpecification' => array_filter([
                    'labelFormatType' => Arr::get($options, 'labelFormatType', 'COMMON2D'),
                    'labelOrder' => Arr::get($options, 'labelOrder', 'SHIPPING_LABEL_FIRST'),
                    'customerSpecifiedDetail' => Arr::get($options, 'customerSpecifiedDetail'),
                    'labelStockType' => Arr::get($options, 'labelStockType', 'PAPER_85X11_TOP_HALF_LABEL'),
                    'labelRotation' => Arr::get($options, 'labelRotation', 'UPSIDE_DOWN'),
                    'imageType' => Arr::get($options, 'imageType', 'PDF'),
                    'labelPrintingOrientation' => Arr::get($options, 'labelPrintingOrientation', 'TOP_EDGE_OF_TEXT_FIRST'),
                    'returnedDispositionDetail' => Arr::get($options, 'returnedDispositionDetail'),
                ]),
                'rateRequestType' => [
                    'LIST',
                ],
                'preferredCurrency' => $shipment->getCurrency(),
                'totalWeight' => $this->getTotalWeight($shipment),
                'totalPackageCount' => count($shipment->getPackages()),
                'requestedPackageLineItems' => $this->getPackages($shipment),
            ],
            'labelResponseOptions' => Arr::get($options, 'labelResponseOptions', 'LABEL'),
            'accountNumber' => [
                'value' => $this->accountNumber,
            ],
            'shipAction' => Arr::get($options, 'shipAction', 'CONFIRM'),
            'processingOptionType' => Arr::get($options, 'processingOptionType', 'SYNCHRONOUS_ONLY'),
            // Every package in one request (single-shot multi-piece shipment). One label at a time takes a request
            // for each package
            'oneLabelAtATime' => Arr::get($options, 'oneLabelAtATime', false),
        ];

        if (!self::isDomestic($shipment)) {
            $payload['requestedShipment']['customsClearanceDetail'] = [
                'dutiesPayment' => [
                    'paymentType' => 'SENDER',
                ],
                'commodities' => array_map(function(Package $package) use ($shipment) {
                    return [
                        'description' => $this->getCommodityDescription($package),
                        'countryOfManufacture' => 'US',
                        'quantity' => 1,
                        'quantityUnits' => 'PCS',
                        'weight' => [
                            'units' => strtoupper(self::getWeightUnit($shipment)),
                            'value' => (float)$package->getWeight(),
                        ],
                        'unitPrice' => [
                            'amount' => (float)$package->getPrice(),
                            'currency' => $shipment->getCurrency(),
                        ],
                        'customsValue' => [
                            'amount' => (float)$package->getPrice(),
                            'currency' => $shipment->getCurrency(),
                        ],
                    ];
                }, $shipment->getPackages()),
            ];
        }

        return new Request([
            'method' => 'POST',
            'endpoint' => 'ship/v1/shipments',
            'payload' => [
                'json' => $payload,
            ],
        ]);
    }

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        $imageType = match ($format) {
            Label::FORMAT_EPL2 => 'EPL2',
            Label::FORMAT_ZPL => 'ZPLII',
            default => strtoupper($format),
        };

        $options = ['imageType' => $imageType];

        if (in_array($format, [Label::FORMAT_EPL2, Label::FORMAT_ZPL], true)) {
            $options['labelStockType'] = 'STOCK_4X6';
        }

        return $options;
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['imageType'];
    }

    protected function getAddress(Address $address): array
    {
        // FedEx takes up to three lines, without empty ones, and needs at least one
        $streetLines = array_values(array_filter([
            $address->getStreet1(),
            $address->getStreet2(),
            $address->getStreet3(),
        ], fn($line) => trim($line) !== '')) ?: [$address->getStreet1()];

        $stateProvince = $address->getStateProvince();

        // State codes are two letters, and only needed for the US, Canada and Puerto Rico. A longer one from another
        // country, such as `NSW`, can't be shortened to a valid code, so it's left out
        if (in_array($address->getCountryCode(), ['US', 'CA', 'PR'], true) || strlen($stateProvince) <= 2) {
            $stateProvince = substr($stateProvince, 0, 2);
        } else {
            $stateProvince = null;
        }

        return array_filter([
            'streetLines' => $streetLines,
            'city' => $address->getCity(),
            'stateOrProvinceCode' => $stateProvince,
            'postalCode' => $address->getPostalCode(),
            'countryCode' => $address->getCountryCode(),
            'residential' => $address->isResidential(),
        ], fn($value) => $value !== null);
    }

    protected function getContact(Address $address): array
    {
        $contact = [
            'personName' => trim($address->getFullName()),
            'emailAddress' => $address->getEmail(),
            'phoneNumber' => $address->getPhone(),
        ];

        // FedEx needs a person or company name
        if ($companyName = $address->getCompanyName()) {
            $contact['companyName'] = $companyName;
        }

        return $contact;
    }

    protected function getTotalWeight(Shipment $shipment): float
    {
        $totalWeight = 0;

        foreach ($shipment->getPackages() as $package) {
            $totalWeight += (float)$package->getWeight();
        }

        return round($totalWeight, 1);
    }

    protected function getCommodityDescription(Package $package): string
    {
        // FedEx rejects vague descriptions like "Products", so prefer what the package says it holds
        $description = trim($package->getDescription()) ?: trim($package->getContent());

        if ($description === '') {
            return 'Products';
        }

        return mb_substr($description, 0, self::COMMODITY_DESCRIPTION_LENGTH);
    }

    protected function getPackages(Shipment $shipment): array
    {
        return array_map(function($package) use ($shipment) {
            return [
                'groupPackageCount' => 1,
                'weight' => [
                    'units' => strtoupper(self::getWeightUnit($shipment)),
                    'value' => (float)$package->getWeight(),
                ],
                // FedEx takes whole-number dimensions
                'dimensions' => [
                    'length' => (int)$package->getLength(0),
                    'width' => (int)$package->getWidth(0),
                    'height' => (int)$package->getHeight(0),
                    'units' => strtoupper(self::getDimensionUnit($shipment)),
                ],
            ];
        }, $shipment->getPackages());
    }


    // Private Methods
    // =========================================================================

    private function _createApiClient(string $clientId, string $clientSecret): HttpClient
    {
        if ($this->isProduction()) {
            $url = 'https://apis.fedex.com/';
        } else {
            $url = 'https://apis-sandbox.fedex.com/';
        }

        // The carrier's own keys go through `getAccessToken()`, which custom carriers may override
        $accessToken = $clientId === (string)$this->clientId && $clientSecret === (string)$this->clientSecret
            ? $this->getAccessToken($url)
            : $this->_getAccessToken($url, $clientId, $clientSecret);

        return $this->createHttpClient([
            'base_uri' => $url,
            'headers' => [
                'Authorization' => 'Bearer ' . $accessToken,
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    private function _getAccessToken(string $url, string $clientId, string $clientSecret): string
    {
        $cacheKey = md5($url . '|' . $clientId);
        $cachedToken = self::$accessTokenCache[$cacheKey] ?? null;

        if ($cachedToken !== null && ($cachedToken['expiresAt'] ?? 0) > time()) {
            return $cachedToken['token'];
        }

        $authResponse = Json::decode((string)($this->createHttpClient())
            ->request('POST', $url . 'oauth/token', [
                'headers' => [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                'form_params' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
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

    /**
     * Picks the account or list rate from a rate reply, as set by `rateType`. Without one, it's the first rate
     * FedEx returned, as it has always been.
     */
    private function _getRatedShipmentDetail(array $ratedShipmentDetails): array
    {
        foreach ($ratedShipmentDetails as $ratedShipmentDetail) {
            if (Arr::get($ratedShipmentDetail, 'rateType') === $this->rateType) {
                return $ratedShipmentDetail;
            }
        }

        return $ratedShipmentDetails[0] ?? [];
    }

    private function _mapTrackingStatus(string $status): string
    {
        // FedEx's tracking event codes, from its API reference guide. `AP`, `HL`, `IX` and `RS` are older codes
        // that FedEx still returns in places
        return match ($status) {
            'OC', 'OX', 'MD', 'DS', 'PD' => Tracking::STATUS_PRE_TRANSIT,
            'DO', 'PU', 'IP', 'IT', 'AF', 'AR', 'DP', 'TR', 'PM', 'CH', 'AC', 'CC', 'CP', 'EA', 'DD', 'AE', 'AO', 'DY', 'US', 'IX' => Tracking::STATUS_IN_TRANSIT,
            'HP', 'HL', 'AP' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            'OD' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'DL' => Tracking::STATUS_DELIVERED,
            'RS' => Tracking::STATUS_RETURN_TO_SENDER,
            'CA' => Tracking::STATUS_CANCELLED,
            'CD', 'DE', 'SE' => Tracking::STATUS_ERROR,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

}
