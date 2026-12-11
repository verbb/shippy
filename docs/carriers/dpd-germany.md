# DPD Germany
Shippy provides the following feature support for DPD Germany.

- Rates (from your own [price table](docs:get-started/price-tables))
- Tracking
- Labels
- Pickup points

Shippy connects to DPD Germany through the DPD Cloud Service, DPD's API for shipping software. It's for businesses sending parcels from Germany, within Germany or to DPD's international destinations.

DPD don't offer rates through their API, and they agree prices with each business rather than publishing a list. To quote rates, set a price table with your DPD prices and the service codes below. Without one, `getRates()` returns a `configuration` failure and `canFetchRates()` returns `false`.

## API Credentials
Every Cloud Service request needs two sets of credentials. The partner credentials (a name and token) identify the shipping software, and the user credentials (a Cloud user ID and token) identify the DPD customer whose account the parcels are sent on.

To test with DPD's sandbox, register for a developer account at <a href="https://esolutions.dpd.com/entwickler/registrieren.aspx" target="_blank">DPD Entwickler</a>. Your sandbox partner and user credentials are shown in the developer portal under **Sandbox Zugangsdaten**.

To send real parcels, ask DPD eSolutions to activate the Cloud Service for your DPD customer account, through the eSolutions portal or by email to cit@dpd.de. DPD then gives you new credentials for the live system, which you use with `isProduction` set to `true`. Sandbox and live credentials can't be swapped.

```php
use verbb\shippy\carriers\DPDGermany;

new DPDGermany([
    'isProduction' => false,
    'partnerName' => '••••••••••••••••',
    'partnerToken' => '••••••••••••••••',
    'cloudUserId' => '••••••',
    'userToken' => '••••••••••••••••',

    // The language of DPD's messages, `en_EN` (the default) or `de_DE`
    'language' => 'en_EN',
]);
```

Tracking, labels and pickup points need all four credentials, so `canFetchTrackingStatus()`, `canCreateLabels()` and `canFetchPickupPoints()` return `false` until they're set. DPD's own error code is included in each error, such as `CLOUD_ADDRESS_ZIPCODE: …` for a postcode it doesn't recognise, and rejected credentials are `authentication` failures.

## Services
Use these service codes in your price table and for the rate you create a label with.

| Service code | Service |
| --- | --- |
| `Classic` | DPD Classic, delivered to the customer's address. |
| `Classic_Predict` | DPD Predict, which tells the customer a one-hour delivery window. It needs the customer's email address or mobile number. |
| `Shop_Delivery` | DPD Shop Delivery, delivered to a DPD Pickup parcel shop or locker the customer chose. |
| `Express_830` | DPD Express, delivered by 8:30 the next working day. Germany only. |
| `Express_10` | DPD Express, delivered by 10:00 the next working day. Germany only. |
| `Express_12` | DPD Express, delivered by 12:00 the next working day. Germany only. |
| `Express_18` | DPD Express, delivered by 18:00 the next working day. Germany only. |
| `Express_12_Saturday` | DPD Express, delivered by 12:00 on Saturday. Germany only. |
| `Express_International` | DPD Express to other countries. The Cloud Service can't send customs data, so it suits destinations that don't need it. |

Parcels can weigh up to 31.5 kg. DPD Shop Delivery is the only service that delivers to a pickup point, so `isPickupPointService('Shop_Delivery')` returns `true`.

## Prices
Here's a price table for DPD Classic and DPD Shop Delivery within Germany, and DPD Classic to Austria and France. Rates are in euros unless you set the table's `currency`.

```php
use verbb\shippy\carriers\DPDGermany;

new DPDGermany([
    // ...
    'priceTable' => [
        'currency' => 'EUR',
        'rows' => [
            ['service' => 'Classic', 'countries' => 'domestic', 'maxWeight' => 3, 'price' => 4.90],
            ['service' => 'Classic', 'countries' => 'domestic', 'maxWeight' => 31.5, 'price' => 6.40],
            ['service' => 'Shop_Delivery', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 4.20],
            ['service' => 'Classic', 'countries' => 'AT FR', 'maxWeight' => 31.5, 'price' => 12.50],
        ],
    ],
]);
```

The [price tables](docs:get-started/price-tables) guide explains how packages are priced and how to import a table from a spreadsheet.

## Labels
DPD creates an order for each package, because the Cloud Service doesn't group packages into one shipment. Shippy sends every package in one request, up to DPD's limit of 30, and DPD returns one PDF with every package's label. The label response has one label, whose tracking number is the first package's DPD parcel number, and every parcel number is in its response's `trackingNumbers`.

```php
$labelResponse = $shipment->getLabels($rate);

foreach ($labelResponse->getLabels() as $label) {
    $trackingNumbers = $label->getResponse()['trackingNumbers'];
}
```

### Sender Address
DPD prints the sender address stored on your DPD Cloud account, so the shipment's `from` address isn't sent. If you need labels with another sender address, ask DPD for another Cloud account with that address.

### Recipient Address
DPD takes the street and house number separately. Shippy reads the house number from the end of the address's first line, such as `Pariser Platz 1`, or from its start, such as `5 Rue de Lobau`. When the first line has no number, a short second line with a digit in it is used as the house number, which suits checkouts that ask for the house number separately. DPD requires a house number for addresses in Germany, and checks German addresses against its address database, so a misspelt street returns an error with DPD's suggested spelling.

The customer's first and last name are sent when both are set, and their company name when they have one. A state is only sent for the United States and Canada, where DPD requires it.

### Package Details
DPD requires a description of each package's contents, and a reference. Shippy sends the package's `description`, or its `content`, or "Goods" when neither is set. The package's `reference`, or its position in the shipment when it has none, is sent as both DPD's internal ID and its first reference, which is printed on the label. DPD treats packages under 3 kg as small parcels without being told.

### Label Options
Labels are PDF files, A6 by default. Set `labelSize` to `PDF_A4` to print four labels on each A4 page, and `labelStartPosition` to the position of the first label, `UpperLeft`, `UpperRight`, `LowerLeft` or `LowerRight`. You can also pass `'format' => 'pdf'` with `'size' => 'A4'` or `'A6'` as label options.

Other label options are Cloud Service fields. `OrderSettings` replaces the order's settings, and `ParcelData` and `ShipAddress` replace fields in every package's order.

```php
$labelResponse = $shipment->getLabels($rate, [
    'OrderSettings' => [
        // Labels are for today by default. DPD doesn't collect on Sundays or public holidays.
        'ShipDate' => new DateTime('next monday'),
    ],
    'ParcelData' => [
        'Content' => 'Clothing',
        'Reference2' => 'Gift',
    ],
]);
```

`ShipDate` can be a `DateTime` or a `YYYY-MM-DD` date.

You don't need to cancel a label you won't use. DPD only charges for parcels its driver scans, so you can throw the label away.

## Pickup Points
`getPickupPoints()` finds DPD Pickup parcel shops and lockers near an address, using its street, postcode, city and country. DPD needs at least a postcode or a city.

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
| `latitude`, `longitude` | Search around these coordinates in place of the address. |
| `service` | The service the parcel shops must offer. Defaults to `ConsigneePickup` (collection by the recipient). `ReturnService` finds parcel shops that accept returns. |
| `hideOnClosedAt` | A `DateTime`. Parcel shops closed at that time are left out. |

Each point's ID is DPD's parcel shop number. Lockers have the `locker` type and other parcel shops the `shop` type. The distance is DPD's distance from the address searched, and opening hours are listed for each day the parcel shop opens.

When the customer chooses a point, create a `Shop_Delivery` label with it as the `pickupPoint` option. A DPD Shop Delivery label without a pickup point returns a `configuration` failure without contacting DPD. The pickup point is only sent for DPD Shop Delivery, so other services ignore it.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => $pickupPoint,
]);
```

## Tracking
Tracking uses DPD parcel numbers. DPD only shows the recipient's details and the full history when it's sent the recipient's postcode, so pass it as the `postalCode` option, either as one postcode for every number or keyed by tracking number. Without it, DPD returns a shorter, anonymous history.

```php
$response = $carrier->getTrackingStatus(['09981122334455'], [
    'postalCode' => '10117',
]);
```

DPD reports the milestones a parcel has reached (handed to DPD, on the road, at the delivery depot, out for delivery and delivered), and its latest status when it's another one, such as waiting at a parcel shop. Tracking details are listed newest first, with the depot's city as the location where DPD gives one.
