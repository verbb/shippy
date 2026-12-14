# DHL Parcel Benelux
Shippy provides the following feature support for DHL Parcel Benelux.

- Rates (from your own [price table](docs:get-started/price-tables))
- Tracking
- Labels
- Pickup points

Shippy connects to DHL Parcel in the Netherlands, Belgium and Luxembourg (now DHL eCommerce Benelux) through DHL's API gateway. It's for businesses with a My DHL Portal business account sending parcels from the Benelux.

Labels, tracking and pickup points are built and tested against DHL's published API specification. Pickup points have also been checked against DHL's acceptance environment, which doesn't need an account for them. Labels, and tracking for a real parcel, haven't yet been tested with a DHL account.

DHL don't offer rates through their API, and business customers' prices are agreed with DHL rather than published. To quote rates, set a price table with your DHL prices and the service codes below. Without one, `getRates()` returns a `configuration` failure and `canFetchRates()` returns `false`.

## API Credentials
Labels need an API key from My DHL Portal. DHL's sales team issue business accounts, and you can create the key yourself once you have one. Tracking and pickup points don't need credentials. DHL's <a href="https://api-gw.dhlparcel.nl/docs/" target="_blank">API guide</a> has more on each step.

1. Log in to My DHL Portal with your business account.
1. Open **Settings** from the user menu, and go to the **API Keys** tab.
1. Click **Create API Key**. Copy the user ID as the `userId` with the Shippy carrier, and the key as the `apiKey`. DHL only shows the key once, and creating another key replaces it.
1. Copy the account number DHL gave you for shipping as the `accountId`.

```php
use verbb\shippy\carriers\DHLParcelBenelux;

new DHLParcelBenelux([
    'isProduction' => false,
    'userId' => '••••••••-••••-••••-••••-••••••••••••',
    'apiKey' => '••••••••-••••-••••-••••-••••••••••••',
    'accountId' => '••••••••',
]);
```

With `isProduction` set to `false`, Shippy uses DHL's acceptance environment at `api-gw-accept.dhlparcel.nl`, which needs a test business account from DHL. Set it to `true` to use `api-gw.dhlparcel.nl`. Tracking and pickup points use the same host as labels.

Shippy gets an access token with your user ID and key before creating labels, and keeps it until it expires. Rejected credentials are `authentication` failures.

`canCreateLabels()` returns `false` until the `userId`, `apiKey` and `accountId` are set. `canFetchTrackingStatus()` and `canFetchPickupPoints()` always return `true`.

## Services
Use these service codes in your price table and for the rate you create a label with. DHL chooses the product for each shipment from the delivery options, the parcel type and the destination, and checks that your account can send it.

| Service code | Service | Delivery options |
| --- | --- | --- |
| `door` | DHL Parcel, delivered to the door. | `DOOR` |
| `evening` | Delivered to the door in the evening. | `DOOR`, `EVE` |
| `saturday` | Delivered to the door on a Saturday. | `DOOR`, `S` |
| `express` | Express delivery to the door. | `DOOR`, `EXP` |
| `mailbox` | A mailbox parcel, through the letterbox. | `BP` |
| `servicepoint` | Delivered to a DHL ServicePoint the customer chooses. | `PS` |

`servicepoint` is the only pickup point service, so `isPickupPointService()` returns `true` for it alone. Evening, Saturday, mailbox and ServicePoint deliveries are for consumers, so the recipient is always sent as a consumer for them. For door and express deliveries, a recipient with a company name is sent as a business.

## Prices
Here's a price table for DHL Parcel within the Netherlands, mailbox parcels, ServicePoint delivery, and DHL Parcel to Belgium and Luxembourg. Rates are in euros unless you set the table's `currency`.

```php
use verbb\shippy\carriers\DHLParcelBenelux;

new DHLParcelBenelux([
    // ...
    'priceTable' => [
        'currency' => 'EUR',
        'rows' => [
            ['service' => 'mailbox', 'countries' => 'domestic', 'maxWeight' => 2, 'price' => 4.25],
            ['service' => 'door', 'countries' => 'domestic', 'maxWeight' => 10, 'price' => 6.95],
            ['service' => 'door', 'countries' => 'domestic', 'maxWeight' => 31, 'price' => 12.50],
            ['service' => 'servicepoint', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 5.45],
            ['service' => 'door', 'countries' => 'BE LU', 'maxWeight' => 10, 'price' => 9.95],
        ],
    ],
]);
```

The [price tables](docs:get-started/price-tables) guide explains how packages are priced and how to import a table from a spreadsheet.

## Labels
DHL creates a shipment for each package, with its own tracking code and label. Shippy creates the shipment, then downloads its label. Each label's tracking number is the piece's DHL tracking code, and its label ID is DHL's label ID.

```php
$labelResponse = $shipment->getLabels($rate);
```

The shipment's `from` address is sent as the shipper, and its `to` address as the receiver. DHL takes the street, house number and addition separately, so Shippy splits them from the first address line, such as `Reactorweg 25 A`. A short second address line, up to 10 characters, is sent as the addition when the first line doesn't have one. Dutch postcodes are sent without their space.

Packages are sent in kilograms, and in centimetres with the longest side as the length when the package has a length, width and height. Each package gets the smallest parcel type that holds its weight and size: `SMALL` up to 10 kg and 80 x 60 x 50 cm, `SMALL_MEDIUM` up to 20 kg and the same size, and `MEDIUM` up to 31 kg and 180 x 100 x 50 cm. Mailbox parcels are always `XSMALL`. DHL checks the weight and size against the parcel type, and returns an error for a parcel outside it.

### Label Formats
Labels are PDF files by default. Pass `'format' => 'zpl'` for ZPL labels.

| Option | Description |
| --- | --- |
| `labelFormat` | The label's media type, `application/pdf` or `application/zpl`. |

### Other Options
These label options change what Shippy sends.

| Option | Description |
| --- | --- |
| `shipmentOptions` | More DHL shipment options, as keys such as `'NBB'`, or with an input such as `['key' => 'REFERENCE', 'input' => 'Order 1001']`. They're added to the service's options. |
| `parcelType` | The parcel type to use in place of the one from the package's weight and size, such as `MEDIUM`. |

Any other label option is added to each package's shipment in DHL's format, such as `orderReference`, `customsDeclaration`, `onBehalfOf` or `product`.

```php
$labelResponse = $shipment->getLabels($rate, [
    'orderReference' => 'Order 1001',
    'shipmentOptions' => [
        'ADD_RETURN_LABEL',
        ['key' => 'INS', 'input' => '500'],
    ],
]);
```

DHL's capabilities endpoint lists the options available to your account for each destination and parcel type.

## Pickup Points
`getPickupPoints()` finds DHL ServicePoints and parcel lockers near an address, nearest first. It searches with the address's street, house number, postcode and city in its country.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'street1' => 'Reactorweg 25',
    'city' => 'Utrecht',
    'postalCode' => '3542 AD',
    'countryCode' => 'NL',
]), [
    'limit' => 10,
]);
```

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return, up to 50. Defaults to 10. |
| `latitude`, `longitude` | Search around a point in place of the address. |
| `radius` | How far to search around `latitude` and `longitude`, in metres. |
| `lockers` | `false` to leave out parcel lockers. |
| `serviceType` | DHL's service type filter. Defaults to `parcel-last-mile`, for points that hand parcels to customers. Pass `null` for every point. |

Each point's ID is DHL's ServicePoint ID, such as `8004-NL-272403`. Parcel shops have the `shop` type, and parcel lockers the `locker` type. The distance is in metres.

When the customer chooses a point, create the label for the `servicepoint` service with it as the `pickupPoint` option. A ServicePoint label without one returns a `configuration` failure without contacting DHL.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => $pickupPoint,
]);
```

## Tracking
Tracking uses DHL tracking codes, and Shippy sends all the numbers in one request.

```php
$response = $carrier->getTrackingStatus(['JVGL06213497000116381240'], [
    // The receiver's postcode, for the full details
    'postalCode' => '3542 AD',
]);
```

DHL only returns the full details, such as who signed for a parcel, when the receiver's postcode is given. Pass it as the `postalCode` option, or add it to a tracking number after a `+`, such as `JVGL06213497000116381240+3542AD`. A number DHL doesn't list is returned with the `not_found` status.

Tracking details are listed newest first, leaving out DHL's routing events. The estimated delivery is the start of DHL's planned delivery window.
