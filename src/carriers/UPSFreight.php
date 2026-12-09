<?php
namespace verbb\shippy\carriers;


use verbb\shippy\models\Failure;
use verbb\shippy\models\Label;
use verbb\shippy\models\LabelResponse;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\RateResponse;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\TrackingResponse;

/**
 * @deprecated in 1.5.0. UPS stopped supporting its freight APIs on 1 May 2024, when they moved to TForce Freight,
 * so every request returns a configuration failure.
 */
class UPSFreight extends UPS
{
    // Constants
    // =========================================================================

    private const UNAVAILABLE_MESSAGE = 'UPS stopped supporting its freight APIs on 1 May 2024, when they moved to TForce Freight. The UPS Freight carrier is deprecated and will be removed in Shippy 2.';


    // Static Methods
    // =========================================================================

    public static function getName(): string
    {
        return 'UPS Freight';
    }

    public static function getSupportedLabelFormats(): array
    {
        return [Label::FORMAT_GIF];
    }


    // Properties
    // =========================================================================

    protected ?string $freightClass = '50';
    protected ?string $freightService = '308';
    protected ?string $freightPackingType = 'BAG';
    protected ?string $pickupDate = null;
    protected ?string $earliestTimeReady = '0900';
    protected ?string $latestTimeReady = '1700';
    protected ?string $shipmentBillingOption = '10';
    protected ?string $alternateRateOptions = '3';


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        if (!$this->pickupDate) {
            $this->pickupDate = date('Ymd');
        }

        parent::init();
    }

    public function getFreightClass(): ?string
    {
        return $this->freightClass;
    }

    public function setFreightClass(?string $freightClass): UPS
    {
        $this->freightClass = $freightClass;
        return $this;
    }

    public function getFreightService(): ?string
    {
        return $this->freightService;
    }

    public function setFreightService(?string $freightService): UPS
    {
        $this->freightService = $freightService;
        return $this;
    }

    public function getFreightPackingType(): ?string
    {
        return $this->freightPackingType;
    }

    public function setFreightPackingType(?string $freightPackingType): UPS
    {
        $this->freightPackingType = $freightPackingType;
        return $this;
    }

    public function getRates(Shipment $shipment): ?RateResponse
    {
        return new RateResponse([
            'response' => $this->createUnavailableResponseData(Failure::OPERATION_RATES, self::UNAVAILABLE_MESSAGE),
        ]);
    }

    public function getTrackingStatus(array $trackingNumbers, array $options = []): ?TrackingResponse
    {
        return new TrackingResponse([
            'response' => $this->createUnavailableResponseData(Failure::OPERATION_TRACKING, self::UNAVAILABLE_MESSAGE),
        ]);
    }

    public function getLabels(Shipment $shipment, Rate $rate, array $options = []): ?LabelResponse
    {
        return new LabelResponse([
            'response' => $this->createUnavailableResponseData(Failure::OPERATION_LABELS, self::UNAVAILABLE_MESSAGE),
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function getPackages(Shipment $shipment): array
    {
        return array_map(function($key, Package $package) use ($shipment) {
            return [
                'Description' => 'FRS-Freight-' . $key,
                'Weight' => [
                    'Value' => $package->getWeight(),
                    'UnitOfMeasurement' => [
                        'Code' => $this->_getWeightUnit($shipment),
                    ],
                ],
                'Dimensions' => [
                    'Length' => $package->getLength(),
                    'Width' => $package->getWidth(),
                    'Height' => $package->getHeight(),
                    'UnitOfMeasurement' => [
                        'Code' => $this->_getDimensionUnit($shipment),
                    ],
                ],
                'FreightClass' => $this->freightClass,
                'NumberOfPieces' => '1',
                'PackagingType' => [
                    'Code' => $this->freightPackingType,
                ],
            ];
        }, array_keys($shipment->getPackages()), $shipment->getPackages());
    }

    protected function getLabelFormatOptionPaths(): array
    {
        return [];
    }


    // Private Methods
    // =========================================================================

    private function _getWeightUnit(Shipment $shipment): string
    {
        $unit = self::getWeightUnit($shipment);

        return match ($unit) {
            'lb' => 'LBS',
            'kg' => 'KGS',
        };
    }

    private function _getDimensionUnit(Shipment $shipment): string
    {
        $unit = self::getDimensionUnit($shipment);

        return match ($unit) {
            'in' => 'IN',
            'cm' => 'CM',
        };
    }
}
