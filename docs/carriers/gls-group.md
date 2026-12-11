# GLS Group
Shippy provides the following feature support for GLS Group.

- Rates (from your own [price table](docs:get-started/price-tables))
- Tracking
- Labels
- Pickup points

Shippy connects to GLS through ShipIT, the shipping API GLS Group runs for Germany and the other GLS countries that use it. It's for businesses with a GLS contract sending parcels from those countries. GLS Canada is a separate carrier with its own API, so use the [GLS Canada](docs:carriers/gls-canada) carrier for parcels from Canada.

Tracking, labels and pickup points are built and tested against GLS's published ShipIT documentation and API specification, and haven't yet been tested with a GLS account.

GLS don't offer rates through their API, and they agree prices with each business rather than publishing a list. To quote rates, set a price table with your GLS prices and the service codes below. Without one, `getRates()` returns a `configuration` failure and `canFetchRates()` returns `false`.

## API Credentials
ShipIT needs a GLS contract. GLS gives you a Contact ID for it, which identifies the sender on every label. There are two ways to connect, and GLS tells you which one your account uses.

### ShipIT-Farm
ShipIT-Farm is ShipIT on GLS's API gateway, which you reach with an app from the GLS developer portal.

1. Register at the <a href="https://dev-portal.gls-group.net/" target="_blank">GLS developer portal</a>.
1. Create an app with the **Authentication API v2** and **ShipIT-Farm** APIs.
1. Ask your GLS contact to activate ShipIT-Farm for the app against your Contact ID.
1. Copy the app's client ID and secret as the `clientId` and `clientSecret` with the Shippy carrier, and your Contact ID as `contactId`.

```php
use verbb\shippy\carriers\GLSGroup;

new GLSGroup([
    'isProduction' => false,
    'clientId' => '••••••••••••••••',
    'clientSecret' => '••••••••••••••••',
    'contactId' => '••••••••••',
]);
```

When `isProduction` is off, Shippy uses GLS's sandbox gateway, which doesn't send shipment data on to GLS. Turn `isProduction` on to create real labels.

### ShipIT Web Backend
Some GLS customers are given the address of a ShipIT web backend with a username and password instead. Set the address as `apiUrl`, along with the `username` and `password`. Shippy then sends every request to that backend, so test mode doesn't change where requests go.

```php
use verbb\shippy\carriers\GLSGroup;

new GLSGroup([
    'apiUrl' => 'https://shipit-wbm-de01.gls-group.eu:8443',
    'username' => '••••••••',
    'password' => '••••••••',
    'contactId' => '••••••••••',
]);
```

Tracking and pickup points need the client ID and secret, or the web backend's username and password, and labels need the Contact ID as well. Until they're set, `canFetchTrackingStatus()`, `canCreateLabels()` and `canFetchPickupPoints()` return `false`. GLS's own error code is included in each error, such as `INVALID_FIELD_VALUE: …` for a field it doesn't accept, and rejected credentials are `authentication` failures.

## Services
Use these service codes in your price table and for the rate you create a label with. ShipIT picks the exact GLS product from the route and the parcel's weight, such as BusinessParcel within a country, EuroBusinessParcel within Europe and GlobalBusinessParcel further afield, and small parcels for light ones.

| Service code | Service |
| --- | --- |
| `PARCEL` | GLS parcel, delivered to the customer's address. |
| `SHOP_DELIVERY` | GLS ShopDeliveryService, delivered to a GLS ParcelShop or locker the customer chose. |
| `EXPRESS` | GLS Express, delivered by the end of the next working day. |
| `EXPRESS_0800` | GLS Express, delivered by 8:00 the next working day. |
| `EXPRESS_0900` | GLS Express, delivered by 9:00 the next working day. |
| `EXPRESS_1000` | GLS Express, delivered by 10:00 the next working day. |
| `EXPRESS_1200` | GLS Express, delivered by 12:00 the next working day. |
| `EXPRESS_1300` | GLS Express, delivered by 13:00 the next working day. GLS France requires it for express parcels within France. |
| `EXPRESS_SATURDAY_0900` | GLS Express, delivered by 9:00 on Saturday. |
| `EXPRESS_SATURDAY_1000` | GLS Express, delivered by 10:00 on Saturday. |
| `EXPRESS_SATURDAY_1200` | GLS Express, delivered by 12:00 on Saturday. |

Which services you can book depends on your contract and the countries you send between, so check with your GLS contact. GLS ShopDeliveryService is the only service that delivers to a pickup point, so `isPickupPointService('SHOP_DELIVERY')` returns `true`.

## Prices
Here's a price table for GLS parcels within Germany and to Austria, and GLS ShopDeliveryService within Germany. Rates are in euros unless you set the table's `currency`.

```php
use verbb\shippy\carriers\GLSGroup;

new GLSGroup([
    // ...
    'priceTable' => [
        'currency' => 'EUR',
        'rows' => [
            ['service' => 'PARCEL', 'countries' => 'DE', 'maxWeight' => 5, 'price' => 4.90],
            ['service' => 'PARCEL', 'countries' => 'DE', 'maxWeight' => 40, 'price' => 7.20],
            ['service' => 'SHOP_DELIVERY', 'countries' => 'DE', 'maxWeight' => 20, 'price' => 4.30],
            ['service' => 'PARCEL', 'countries' => 'AT', 'maxWeight' => 40, 'price' => 11.50],
        ],
    ],
]);
```

The [price tables](docs:get-started/price-tables) guide explains how packages are priced and how to import a table from a spreadsheet.

## Labels
GLS creates one shipment with a parcel for each package, up to 150 packages. With PDF and PNG labels, GLS returns a label for each parcel, so the label response has one label per package. A ZPL label comes as one file for the whole shipment, so the response has one label, whose tracking number is the first parcel's, with every parcel's number in its response's `trackingNumbers`.

Each label's tracking number is the GLS parcel number printed under the barcode, which customers can track on GLS's website. Its label ID is ShipIT's TrackID, which GLS uses for the parcel in ShipIT.

```php
$labelResponse = $shipment->getLabels($rate);

foreach ($labelResponse->getLabels() as $label) {
    $parcelNumber = $label->getTrackingNumber();
    $trackId = $label->getLabelId();
}
```

### Sender Address
GLS prints the sender address stored for your Contact ID, and asks for the shipment's `from` address not to be sent. In countries where GLS gives customers a shared Contact ID, such as the Netherlands and Hungary, set `sendShipperAddress` to `true` to send it. To print a different address on the label without changing where returns go, pass `Shipment.Shipper.AlternativeShipperAddress` as a label option.

### Recipient Address
The customer's name is sent as the first name line, with their company name on the second line. The address's first line is sent whole as the street, as ShipIT reads the house number from it, and a second address line goes on the third name line. The customer's phone number is sent as both their landline and mobile, and their email address is sent so GLS can tell them about the delivery. Addresses with a company name are marked as business addresses, and residential addresses as private.

### Package Details
Each package is sent with its weight in kilograms, rounded to two decimals, with a minimum of 0.1 kg. The package's `reference` is sent as the parcel reference, and its `description` as the first parcel note.

### Label Formats
Labels are PDF files by default. Pass `'format' => 'png'` for PNG images, or `'format' => 'zpl'` for Zebra printers. ZPL labels are for 200 dpi printers unless you also pass `'resolution' => 300`.

### Label Options
Label options are ShipIT fields, merged into the request. For example, `Shipment.IncotermCode` sets the Incoterm that GLS needs for parcels to countries outside the EU customs area, such as Switzerland, and `Shipment.ShipmentReference` sets your references for the shipment. A `PrintingOptions` option replaces the default label format.

The `services` option adds GLS services to the shipment, each as a ShipIT service name or a ShipIT service array.

```php
$labelResponse = $shipment->getLabels($rate, [
    'Shipment' => [
        'ShipmentReference' => ['Order 1001'],
        'IncotermCode' => '10',
    ],
    'services' => [
        // GLS FlexDeliveryService lets the customer change the delivery
        'service_flexdelivery',
        ['Deposit' => ['ServiceName' => 'service_deposit', 'PlaceOfDeposit' => 'Garage']],
    ],
]);
```

Services booked on each parcel, such as `AddonLiability` for extra insurance, go in that parcel's `Shipment.ShipmentUnit` entry. Options merge into list entries by position, so `Shipment.ShipmentUnit.0` changes the first package.

`middleware` names the software sending the shipment, which ShipIT records with it. It's `Shippy` by default.

## Pickup Points
`getPickupPoints()` finds GLS ParcelShops and lockers near an address, using its street, postcode, city and country. GLS needs at least a postcode and a country.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'street1' => 'Unter den Linden 77',
    'city' => 'Berlin',
    'postalCode' => '10117',
    'countryCode' => 'DE',
]), [
    'limit' => 10,
]);
```

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return, up to 100. Defaults to 10. |
| `radius` | How far to search, in metres. GLS searches from 1 to 50 km, and 30 km by default. |
| `latitude`, `longitude` | Search around these coordinates in place of the address. |
| `type` | Only find one kind of point, `SHOP`, `LOCKER`, `SHOPINSHOP` or `KEEPER`. |
| `partnerIds` | Only find points from these ParcelShop networks, such as `['GLS_DE']`. |

GLS only lists ParcelShops that are open on at least half of the next 15 days and accept parcels for collection. Each point's ID is GLS's ParcelShop ID, such as `GLS_DE-2760000001`. Lockers have the `locker` type and other points the `shop` type. The distance is the straight-line distance from the address searched, and opening hours are listed for each day the point opens, with a lunch break splitting the day into two periods.

When the customer chooses a point, create a `SHOP_DELIVERY` label with it as the `pickupPoint` option. The ParcelShop must be in the same country as the customer's address, which GLS still needs. A GLS ShopDeliveryService label without a pickup point returns a `configuration` failure without contacting GLS, and other services ignore the option.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => $pickupPoint,
]);
```

## Tracking
Tracking takes GLS parcel numbers or ShipIT TrackIDs. ShipIT only tracks parcels created with the same GLS account.

```php
$response = $carrier->getTrackingStatus(['500170625021']);
```

GLS reports when the parcel data arrives, when GLS collects the parcel, when it passes through a hub, when it's out for delivery and when it's delivered, along with the depot for each event. Tracking details are listed newest first. Delivered parcels include the name GLS recorded as the signature, and unknown numbers have the `not_found` status.
