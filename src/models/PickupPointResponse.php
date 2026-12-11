<?php
namespace verbb\shippy\models;

class PickupPointResponse extends ResourceResponse
{
    // Properties
    // =========================================================================

    protected array $pickupPoints = [];


    // Public Methods
    // =========================================================================

    /**
     * @return PickupPoint[]
     */
    public function getPickupPoints(): array
    {
        return $this->pickupPoints;
    }

    public function setPickupPoints(array $pickupPoints): PickupPointResponse
    {
        $this->pickupPoints = $pickupPoints;

        return $this;
    }
}
