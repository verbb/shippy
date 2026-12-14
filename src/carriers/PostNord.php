<?php
namespace verbb\shippy\carriers;

use verbb\shippy\exceptions\InvalidRequestException;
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

use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Support\Arr;
use Psr\Http\Message\RequestInterface;

class PostNord extends AbstractCarrier
{
    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'PostNord';
    }

    public static function getWeightUnit(Shipment $shipment): string
    {
        return 'kg';
    }

    public static function getDimensionUnit(Shipment $shipment): string
    {
        return 'cm';
    }

    public static function getTrackingUrl(string $trackingNumber): ?string
    {
        return 'https://tracking.postnord.com/se/?id=' . rawurlencode($trackingNumber);
    }

    /**
     * PostNord's basic service codes for parcels, as used in its booking instructions.
     */
    public static function getServiceCodes(): array
    {
        return [
            '17' => 'MyPack Home',
            '18' => 'Parcel',
            '19' => 'MyPack Collect',
            '86' => 'Varubrev',
        ];
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_PDF, Label::FORMAT_ZPL];
    }

    public static function supportsPickupPoints(): bool
    {
        return true;
    }

    /**
     * MyPack Collect only delivers to a service point. Without a chosen point, PostNord delivers to the default
     * service point for the recipient's postcode.
     */
    public static function getPickupPointServiceCodes(): array
    {
        return ['19'];
    }


    // Properties
    // =========================================================================

    protected ?string $apiKey = null;
    protected ?string $customerNumber = null;
    protected ?string $applicationId = null;


    // Public Methods
    // =========================================================================

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function setApiKey(?string $apiKey): PostNord
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    public function getCustomerNumber(): ?string
    {
        return $this->customerNumber;
    }

    public function setCustomerNumber(?string $customerNumber): PostNord
    {
        $this->customerNumber = $customerNumber;

        return $this;
    }

    public function getApplicationId(): ?string
    {
        return $this->applicationId;
    }

    public function setApplicationId(string|int|null $applicationId): PostNord
    {
        $this->applicationId = $applicationId !== null ? (string)$applicationId : null;

        return $this;
    }

    /**
     * PostNord has no rates API and charges contract prices, so rates come only from a price table.
     */
    public function canFetchRates(): bool
    {
        return $this->getPriceTable() !== null;
    }

    /**
     * Bookings are invoiced to a PostNord customer number, and need the application ID PostNord issues with the key.
     */
    public function canCreateLabels(): bool
    {
        return $this->customerNumber && $this->applicationId;
    }

    public function getRates(Shipment $shipment): ?RateResponse
    {
        return $this->getPriceTableRateResponse($shipment, $this->_getCurrency($shipment->getFrom()->getCountryCode()));
    }

    /**
     * @throws InvalidRequestException
     */
    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        $this->validate('apiKey');

        $responses = [];
        $tracking = [];

        foreach ($trackingNumbers as $trackingNumber) {
            $trackingNumber = str_replace(' ', '', (string)$trackingNumber);

            $request = new Request([
                'method' => 'GET',
                'endpoint' => 'rest/shipment/v5/trackandtrace/findByIdentifier.json',
                'payload' => [
                    'query' => [
                        'id' => $trackingNumber,
                        'locale' => $options['locale'] ?? 'en',
                    ],
                ],
            ]);

            $data = $this->fetchTracking($request, function(Response $response) {
                return $this->_addFaults($response->json(), Failure::OPERATION_TRACKING, $response);
            });

            $responses[$trackingNumber] = $data;
            $shipments = Arr::get($data, 'TrackingInformationResponse.shipments') ?: [];

            // An unknown number returns no shipments and no fault
            if (!$shipments && !isset($data['__errors'])) {
                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => $data,
                    'trackingNumber' => $trackingNumber,
                    'status' => Tracking::STATUS_NOT_FOUND,
                ]);

                continue;
            }

            foreach ($shipments as $trackedShipment) {
                $items = Arr::get($trackedShipment, 'items') ?: [];

                // An item ID tracks that item, and a shipment ID tracks all of its items
                $matchingItems = array_values(array_filter($items, function($item) use ($trackingNumber) {
                    return strcasecmp((string)Arr::get($item, 'itemId'), $trackingNumber) === 0;
                }));

                $status = count($matchingItems) === 1 ? Arr::get($matchingItems[0], 'status') : Arr::get($trackedShipment, 'status');

                $tracking[] = new Tracking([
                    'carrier' => $this,
                    'response' => count($matchingItems) === 1 ? $matchingItems[0] : $trackedShipment,
                    'trackingNumber' => $trackingNumber,
                    'status' => $this->_mapTrackingStatus((string)$status),
                    'estimatedDelivery' => Arr::get($trackedShipment, 'estimatedTimeOfArrival'),
                    'details' => $this->_getTrackingDetails($matchingItems ?: $items),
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
        $this->validate('apiKey', 'customerNumber', 'applicationId');

        // Read before the options are resolved, which removes the pickup point
        $pickupPoint = $this->getPickupPointOption($options);
        $options = $this->resolveLabelOptions($options);

        $from = $shipment->getFrom();
        $to = $shipment->getTo();
        $serviceCode = (string)$rate->getServiceCode();
        $issuerCode = Arr::get($options, 'issuerCode') ?: $this->_getIssuerCode($from->getCountryCode());

        // The issuer code is the PostNord company the customer number belongs to, which is in the sender's country
        if (!$issuerCode) {
            return new LabelResponse([
                'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, 'PostNord labels need a sender in Denmark, Finland, Norway or Sweden, or the issuerCode option.'),
            ]);
        }

        $packages = $shipment->getPackages();
        $additionalServiceCodes = array_map('strval', (array)Arr::get($options, 'additionalServiceCodes', []));
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $parties = [
            'consignor' => [
                'issuerCode' => $issuerCode,
                'partyIdentification' => [
                    'partyId' => $this->customerNumber,
                    // PostNord's static type for a customer number
                    'partyIdType' => '160',
                ],
                'party' => $this->_getParty($from),
            ],
            'consignee' => [
                'party' => $this->_getParty($to),
            ],
        ];

        // A chosen service point is the delivery party, with the Optional Service Point add-on
        if ($pickupPoint && $this->isPickupPointService($serviceCode)) {
            // PostNord needs the point's name, so a point given only by its ID is looked up
            if (!$pickupPoint->getName()) {
                $countryCode = $pickupPoint->getAddress()?->getCountryCode() ?: $to->getCountryCode();
                $data = $this->_fetchServicePoint($pickupPoint->getId(), $countryCode);

                if (!$servicePoint = Arr::get($data, 'servicePointInformationResponse.servicePoints.0')) {
                    return new LabelResponse([
                        'response' => isset($data['__errors']) ? $data : $this->mergeResponseErrors($data, $this->createUnavailableResponseData(Failure::OPERATION_LABELS, "PostNord has no service point “{$pickupPoint->getId()}” in {$countryCode}.")),
                    ]);
                }

                $pickupPoint = $this->_createPickupPoint($servicePoint);
            }

            $parties['deliveryParty'] = $this->_getDeliveryParty($pickupPoint, $to);
            $additionalServiceCodes[] = 'A7';
        }

        $service = ['basicServiceCode' => $serviceCode];

        if ($additionalServiceCodes = array_values(array_unique($additionalServiceCodes))) {
            $service['additionalServiceCode'] = $additionalServiceCodes;
        }

        $shipmentPayload = [
            // A zero ID lets PostNord allocate shipment and item IDs from its own ranges
            'shipmentIdentification' => [
                'shipmentId' => '0',
            ],
            'dateAndTimes' => [
                'loadingDate' => $now,
            ],
            'service' => $service,
            'numberOfPackages' => [
                'value' => count($packages),
            ],
            'totalGrossWeight' => [
                'value' => round(array_sum(array_map(fn(Package $package) => (float)$package->getWeight(3), $packages)), 3),
                'unit' => 'KGM',
            ],
            'parties' => $parties,
            'goodsItem' => array_map(fn(Package $package) => $this->_getGoodsItem($package), array_values($packages)),
        ];

        if ($reference = Arr::get($options, 'reference')) {
            $shipmentPayload['references'] = [
                [
                    'referenceNo' => (string)$reference,
                    'referenceType' => 'CU',
                ],
            ];
        }

        $payload = [
            'messageDate' => $now,
            'messageFunction' => 'Instruction',
            'messageId' => (string)(Arr::get($options, 'messageId') ?: bin2hex(random_bytes(7))),
            'application' => [
                'applicationId' => is_numeric($this->applicationId) ? (int)$this->applicationId : $this->applicationId,
                'name' => 'Shippy',
            ],
            'updateIndicator' => 'Original',
            'shipment' => [$shipmentPayload],
        ];

        $format = strtolower((string)Arr::get($options, 'labelFormat', Label::FORMAT_PDF)) === Label::FORMAT_ZPL ? Label::FORMAT_ZPL : Label::FORMAT_PDF;

        $request = new Request([
            'method' => 'POST',
            'endpoint' => "rest/shipment/v3/edi/labels/{$format}",
            'payload' => [
                'query' => array_replace($this->_getLabelQuery($format, $options), (array)Arr::get($options, 'query', [])),
                'json' => $payload,
            ],
        ]);

        $data = $this->fetchLabels($request, function(Response $response) {
            $json = $this->_addFaults($response->json(), Failure::OPERATION_LABELS, $response);
            $booking = Arr::get($json, 'bookingResponse') ?: $json;

            foreach (Arr::get($booking, 'idInformation') ?: [] as $information) {
                if (($status = Arr::get($information, 'status')) && $status !== 'OK') {
                    $json = $this->_addError($json, Failure::OPERATION_LABELS, $response, $status, "PostNord returned the booking status “{$status}”.");
                }
            }

            foreach (Arr::get($json, 'labelPrintout') ?: [] as $printout) {
                foreach (Arr::get($printout, 'itemIds') ?: [] as $item) {
                    if (($status = Arr::get($item, 'status')) && $status !== 'OK') {
                        $itemId = Arr::get($item, 'itemIds');

                        $json = $this->_addError($json, Failure::OPERATION_LABELS, $response, $status, "PostNord couldn’t print a label for {$itemId}: {$status}.");
                    }
                }
            }

            return $json;
        });

        $bookingId = Arr::get($data, 'bookingResponse.bookingId') ?: Arr::get($data, 'bookingId');
        $labels = [];

        foreach (Arr::get($data, 'labelPrintout') ?: [] as $printout) {
            $content = (string)Arr::get($printout, 'printout.data', '');

            if ($content === '') {
                continue;
            }

            // PDFs arrive encoded as base64, and ZPL as plain text
            if (strtolower((string)Arr::get($printout, 'printout.encoding')) !== 'base64') {
                $content = base64_encode($content);
            }

            $labels[] = new Label([
                'carrier' => $this,
                'response' => $printout,
                'rate' => $rate,
                'trackingNumber' => (string)Arr::get($printout, 'itemIds.0.itemIds', ''),
                'labelId' => (string)$bookingId,
                'labelData' => $content,
                'labelMime' => $this->getLabelMime((string)Arr::get($printout, 'printout.labelFormat', $format)),
            ]);
        }

        if (!$labels && !isset($data['__errors'])) {
            $data = $this->mergeResponseErrors($data, [
                '__errors' => ['PostNord returned a booking without a label.'],
                '__failures' => [
                    $this->createFailure(Failure::OPERATION_LABELS, [
                        'category' => Failure::CATEGORY_CARRIER,
                        'message' => 'PostNord returned a booking without a label.',
                    ]),
                ],
            ]);
        }

        return new LabelResponse([
            'response' => $data,
            'labels' => $labels,
        ]);
    }

    /**
     * Looks up the service points nearest an address. Options are `limit` (10 by default), `agreementCountry`
     * (the sender's country, so only points that country's customers can use are returned), `context` and `typeId`.
     *
     * @throws InvalidRequestException
     */
    public function getPickupPoints(Address $address, array $options = []): ?PickupPointResponse
    {
        $this->validate('apiKey');

        $typeId = Arr::get($options, 'typeId');

        $query = array_filter([
            'returnType' => 'json',
            'countryCode' => $address->getCountryCode(),
            'agreementCountry' => Arr::get($options, 'agreementCountry'),
            'city' => $address->getCity(),
            // PostNord wants postcodes without spaces, though hyphens are part of some
            'postalCode' => str_replace(' ', '', $address->getPostalCode()),
            'streetName' => $address->getStreet1(),
            'numberOfServicePoints' => (int)Arr::get($options, 'limit', 10),
            'context' => Arr::get($options, 'context', 'optionalservicepoint'),
            'responseFilter' => 'public',
            'typeId' => is_array($typeId) ? implode(',', $typeId) : $typeId,
        ], fn($value) => $value !== null && $value !== '');

        $request = new Request([
            'method' => 'GET',
            'endpoint' => 'rest/businesslocation/v5/servicepoints/nearest/byaddress',
            'payload' => [
                'query' => $query,
            ],
        ]);

        $data = $this->fetchPickupPoints($request, function(Response $response) {
            return $this->_addFaults($response->json(), Failure::OPERATION_PICKUP_POINTS, $response);
        });

        $pickupPoints = [];

        foreach (Arr::get($data, 'servicePointInformationResponse.servicePoints') ?: [] as $servicePoint) {
            $pickupPoints[] = $this->_createPickupPoint($servicePoint);
        }

        return new PickupPointResponse([
            'response' => $data,
            'pickupPoints' => $pickupPoints,
        ]);
    }

    public function getHttpClient(): HttpClient
    {
        $stack = HttpClient::createHandlerStack($this->getHttpHandler());

        // PostNord takes the key as a query parameter. It's added here, so it stays out of logged request payloads
        $stack->push(Middleware::mapRequest(function(RequestInterface $request) {
            return $request->withUri(Uri::withQueryValue($request->getUri(), 'apikey', (string)$this->apiKey));
        }), 'apikey');

        return $this->createHttpClient([
            'base_uri' => $this->isProduction() ? 'https://api2.postnord.com/' : 'https://atapi2.postnord.com/',
            'handler' => $stack,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getLabelFormatOptions(string $format, array $labelOptions): array
    {
        return ['labelFormat' => $format];
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return ['labelFormat'];
    }


    // Private Methods
    // =========================================================================

    private function _mapTrackingStatus(string $status): string
    {
        return match (strtoupper($status)) {
            'CREATED', 'INFORMED' => Tracking::STATUS_PRE_TRANSIT,
            'EN_ROUTE', 'DELAYED', 'EXPECTED_DELAY' => Tracking::STATUS_IN_TRANSIT,
            // Waiting at a service point or parcel locker for the recipient to collect
            'AVAILABLE_FOR_DELIVERY' => Tracking::STATUS_AVAILABLE_FOR_PICKUP,
            'DELIVERED' => Tracking::STATUS_DELIVERED,
            'DELIVERY_IMPOSSIBLE', 'DELIVERY_REFUSED', 'STOPPED' => Tracking::STATUS_FAILURE,
            'RETURNED' => Tracking::STATUS_RETURN_TO_SENDER,
            default => Tracking::STATUS_UNKNOWN,
        };
    }

    /**
     * The events of the tracked items, newest first. Shipment-level events are repeated on each item.
     */
    private function _getTrackingDetails(array $items): array
    {
        $details = [];

        foreach ($items as $item) {
            foreach (Arr::get($item, 'events') ?: [] as $event) {
                $location = implode(', ', array_filter([
                    Arr::get($event, 'location.displayName') ?: Arr::get($event, 'location.name'),
                    Arr::get($event, 'location.city'),
                    Arr::get($event, 'location.country'),
                ]));

                $description = (string)Arr::get($event, 'eventDescription', '');
                $date = (string)Arr::get($event, 'eventTime', '');
                $key = implode('|', [$date, Arr::get($event, 'eventCode', ''), $description, $location]);

                $details[$key] ??= new TrackingDetail([
                    'location' => $location,
                    'description' => $description,
                    'date' => $date,
                ]);
            }
        }

        $details = array_values($details);

        // PostNord lists events oldest first
        usort($details, function(TrackingDetail $a, TrackingDetail $b) {
            return ($b->getDate()?->getTimestamp() ?? 0) <=> ($a->getDate()?->getTimestamp() ?? 0);
        });

        return $details;
    }

    private function _createPickupPoint(array $servicePoint): PickupPoint
    {
        // The visiting address guides the customer, and the delivery address is what labels use
        $address = Arr::get($servicePoint, 'visitingAddress') ?: Arr::get($servicePoint, 'deliveryAddress') ?: [];
        $coordinates = Arr::get($servicePoint, 'coordinates.0') ?: [];

        return new PickupPoint([
            'carrier' => $this,
            'response' => $servicePoint,
            'id' => (string)Arr::get($servicePoint, 'servicePointId', ''),
            'name' => Arr::get($servicePoint, 'name'),
            'type' => $this->_mapPickupPointType((string)Arr::get($servicePoint, 'type.groupTypeName', '')),
            'address' => [
                'companyName' => (string)Arr::get($servicePoint, 'name', ''),
                'street1' => $this->_getStreet($address),
                'city' => (string)Arr::get($address, 'city', ''),
                'postalCode' => (string)Arr::get($address, 'postalCode', ''),
                'countryCode' => (string)Arr::get($address, 'countryCode', ''),
            ],
            'latitude' => Arr::get($coordinates, 'northing'),
            'longitude' => Arr::get($coordinates, 'easting'),
            'distance' => Arr::get($servicePoint, 'routeDistance'),
            'openingHours' => $this->_getOpeningHours(Arr::get($servicePoint, 'openingHours.postalServices') ?: []),
        ]);
    }

    private function _mapPickupPointType(string $groupTypeName): ?string
    {
        $groupTypeName = strtolower($groupTypeName);

        return match (true) {
            str_contains($groupTypeName, 'box'), str_contains($groupTypeName, 'locker') => PickupPoint::TYPE_LOCKER,
            str_contains($groupTypeName, 'agent'), str_contains($groupTypeName, 'store'), str_contains($groupTypeName, 'shop') => PickupPoint::TYPE_SHOP,
            str_contains($groupTypeName, 'office'), str_contains($groupTypeName, 'posthus'), str_contains($groupTypeName, 'postbutik') => PickupPoint::TYPE_POST_OFFICE,
            str_contains($groupTypeName, 'terminal'), str_contains($groupTypeName, 'depot') => PickupPoint::TYPE_DEPOT,
            default => null,
        };
    }

    private function _getOpeningHours(array $periods): array
    {
        $days = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];
        $openingHours = [];

        foreach ($periods as $period) {
            $day = $days[strtolower((string)Arr::get($period, 'openDay'))] ?? null;
            $open = $this->_formatTime((string)Arr::get($period, 'openTime'));
            $close = $this->_formatTime((string)Arr::get($period, 'closeTime'));

            if ($day && $open && $close) {
                $openingHours[] = [
                    'day' => $day,
                    'open' => $open,
                    'close' => $close,
                ];
            }
        }

        return $openingHours;
    }

    private function _formatTime(string $time): ?string
    {
        if (!preg_match('/^(\d{1,2}):?(\d{2})/', $time, $matches)) {
            return null;
        }

        return sprintf('%02d:%s', $matches[1], $matches[2]);
    }

    private function _getStreet(array $address): string
    {
        return trim(Arr::get($address, 'streetName', '') . ' ' . Arr::get($address, 'streetNumber', ''));
    }

    private function _getParty(Address $address): array
    {
        $party = [
            'nameIdentification' => [
                'name' => $address->getCompanyName() ?: $address->getFullName(),
            ],
            'address' => [
                'streets' => array_values(array_filter([$address->getStreet1(), $address->getStreet2()])),
                'postalCode' => $address->getPostalCode(),
                'city' => $address->getCity(),
                'countryCode' => $address->getCountryCode(),
            ],
        ];

        // PostNord sends delivery notifications by SMS and email, so the phone is used for both calls and texts
        $contact = array_filter([
            'contactName' => $address->getFullName(),
            'emailAddress' => $address->getEmail(),
            'phoneNo' => $address->getPhone(),
            'smsNo' => $address->getPhone(),
        ]);

        if ($contact) {
            $party['contact'] = $contact;
        }

        return $party;
    }

    /**
     * Looks up a service point by its ID, which is only unique within a country.
     */
    private function _fetchServicePoint(string $id, string $countryCode): array
    {
        $request = new Request([
            'method' => 'GET',
            'endpoint' => 'rest/businesslocation/v5/servicepoints/ids',
            'payload' => [
                'query' => [
                    'returnType' => 'json',
                    'countryCode' => $countryCode,
                    'ids' => $id,
                    'responseFilter' => 'public',
                ],
            ],
        ]);

        return $this->fetchLabels($request, function(Response $response) {
            return $this->_addFaults($response->json(), Failure::OPERATION_LABELS, $response);
        });
    }

    /**
     * The service point a label is delivered to. Its delivery address goes on the label, as it was returned by
     * the lookup.
     */
    private function _getDeliveryParty(PickupPoint $pickupPoint, Address $to): array
    {
        $deliveryParty = [
            'partyIdentification' => [
                'partyId' => $pickupPoint->getId(),
                // PostNord's static type for a service point ID
                'partyIdType' => '156',
            ],
        ];

        $deliveryAddress = Arr::get($pickupPoint->getResponse(), 'deliveryAddress');
        $address = $pickupPoint->getAddress();

        if ($deliveryAddress) {
            $streets = array_values(array_filter([$this->_getStreet($deliveryAddress)]));
            $postalCode = (string)Arr::get($deliveryAddress, 'postalCode', '');
            $city = (string)Arr::get($deliveryAddress, 'city', '');
            $countryCode = (string)Arr::get($deliveryAddress, 'countryCode', '');
        } else {
            $streets = $address ? array_values(array_filter([$address->getStreet1(), $address->getStreet2()])) : [];
            $postalCode = $address?->getPostalCode() ?? '';
            $city = $address?->getCity() ?? '';
            $countryCode = $address?->getCountryCode() ?? '';
        }

        $deliveryParty['party'] = array_filter([
            'nameIdentification' => array_filter(['name' => $pickupPoint->getName()]),
            'address' => array_filter([
                'streets' => $streets,
                'postalCode' => $postalCode,
                'city' => $city,
                'countryCode' => $countryCode ?: $to->getCountryCode(),
            ]),
        ]);

        return $deliveryParty;
    }

    private function _getGoodsItem(Package $package): array
    {
        $item = [
            // A zero ID lets PostNord allocate the item ID
            'itemIdentification' => [
                'itemId' => '0',
            ],
            'grossWeight' => [
                'value' => (float)$package->getWeight(3),
                'unit' => 'KGM',
            ],
            // PostNord takes whole centimetres, so dimensions are rounded up to cover the package
            'dimensions' => [
                'height' => ['value' => (int)ceil((float)$package->getHeight()), 'unit' => 'CMT'],
                'width' => ['value' => (int)ceil((float)$package->getWidth()), 'unit' => 'CMT'],
                'length' => ['value' => (int)ceil((float)$package->getLength()), 'unit' => 'CMT'],
            ],
        ];

        $goodsItem = [
            'packageTypeCode' => 'PC',
            'items' => [$item],
        ];

        if ($description = $package->getDescription()) {
            $goodsItem['goodsDescription'] = $description;
        }

        return $goodsItem;
    }

    private function _getLabelQuery(string $format, array $options): array
    {
        $query = [
            'labelType' => 'standard',
            'pnInfoText' => 'false',
            'labelsPerPage' => 100,
            'page' => 1,
            'processOffline' => 'false',
            'storeLabel' => 'false',
        ];

        if ($format === Label::FORMAT_ZPL) {
            return [
                'multiZPL' => 'false',
                'cutter' => 'false',
                'dpmm' => '8dpmm',
                'labelLength' => 190,
            ] + $query;
        }

        return [
            'paperSize' => Arr::get($options, 'paperSize', 'A4'),
            'rotate' => 0,
            'multiPDF' => 'false',
        ] + $query;
    }

    /**
     * The PostNord company a customer number belongs to, by the sender's country.
     */
    private function _getIssuerCode(string $countryCode): ?string
    {
        return match (strtoupper($countryCode)) {
            'DK' => 'Z11',
            'SE' => 'Z12',
            'NO' => 'Z13',
            'FI' => 'Z14',
            default => null,
        };
    }

    /**
     * The currency PostNord invoices in from the sender's country, for price tables that don't set one.
     */
    private function _getCurrency(string $countryCode): ?string
    {
        return match (strtoupper($countryCode)) {
            'DK' => 'DKK',
            'SE' => 'SEK',
            'NO' => 'NOK',
            'FI' => 'EUR',
            default => null,
        };
    }

    /**
     * Adds the faults PostNord reports in a response, which can sit at the top level or inside the response's
     * wrapper, even when the HTTP status is 200.
     */
    private function _addFaults(array $json, string $operation, Response $response): array
    {
        $faults = [];

        foreach ([$json, Arr::get($json, 'servicePointInformationResponse'), Arr::get($json, 'TrackingInformationResponse'), Arr::get($json, 'bookingResponse')] as $container) {
            if (is_array($container)) {
                $faults = array_merge($faults, Arr::get($container, 'compositeFault.faults') ?: []);
            }
        }

        // PostNord also lists rules it only logs for now, which don't stop a booking
        $faults = array_filter($faults, fn($fault) => !in_array('LOG_MODE', array_column(Arr::get($fault, 'faultReferences') ?: [], 'value'), true));

        foreach ($faults as $fault) {
            $code = Arr::get($fault, 'faultCode');

            $json = $this->_addError($json, $operation, $response, $code !== null ? (string)$code : null, Arr::get($fault, 'explanationText'));
        }

        // Validation errors from the gateway can be a plain message
        if (!$faults && is_string($message = Arr::get($json, 'message')) && $message !== '') {
            $json = $this->_addError($json, $operation, $response, null, $message);
        }

        return $json;
    }

    /**
     * Records an error from PostNord's response as both an error and a carrier failure.
     */
    private function _addError(array $json, string $operation, Response $response, ?string $code, ?string $message): array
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
}
