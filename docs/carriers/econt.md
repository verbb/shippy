# Econt
Shippy provides the following feature support for Econt.

- Rates
- Tracking
- Labels
- Pickup points

Shippy connects to Econt Express through its e-Econt services. Econt is Bulgaria's largest courier, and delivers to the customer's address, to an Econt office or to an Econtomat parcel machine. Econt calculates the prices for the account you connect with.

## API Credentials
Econt's services use the username and password of an e-Econt account. Any e-Econt user can connect.

1. Register at [e-Econt](https://ee.econt.com/load_direct.php?target=Register), or ask your Econt representative for an account linked to your contract.
1. Pass the account's username and password as `username` and `password`.

```php
use verbb\shippy\carriers\Econt;

new Econt([
    'isProduction' => true,
    'username' => '••••••••',
    'password' => '••••••••',
]);
```

With `isProduction` set to `false`, Shippy connects to Econt's demo system, which is separate from the live system. Econt publishes a demo login on its [services page](https://ee.econt.com/services/), so you can try every feature without an account. Shipments created on the demo system are test shipments.

## Services
Econt has no service codes of its own. It prices a shipment by where it's delivered, so Shippy's services are the delivery types.

| Service code | What it books |
| --- | --- |
| `door` | Delivery to the customer's address. |
| `office` | Delivery to an Econt office the customer chooses. |
| `aps` | Delivery to an Econtomat parcel machine the customer chooses. |

`office` and `aps` deliver only to a pickup point, so `isPickupPointService()` returns `true` for them, and a label for either needs the point the customer chose.

An Econtomat takes one parcel up to 61 × 44 × 37 cm, so Shippy only quotes `aps` for a shipment with one package that fits.

## Sending From an Office
By default, Econt collects shipments from the shipment's `from` address. If you hand parcels in at an Econt office, set `senderOfficeCode` to that office's code, which is often cheaper.

```php
new Econt([
    // ...
    'senderOfficeCode' => '1107',
]);
```

## Rates
Econt calculates each service's price for the shipment, in one request. An office or Econtomat delivery is priced to the office and Econtomat nearest the `to` address, which Shippy looks up first, as for [pickup points](#pickup-points). If Econt can't find one near the address, that service isn't quoted.

Prices are in the currency Econt gives, which is euros for Bulgaria since 1 January 2026. Each rate has Econt's expected delivery date.

Econt needs the town's name and its postcode to match. Within Bulgaria, a town and postcode are enough for a price, and addresses outside Bulgaria also need a street.

## Pickup Points
Look up the Econt offices and Econtomats near the customer's address with `getPickupPoints()`. Read [Pickup Points](docs:get-started/pickup-points) for how a customer chooses one and how it's sent with the label.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'street1' => 'пл. Свобода 6',
    'city' => 'Русе',
    'postalCode' => '7000',
    'countryCode' => 'BG',
]), [
    'limit' => 10,
]);
```

Shippy asks Econt to place the address, then returns the offices and Econtomats in its town, nearest first, with their distance from the address. Without a street, or with a street Econt doesn't know, Shippy searches from the town centre, which Econt can place for most towns. When Econt can't place the address at all, Shippy returns the offices Econt finds nearest it, which never include Econtomats and have no distance. If neither works for a town, pass its Econt city ID as the `cityId` option. Every point Shippy returns has its city ID in its `response`, at `address.city.id`.

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return. Defaults to 10. Set it to `0` for every point in the town. |
| `type` | `office` for offices only, or `aps` for Econtomats only. Both are returned by default. |
| `cityId` | Econt's ID for a town, to list its points without placing the address. |
| `language` | `en` for the English names Econt gives, in place of Bulgarian. |

Each point's ID is its Econt office code, such as `7020`. Offices have the `postOffice` type and Econtomats the `locker` type. Opening hours are Econt's weekday hours from Monday to Friday and its half-day hours on Saturday. Econtomats are given their hours for every day of the week. Points that don't take parcels, such as pallet depots, are left out.

## Labels
Pass the chosen point as the `pickupPoint` label option for the `office` and `aps` services. It can be a `PickupPoint`, its properties as an array, or its office code. The `door` service ignores it and delivers to the shipment's `to` address.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => '7020',
]);
```

Shippy creates one Econt shipment holding every package, with one tracking number and one PDF label. The label's ID is the shipment number. Econt checks the office when it creates the label, and refuses one that can't receive the shipment, even when it priced the delivery there.

The sender and receiver each need a name and phone number. When an address has a company name, the company is sent as the client and the person at the address as its agent. Econt reads the street, number and other details from one line, so Shippy sends both address lines together. Bulgarian addresses can be in Bulgarian or in Latin letters.

Econt requires a description of the contents. Shippy sends the first package's description, or `Goods` when there's none. A shipment due on a weekend or public holiday is delivered on the next working day.

### Label Options
Other label options are added to Econt's label, and replace any of its own values. You can use them for Econt's label fields, such as cash on delivery, declared value, your order number or who pays.

```php
$labelResponse = $shipment->getLabels($rate, [
    'shipmentDescription' => 'Books',
    'orderNumber' => 'ORDER-1001',
    'services' => [
        'cdAmount' => 25.50,
        'cdType' => 'get',
        'cdCurrency' => 'EUR',
    ],
]);
```

`requestCourierTimeFrom` and `requestCourierTimeTo` are sent with the label rather than in it, and ask Econt to collect the shipment from your address between those times, such as `'10:00'` and `'17:00'`. Econt needs a currency for cash on delivery and declared value.

## Tracking
Tracking returns each shipment's Econt events, newest first, with their dates and offices. Econt's statuses are mapped to Shippy's, so a shipment waiting at an office or Econtomat is `available_for_pickup` and one the customer has received is `delivered`. A shipment number Econt doesn't know is returned with the `not_found` status. Econt's English status, such as `Arrived in office`, is the tracking's status detail.
