# Pickup Points
Many carriers deliver to pickup points, such as parcel lockers, partner shops and post offices, where the customer collects their parcel. Shippy can look up the pickup points near an address, so a customer can choose one, and then send the chosen point with the label.

## Checking Support
Not every carrier has pickup points. Call `canFetchPickupPoints()` on a configured carrier before looking them up. Some services only deliver to a pickup point, and `isPickupPointService()` tells you whether a rate's service is one of them, so you can ask the customer to choose a point before they check out.

```php
if ($carrier->canFetchPickupPoints() && $carrier->isPickupPointService($rate->getServiceCode())) {
    // Ask the customer to choose a pickup point
}
```

## Looking Up Pickup Points
Pass `getPickupPoints()` the [Address](docs:models/address) to search near, usually the customer's shipping address. Carriers search by whatever their API accepts, most often the postcode and country, so include as much of the address as you have.

```php
use verbb\shippy\models\Address;

$address = new Address([
    'street1' => 'Invalidenstraße 1',
    'city' => 'Berlin',
    'postalCode' => '10115',
    'countryCode' => 'DE',
]);

$response = $carrier->getPickupPoints($address, [
    'limit' => 10,
]);

foreach ($response->getPickupPoints() as $pickupPoint) {
    echo $pickupPoint->getName() . ', ' . $pickupPoint->getAddress()->getStreet1();
}
```

The `limit` option is the most points to return, which carriers apply where their API allows. Other options depend on the carrier and are listed on its page.

The [PickupPointResponse](docs:models/pickup-point-response) holds a [PickupPoint](docs:models/pickup-point) for each point, with its ID, name, address, location, distance and opening hours where the carrier gives them. Any problems are returned from `getErrors()` and `getFailures()`, as for rates. A carrier without pickup points returns a `configuration` failure rather than throwing an exception.

## Delivering to a Pickup Point
Store the chosen point's ID, or the whole point, with the order. When you create the label, pass it as the `pickupPoint` option, and the carrier sends it in its shipment request.

```php
$response = $shipment->getLabels($rate, [
    'pickupPoint' => $pickupPoint,
]);
```

The option accepts a [PickupPoint](docs:models/pickup-point), an array of its properties, or the carrier's ID for the point, such as `'pickupPoint' => 'BER123'`. The shipment's `to` address stays the customer's own address, because carriers use it to notify the customer.
