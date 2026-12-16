<?php
namespace verbb\shippy\carriers;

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
use DateTimeZone;
use Throwable;

use Illuminate\Support\Arr;

/**
 * Chilexpress, Chile's largest courier, through its developer APIs. Chilexpress prices a shipment between two of its
 * coverage areas, which are Chile's communes, and delivers to the customer's address or to a Chilexpress office.
 */
class Chilexpress extends AbstractCarrier
{
    // Constants
    // =========================================================================

    /**
     * Chilexpress gives times in Chilean time.
     */
    public const TIMEZONE = 'America/Santiago';

    /**
     * Chilexpress's region codes, keyed by their ISO 3166-2 codes. Chilexpress numbers regions as Chile does, apart
     * from the Santiago Metropolitan Region, which is `RM`.
     */
    public const REGIONS = [
        'RM' => 'RM',
        'AP' => 'R15',
        'TA' => 'R1',
        'AN' => 'R2',
        'AT' => 'R3',
        'CO' => 'R4',
        'VS' => 'R5',
        'LI' => 'R6',
        'ML' => 'R7',
        'NB' => 'R16',
        'BI' => 'R8',
        'AR' => 'R9',
        'LR' => 'R14',
        'LL' => 'R10',
        'AI' => 'R11',
        'MA' => 'R12',
    ];

    /**
     * Words in each region's name, for regions given by name.
     */
    private const REGION_NAMES = [
        'METROPOLITANA' => 'RM',
        'SANTIAGO' => 'RM',
        'ARICA' => 'R15',
        'PARINACOTA' => 'R15',
        'TARAPACA' => 'R1',
        'ANTOFAGASTA' => 'R2',
        'ATACAMA' => 'R3',
        'COQUIMBO' => 'R4',
        'VALPARAISO' => 'R5',
        'HIGGINS' => 'R6',
        'MAULE' => 'R7',
        'NUBLE' => 'R16',
        'BIOBIO' => 'R8',
        'BIO BIO' => 'R8',
        'ARAUCANIA' => 'R9',
        'LOS RIOS' => 'R14',
        'LOS LAGOS' => 'R10',
        'AYSEN' => 'R11',
        'AISEN' => 'R11',
        'MAGALLANES' => 'R12',
    ];

    private const DAYS = [
        'LUNES' => 1,
        'MARTES' => 2,
        'MIERCOLES' => 3,
        'JUEVES' => 4,
        'VIERNES' => 5,
        'SABADO' => 6,
        'DOMINGO' => 7,
    ];

    // Reverse-logistics services, which Chilexpress quotes beside the deliveries they return
    private const RETURN_SERVICE_CODES = ['14', '15', '16', '43', '44', '45', '47'];

    private const LABEL_TYPE_EPL = 1;
    private const LABEL_TYPE_IMAGE = 2;


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Chilexpress';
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
     * Chilexpress's delivery services, by the code its rates and transport orders use.
     */
    public static function getServiceCodes(): array
    {
        return [
            '2' => 'Chilexpress Prioritario',
            '3' => 'Chilexpress Express',
            '4' => 'Chilexpress Extendido',
            '5' => 'Chilexpress Extremos',
            '8' => 'Chilexpress AM/PM',
            '41' => 'Chilexpress Encomiendas Grandes',
            '42' => 'Chilexpress Encomiendas Grandes Extendido',
        ];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_JPG, Label::FORMAT_EPL2];
    }


    // Properties
    // =========================================================================

    protected ?string $coverageApiKey = null;
    protected ?string $ratesApiKey = null;
    protected ?string $shipmentsApiKey = null;
    protected ?string $customerCardNumber = null;
    protected ?string $rut = null;
    protected ?string $originCountyCode = null;
    protected bool $businessRates = false;

    private array $_coverageAreas = [];

    // Keys Chilexpress refused, so a wrong key isn't sent again for each commune, package or tracking number
    private array $_refusedKeys = [];


    // Public Methods
    // =========================================================================

    /**
     * The subscription key for Chilexpress's Coberturas API, which finds coverage areas and offices.
     */
    public function getCoverageApiKey(): ?string
    {
        return $this->coverageApiKey;
    }

    public function setCoverageApiKey(?string $coverageApiKey): Chilexpress
    {
        $this->coverageApiKey = $coverageApiKey;

        return $this;
    }

    /**
     * The subscription key for Chilexpress's Cotizador API, which prices shipments.
     */
    public function getRatesApiKey(): ?string
    {
        return $this->ratesApiKey;
    }

    public function setRatesApiKey(?string $ratesApiKey): Chilexpress
    {
        $this->ratesApiKey = $ratesApiKey;

        return $this;
    }

    /**
     * The subscription key for Chilexpress's Envíos API, which creates transport orders and tracks them.
     */
    public function getShipmentsApiKey(): ?string
    {
        return $this->shipmentsApiKey;
    }

    public function setShipmentsApiKey(?string $shipmentsApiKey): Chilexpress
    {
        $this->shipmentsApiKey = $shipmentsApiKey;

        return $this;
    }

    /**
     * The account's Chilexpress customer card number (TCC), which labels are billed to.
     */
    public function getCustomerCardNumber(): ?string
    {
        return $this->customerCardNumber;
    }

    public function setCustomerCardNumber(?string $customerCardNumber): Chilexpress
    {
        $this->customerCardNumber = $customerCardNumber;

        return $this;
    }

    /**
     * The RUT of the company that creates the transport orders, without dots or its check digit. Tracking needs it.
     */
    public function getRut(): ?string
    {
        return $this->rut;
    }

    public function setRut(?string $rut): Chilexpress
    {
        $this->rut = $rut;

        return $this;
    }

    /**
     * The Chilexpress coverage code of the commune shipments leave from, such as `STGO`. Without one, it's found from
     * the shipment's `from` address.
     */
    public function getOriginCountyCode(): ?string
    {
        return $this->originCountyCode;
    }

    public function setOriginCountyCode(?string $originCountyCode): Chilexpress
    {
        $this->originCountyCode = $originCountyCode;

        return $this;
    }

    /**
     * Whether rates are the account's business prices for its customer card number, in place of Chilexpress's list
     * prices.
     */
    public function getBusinessRates(): bool
    {
        return $this->businessRates;
    }

    public function setBusinessRates(bool $businessRates): Chilexpress
    {
        $this->businessRates = $businessRates;

        return $this;
    }

    public function getHttpClient(): HttpClient
    {
        if ($this->isProduction()) {
            $url = 'https://services.wschilexpress.com/';
        } else {
            $url = 'https://testservices.wschilexpress.com/';
        }

        return $this->createHttpClient([
            'base_uri' => $url,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ]);
    }

    /**
     * Chilexpress prices one package at a time between two coverage areas, so each package is priced and a service's
     * rate is the sum for every package. Services that can't carry every package aren't returned.
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('ratesApiKey', 'coverageApiKey');

        if ($this->businessRates) {
            $this->validate('customerCardNumber');
        }

        if ($error = $this->_getCountryError(Failure::OPERATION_RATES, $shipment->getFrom(), $shipment->getTo())) {
            return new RateResponse([
                'response' => $error,
                'rates' => [],
            ]);
        }

        $data = [];
        $origin = $this->originCountyCode;

        if (!$origin) {
            [$area, $data] = $this->_findCoverageArea($shipment->getFrom(), Failure::OPERATION_RATES, $data);
            $origin = $area['countyCode'] ?? null;

            // The destination isn't looked up without an origin to price from
            if (!$origin) {
                return new RateResponse([
                    'response' => $data,
                    'rates' => [],
                ]);
            }
        }

        [$area, $data] = $this->_findCoverageArea($shipment->getTo(), Failure::OPERATION_RATES, $data);
        $destination = $area['countyCode'] ?? null;

        if (!$origin || !$destination) {
            return new RateResponse([
                'response' => $data,
                'rates' => [],
            ]);
        }

        $packages = $shipment->getPackagesForCarrier($this);
        $productType = $this->_getProductCode($packages);
        $totals = [];
        $options = [];

        foreach (array_values($packages) as $index => $package) {
            $payload = [
                'originCountyCode' => $origin,
                'destinationCountyCode' => $destination,
                'package' => $this->_getPackageSize($package),
                'productType' => $productType,
                'contentType' => 1,
                'declaredWorth' => (string)$this->_getDeclaredValue($shipment, $package),
                'deliveryTime' => 0,
            ];

            if ($this->businessRates) {
                $payload['customerCardNumber'] = (string)$this->customerCardNumber;
            }

            $result = $this->_send(Failure::OPERATION_RATES, 'ratesApiKey', new Request([
                'endpoint' => $this->businessRates ? 'rating/api/v1.0/rates/business' : 'rating/api/v1.0/rates/courier',
                'payload' => [
                    'json' => $payload,
                ],
            ]), function(Response $response) {
                return $this->_parseResponse($response);
            });

            $data = $this->mergeResponseErrors($data, $result, count($packages) > 1 ? 'package ' . ($index + 1) : null);
            $data['packages'][] = Arr::except($result, ['__errors', '__failures']);

            // A service must carry every package, so once one can't be priced there are no rates to find
            if (isset($result['__errors'])) {
                $totals = [];

                break;
            }

            $packageTotals = [];

            foreach ((array)Arr::get($result, 'data.courierServiceOptions', []) as $option) {
                $serviceCode = (string)Arr::get($option, 'serviceTypeCode', '');
                $price = $this->businessRates ? (Arr::get($option, 'serviceValueDiscount') ?? Arr::get($option, 'serviceValue')) : Arr::get($option, 'serviceValue');

                if ($this->_isReturnService($serviceCode, (string)Arr::get($option, 'serviceDescription', ''))) {
                    continue;
                }

                if ($serviceCode !== '' && is_numeric($price)) {
                    $packageTotals[$serviceCode] = (float)$price;
                    $options[$serviceCode] ??= $option;
                }
            }

            // Only services that carry every package are kept
            if ($index === 0) {
                $totals = $packageTotals;
            } else {
                foreach ($totals as $serviceCode => $total) {
                    if (isset($packageTotals[$serviceCode])) {
                        $totals[$serviceCode] = $total + $packageTotals[$serviceCode];
                    } else {
                        unset($totals[$serviceCode]);
                    }
                }
            }
        }

        $rates = [];

        foreach ($totals as $serviceCode => $total) {
            $serviceCode = (string)$serviceCode;

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $options[$serviceCode],
                'serviceName' => self::getServiceCodes()[$serviceCode] ?? ('Chilexpress ' . ucwords(strtolower((string)Arr::get($options[$serviceCode], 'serviceDescription', $serviceCode)))),
                'serviceCode' => $serviceCode,
                'rate' => (string)$total,
                'currency' => 'CLP',
            ]);
        }

        return new RateResponse([
            'response' => $data,
            'rates' => $rates,
        ]);
    }

    /**
     * Tracks each transport order. Chilexpress looks an order up by its number, the reference it was created with and
     * the RUT of the company that created it. Pass the reference as the `reference` option, or `references` keyed by
     * tracking number for several orders. Without one, the tracking number is sent as the reference.
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('shipmentsApiKey', 'rut');

        $trackingNumbers = array_values(array_unique(array_filter(array_map(fn($number) => preg_replace('/\s+/', '', (string)$number), $trackingNumbers))));
        $references = (array)($options['references'] ?? []);
        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $reference = (string)($references[$trackingNumber] ?? $options['reference'] ?? $trackingNumber);

            $data = $this->_send(Failure::OPERATION_TRACKING, 'shipmentsApiKey', new Request([
                'endpoint' => 'transport-orders/api/v1.0/tracking',
                'payload' => [
                    'json' => [
                        'reference' => $reference,
                        'transportOrderNumber' => $this->_toNumber($trackingNumber),
                        'rut' => $this->_toNumber($this->_getRutNumber()),
                        'showTrackingEvents' => 1,
                    ],
                ],
            ]), function(Response $response) {
                return $this->_parseTrackingResponse($response);
            });

            $responses[$trackingNumber] = $data;

            if (!empty($data['__notFound'])) {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => Arr::except($data, ['__notFound']),
                    'trackingNumber' => $trackingNumber,
                    'status' => Tracking::STATUS_NOT_FOUND,
                ]);
            } elseif (!isset($data['__errors']) && is_array(Arr::get($data, 'data'))) {
                $tracking[] = $this->_getTracking($trackingNumber, $data);
            }
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * Creates a Chilexpress transport order for each package, billed to the customer card number, with its own tracking
     * number and label. Packages in one shipment are grouped as one multi-package delivery.
     *
     * Pass the chosen office as the `pickupPoint` option to deliver there instead of the customer's address. Other
     * options are `reference` (the delivery reference, also needed for tracking), `declaredContent`,
     * `receivableAmountInDelivery`, `observation`, `certificateNumber`, and `header` and `package` for Chilexpress's
     * own fields.
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('shipmentsApiKey', 'coverageApiKey', 'customerCardNumber');

        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);
        $packages = array_values($shipment->getPackagesForCarrier($this));
        $data = [];

        // An office is in its own commune, which may not be the customer's
        $destinationAddress = $pickupPoint?->getAddress() && $pickupPoint->getAddress()->getCity() !== '' ? $pickupPoint->getAddress() : $shipment->getTo();

        if ($error = $this->_getCountryError(Failure::OPERATION_LABELS, $shipment->getFrom(), $shipment->getTo(), $destinationAddress)) {
            return new LabelResponse([
                'response' => $error,
            ]);
        }

        $origin = $this->originCountyCode;

        if (!$origin) {
            [$area, $data] = $this->_findCoverageArea($shipment->getFrom(), Failure::OPERATION_LABELS, $data);
            $origin = $area['countyCode'] ?? null;

            if (!$origin) {
                return new LabelResponse([
                    'response' => $data,
                ]);
            }
        }

        [$area, $data] = $this->_findCoverageArea($destinationAddress, Failure::OPERATION_LABELS, $data);
        $destination = $area['countyCode'] ?? null;

        if (!$origin || !$destination) {
            return new LabelResponse([
                'response' => $data,
            ]);
        }

        $reference = (string)($options['reference'] ?? $this->_getReference($packages));
        $labelType = (int)(Arr::get($options, 'header.labelType') ?? $options['labelType'] ?? self::LABEL_TYPE_IMAGE);

        $header = array_filter([
            'certificateNumber' => isset($options['certificateNumber']) ? (int)$options['certificateNumber'] : null,
            'customerCardNumber' => (string)$this->customerCardNumber,
            'countyOfOriginCoverageCode' => $origin,
            'labelType' => $labelType,
        ], fn($value) => $value !== null);

        $destinationPayload = $this->_getAddress($destinationAddress, $destination, 'DEST');

        // Chilexpress needs a street, so a point given without one has the customer's
        if (!isset($destinationPayload['streetName'])) {
            $destinationPayload = array_merge($destinationPayload, Arr::only($this->_getAddress($shipment->getTo(), $destination, 'DEST'), ['streetName', 'streetNumber', 'supplement']));
        }

        $destinationPayload['deliveryOnCommercialOffice'] = $pickupPoint !== null;

        if ($pickupPoint) {
            $destinationPayload['commercialOfficeId'] = $this->_toNumber($pickupPoint->getId());
        }

        if (isset($options['observation'])) {
            $destinationPayload['observation'] = (string)$options['observation'];
        }

        $addresses = [$destinationPayload];

        // Returned parcels go back to the sender's address
        if (trim($shipment->getFrom()->getStreet1()) !== '') {
            $addresses[] = $this->_getAddress($shipment->getFrom(), $origin, 'DEV') + [
                'deliveryOnCommercialOffice' => false,
            ];
        }

        $packagePayloads = [];

        foreach ($packages as $package) {
            $packagePayload = $this->_getPackageSize($package) + [
                'serviceDeliveryCode' => (string)$rate->getServiceCode(),
                'productCode' => (string)$this->_getProductCode([$package]),
                'deliveryReference' => $reference,
                'groupReference' => count($packages) > 1 ? $reference : '',
                'declaredValue' => (string)$this->_getDeclaredValue($shipment, $package),
                'declaredContent' => (string)($options['declaredContent'] ?? '5'),
            ];

            if (isset($options['receivableAmountInDelivery'])) {
                $packagePayload['receivableAmountInDelivery'] = (int)$options['receivableAmountInDelivery'];
            }

            $packagePayloads[] = array_replace($packagePayload, (array)($options['package'] ?? []));
        }

        $request = new Request([
            'endpoint' => 'transport-orders/api/v1.0/transport-orders',
            'payload' => [
                'json' => [
                    'header' => array_replace($header, (array)($options['header'] ?? [])),
                    'details' => [
                        [
                            'addresses' => $addresses,
                            'contacts' => [
                                $this->_getContact($shipment->getFrom(), 'R'),
                                $this->_getContact($shipment->getTo(), 'D'),
                            ],
                            'packages' => $packagePayloads,
                        ],
                    ],
                ],
            ],
        ]);

        $result = $this->_send(Failure::OPERATION_LABELS, 'shipmentsApiKey', $request, function(Response $response) {
            return $this->_parseResponse($response);
        });

        $data = $this->mergeResponseErrors(array_merge($data, Arr::except($result, ['__errors', '__failures'])), $result);
        $labels = [];

        foreach ((array)Arr::get($result, 'data.detail', []) as $detail) {
            $trackingNumber = (string)Arr::get($detail, 'transportOrderNumber', '');
            $statusCode = Arr::get($detail, 'statusCode');

            if ($trackingNumber === '' || $trackingNumber === '0') {
                $data = $this->mergeResponseErrors($data, ['__errors' => [(string)(Arr::get($detail, 'statusDescription') ?: static::getName() . ' didn’t return a transport order number.')]]);

                continue;
            }

            if (is_numeric($statusCode) && (int)$statusCode !== 0) {
                $data = $this->mergeResponseErrors($data, ['__errors' => [(string)(Arr::get($detail, 'statusDescription') ?: static::getName() . " refused transport order {$trackingNumber}.")]], $trackingNumber);

                continue;
            }

            $label = $this->_getLabelFile((string)Arr::get($detail, 'label.labelData', ''));

            if ($label === null) {
                $data = $this->mergeResponseErrors($data, ['__errors' => [static::getName() . " created transport order {$trackingNumber} without a label."]], $trackingNumber);

                continue;
            }

            $labels[] = new Label([
                'carrier' => $this,
                'response' => $detail,
                'rate' => $rate,
                'trackingNumber' => $trackingNumber,
                'labelId' => $trackingNumber,
                'labelData' => base64_encode($label['content']),
                'labelMime' => $label['mime'],
            ]);
        }

        if (!$labels && !isset($data['__errors'])) {
            $data = $this->mergeResponseErrors($data, ['__errors' => [static::getName() . ' didn’t return a transport order.']]);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Looks up Chilexpress offices for an address. With a street and number, Chilexpress places the address and the
     * offices nearest it are returned, nearest first. Otherwise, or when Chilexpress can't place it, the offices in
     * the address's commune are returned.
     *
     * Options are `limit` (10 by default), `type` (`office` for Chilexpress's own offices or `shop` for its Pick Up
     * shops) and `radius` (the search radius in kilometres around a placed address).
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        $this->validate('coverageApiKey');

        if ($error = $this->_getCountryError(Failure::OPERATION_PICKUP_POINTS, $address)) {
            return new PickupPointResponse([
                'response' => $error,
            ]);
        }

        [$area, $data] = $this->_findCoverageArea($address, Failure::OPERATION_PICKUP_POINTS, []);

        if (!$area) {
            return new PickupPointResponse([
                'response' => $data,
            ]);
        }

        $type = strtolower((string)($options['type'] ?? ''));
        $offices = null;
        [$streetName, $streetNumber] = $this->_splitStreet($address);

        if ($streetName !== '' && $streetNumber !== '') {
            $addressId = $this->_placeAddress((string)$area['countyName'], $streetName, $streetNumber);

            if ($addressId) {
                $query = array_filter([
                    'type' => match ($type) {
                        'office' => 0,
                        'shop' => 4,
                        default => null,
                    },
                    'radius' => isset($options['radius']) ? (int)$options['radius'] : null,
                ], fn($value) => $value !== null);

                $result = $this->_send(Failure::OPERATION_PICKUP_POINTS, 'coverageApiKey', new Request([
                    'method' => 'GET',
                    'endpoint' => "georeference/api/v1.0/nearby-offices/{$addressId}",
                    'payload' => [
                        'query' => $query,
                    ],
                ]), function(Response $response) {
                    return $this->_parseResponse($response, true);
                });

                // Chilexpress can place an address in the wrong city, so offices in another region are left out
                $nearbyOffices = array_filter((array)Arr::get($result, 'nearbyOffice', []), function($nearby) use ($area) {
                    $regionCode = $this->_getRegionCode((string)(Arr::get($nearby, 'office.regionCode') ?? Arr::get($nearby, 'office.regionName') ?? ''));

                    return $regionCode === null || $regionCode === (string)$area['regionCode'];
                });

                // With none nearby, the commune's offices are listed instead
                if (!isset($result['__errors']) && $nearbyOffices) {
                    $data = array_merge($data, $result);
                    $offices = [];

                    foreach ($nearbyOffices as $nearby) {
                        $distance = Arr::get($nearby, 'distance');
                        $offices[] = [(array)Arr::get($nearby, 'office', []), is_numeric($distance) ? (int)round((float)$distance) : null];
                    }
                }
            }
        }

        // Without a placed address, or offices near it, the commune's offices are listed
        if ($offices === null) {
            $result = $this->_send(Failure::OPERATION_PICKUP_POINTS, 'coverageApiKey', new Request([
                'method' => 'GET',
                'endpoint' => 'georeference/api/v1.0/offices',
                'payload' => [
                    'query' => [
                        'Type' => match ($type) {
                            'office' => 1,
                            'shop' => 4,
                            default => 0,
                        },
                        'RegionCode' => (string)$area['regionCode'],
                        'CountyName' => (string)$area['countyName'],
                    ],
                ],
            ]), function(Response $response) {
                return $this->_parseResponse($response, true);
            });

            $data = $this->mergeResponseErrors(array_merge($data, Arr::except($result, ['__errors', '__failures'])), $result);
            $offices = array_map(fn($office) => [(array)$office, null], (array)Arr::get($result, 'offices', []));
        }

        $pickupPoints = [];

        foreach ($offices as [$office, $distance]) {
            $isShop = (int)Arr::get($office, 'officeType') === 4;

            if (($type === 'office' && $isShop) || ($type === 'shop' && !$isShop)) {
                continue;
            }

            $pickupPoints[] = $this->_getPickupPoint($office, $isShop, $distance);
        }

        $limit = (int)($options['limit'] ?? 10);

        if ($limit > 0) {
            $pickupPoints = array_slice($pickupPoints, 0, $limit);
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => $pickupPoints,
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        return [
            'labelType' => $format === Label::FORMAT_EPL2 ? self::LABEL_TYPE_EPL : self::LABEL_TYPE_IMAGE,
        ];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['labelType', 'header.labelType'];
    }


    // Private Methods
    // =========================================================================

    /**
     * Finds the Chilexpress coverage area for an address's commune, from its city. The region, from the address's
     * state or province, picks which coverage areas to search. Without a region Shippy knows, every region is searched
     * until the commune is found.
     *
     * @return array The coverage area, or `null`, and the response data with any errors added
     */
    private function _findCoverageArea(Address $address, string $operation, array $data): array
    {
        $city = $this->_normalize($address->getCity());

        if ($city === '') {
            return [null, $this->mergeResponseErrors($data, ['__errors' => [static::getName() . ' needs the commune as the address’s city to find its coverage area.']])];
        }

        $region = $this->_getRegionCode($address->getStateProvince());
        $regions = $region ? [$region] : array_values(array_unique(self::REGIONS));

        foreach ($regions as $regionCode) {
            if (!isset($this->_coverageAreas[$regionCode])) {
                $result = $this->_send($operation, 'coverageApiKey', new Request([
                    'method' => 'GET',
                    'endpoint' => 'georeference/api/v1.0/coverage-areas',
                    'payload' => [
                        'query' => [
                            'RegionCode' => $regionCode,
                            'type' => 0,
                        ],
                    ],
                ]), function(Response $response) {
                    return $this->_parseResponse($response, true);
                });

                // A failed lookup, such as a wrong key, won't work for another region either
                if (isset($result['__errors'])) {
                    return [null, $this->mergeResponseErrors($data, $result)];
                }

                $this->_coverageAreas[$regionCode] = array_values(array_filter((array)Arr::get($result, 'coverageAreas', []), 'is_array'));
            }

            if ($area = $this->_matchCoverageArea($this->_coverageAreas[$regionCode], $city)) {
                return [$area, $data];
            }
        }

        return [null, $this->mergeResponseErrors($data, ['__errors' => [static::getName() . " has no coverage area for “{$address->getCity()}”."]])];
    }

    /**
     * Response data refusing an address outside Chile, or `null` when every address is in Chile or has no country.
     */
    private function _getCountryError(string $operation, ?Address ...$addresses): ?array
    {
        foreach ($addresses as $address) {
            $countryCode = strtoupper(trim((string)$address?->getCountryCode()));

            if ($countryCode !== '' && $countryCode !== 'CL') {
                $message = static::getName() . ' only ships within Chile.';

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
        }

        return null;
    }

    /**
     * Sends a request with one of Chilexpress's subscription keys, named by its setting. A key Chilexpress refused
     * isn't sent again, so a wrong key gives one refusal rather than one for every commune, package or tracking
     * number. A timeout or server error is tried again.
     */
    private function _send(string $operation, string $keySetting, Request $request, callable $callback): array
    {
        $key = (string)$this->$keySetting;
        $refusedKey = $keySetting . '|' . md5($key);

        if (isset($this->_refusedKeys[$refusedKey])) {
            return $this->_copyRefusal($this->_refusedKeys[$refusedKey], $operation);
        }

        $payload = $request->getPayload();
        $payload['headers']['Ocp-Apim-Subscription-Key'] = $key;
        $request->setPayload($payload);

        $data = match ($operation) {
            Failure::OPERATION_RATES => $this->fetchRates($request, $callback),
            Failure::OPERATION_TRACKING => $this->fetchTracking($request, $callback),
            Failure::OPERATION_PICKUP_POINTS => $this->fetchPickupPoints($request, $callback),
            default => $this->fetchLabels($request, $callback),
        };

        foreach ($data['__failures'] ?? [] as $failure) {
            if ($failure instanceof Failure && $failure->getCategory() === Failure::CATEGORY_AUTHENTICATION) {
                $this->_refusedKeys[$refusedKey] = $this->_copyRefusal(Arr::only($data, ['__errors', '__failures']), $operation);

                break;
            }
        }

        return $data;
    }

    /**
     * A copy of a refused key's errors for another request, so each request's failures name its own operation and
     * get their own reference.
     */
    private function _copyRefusal(array $data, string $operation): array
    {
        $data['__failures'] = array_map(function($failure) use ($operation) {
            if (!$failure instanceof Failure) {
                return $failure;
            }

            return (clone $failure)->setOperation($operation)->setReference(null);
        }, $data['__failures'] ?? []);

        return $data;
    }

    /**
     * A commune's coverage area, matched by name or code. Santiago is also tried as Santiago Centro, its commune.
     */
    private function _matchCoverageArea(array $areas, string $city): ?array
    {
        $names = [$city];

        if ($city === 'SANTIAGO') {
            $names[] = 'SANTIAGO CENTRO';
        }

        foreach ($names as $name) {
            // A commune itself is preferred over a sector within it
            foreach ([1, null] as $queryMode) {
                foreach ($areas as $area) {
                    if ($queryMode !== null && (int)Arr::get($area, 'queryMode') !== $queryMode) {
                        continue;
                    }

                    if (in_array($name, [$this->_normalize((string)Arr::get($area, 'countyName', '')), $this->_normalize((string)Arr::get($area, 'coverageName', ''))], true)) {
                        return $area;
                    }
                }
            }
        }

        foreach ($areas as $area) {
            if ($this->_normalize((string)Arr::get($area, 'countyCode', '')) === $city) {
                return $area;
            }
        }

        return null;
    }

    /**
     * Chilexpress's code for a region given by its ISO 3166-2 code (with or without `CL-`), its Chilexpress code, its
     * number or its name.
     */
    private function _getRegionCode(string $state): ?string
    {
        $state = $this->_normalize($state);

        if ($state === '') {
            return null;
        }

        $code = preg_replace('/^CL /', '', $state);

        if (isset(self::REGIONS[$code])) {
            return self::REGIONS[$code];
        }

        if (in_array($code, self::REGIONS, true)) {
            return $code;
        }

        if (preg_match('/^(?:R|REGION )?(\d{1,2})$/', $code, $matches)) {
            $number = (int)$matches[1];

            if ($number === 13) {
                return 'RM';
            }

            if (in_array("R{$number}", self::REGIONS, true)) {
                return "R{$number}";
            }
        }

        foreach (self::REGION_NAMES as $name => $regionCode) {
            if (str_contains($state, $name)) {
                return $regionCode;
            }
        }

        return null;
    }

    /**
     * Chilexpress's ID for an address in a commune, or `null` when it can't place it.
     */
    private function _placeAddress(string $countyName, string $streetName, string $streetNumber): ?int
    {
        $result = $this->_send(Failure::OPERATION_PICKUP_POINTS, 'coverageApiKey', new Request([
            'endpoint' => 'georeference/api/v1.0/addresses/georeference',
            'payload' => [
                'json' => [
                    'countyName' => $countyName,
                    'streetName' => $streetName,
                    'number' => $streetNumber,
                ],
            ],
        ]), function(Response $response) {
            return $this->_parseResponse($response, true);
        });

        $addressId = Arr::get($result, 'data.addressId');

        if (isset($result['__errors']) || !is_numeric($addressId) || (int)$addressId <= 0) {
            return null;
        }

        return (int)$addressId;
    }

    private function _getPickupPoint(array $office, bool $isShop, ?int $distance): PickupPoint
    {
        $street = trim(Arr::get($office, 'streetName', '') . ' ' . Arr::get($office, 'streetNumber', ''));

        if ($street === '') {
            $street = trim((string)preg_replace('/\s+/', ' ', (string)Arr::get($office, 'complement', '')));
        }

        $latitude = Arr::get($office, 'latitude');
        $longitude = Arr::get($office, 'longitude');

        return new PickupPoint([
            'carrier' => $this,
            'response' => $office,
            'id' => (string)Arr::get($office, 'officeCode', ''),
            'name' => Arr::get($office, 'officeName'),
            'type' => $isShop ? PickupPoint::TYPE_SHOP : PickupPoint::TYPE_POST_OFFICE,
            'address' => [
                'street1' => $street,
                'city' => (string)(Arr::get($office, 'countyName') ?? ''),
                'stateProvince' => (string)(Arr::get($office, 'regionCode') ?? ''),
                'countryCode' => 'CL',
                // Pick Up shops have "0" for a telephone
                'phone' => in_array(trim((string)Arr::get($office, 'telephone', '')), ['', '0'], true) ? '' : trim((string)Arr::get($office, 'telephone')),
            ],
            'latitude' => is_numeric($latitude) && (float)$latitude !== 0.0 ? (float)$latitude : null,
            'longitude' => is_numeric($longitude) && (float)$longitude !== 0.0 ? (float)$longitude : null,
            'distance' => $distance,
            'openingHours' => $this->_getOpeningHours((array)(Arr::get($office, 'businessHour') ?? [])),
        ]);
    }

    /**
     * Chilexpress gives a morning and an afternoon opening for each day, which are joined when one follows the other.
     */
    private function _getOpeningHours(array $businessHours): array
    {
        $openingHours = [];

        foreach ($businessHours as $hours) {
            $day = self::DAYS[$this->_normalize((string)Arr::get($hours, 'day', ''))] ?? null;

            if ($day === null) {
                continue;
            }

            $ranges = [
                [$this->_formatTime(Arr::get($hours, 'initialStartHour')), $this->_formatTime(Arr::get($hours, 'initialEndHour'))],
                [$this->_formatTime(Arr::get($hours, 'finalStartHour')), $this->_formatTime(Arr::get($hours, 'finalEndHour'))],
            ];

            $ranges = array_values(array_filter($ranges, fn($range) => $range[0] !== null && $range[1] !== null && $range[0] !== $range[1]));

            if (count($ranges) === 2 && $ranges[0][1] === $ranges[1][0]) {
                $ranges = [[$ranges[0][0], $ranges[1][1]]];
            }

            foreach ($ranges as [$open, $close]) {
                $openingHours[] = ['day' => $day, 'open' => $open, 'close' => $close];
            }
        }

        usort($openingHours, fn($a, $b) => [$a['day'], $a['open']] <=> [$b['day'], $b['open']]);

        return $openingHours;
    }

    private function _formatTime(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/(?:^|[T\s])(\d{1,2}):(\d{2})/', $value, $matches)) {
            return null;
        }

        return sprintf('%02d:%02d', (int)$matches[1], (int)$matches[2]);
    }

    /**
     * An address in a transport order. Chilexpress takes the street name and number separately, with the rest of the
     * address as a supplement, such as an apartment.
     */
    private function _getAddress(Address $address, string $countyCode, string $type): array
    {
        [$streetName, $streetNumber, $supplement] = $this->_splitStreet($address);

        return array_filter([
            'countyCoverageCode' => $countyCode,
            'streetName' => $streetName,
            'streetNumber' => $streetNumber,
            'supplement' => $supplement,
            'addressType' => $type,
        ], fn($value) => $value !== '');
    }

    /**
     * Splits the first address line into the street's name and number, with anything after the number, such as
     * "Depto 301", and the second address line as the supplement.
     *
     * @return string[] The street name, the number and the supplement
     */
    private function _splitStreet(Address $address): array
    {
        $line = trim((string)preg_replace('/\s+/', ' ', $address->getStreet1()));
        $extra = [];

        // A comma starts the supplement
        if (preg_match('/^(.*?)\s*,\s*(.*)$/u', $line, $matches) && $matches[1] !== '') {
            $line = trim($matches[1]);
            $extra[] = trim($matches[2]);
        }

        // So does a word for an apartment, office or the like after the number, as streets such as "Camino La Torre"
        // use the same words
        if (preg_match('/^(.*?\s(?:N[°º.]?\s*|#\s*)?\d+[A-Za-z]?)\s+((?:depto|dpto|departamento|depart|of|oficina|casa|block|torre|local|piso)\b.*)$/iu', $line, $matches)) {
            $line = trim($matches[1]);
            array_unshift($extra, trim($matches[2]));
        }

        $streetName = $line;
        $streetNumber = '';

        if (preg_match('/^(.+?)\s+(?:N[°º.]?\s*|#\s*)?(\d+[A-Za-z]?)$/u', $line, $matches)) {
            $streetName = trim($matches[1]);
            $streetNumber = $matches[2];
        }

        $extra[] = trim($address->getStreet2());

        return [$streetName, $streetNumber, implode(', ', array_filter($extra, fn($part) => $part !== ''))];
    }

    private function _getContact(Address $address, string $type): array
    {
        $name = trim($address->getFullName()) ?: trim($address->getCompanyName());
        $phone = (string)preg_replace('/[^\d+]/', '', $address->getPhone());

        return [
            'name' => mb_substr($name, 0, 100),
            // Chilexpress takes up to 15 characters, and a longer number, such as two in the one field, can't be cut
            'phoneNumber' => strlen($phone) <= 15 ? $phone : '',
            'mail' => $address->getEmail(),
            'contactType' => $type,
        ];
    }

    /**
     * A package's weight in kilograms and its sides in whole centimetres, as Chilexpress takes them.
     */
    private function _isReturnService(string $serviceCode, string $description): bool
    {
        // The descriptions catch return services added after the codes were collected
        return in_array($serviceCode, self::RETURN_SERVICE_CODES, true) || preg_match('/\bLDEV\b|\bLOG DEV|\bDEVOLUCION\b/', $this->_normalize($description)) === 1;
    }

    private function _getPackageSize(Package $package): array
    {
        return [
            'weight' => number_format(max(0.01, (float)$package->getWeight(2)), 2, '.', ''),
            'height' => (string)max(1, (int)ceil((float)$package->getHeight(2))),
            'width' => (string)max(1, (int)ceil((float)$package->getWidth(2))),
            'length' => (string)max(1, (int)ceil((float)$package->getLength(2))),
        ];
    }

    /**
     * Chilexpress's product: documents (1) when every package is a document, and parcels (3) otherwise.
     *
     * @param Package[] $packages
     */
    private function _getProductCode(array $packages): int
    {
        foreach ($packages as $package) {
            if (!$package->isDocument()) {
                return 3;
            }
        }

        return $packages ? 1 : 3;
    }

    private function _getDeclaredValue(Shipment $shipment, Package $package): int
    {
        try {
            return max(0, (int)round($this->getPackageValue($shipment, $package, 'CLP')));
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @param Package[] $packages
     */
    private function _getReference(array $packages): string
    {
        foreach ($packages as $package) {
            $reference = trim((string)$package->getReference());

            if ($reference !== '') {
                return mb_substr($reference, 0, 150);
            }
        }

        return 'SHIPPY-' . (new DateTime('now', new DateTimeZone(self::TIMEZONE)))->format('YmdHis');
    }

    /**
     * The label file's content and type. Chilexpress sends an image label as Base64 and an EPL label as XML.
     */
    private function _getLabelFile(string $labelData): ?array
    {
        $labelData = trim($labelData);

        if ($labelData === '') {
            return null;
        }

        $decoded = base64_decode($labelData, true);

        if ($decoded !== false && $decoded !== '') {
            $mime = match (true) {
                str_starts_with($decoded, '%PDF') => 'application/pdf',
                str_starts_with($decoded, "\x89PNG") => 'image/png',
                str_starts_with($decoded, "\xFF\xD8") => 'image/jpeg',
                str_starts_with($decoded, 'GIF8') => 'image/gif',
                default => null,
            };

            if ($mime) {
                return ['content' => $decoded, 'mime' => $mime];
            }
        }

        return ['content' => $this->_getEplCommands($labelData) ?? $labelData, 'mime' => 'text/plain'];
    }

    /**
     * The EPL commands from a label's XML, one on each line as a printer reads them, or `null` when the label isn't
     * XML. The commands are in an XML document of their own, escaped inside the outer one. Chilexpress doesn't escape
     * the text in it, such as an `&` in a name, so it can't be read with an XML parser.
     */
    private function _getEplCommands(string $labelData): ?string
    {
        if (!str_starts_with($labelData, '<')) {
            return null;
        }

        $commands = html_entity_decode($labelData, ENT_QUOTES | ENT_XML1, 'UTF-8');

        if (!preg_match_all('#<(LINEA_[A-Z]+_\d+)\s*(?:/>|>(.*?)</\1>)#s', $commands, $matches)) {
            return null;
        }

        return rtrim(implode("\n", $matches[2]), "\n") . "\n";
    }

    /**
     * The RUT's number, as Chilexpress takes it, from a RUT that may be written with dots and its check digit, such as
     * `96.756.430-3`.
     */
    private function _getRutNumber(): string
    {
        return (string)preg_replace('/[^\d]/', '', explode('-', (string)$this->rut)[0]);
    }

    private function _parseTrackingResponse(Response $response): array
    {
        $data = trim($response->getContent()) !== '' ? $response->json() : [];

        // "La OT no se encuentra disponible para consultar" is Chilexpress's answer for an order it can't find
        $description = $this->_normalize((string)Arr::get($data, 'statusDescription', ''));

        if ((int)Arr::get($data, 'statusCode', 0) === -41 || str_contains($description, 'NO SE ENCUENTRA') || str_contains($description, 'NO EXISTE')) {
            $response->setErrorMessage(null);

            return array_merge($data, ['__notFound' => true]);
        }

        return $this->_parseResponse($response);
    }

    private function _getTracking(string $trackingNumber, array $data): Tracking
    {
        $events = array_values(array_filter((array)(Arr::get($data, 'data.trackingEvents') ?? []), 'is_array'));

        usort($events, fn($a, $b) => ($this->_parseTime(Arr::get($b, 'eventDateTime'), Arr::get($b, 'eventDate'), Arr::get($b, 'eventHour'))?->getTimestamp() ?? 0) <=> ($this->_parseTime(Arr::get($a, 'eventDateTime'), Arr::get($a, 'eventDate'), Arr::get($a, 'eventHour'))?->getTimestamp() ?? 0));

        $orderStatus = (string)Arr::get($data, 'data.transportOrderData.status', '');
        $status = null;

        if ($events) {
            $status = $this->_getEventStatus($events[0]);
        }

        if ($status === null || $status === Tracking::STATUS_UNKNOWN) {
            $status = $this->_mapStatus($orderStatus) ?? $status;
        }

        $receptor = trim((string)(Arr::get($data, 'data.deliveryData.receptorName') ?? ''));
        $weight = Arr::get($data, 'data.transportOrderData.weight');

        return new Tracking([
            'carrier' => $this,
            'response' => $data,
            'trackingNumber' => $trackingNumber,
            'status' => $status ?? Tracking::STATUS_PRE_TRANSIT,
            'statusDetail' => $events ? (Arr::get($events[0], 'description') ?: null) : ($orderStatus ?: null),
            'signedBy' => $receptor !== '' ? $receptor : null,
            'weight' => is_numeric($weight) && (float)$weight > 0 ? (string)$weight : null,
            'weightUnit' => is_numeric($weight) && (float)$weight > 0 ? 'kg' : null,
            'details' => array_map(function($event) {
                return new TrackingDetail([
                    'description' => Arr::get($event, 'description'),
                    'date' => $this->_parseTime(Arr::get($event, 'eventDateTime'), Arr::get($event, 'eventDate'), Arr::get($event, 'eventHour')),
                    'location' => trim((string)(Arr::get($event, 'location') ?? '')),
                    'status' => $this->_getEventStatus($event),
                    'statusDetail' => (Arr::get($event, 'code.clientEventDescription') ?: Arr::get($event, 'code.eventCode')) ?: null,
                ]);
            }, $events),
        ]);
    }

    /**
     * An event's status from its description, or from the broader description Chilexpress maps it to for customers when
     * the event's own isn't known. The broader one can be "EN RUTA" for a parcel just received, so it comes second.
     */
    private function _getEventStatus(array $event): string
    {
        $status = $this->_mapStatus((string)(Arr::get($event, 'description') ?? ''));

        if ($status === null || $status === Tracking::STATUS_UNKNOWN) {
            $status = $this->_mapStatus((string)(Arr::get($event, 'code.clientEventDescription') ?? '')) ?? $status;
        }

        return $status ?? Tracking::STATUS_UNKNOWN;
    }

    /**
     * Maps Chilexpress's description of an event or status to a Shippy status, or `null` for a blank one. A parcel held
     * by Chilexpress ("retención") is still in transit, and one it couldn't deliver ("sobrancia") is a failure.
     */
    private function _mapStatus(string $text): ?string
    {
        $text = $this->_normalize($text);

        if ($text === '') {
            return null;
        }

        $has = function(array $words) use ($text) {
            foreach ($words as $word) {
                if (str_contains($text, $word)) {
                    return true;
                }
            }

            return false;
        };

        return match (true) {
            $has(['ANULAD', 'CANCELAD']) => Tracking::STATUS_CANCELLED,
            $has(['DEVOLUCION', 'DEVUELT', 'AL REMITENTE', 'A REMITENTE']) => Tracking::STATUS_RETURN_TO_SENDER,
            $has(['NO ENTREGAD', 'FALLID', 'RECHAZ', 'SOBRANCIA', 'SIN MORADOR', 'NADIE EN', 'DIRECCION INCORRECTA', 'DIRECCION INEXISTENTE']) => Tracking::STATUS_FAILURE,
            $has(['ENTREGAD']) => Tracking::STATUS_DELIVERED,
            $has(['DISPONIBLE PARA RETIRO', 'LISTO PARA RETIRO', 'DISPONIBLE EN']) => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            $has(['EN RUTA', 'EN REPARTO']) => Tracking::STATUS_OUT_FOR_DELIVERY,
            $has(['PRE RECEPCION']) => Tracking::STATUS_PRE_TRANSIT,
            $has(['TRANSITO', 'RETIRO DESDE', 'RECEPCION', 'TRANSFERENCIA', 'RETENCION', 'INCIDENCIA', 'RECIBID', 'DESCARGAD', 'CARGAD', 'ADMITID', 'EN CENTRO', 'EN BODEGA']) => Tracking::STATUS_IN_TRANSIT,
            $has(['EMITID', 'GENERAD', 'CREAD', 'PREPARACION', 'INGRESAD']) => Tracking::STATUS_PRE_TRANSIT,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    /**
     * Chilexpress labels its event times as UTC, but they're Chilean times, so the offset is ignored. The date and
     * hour are used when there's no combined time.
     */
    private function _parseTime(mixed $dateTime, mixed $date = null, mixed $hour = null): ?DateTime
    {
        $value = null;

        if (is_string($dateTime) && preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}(?::\d{2})?)/', $dateTime, $matches)) {
            $value = $matches[1] . ' ' . $matches[2];
        } elseif (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $value = $date . ' ' . ($this->_formatTime(is_string($hour) ? ' ' . $hour : null) ?? '00:00');
        }

        if ($value === null) {
            return null;
        }

        try {
            return new DateTime($value, new DateTimeZone(self::TIMEZONE));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Decodes a JSON response and adds Chilexpress's errors. Chilexpress gives a result code with every response, and
     * anything other than 0 is an error, with its description and any details.
     *
     * @param bool $emptyIsData Whether "no information found" is an empty result rather than an error
     */
    private function _parseResponse(Response $response, bool $emptyIsData = false): array
    {
        $content = trim($response->getContent());

        if ($content === '') {
            return [];
        }

        $data = $response->json();
        $statusCode = Arr::get($data, 'statusCode');

        if (!$response->getErrorMessage() && (!is_numeric($statusCode) || (int)$statusCode === 0)) {
            return $data;
        }

        // "No se encontró información" is an empty list, such as a commune without offices
        if ($emptyIsData && (int)$statusCode === -1) {
            $response->setErrorMessage(null);

            return $data;
        }

        $messages = [];

        foreach ([Arr::get($data, 'statusDescription'), Arr::get($data, 'message')] as $message) {
            if (is_string($message) && trim($message) !== '') {
                $messages[] = trim($message);
            }
        }

        foreach ((array)(Arr::get($data, 'errors') ?? []) as $error) {
            if (is_string($error) && trim($error) !== '') {
                $messages[] = trim($error);
            }
        }

        if ($messages) {
            $data['__errors'] = array_values(array_unique($messages));
        }

        return $data;
    }

    private function _normalize(string $value): string
    {
        $value = strtr(mb_strtoupper(trim($value)), [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
            'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U', '’' => '', '\'' => '',
        ]);

        return trim((string)preg_replace('/[^A-Z0-9]+/', ' ', $value));
    }

    private function _toNumber(?string $value): int|float|string
    {
        $value = trim((string)$value);

        if (!preg_match('/^\d+$/', $value)) {
            return $value;
        }

        // Transport order numbers have 12 digits, which fit an integer on 64-bit PHP
        return PHP_INT_SIZE >= 8 || strlen($value) < 10 ? (int)$value : (float)$value;
    }
}
