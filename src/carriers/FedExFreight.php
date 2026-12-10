<?php
namespace verbb\shippy\carriers;

use Illuminate\Support\Arr;
use PhpUnitsOfMeasure\PhysicalQuantity\Mass;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\Shippy;
use verbb\shippy\models\Address;
use verbb\shippy\models\LabelResponse;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Request;
use verbb\shippy\models\Shipment;

class FedExFreight extends FedEx
{
    // Constants
    // =========================================================================

    // FedEx Freight LTL rates are only fetched for shipments of at least this many pounds
    public const MINIMUM_WEIGHT_LB = 150;


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'FedEx Freight';
    }


    // Properties
    // =========================================================================

    protected ?Address $billing = null;
    protected ?Address $shipper = null;
    protected ?string $freightAccountNumber = null;
    protected string $freightClass = 'CLASS_050';
    protected ?string $subPackagingType = null;


    // Public Methods
    // =========================================================================

    public function getBilling(): ?Address
    {
        return $this->billing;
    }

    public function setBilling(Address $billing): FedExFreight
    {
        $this->billing = $billing;
        return $this;
    }

    public function getShipper(): ?Address
    {
        return $this->shipper;
    }

    public function setShipper(Address $shipper): FedExFreight
    {
        $this->shipper = $shipper;
        return $this;
    }

    public function getFreightAccountNumber(): ?string
    {
        return $this->freightAccountNumber;
    }

    public function setFreightAccountNumber(?string $freightAccountNumber): FedExFreight
    {
        $this->freightAccountNumber = $freightAccountNumber;
        return $this;
    }

    public function getFreightClass(): string
    {
        return $this->freightClass;
    }

    public function setFreightClass(?string $freightClass): FedExFreight
    {
        $this->freightClass = $freightClass ?: 'CLASS_050';
        return $this;
    }

    public function getSubPackagingType(): ?string
    {
        return $this->subPackagingType;
    }

    public function setSubPackagingType(?string $subPackagingType): FedExFreight
    {
        $this->subPackagingType = $subPackagingType ?: null;
        return $this;
    }

    /**
     * @throws InvalidRequestException
     */
    public function getRates(Shipment $shipment): ?RateResponse
    {
        $this->validate('freightAccountNumber', 'shipper', 'billing');

        // FedEx Freight LTL is for shipments of 150 lb or more, whatever units the packages use
        $totalWeight = 0;

        foreach ($shipment->getPackages() as $package) {
            $totalWeight += (new Mass((float)$package->getWeight(4), $package->getWeightUnit()))->toUnit('lb');
        }

        if ($totalWeight < self::MINIMUM_WEIGHT_LB) {
            Shippy::debug('{name}: No rates for {weight} lb, as FedEx Freight is only quoted for shipments of {minimum} lb or more.', [
                'name' => static::getName(),
                'weight' => round($totalWeight, 2),
                'minimum' => self::MINIMUM_WEIGHT_LB,
            ]);

            return null;
        }

        return parent::getRates($shipment);
    }

    /**
     * @throws InvalidRequestException
     */
    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        $this->validate('freightAccountNumber', 'shipper', 'billing');

        return parent::getLabels($shipment, $rate, $options);
    }


    // Protected Methods
    // =========================================================================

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
            'freightRequestedShipment' => [
                'shipper' => [
                    'address' => $this->getAddress($this->shipper),
                ],
                'recipient' => [
                    'address' => $this->getAddress($shipment->getTo()),
                ],
                'shippingChargesPayment' => [
                    'payor' => [
                        'responsibleParty' => [
                            'accountNumber' => [
                                'value' => $this->freightAccountNumber,
                            ],
                        ],
                    ],
                    'paymentType' => 'SENDER',
                ],
                'requestedPackageLineItems' => $this->getFreightPackages($shipment, $this->subPackagingType ?? 'BAG'),
                'freightShipmentDetail' => [
                    'role' => 'SHIPPER',
                    'accountNumber' => [
                        'value' => $this->freightAccountNumber,
                    ],
                    'fedExFreightBillingContactAndAddress' => [
                        'address' => $this->getAddress($this->billing),
                    ],
                    'totalHandlingUnits' => count($shipment->getPackages()),
                    'lineItem' => $this->getFreightLineItems($shipment, $this->subPackagingType ?? 'BAG'),
                ],
            ],
        ];

        return new Request([
            'endpoint' => 'rate/v1/freight/rates/quotes',
            'payload' => [
                'json' => $payload,
            ],
        ]);
    }

    protected function getLabelRequest(Shipment $shipment, Rate $rate, array $options = []): Request
    {
        // FedEx Freight labels don't take a bag as their packaging, so pallets are the default
        $subPackagingType = $this->subPackagingType ?? 'PALLET';

        $payload = [
            'labelResponseOptions' => Arr::get($options, 'labelResponseOptions', 'LABEL'),
            'accountNumber' => [
                'value' => $this->accountNumber,
            ],
            'oneLabelAtATime' => false,
            'freightRequestedShipment' => array_filter([
                'shipper' => [
                    'address' => $this->getAddress($this->shipper),
                    'contact' => $this->getShipperContact($shipment),
                ],
                'recipient' => [
                    'address' => $this->getAddress($shipment->getTo()),
                    'contact' => $this->getContact($shipment->getTo()),
                ],
                'serviceType' => $rate->getServiceCode(),
                'pickupType' => Arr::get($options, 'pickupType', $this->pickupType),
                'packagingType' => $this->packagingType,
                // The Freight LTL API takes the total weight in whole units
                'totalWeight' => (int)ceil($this->getTotalWeight($shipment)),
                'shippingChargesPayment' => [
                    'paymentType' => 'SENDER',
                    'payor' => [
                        'responsibleParty' => [
                            'accountNumber' => [
                                'value' => $this->freightAccountNumber,
                            ],
                        ],
                    ],
                ],
                'freightShipmentDetail' => [
                    'role' => 'SHIPPER',
                    'fedExFreightAccountNumber' => [
                        'value' => $this->freightAccountNumber,
                    ],
                    'fedExFreightBillingContactAndAddress' => array_filter([
                        'contact' => array_filter($this->getContact($this->billing)),
                        'address' => $this->getAddress($this->billing),
                    ]),
                    'totalHandlingUnits' => count($shipment->getPackages()),
                    'lineItem' => $this->getFreightLineItems($shipment, $subPackagingType, true),
                ],
                'labelSpecification' => array_filter([
                    'labelFormatType' => Arr::get($options, 'labelFormatType', 'COMMON2D'),
                    'labelStockType' => Arr::get($options, 'labelStockType', 'PAPER_4X6'),
                    'imageType' => Arr::get($options, 'imageType', 'PDF'),
                    'customerSpecifiedDetail' => Arr::get($options, 'customerSpecifiedDetail'),
                ]),
                // Such as a bill of lading, which FedEx returns with the shipment
                'shippingDocumentSpecification' => Arr::get($options, 'shippingDocumentSpecification'),
                'requestedPackageLineItems' => $this->getFreightPackages($shipment, $subPackagingType),
            ]),
        ];

        return new Request([
            'method' => 'POST',
            'endpoint' => 'ship/v1/freight/shipments',
            'payload' => [
                'json' => $payload,
            ],
        ]);
    }

    /**
     * The shipper's contact details, with any it doesn't have, such as a phone number, from the shipment's sender.
     * FedEx needs a name and phone number, and the shipper can be an address on its own.
     */
    protected function getShipperContact(Shipment $shipment): array
    {
        $contact = $this->getContact($this->shipper);

        foreach ($this->getContact($shipment->getFrom()) as $key => $value) {
            if (($contact[$key] ?? '') === '') {
                $contact[$key] = $value;
            }
        }

        return $contact;
    }

    /**
     * Each package is one handling unit, and its own freight line item.
     */
    protected function getFreightLineItems(Shipment $shipment, string $subPackagingType, bool $forLabel = false): array
    {
        $packages = $shipment->getPackages();

        return array_map(function($key, Package $package) use ($shipment, $subPackagingType, $forLabel) {
            $lineItem = [
                'id' => 'id_' . $key,
                'freightClass' => $this->freightClass,
                'subPackagingType' => $subPackagingType,
                'pieces' => 1,
                'handlingUnits' => 1,
                'weight' => [
                    'units' => strtoupper(self::getWeightUnit($shipment)),
                    'value' => $package->getWeight(),
                ],
                'dimensions' => $this->getFreightDimensions($shipment, $package, $forLabel),
            ];

            if ($forLabel) {
                $lineItem['description'] = $package->getDescription() ?: ($package->getContent() ?: 'Freight');
            }

            return $lineItem;
        }, array_keys($packages), $packages);
    }

    protected function getFreightPackages(Shipment $shipment, string $subPackagingType): array
    {
        $packages = $shipment->getPackages();

        return array_map(function($key, Package $package) use ($shipment, $subPackagingType) {
            return [
                'subPackagingType' => $subPackagingType,
                'groupPackageCount' => 1,
                'weight' => [
                    'units' => strtoupper(self::getWeightUnit($shipment)),
                    'value' => $package->getWeight(),
                ],
                'dimensions' => $this->getFreightDimensions($shipment, $package),
                'associatedFreightLineItems' => [
                    [
                        'id' => 'id_' . $key,
                    ],
                ],
            ];
        }, array_keys($packages), $packages);
    }

    protected function getFreightDimensions(Shipment $shipment, Package $package, bool $integers = false): array
    {
        // Dimensions are whole numbers, which freight labels need as integers
        $dimension = fn(string $value) => $integers ? (int)$value : $value;

        return [
            'length' => $dimension($package->getLength(0)),
            'width' => $dimension($package->getWidth(0)),
            'height' => $dimension($package->getHeight(0)),
            'units' => strtoupper(self::getDimensionUnit($shipment)),
        ];
    }
}
