# InPost
Shippy provides the following feature support for InPost.

- Rates (from your own price table)
- Tracking
- Labels
- Pickup points

Shippy connects to the InPost Global API, which covers InPost's parcel lockers, partner points and couriers in Poland, the United Kingdom and Italy, and InPost's international routes across Europe. Deliveries to pickup points in France, Belgium, the Netherlands and Luxembourg go through Mondial Relay's network, which InPost owns, so those points are looked up and booked through the same carrier.

## API Credentials
InPost issues API credentials to businesses with an InPost contract. Ask the InPost integration team for your market to set up access, and you'll receive an invitation to InPost's Merchant Portal, where you generate the credentials. The Stage environment for testing and Production each have their own credentials.

1. In the Merchant Portal, generate a **Client ID** and **Client Secret** for the environment you're connecting to. Pass them as `clientId` and `clientSecret`.
1. Copy your **Organization ID** as `organizationId`. On markets where InPost works with brands, such as Poland, use the brand ID from your onboarding. With the plain organization ID, InPost accepts the credentials but refuses to create shipments.
1. Make sure the credentials have the scopes for what you'll use. Labels need `api:shipments:write`, tracking needs `api:tracking:read` and pickup points need `api:points:read`.

```php
use verbb\shippy\carriers\InPost;

new InPost([
    'isProduction' => false,
    'clientId' => '••••••••••••••••',
    'clientSecret' => '••••••••••••••••',
    'organizationId' => '••••••••-••••-••••-••••-••••••••••••',
]);
```

With `isProduction` set to `false`, Shippy connects to InPost's Stage environment, where shipments are test shipments.

## Prices
The InPost Global API doesn't quote prices, and InPost's business prices are set by your contract, so Shippy quotes InPost rates from a [price table](docs:get-started/price-tables) you set with your own prices. Without one, `canFetchRates()` returns `false`, and `getRates()` returns a `configuration` failure explaining that a price table is needed.

Use the service codes below in the table's rows. Prices are in the table's currency, or in złoty for shipments from Poland, pounds for shipments from the United Kingdom and euros from anywhere else when the table doesn't set one.

```php
use verbb\shippy\carriers\InPost;

new InPost([
    'clientId' => '••••••••••••••••',
    'clientSecret' => '••••••••••••••••',
    'organizationId' => '••••••••-••••-••••-••••-••••••••••••',
    'priceTable' => [
        'currency' => 'PLN',
        'rows' => [
            ['service' => 'pickup-point', 'countries' => ['domestic'], 'maxWeight' => 25, 'price' => 14.55],
            ['service' => 'courier', 'countries' => ['domestic'], 'maxWeight' => 25, 'price' => 18.20],
            ['service' => 'pickup-point', 'countries' => ['FR', 'BE', 'NL', 'LU'], 'maxWeight' => 20, 'price' => 32.00],
        ],
    ],
]);
```

Only add rows for the routes your contract covers, because InPost refuses a shipment on a route it doesn't serve for you.

## Services
The Global API has no service codes of its own. InPost decides the service from where the parcel goes, so Shippy's services describe the delivery type.

| Service code | What it books |
| --- | --- |
| `pickup-point` | Delivery to a parcel locker or partner point the customer chooses. This is the only service for some routes, such as from Poland to France, Belgium, the Netherlands and Luxembourg. |
| `courier` | Courier delivery to the customer's address. |
| `courier-express` | Express courier delivery, within Poland only. |
| `courier-saturday` | Courier delivery on a Saturday, within Poland only. |

`pickup-point` delivers only to a pickup point, so `isPickupPointService('pickup-point')` returns `true`, and a label for it needs the point the customer chose.

## Sending Method
The `sendingMethod` setting tells InPost how your parcels reach its network. It's the same for every shipment.

| Value | Meaning |
| --- | --- |
| `ANY_POINT` | You drop parcels off at any InPost locker or point. This is the default. |
| `APM` | You drop parcels off at a parcel locker. |
| `PUDO` | You drop parcels off at a partner point. |
| `HUB` | You drop parcels off at an InPost hub. |
| `ADDRESS` | A courier collects parcels from the shipment's `from` address. Shippy doesn't book the collection, so arrange it with InPost. |

The constants on the carrier class hold the same values, such as `InPost::SENDING_METHOD_ADDRESS`. InPost requires the sender's region for drop-offs in the United Kingdom, so set `senderRegion` to `GB-ENG`, `GB-SCT`, `GB-WLS`, `GB-GBN` or `GB-NIR` if you send from there.

```php
new InPost([
    // ...
    'sendingMethod' => InPost::SENDING_METHOD_ANY_POINT,
    'senderRegion' => 'GB-ENG',
]);
```

## Pickup Points
Look up the lockers and partner points near the customer's address with `getPickupPoints()`. Shippy searches from the address's postcode and country, and returns the nearest points first. Read [Pickup Points](docs:get-started/pickup-points) for how a customer chooses one and how it's sent with the label.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'postalCode' => '30-727',
    'countryCode' => 'PL',
]), [
    'limit' => 10,
]);
```

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return. Defaults to 10. |
| `type` | `APM` for parcel lockers only, or `PUDO` for partner points only. Both are returned by default. |
| `maxDistance` | How far from the address to search, in metres. InPost searches 10 km by default and up to 50 km. |
| `latitude`, `longitude` | Search from these coordinates in place of the postcode, such as from a point on a map. |
| `language` | The language for point descriptions, such as `en-GB`. |

Each point's ID is InPost's ID for it, such as `PL_KRA02APP`. Lockers have the `locker` type and partner points the `shop` type. Lockers open around the clock are given opening hours of `00:00` to `24:00` every day when InPost doesn't list their hours.

## Labels
Pass the chosen point as the `pickupPoint` label option for the `pickup-point` service. It can be a `PickupPoint`, its properties as an array, or its ID. Courier services ignore it and deliver to the shipment's `to` address.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => 'PL_KRA02APP',
]);
```

InPost allows one parcel per shipment to a pickup point, and to or from the United Kingdom, so Shippy creates an InPost shipment for each package. Each package gets its own tracking number and label, and the label's ID is its tracking number.

The sender and recipient each need a first name, last name, email address and phone number. When an address has only a company name, Shippy splits it into the two names InPost requires. Phone numbers are best given with their international prefix, such as `+48512345678`.

InPost wants the house and flat numbers apart from the street. Shippy takes them from the end of the first address line, as in `Pana Tadeusza 4/10`, or from its start, as in `10 Downing Street`, and sends the second address line as the flat number.

### Label Formats
Labels are PDF by default, on A6 paper. Pass the `format` label option to choose another, with `size` or `resolution` where they apply.

| Format | Options |
| --- | --- |
| `pdf` | `size` of `A6` (the default) or `A4`, which prints the A6 label on a quarter of the page. |
| `zpl` | `resolution` of `203` (the default) or `300` dpi. |
| `epl2` | 203 dpi. InPost offers EPL2 for shipments within Poland only. |

To ask for one of InPost's other formats, pass its media type as `labelFormat`, such as `'labelFormat' => 'text/dpl+json;dpi=203'` for Datamax printers, which InPost offers for some services within Poland.

### Label Options
Other label options are added to each InPost shipment request, and replace any of its own values. You can use them for InPost's shipment fields, such as your own references, additional cover, cash on delivery or customs details. `valueAddedServices` are added to the service's own, so Express or Saturday delivery is kept.

```php
$labelResponse = $shipment->getLabels($rate, [
    'references' => [
        'custom' => ['orderId' => 'ORDER-1001'],
    ],
    'valueAddedServices' => [
        ['id' => 'additionalCover', 'value' => 100, 'currency' => 'PLN'],
    ],
]);
```

InPost accepts additional cover and cash on delivery up to 5,000, in złoty for shipments within Poland and in euros otherwise, and cash on delivery within Poland only. Shipments that cross a customs border, such as from Great Britain to Northern Ireland, Ireland or the Channel Islands, need a `customsClearance` option, which InPost documents in its customs clearance guide.

## Tracking
Tracking returns each parcel's InPost events, newest first, with their dates and locations. InPost's events are mapped to Shippy's statuses, so a parcel waiting in a locker is `available_for_pickup` and a collected one is `delivered`. Notices such as a delay don't change a parcel's status. A tracking number InPost doesn't know is returned with the `not_found` status.

Shippy asks InPost for its first version of tracking events, which InPost supports indefinitely, so the statuses stay the same as InPost adds new events.
