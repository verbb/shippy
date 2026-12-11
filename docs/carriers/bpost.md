# bpost
Shippy provides the following feature support for bpost.

- Rates (from your own [price table](docs:get-started/price-tables))
- Tracking
- Labels
- Pickup points

Shippy connects to bpost through Shipping Manager, bpost's API for businesses sending bpack parcels from Belgium. Labels come from the Shipping Manager API, tracking from bpost's Track & Trace API, and pickup points from its GeoLocator API.

bpost support is at Spec level. Shippy's orders are checked against the XML schema bpost publishes for Shipping Manager, and its handling of responses follows the examples in bpost's integration manual, but they haven't yet been checked against a bpost account. bpost has no separate test environment, so it'll move up a level once it has been run against a merchant's own account.

bpost don't offer rates through their API, and they agree prices with each business rather than publishing a list. To quote rates, set a price table with your bpost prices and the service codes below. Without one, `getRates()` returns a `configuration` failure and `canFetchRates()` returns `false`.

## API Credentials
Each bpost API has its own credentials, so set the ones for the features you use.

1. Your account ID is the six-digit number of your bpost Shipping Manager account.
1. For labels, log in to Shipping Manager, open the **Admin** panel and copy the API passphrase. If there's none, generate one there.
1. For tracking, ask bpost's eSolutions team at esolutions@bpost.be for a Track & Trace API password for your account ID.
1. For pickup points, ask bpost's eSolutions team for a GeoLocator API key.

```php
use verbb\shippy\carriers\Bpost;

new Bpost([
    'accountId' => '••••••',
    'passphrase' => '••••••••••••••••',
    'trackingPassword' => '••••••••••••••••',
    'geoLocatorApiKey' => '••••••••••••••••',

    // The language of bpost's messages to the customer, `EN` (the default), `NL`, `FR` or `DE`
    'language' => 'EN',

    // Groups orders on bpost's invoice, such as by shop or warehouse
    'costCenter' => 'Webshop',
]);
```

`canCreateLabels()` returns `false` until the account ID and passphrase are set, `canFetchTrackingStatus()` until the account ID and tracking password are set, and `canFetchPickupPoints()` until the account ID and GeoLocator API key are set. Rejected credentials are `authentication` failures.

bpost has no test environment, so `isProduction` makes no difference. Every label you create is a real Shipping Manager order, so cancel any test orders in Shipping Manager.

## Services
Use these service codes in your price table and for the rate you create a label with. Your Shipping Manager account only offers the products in your bpost contract.

| Service code | Service |
| --- | --- |
| `BPACK_24H_PRO` | bpack 24h Pro, delivered to the customer's address the next working day. |
| `BPACK_24H_BUSINESS` | bpack 24h business, delivered to a business address the next working day. |
| `BPACK_XL` | bpack XL, for large parcels delivered to the customer's address. bpost needs each package's dimensions. |
| `BPACK_AT_BPOST` | bpack@bpost, delivered to a post office, post point or parcel point the customer chose. |
| `BPACK_247` | bpack 24/7, delivered to a bpost parcel locker the customer chose. |
| `BPACK_EUROPE_BUSINESS` | bpack Europe Business, delivered to the customer's address in another European country. |
| `BPACK_WORLD_BUSINESS` | bpack World Business, delivered to the customer's address in another country. |
| `BPACK_WORLD_EXPRESS_PRO` | bpack World Express Pro, an express service to other countries. |
| `BPACK_AT_BPOST_INTERNATIONAL` | bpack@bpost international, delivered to a pickup point the customer chose in another country. |

`BPACK_AT_BPOST`, `BPACK_247` and `BPACK_AT_BPOST_INTERNATIONAL` deliver to a pickup point, so `isPickupPointService()` returns `true` for them.

## Prices
Here's a price table for bpack 24h Pro and bpack@bpost within Belgium, and bpack Europe Business to the Netherlands and France. Rates are in euros unless you set the table's `currency`.

```php
use verbb\shippy\carriers\Bpost;

new Bpost([
    // ...
    'priceTable' => [
        'currency' => 'EUR',
        'rows' => [
            ['service' => 'BPACK_24H_PRO', 'countries' => 'domestic', 'maxWeight' => 2, 'price' => 5.90],
            ['service' => 'BPACK_24H_PRO', 'countries' => 'domestic', 'maxWeight' => 30, 'price' => 8.40],
            ['service' => 'BPACK_AT_BPOST', 'countries' => 'domestic', 'maxWeight' => 30, 'price' => 4.95],
            ['service' => 'BPACK_EUROPE_BUSINESS', 'countries' => 'NL FR', 'maxWeight' => 30, 'price' => 14.50],
        ],
    ],
]);
```

The [price tables](docs:get-started/price-tables) guide explains how packages are priced and how to import a table from a spreadsheet.

## Labels
Shippy creates a Shipping Manager order with a box for each package, then fetches the order's labels. bpost can return one file with every box's label or a file for each box, and each file becomes a label. Each label's tracking number is the first bpost barcode printed on it, and every barcode on it is in its response's `trackingNumbers`.

```php
$labelResponse = $shipment->getLabels($rate);

foreach ($labelResponse->getLabels() as $label) {
    $trackingNumbers = $label->getResponse()['trackingNumbers'];
}

// The Shipping Manager order's reference
$reference = $labelResponse->getResponse()['reference'];
```

### Order Reference
bpost adds boxes to an existing order when it's sent the same reference again, so each label request needs its own. Shippy uses the first package's `reference` followed by the date, time and a random suffix, or pass your own as the `reference` label option. If the order was created but bpost couldn't return its labels, the response still has the order's reference, and the order is in Shipping Manager.

### Sender Address
The shipment's `from` address is printed as the sender. When it has no street, bpost prints the sender address set in Shipping Manager instead.

### Recipient Address
bpost takes the street, house number and box number separately. Shippy reads them from the address's first line, such as `Rue de la Loi 16 bte 3`, `Kerkstraat 12 bus 3`, `Kerkstraat 12/3` or `5 Rue de Lobau`. When the first line has no number, a short second line with a digit in it is used as the house number, which suits checkouts that ask for the house number separately. Any other second line is sent as bpost's second address line.

The customer's email address and phone number are sent when they're set. bpost uses them to tell the customer about their parcel.

### Package Details
Package weights are sent in grams. bpack XL also sends each package's length, width and height in millimetres. The package's `reference` is printed on its label as the box's remark.

### International Parcels
Parcels to other countries need a customs declaration, except with bpack Europe Business. Shippy sends the package's `price` as the parcel's value, its `description` (or `content`) as the contents, and the shipment's currency when it's euros, pounds, US dollars or yuan. bpost needs a list of contents for parcels leaving Europe, so pass it as the `parcelContents` label option, using bpost's field names. Values are in cents and weights in grams, and the parcel's weight and value are then the totals of its contents.

```php
$labelResponse = $shipment->getLabels($rate, [
    'parcelContents' => [
        [
            'numberOfItemType' => 2,
            'valueOfItem' => 5998,
            'itemDescription' => 'Cotton shirts',
            'nettoWeight' => 640,
            'hsTariffCode' => '620520',
            'originOfGoods' => 'BE',
        ],
    ],
    'customsInfo' => [
        'shipmentType' => 'GOODS',
        'parcelReturnInstructions' => 'RTS',
    ],
]);
```

The `customsInfo` option replaces any of bpost's customs fields, `parcelValue` (in cents), `contentDescription`, `shipmentType` (`SAMPLE`, `GIFT`, `GOODS`, `OTHER` or `DOCUMENTS`), `parcelReturnInstructions` (`RTS` to return to sender, `RTA` to return to another address or `ABANDONED`), `privateAddress`, `currency` and `amtPostagePaidByAddresse`.

### Label Options
Labels are A6 PDF files by default. Set `labelFormat` to `PDF`, `PNG` or `ZPL` and `labelSize` to `A6` or `A4`, or pass them as label options. You can also pass `'format' => 'pdf'`, `'png'` or `'zpl'` with `'size' => 'A4'` or `'A6'`. ZPL labels are always A6.

| Option | Description |
| --- | --- |
| `reference` | The Shipping Manager order's reference, up to 100 characters. |
| `costCenter` | Replaces the `costCenter` setting for this order. |
| `remark` | Printed on each label in place of the package's reference, up to 50 characters. |
| `additionalCustomerReference` | Another reference for each box, up to 50 characters. |
| `requestedDeliveryDate` | A `DateTime` or `YYYY-MM-DD` date to deliver on, for services that allow it. |
| `withReturnLabels` | `true` to print a return label with each label. Return barcodes are in the label response's `returnTrackingNumbers`. |
| `infoDistributed`, `infoNextDay`, `infoReminder`, `keepMeInformed` | bpost's notifications to the customer. `true` sends them to the customer's email address, or their phone when they have no email. An array with `emailAddress` or `mobilePhone` sends them there. |
| `signed` | `true` to require a signature. |
| `saturdayDelivery` | `true` to deliver on Saturday. |
| `automaticSecondPresentation` | `true` to try delivering again the next day. |
| `fragile` | `true` to mark the parcel as fragile. |
| `insured` | `true` for basic insurance, or `1`, `2` or `3` for bpost's levels of additional insurance. |
| `cod` | Cash on delivery, an array with `amount` (in euros), `iban` and `bic`. |

bpack@bpost and bpack@bpost international parcels send the `keepMeInformed` notification by default, so the customer knows when their parcel is ready to collect. Pass `'keepMeInformed' => false` to turn it off.

## Pickup Points
`getPickupPoints()` finds bpost post offices, post points, parcel points and parcel lockers near an address, using its street, house number, postcode (or city) and country.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'street1' => 'Rue de la Loi 16',
    'city' => 'Bruxelles',
    'postalCode' => '1000',
    'countryCode' => 'BE',
]), [
    'service' => 'BPACK_AT_BPOST',
    'limit' => 10,
]);
```

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return, up to 20. Defaults to 10. |
| `service` | Only find the points this service delivers to. `BPACK_AT_BPOST` finds post offices, post points and parcel points, `BPACK_247` finds parcel lockers and `BPACK_AT_BPOST_INTERNATIONAL` finds pickup points in other countries. |
| `type` | bpost's own point types, added together, in place of `service`. `1` is post offices, `2` post points, `4` parcel lockers, `8` click and collect points and `16` parcel points. |
| `deliveryDate` | A `DateTime`. Only points open to receive a parcel on that date are returned. |
| `language` | `NL` or `FR`, the language of the points' names and addresses. Defaults to French when the `language` setting is `FR`, and Dutch otherwise. |

Without `service` or `type`, every kind of point in Belgium is returned, or bpost's pickup points in other countries. Each point's ID is bpost's point ID. Parcel lockers have the `locker` type, post offices the `postOffice` type and other points the `shop` type. The distance is in metres from the address searched, and opening hours are listed for each day the point opens, with a period for the morning and the afternoon when it closes for lunch.

When the customer chooses a point, create a label for the matching service with it as the `pickupPoint` option. bpost prints the point's name and address on the label, so pass the point from `getPickupPoints()`, or one with its ID, name and address. A pickup point service without one returns a `configuration` failure without contacting bpost. bpack 24/7 also needs the customer's email address, where bpost sends the code that opens the locker.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => $pickupPoint,
]);
```

## Tracking
Tracking uses bpost barcodes. Each barcode is looked up separately, and an error for one doesn't stop the rest.

```php
$response = $carrier->getTrackingStatus(['323299901059912037679030']);
```

bpost reports each event's code and description, such as `U01` for a parcel delivered normally. Tracking details are listed newest first, with bpost's code as each detail's `statusDetail`. The parcel's weight is included in grams when bpost has weighed it.
