<?php
namespace verbb\shippy\carriers;

use DateTime;
use Illuminate\Support\Arr;
use verbb\shippy\exceptions\InvalidRequestException;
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

class Bring extends AbstractCarrier
{
    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'Bring';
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
        return "https://tracking.bring.com/tracking/{$trackingNumber}";
    }

    public static function getServiceCodes(): array
    {
        return [
            // https://developer.bring.com/files/Labelspecifications_for_Bring_v_4_991.pdf
            // Bring Parcels AB
            '0330' => 'Business Parcel',
            '0331' => 'Business Parcel Return',
            '0332' => 'Business Parcel Bulk',
            '0333' => 'Business Parcel Return Bulk',
            '0336' => 'Business Pallet',
            '0340' => 'PickUp Parcel',
            '0341' => 'PickUp Parcel Return',
            '0342' => 'PickUp Parcel Bulk',
            '0343' => 'PickUp Parcel Return Bulk',
            '0349' => 'Home Delivery Parcel',

            // Parcel Domestic
            '3570' => 'Pakke i postkassen (sporbar)',
            '3584' => 'Pakke i postkassen',
            '4850' => 'Ekspress neste dag',
            '5000' => 'Pakke til bedrift',
            '5100' => 'Stykkgods til bedrift',
            '5300' => 'Partigods til bedrift',
            '5400' => 'Pall til bedrift',
            '5600' => 'Pakke levert hjem',
            '5800' => 'Pakke til hentested',
            '9000' => 'Retur pakke fra bedrift',
            '9100' => 'Retur stykkgods fra bedrift',
            '9300' => 'Retur fra hentested',
            '9600' => 'Returekspress',
        ];
    }


    // Properties
    // =========================================================================

    protected ?string $username = null;
    protected ?string $apiKey = null;
    protected ?string $customerNumber = null;
    protected ?string $clientUrl = null;
    protected bool $includeVat = true;
    protected bool $useNetPrices = false;


    // Public Methods
    // =========================================================================

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(?string $username): Bring
    {
        $this->username = $username;
        return $this;
    }

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): Bring
    {
        $this->apiKey = $apiKey;
        return $this;
    }

    public function getCustomerNumber(): ?string
    {
        return $this->customerNumber;
    }

    public function setCustomerNumber(?string $customerNumber): Bring
    {
        $this->customerNumber = $customerNumber;
        return $this;
    }

    public function getClientUrl(): ?string
    {
        return $this->clientUrl;
    }

    public function setClientUrl(?string $clientUrl): Bring
    {
        $this->clientUrl = $clientUrl;
        return $this;
    }

    public function getIncludeVat(): bool
    {
        return $this->includeVat;
    }

    public function setIncludeVat(bool $includeVat): Bring
    {
        $this->includeVat = $includeVat;
        return $this;
    }

    public function getUseNetPrices(): bool
    {
        return $this->useNetPrices;
    }

    public function setUseNetPrices(bool $useNetPrices): Bring
    {
        $this->useNetPrices = $useNetPrices;
        return $this;
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('username', 'apiKey');

        if ($this->useNetPrices && !$this->customerNumber) {
            return new RateResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_RATES, 'Bring net prices need a customer number.'),
                'rates' => [],
            ]);
        }

        $serviceCodes = $this->_getRequestedServiceCodes();

        // None of the allowed services are Bring services, so there's nothing to quote
        if (!$serviceCodes) {
            return new RateResponse([
                'response' => [],
                'rates' => [],
            ]);
        }

        $payload = [
            'fromPostalCode' => $shipment->getFrom()->getPostalCode(),
            'fromCountryCode' => $shipment->getFrom()->getCountryCode(),
            'toPostalCode' => $shipment->getTo()->getPostalCode(),
            'toCountryCode' => $shipment->getTo()->getCountryCode(),

            'products' => array_map(function($code) {
                $product = ['id' => $code];

                // Agreement prices are only calculated for services requested with a customer number
                if ($this->useNetPrices) {
                    $product['customerNumber'] = $this->customerNumber;
                }

                return $product;
            }, $serviceCodes),

            'packages' => array_map(function($key, Package $package) {
                return [
                    'id' => (string)($key + 1),
                    // Shipping Guide weighs packages in grams, but labels use the carrier's kilograms
                    'grossWeight' => (int)round((float)$package->getWeight(3) * 1000),
                    'height' => (float)$package->getHeight(),
                    'length' => (float)$package->getLength(),
                    'width' => (float)$package->getWidth(),
                ];
            }, array_keys($shipment->getPackages()), $shipment->getPackages()),
        ];

        $request = new Request([
            'method' => 'POST',
            'endpoint' => 'shippingguide/api/v2/products',
            'payload' => [
                // Options belong to the request, beside its consignments
                'json' => [
                    // Tells whether the parcel is delivered at a post office when it is shipped.
                    // A surcharge will be applied for SERVICEPAKKE and BPAKKE_DOR-DOR
                    'postingAtPostoffice' => false,
                    'withExpectedDelivery' => true,
                    'withGuiInformation' => true,
                    'withPrice' => true,
                    'consignments' => [$payload],
                ],
            ],
        ]);

        $data = $this->fetchRates($request, function(Response $response) {
            $json = $response->json();

            // Invalid requests report field errors
            foreach (Arr::get($json, 'fieldErrors') ?: [] as $fieldError) {
                $json = $this->_addCarrierError($json, Failure::OPERATION_RATES, $response, Arr::get($fieldError, 'code'), Arr::get($fieldError, 'message'));
            }

            // Each service reports its own errors, which aren't flagged via HTTP status codes
            foreach (Arr::get($json, 'consignments.0.products') ?: [] as $service) {
                foreach (Arr::get($service, 'errors') ?: [] as $serviceError) {
                    $errorCode = Arr::get($serviceError, 'errorCode') ?: Arr::get($serviceError, 'code');
                    $errorMessage = Arr::get($serviceError, 'description');

                    if ($errorCode || $errorMessage) {
                        $json = $this->_addCarrierError($json, Failure::OPERATION_RATES, $response, $errorCode, implode(': ', array_filter([Arr::get($service, 'id'), $errorCode, $errorMessage])));
                    }
                }
            }

            return $json;
        });

        $rates = [];

        foreach (Arr::get($data, 'consignments.0.products') ?: [] as $service) {
            $price = $this->_getServicePrice($service);

            // Services Bring can't quote report an error instead of a price
            if (!$price) {
                continue;
            }

            $rates[] = new Rate([
                'carrier' => $this,
                'response' => $service,
                'serviceName' => Arr::get($service, 'guiInformation.displayName') ?: Arr::get($service, 'guiInformation.productName', ''),
                'serviceCode' => Arr::get($service, 'id'),
                'deliveryDays' => is_numeric($workingDays = Arr::get($service, 'expectedDelivery.workingDays')) ? (int)$workingDays : null,
                'deliveryDate' => Arr::get($service, 'expectedDelivery.formattedExpectedDeliveryDate', ''),
                'rate' => $price['amount'],
                'currency' => $price['currency'],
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
        $this->validate('username', 'apiKey');

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', $trackingNumber);

            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'tracking/api/v2/tracking.json',
                'payload' => [
                    'query' => [
                        'q' => $trackingNumber,
                    ],
                ],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                $json = $response->json();

                // A number Bring can't find is reported as an error in place of its consignment
                foreach (Arr::get($json, 'consignmentSet') ?: [] as $consignment) {
                    if ($error = Arr::get($consignment, 'error')) {
                        $code = Arr::get($error, 'code');

                        $json = $this->_addCarrierError($json, Failure::OPERATION_TRACKING, $response, $code !== null ? (string)$code : null, Arr::get($error, 'message'));
                    }
                }

                return $json;
            });

            $responses[$trackingNumber] = $data;

            foreach (Arr::get($data, 'consignmentSet') ?: [] as $consignment) {
                if ((string)Arr::get($consignment, 'error.code') === '404') {
                    $tracking[] = new Tracking([
                        'carrier' => $this,
                        'response' => $consignment,
                        'trackingNumber' => $trackingNumber,
                        'status' => Tracking::STATUS_NOT_FOUND,
                    ]);

                    continue;
                }

                $packages = Arr::get($consignment, 'packageSet') ?: [];

                // A package number tracks that package, and a consignment number tracks all of its packages
                $matchingPackages = array_values(array_filter($packages, function($package) use ($trackingNumber) {
                    return (string)Arr::get($package, 'packageNumber') === $trackingNumber;
                }));

                $packages = $matchingPackages ?: $packages;

                if (!$packages) {
                    continue;
                }

                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => count($packages) === 1 ? $packages[0] : $consignment,
                    'trackingNumber' => $trackingNumber,
                    'status' => $this->_getPackagesStatus($packages),
                    'estimatedDelivery' => $this->_getEstimatedDelivery($packages),
                    'details' => $this->_getTrackingDetails($packages),
                ]);
            }
        }

        return new TrackingResponse([
            'response' => $this->combineTrackingResponses($responses),
            'tracking' => $tracking,
        ]);
    }

    /**
     * @throws InvalidRequestException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('username', 'apiKey', 'customerNumber');
        $options = $this->resolveLabelOptions($options);

        $shipDate = (new DateTime())->modify('+1 day')->format('c');

        // Test bookings are marked by a header, as Bring no longer reads the payload's `testIndicator`
        $payload = [
            'schemaVersion' => 1,
            'consignments' => [
                [
                    'packages' => array_map(function($package) {
                        // Bring takes whole centimetres, so dimensions are rounded up to cover the package
                        return [
                            'weightInKg' => (float)$package->getWeight(3),
                            'dimensions' => [
                                'heightInCm' => (int)ceil((float)$package->getHeight()),
                                'lengthInCm' => (int)ceil((float)$package->getLength()),
                                'widthInCm' => (int)ceil((float)$package->getWidth()),
                            ],
                        ];
                    }, $shipment->getPackages()),
                    'parties' => [
                        'recipient' => [
                            'addressLine' => $shipment->getTo()->getStreet1(),
                            'addressLine2' => $shipment->getTo()->getStreet2(),
                            'city' => $shipment->getTo()->getCity(),
                            'contact' => [
                                'email' => $shipment->getTo()->getEmail(),
                                'phoneNumber' => $shipment->getTo()->getPhone(),
                            ],
                            'name' => $shipment->getTo()->getFullName(),
                            'countryCode' => $shipment->getTo()->getCountryCode(),
                            'postalCode' => $shipment->getTo()->getPostalCode(),
                        ],
                        'sender' => [
                            'addressLine' => $shipment->getFrom()->getStreet1(),
                            'addressLine2' => $shipment->getFrom()->getStreet2(),
                            'city' => $shipment->getFrom()->getCity(),
                            'contact' => [
                                'email' => $shipment->getFrom()->getEmail(),
                                'phoneNumber' => $shipment->getFrom()->getPhone(),
                            ],
                            'name' => $shipment->getFrom()->getFullName(),
                            'countryCode' => $shipment->getFrom()->getCountryCode(),
                            'postalCode' => $shipment->getFrom()->getPostalCode(),
                        ],
                    ],
                    'product' => [
                        'customerNumber' => $this->customerNumber,
                        'id' => $rate->getServiceCode(),

                    ],
                    'shippingDateTime' => $shipDate,
                ],
            ],
        ];

        $headers = [];

        if (!$this->isProduction()) {
            $headers['X-Bring-Test-Indicator'] = 'true';
        }

        $request = new Request([
            'method' => 'POST',
            'endpoint' => 'booking/api/create',
            'payload' => [
                'headers' => $headers,
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            $json = $response->json();

            $consignments = Arr::get($json, 'consignments') ?: [];

            // Rejected bookings can return a list of booking responses
            if (isset($json[0])) {
                foreach ($json as $booking) {
                    $consignments = array_merge($consignments, Arr::get($booking, 'consignments') ?: []);
                }
            }

            // Booking errors are reported per consignment, and successful consignments can have `errors: null`
            foreach ($consignments as $consignment) {
                foreach (Arr::get($consignment, 'errors') ?: [] as $error) {
                    foreach (Arr::get($error, 'messages') ?: [] as $message) {
                        if ($errorMessage = Arr::get($message, 'message')) {
                            $json = $this->_addCarrierError($json, Failure::OPERATION_LABELS, $response, Arr::get($error, 'code'), $errorMessage);
                        }
                    }
                }
            }

            return $json;
        });

        $labels = [];

        foreach (Arr::get($data, 'consignments') ?: [] as $consignment) {
            $errors = Arr::get($consignment, 'errors');

            if (!$errors) {
                $trackingNumber = Arr::get($consignment, 'confirmation.consignmentNumber');
                $labelFile = $this->_getConsignmentLabelFile($consignment);

                // A failed download is reported rather than returned as the label
                if (!isset($labelFile['data'])) {
                    $data = $this->mergeResponseErrors($data, $labelFile, $trackingNumber);

                    continue;
                }

                $labels[] = new Label([
                    'carrier' => $this,
                    'response' => $consignment,
                    'rate' => $rate,
                    'trackingNumber' => $trackingNumber,
                    'labelData' => Arr::get($labelFile, 'data', ''),
                    'labelMime' => Arr::get($labelFile, 'mime', 'application/pdf'),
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
            'base_uri' => 'https://api.bring.com/',
            'headers' => [
                'X-MyBring-API-Uid' => $this->username,
                'X-MyBring-API-Key' => $this->apiKey,
                'X-Bring-Client-URL' => $this->clientUrl,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);
    }


    // Private Methods
    // =========================================================================

    private function _mapTrackingStatus(string $status): string
    {
        return match ($status) {
            'ATTEMPTED_DELIVERY', 'TERMINAL', 'NOTIFICATION_SENT', 'IN_TRANSIT', 'INTERNATIONAL', 'HANDED_IN', 'DEVIATION', 'DELIVERY_ORDERED', 'DELIVERY_CHANGED', 'DELIVERY_CANCELLED', 'COLLECTED', 'CUSTOMS' => Tracking::STATUS_IN_TRANSIT,
            'TRANSPORT_TO_RECIPIENT' => Tracking::STATUS_OUT_FOR_DELIVERY,
            'DELIVERED' => Tracking::STATUS_DELIVERED,
            'PRE_NOTIFIED' => Tracking::STATUS_PRE_TRANSIT,
            'READY_FOR_PICKUP' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            'RETURN', 'DELIVERED_SENDER' => Tracking::STATUS_RETURN_TO_SENDER,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    /**
     * The services to quote, which are the allowed services when they're restricted.
     */
    private function _getRequestedServiceCodes(): array
    {
        $serviceCodes = array_map('strval', array_keys(self::getServiceCodes()));

        if (!$this->getAllowedServiceCodes()) {
            return $serviceCodes;
        }

        $allowedServiceCodes = array_map('strval', $this->getAllowedServiceCodes());

        return array_values(array_intersect($serviceCodes, $allowedServiceCodes));
    }

    /**
     * A service's price and currency, or `null` when Bring didn't price it.
     */
    private function _getServicePrice(array $service): ?array
    {
        $price = null;

        if ($this->useNetPrices) {
            $price = Arr::get($service, 'price.netPrice');
        }

        // Bring returns its list price when it can't calculate an agreement price
        $price = $price ?: Arr::get($service, 'price.listPrice');
        $amount = Arr::get($price ?: [], 'priceWithoutAdditionalServices.' . ($this->includeVat ? 'amountWithVAT' : 'amountWithoutVAT'));

        if (!is_numeric($amount)) {
            return null;
        }

        return [
            'amount' => (string)$amount,
            'currency' => Arr::get($price, 'currencyCode'),
        ];
    }

    /**
     * Records an error from Bring's response as both an error and a carrier failure.
     */
    private function _addCarrierError(array $json, string $operation, Response $response, ?string $code, ?string $message): array
    {
        $message = $message ?: $code;

        if (!$message) {
            return $json;
        }

        $json['__errors'][] = $message;

        $json['__failures'][] = $this->createFailure($operation, [
            'category' => Failure::CATEGORY_CARRIER,
            'code' => $code,
            'message' => $message,
            'statusCode' => $response->getResponse() ? $response->getStatusCode() : null,
        ]);

        return $json;
    }

    /**
     * The status of a package, or of a consignment from the package furthest from delivery.
     */
    private function _getPackagesStatus(array $packages): string
    {
        $statuses = array_map(function($package) {
            // Bring lists events newest first
            return $this->_mapTrackingStatus((string)Arr::get($package, 'eventSet.0.status', ''));
        }, $packages);

        $undelivered = array_values(array_filter($statuses, function($status) {
            return $status !== Tracking::STATUS_DELIVERED;
        }));

        return $undelivered[0] ?? $statuses[0];
    }

    private function _getEstimatedDelivery(array $packages): ?string
    {
        foreach ($packages as $package) {
            if ($date = Arr::get($package, 'dateOfEstimatedDelivery')) {
                return $date;
            }
        }

        return null;
    }

    private function _getTrackingDetails(array $packages): array
    {
        $details = [];

        foreach ($packages as $package) {
            foreach (Arr::get($package, 'eventSet') ?: [] as $event) {
                $location = implode(', ', array_filter([
                    Arr::get($event, 'city', ''),
                    Arr::get($event, 'postalCode', ''),
                    Arr::get($event, 'country', ''),
                ]));

                $description = Arr::get($event, 'description', '');
                $date = Arr::get($event, 'dateIso', '');

                // Consignment events are repeated for each of its packages
                $key = implode('|', [$date, Arr::get($event, 'status', ''), $description, $location]);

                $details[$key] ??= new TrackingDetail([
                    'location' => $location,
                    'description' => $description,
                    'date' => $date,
                ]);
            }
        }

        $details = array_values($details);

        // Packages are listed in turn, so their events are put back in order, newest first
        if (count($packages) > 1) {
            usort($details, function(TrackingDetail $a, TrackingDetail $b) {
                return ($b->getDate()?->getTimestamp() ?? 0) <=> ($a->getDate()?->getTimestamp() ?? 0);
            });
        }

        return $details;
    }

    /**
     * The consignment's label, which Bring can return in the booking response or as a link to download.
     */
    private function _getConsignmentLabelFile(array $consignment): array
    {
        if ($base64 = Arr::get($consignment, 'confirmation.labels.base64')) {
            return [
                'data' => $base64,
                'mime' => $this->getLabelMime('PDF'),
            ];
        }

        if ($url = Arr::get($consignment, 'confirmation.links.labels')) {
            return $this->_getLabelFile($url);
        }

        return [
            '__errors' => ['Bring returned a booking without a label.'],
            '__failures' => [
                $this->createFailure(Failure::OPERATION_LABELS, [
                    'category' => Failure::CATEGORY_CARRIER,
                    'message' => 'Bring returned a booking without a label.',
                ]),
            ],
        ];
    }

    private function _getLabelFile(string $url): array
    {
        $labelFile = $this->fetchLabelFile(new Request([
            'method' => 'GET',
            'endpoint' => $url,
            'httpClient' => $this->createHttpClient(),
        ]));

        if (!isset($labelFile['content'])) {
            return $labelFile;
        }

        $content = $labelFile['content'];
        $contentType = $labelFile['contentType'];

        if (!$contentType && str_starts_with(ltrim($content), '^XA')) {
            $contentType = 'application/octet-stream';
        }

        return [
            'data' => base64_encode($content),
            'mime' => $this->getLabelMime($contentType ?: 'PDF'),
        ];
    }
}
