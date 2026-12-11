<?php
namespace verbb\shippy\models;

use verbb\shippy\carriers\CarrierInterface;

/**
 * A place a carrier delivers to for the customer to collect from, such as a parcel locker, shop or post office.
 * Pass one as the `pickupPoint` label option to deliver a shipment there.
 */
class PickupPoint extends Model
{
    // Constants
    // =========================================================================

    public const TYPE_LOCKER = 'locker';
    public const TYPE_SHOP = 'shop';
    public const TYPE_POST_OFFICE = 'postOffice';
    public const TYPE_DEPOT = 'depot';


    // Properties
    // =========================================================================

    protected ?CarrierInterface $carrier = null;
    protected string $id = '';
    protected ?string $name = null;
    protected ?string $type = null;
    protected ?Address $address = null;
    protected ?float $latitude = null;
    protected ?float $longitude = null;
    protected ?int $distance = null;
    protected array $openingHours = [];
    protected array $response = [];


    // Public Methods
    // =========================================================================

    public function __toString(): string
    {
        return $this->id;
    }

    public function getCarrier(): ?CarrierInterface
    {
        return $this->carrier;
    }

    public function setCarrier(?CarrierInterface $carrier): PickupPoint
    {
        $this->carrier = $carrier;

        return $this;
    }

    /**
     * The carrier's ID for the point, which labels send to the carrier.
     */
    public function getId(): string
    {
        return $this->id;
    }

    public function setId(string|int $id): PickupPoint
    {
        $this->id = (string)$id;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): PickupPoint
    {
        $this->name = $name;

        return $this;
    }

    /**
     * One of the `TYPE_*` constants where the carrier says, or `null`.
     */
    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(?string $type): PickupPoint
    {
        $this->type = $type;

        return $this;
    }

    public function getAddress(): ?Address
    {
        return $this->address;
    }

    public function setAddress(Address|array|null $address): PickupPoint
    {
        $this->address = is_array($address) ? new Address($address) : $address;

        return $this;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function setLatitude(float|string|null $latitude): PickupPoint
    {
        $this->latitude = is_numeric($latitude) ? (float)$latitude : null;

        return $this;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function setLongitude(float|string|null $longitude): PickupPoint
    {
        $this->longitude = is_numeric($longitude) ? (float)$longitude : null;

        return $this;
    }

    /**
     * The distance in metres from the address the points were looked up for, where the carrier gives it.
     */
    public function getDistance(): ?int
    {
        return $this->distance;
    }

    public function setDistance(int|float|string|null $distance): PickupPoint
    {
        $this->distance = is_numeric($distance) ? (int)round((float)$distance) : null;

        return $this;
    }

    /**
     * Opening hours as a list of periods, each with an ISO-8601 `day` (1 for Monday to 7 for Sunday) and `open` and
     * `close` times as `HH:MM`. A day with a lunch break has two periods, and a closed day has none.
     */
    public function getOpeningHours(): array
    {
        return $this->openingHours;
    }

    public function setOpeningHours(array $openingHours): PickupPoint
    {
        $this->openingHours = $openingHours;

        return $this;
    }

    public function getResponse(): array
    {
        return $this->response;
    }

    public function setResponse(array $response): PickupPoint
    {
        $this->response = $response;

        return $this;
    }

    public function toArray(): array
    {
        // Remove debug/info attributes
        $vars = parent::toArray();
        unset($vars['carrier'], $vars['response']);

        return $vars;
    }
}
