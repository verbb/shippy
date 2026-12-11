# Chronopost
Shippy provides the following feature support for Chronopost.

- Rates
- Tracking
- Labels
- Pickup points

Shippy connects to Chronopost's web services, which quote your contract's prices with QuickCost, create labels, track parcels and look up Chrono Relais pickup points.

Chronopost support is at Spec level. Shippy's requests are checked against the schemas in the WSDLs Chronopost publishes for each web service, and its handling of responses follows those schemas, but they haven't yet been checked against a Chronopost account. Chronopost has no separate test environment, so it'll move up a level once it has been run against a merchant's own account.

## API Credentials
Rates, labels and pickup points need a Chronopost business contract. Tracking needs no credentials.

1. Ask your Chronopost sales contact for web service access on your contract.
1. Pass your Chronopost account number, which Chronopost also calls the contract number, as `accountNumber`, and the web services password Chronopost gives you as `password`.
1. If your contract has sub-accounts, pass the one to bill labels to as `subAccount`.

```php
use verbb\shippy\carriers\Chronopost;

new Chronopost([
    'accountNumber' => '••••••••',
    'password' => '••••••',
]);
```

Without them, `canFetchRates()`, `canCreateLabels()` and `canFetchPickupPoints()` return `false`, and the methods return a `configuration` failure. Tracking works either way.

Chronopost has no test environment, so `isProduction` makes no difference. Every label Shippy creates is a real Chronopost label.

## Prices
Rates come from Chronopost's QuickCost web service, which quotes your contract's price for each Chronopost product on the route. Shippy quotes each package and adds the prices, and a service is offered when every package has a price for it. Rates are in euros and include French VAT. Set `includeTax` to `false` for prices before VAT.

```php
new Chronopost([
    // ...
    'includeTax' => false,
]);
```

QuickCost leaves out options and surcharges, such as the fuel surcharge, insurance and Saturday delivery, so the price you're billed can be higher.

If you'd rather use your own prices, set a [price table](docs:get-started/price-tables) with the service codes below, and Shippy quotes from it in place of QuickCost. A price table also works without credentials.

## Services
| Service code | Product code | What it books |
| --- | --- | --- |
| `chrono-10` | `02` | Delivery in France before 10 am the next working day. |
| `chrono-13` | `01` | Delivery in France before 1 pm the next working day. |
| `chrono-13-bal` | `58` | Delivery in France before 1 pm the next working day, to the letterbox. |
| `chrono-18` | `16` | Delivery in France before 6 pm the next working day. |
| `chrono-relais` | `86` | Delivery in France to a Chrono Relais pickup point the customer chooses. |
| `chrono-express` | `17` | Express international delivery. |
| `chrono-classic` | `44` | Economy international delivery, within Europe. |

The product codes are on the `Chronopost::PRODUCT_CODES` constant. Chronopost only quotes the products your contract includes. `isPickupPointService('chrono-relais')` returns `true`, and a label for it needs the point the customer chose.

## Pickup Points
Look up the Chrono Relais pickup points near the customer's address with `getPickupPoints()`. Shippy searches from the address's street, postcode, city and country, and returns the nearest points first. Points Chronopost marks as inactive are left out. Read [Pickup Points](docs:get-started/pickup-points) for how a customer chooses one and how it's sent with the label.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'street1' => '5 rue du Bellay',
    'city' => 'Paris',
    'postalCode' => '75004',
    'countryCode' => 'FR',
]), [
    'limit' => 10,
]);
```

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return. Defaults to 10. |
| `maxDistance` | How far from the address to search, in kilometres. Defaults to 10. |
| `weight` | The parcel's weight, so only points that accept it are returned. All points are returned by default. |
| `shippingDate` | The date the parcel is sent, as a `DateTime` or `d/m/Y`, so only points open around its delivery are returned. Defaults to tomorrow. |
| `language` | The language for the response, such as `FR` (the default) or `EN`. |

Each point's ID is Chronopost's ID for it, such as `2953R`, and every point has the `shop` type.

## Labels
Shippy creates a label for each package, and each label's ID is its skybill number, which is also its tracking number.

Pass the chosen point as the `pickupPoint` label option for the `chrono-relais` service. It can be a `PickupPoint`, its properties as an array, or its ID. With a `PickupPoint` or its properties, the label is addressed to the point, with the customer's name as the contact.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => $pickupPoint,
]);
```

Chrono Relais tells the customer when their parcel reaches the point, so give the recipient's mobile number and email address.

### Label Formats
Labels are PDF by default, 10 × 15 cm for thermal printers. Pass the `format` label option to choose another, with `size` or `resolution` where they apply.

| Format | Options |
| --- | --- |
| `pdf` | `size` of `10x15` (the default) or `A4`, which prints the label on an A4 page with a proof of deposit. |
| `zpl` | `resolution` of `203` (the default) or `300` dpi. |

To ask for one of Chronopost's other label modes, such as `PPR` for an A4 page without the proof of deposit, pass it as `['skybillParamsValue' => ['mode' => 'PPR']]` in the label options.

### Label Options
Other label options are merged into each Chronopost shipping request, and replace any of its own values. You can use them for Chronopost's request fields, such as Saturday delivery or your own references.

```php
$labelResponse = $shipment->getLabels($rate, [
    'skybillValue' => [
        'service' => '6',
    ],
    'refValue' => [
        'shipperRef' => 'ORDER-1001',
    ],
]);
```

## Tracking
Tracking returns each parcel's Chronopost events, newest first, with their dates, descriptions and the agency that recorded them. A delivered parcel is `delivered`, and a parcel with any other event is `in_transit`. A tracking number Chronopost has no events for is returned with the `not_found` status.

Event descriptions are in French by default. Set `trackingLanguage` to `en_GB` for English.

La Poste's Suivi API also tracks Chronopost parcels, with more detailed statuses. Read [Colissimo](docs:carriers/colissimo) for how to get a key for it.
