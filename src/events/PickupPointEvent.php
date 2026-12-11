<?php
namespace verbb\shippy\events;

use verbb\shippy\carriers\CarrierInterface;
use verbb\shippy\models\Request;

class PickupPointEvent extends ModelEvent
{
    // Properties
    // =========================================================================

    protected ?CarrierInterface $carrier = null;
    protected ?Request $request = null;
    protected array $data = [];


    // Public Methods
    // =========================================================================

    public function getCarrier(): ?CarrierInterface
    {
        return $this->carrier;
    }

    public function setCarrier(?CarrierInterface $carrier): PickupPointEvent
    {
        $this->carrier = $carrier;

        return $this;
    }

    public function getRequest(): ?Request
    {
        return $this->request;
    }

    public function setRequest(?Request $request): PickupPointEvent
    {
        $this->request = $request;

        return $this;
    }

    public function getData(): array
    {
        return $this->data;
    }

    public function setData(array $data): PickupPointEvent
    {
        $this->data = $data;

        return $this;
    }
}
