# DPD Benelux
Shippy provides the following feature support for DPD Benelux.

- Rates (from your own [price table](docs:get-started/price-tables))
- Tracking
- Labels
- Pickup points

Shippy connects to the DPD Shipper Webservice, the API DPD Netherlands and DPD Belgium & Luxembourg (DPD Belux) give their business customers. It's for businesses sending parcels from the Netherlands, Belgium or Luxembourg. For an account with DPD Germany, use the [DPD Germany](docs:carriers/dpd-germany) carrier.

DPD Benelux support is at Spec level. Shippy's requests and its handling of responses are checked against the schemas in the Shipper Webservice's own WSDL files and DPD's documented examples, but they haven't yet been checked against a DPD account. DPD has separate test environments, so it'll move up a level once it has been run there.

## API Credentials
The Shipper Webservice uses a DelisID and password. Ask your DPD account manager or DPD's IT integration team for Shipper Webservice access. DPD gives you credentials for its test environment first, and checks a set of test labels before it gives you live credentials. Test and live credentials can't be swapped.

```php
use verbb\shippy\carriers\DPDBenelux;

new DPDBenelux([
    'isProduction' => false,
    'delisId' => '••••••••',
    'password' => '••••••••••••',

    // `nl` for DPD Netherlands (the default), or `be` for DPD Belux (Belgium and Luxembourg)
    'businessUnit' => 'nl',
]);
```

These settings are also available.

| Setting | Description |
| --- | --- |
| `language` | The language of DPD's messages, such as `nl_NL`. Defaults to English, `en_US` for DPD Netherlands and `en_EN` for DPD Belux. |
| `depot` | The DPD depot your parcels leave from. DPD gives it with each login, so you only need it when DPD asks you to send another one. |
| `labelSize` | `A6` (the default) or `A4`. |
| `labelStartPosition` | Where the first label goes on an A4 page, `UPPER_LEFT`, `UPPER_RIGHT`, `LOWER_LEFT` or `LOWER_RIGHT`. |

Tracking, labels and pickup points need the DelisID and the password (or a saved token, below), so `canFetchTrackingStatus()`, `canCreateLabels()` and `canFetchPickupPoints()` return `false` until they're set. DPD's own error code is included in each error, such as `COMMON_7: …`, and rejected credentials are `authentication` failures.

### Login Tokens
Each login gives a token that lasts 24 hours, and DPD can block an account that logs in more than 10 times a day. Shippy logs in once and reuses the token for the rest of the request, and doesn't try again after DPD refuses a login, but a new carrier in each web request would log in every time. To keep the token between requests, save it from `authTokenCallback` and pass it back as settings.

```php
use verbb\shippy\carriers\DPDBenelux;

new DPDBenelux([
    'delisId' => '••••••••',
    'password' => '••••••••••••',

    // Saved from the last login
    'authToken' => $saved['authToken'] ?? null,
    'authTokenExpires' => $saved['authTokenExpires'] ?? null,
    'depot' => $saved['depot'] ?? null,

    'authTokenCallback' => function(array $token, DPDBenelux $carrier) {
        // `authToken`, `authTokenExpires` (DPD's expiry time in UTC, such as `2026-12-12T08:37:02.635Z`) and `depot`
        saveDpdToken($token);
    },
]);
```

Shippy logs in again when the saved token is within a minute of expiring, or when DPD says it has expired. The callback isn't included when the carrier is serialised.

## Services
Use these service codes in your price table and for the rate you create a label with. Not every service is offered by both business units.

| Service code | Service | DPD Netherlands | DPD Belux |
| --- | --- | --- | --- |
| `Business` | DPD Business, delivered to a business address. | `B2B` | `CL` |
| `Business_Saturday` | DPD Business, delivered on Saturday. | `B2B` | `CL` |
| `Home` | DPD Home, delivered to the customer's home with a DPD Predict delivery window. | `B2C` | `CL` with Predict |
| `Home_Saturday` | DPD Home, delivered on Saturday. | `B2C` | `CL` with Predict |
| `Shop` | DPD Shop, delivered to a DPD Pickup parcel shop or locker the customer chose. | `PSD` | `CL` with Shop Delivery |
| `Express_830` | DPD Express, delivered by 8:30 the next working day. | `AM0` | Not offered |
| `Express_10` | DPD Express, delivered by 10:00 the next working day. | `AM1` | `E10` |
| `Express_12` | DPD Express, delivered by 12:00 the next working day. | `AM2` | `E12` |
| `Express_Guarantee` | DPD Express, delivered by the end of the next working day. | `PM2` | `E18` |
| `ParcelLetter` | DPD ParcelLetter, a small parcel that fits through the letterbox. | `PL` | Not offered |

A label for a service the business unit doesn't offer returns a `configuration` failure without contacting DPD. Saturday delivery has to be enabled on your DPD account.

`Home` and `Home_Saturday` send DPD Predict, which tells the customer when to expect their parcel, by email when the shipment's `to` address has one, or by text message to its phone number. DPD Shop is the only service that delivers to a pickup point, so `isPickupPointService('Shop')` returns `true`.

## Prices
DPD doesn't quote prices through the Shipper Webservice, and it agrees prices with each business. To quote rates, set a price table with your DPD prices and the service codes above. Without one, `getRates()` returns a `configuration` failure and `canFetchRates()` returns `false`.

```php
use verbb\shippy\carriers\DPDBenelux;

new DPDBenelux([
    // ...
    'priceTable' => [
        'currency' => 'EUR',
        'rows' => [
            ['service' => 'Home', 'countries' => 'domestic', 'maxWeight' => 31.5, 'price' => 6.95],
            ['service' => 'Shop', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 4.95],
            ['service' => 'Business', 'countries' => 'BE LU DE', 'maxWeight' => 31.5, 'price' => 9.50],
        ],
    ],
]);
```

Rates are in euros unless you set the table's `currency`. The [price tables](docs:get-started/price-tables) guide explains how packages are priced and how to import a table from a spreadsheet.

## Labels
Every package in a shipment goes into one DPD shipment, and DPD returns one PDF with every package's label. The label response has one label, whose ID is DPD's shipment number and whose tracking number is the first package's parcel number. Every parcel number is in its response's `trackingNumbers`.

```php
$labelResponse = $shipment->getLabels($rate);

foreach ($labelResponse->getLabels() as $label) {
    $trackingNumbers = $label->getResponse()['trackingNumbers'];
}
```

DPD doesn't group packages to the United Kingdom, so each one is sent as its own shipment, up to 30 at a time.

### Addresses
DPD takes the street and house number separately. Shippy reads the house number from the end of the address's first line, such as `Teststraat 12a`, or from its start, such as `5 Rue de Lobau`. DPD has no field for a Belgian box number, so it stays with the house number: `Kerkstraat 12 bus 4` is sent as `Kerkstraat` and `12/4`. A company name is printed as the first name line, with the person's name below it. A state is only sent for the United States.

### Package Details
Weights are sent in decagrams, and each package's dimensions are sent when all three are set. The package's `reference` is printed on the label as its first reference.

### Label Options
Labels are A6 PDF files by default. Pass `'format' => 'zpl'` for ZPL labels (always A6), or `'format' => 'pdf'` with `'size' => 'A4'` or `'A6'`.

Other label options are Shipper Webservice fields. `printOptions`, `generalShipmentData` and `productAndServiceData` are merged into the request, and `parcels` into every package. Shippy puts the fields in the order DPD's schema needs.

```php
$labelResponse = $shipment->getLabels($rate, [
    'generalShipmentData' => [
        'mpsCustomerReferenceNumber1' => 'ORDER-1001',
        'recipient' => ['comment' => 'Ring twice'],
    ],
    'parcels' => [
        'customerReferenceNumber2' => 'Gift',
    ],
    'productAndServiceData' => [
        'ageCheck' => true,
    ],
]);
```

## Pickup Points
`getPickupPoints()` finds DPD Pickup parcel shops and lockers near an address, using its street, postcode, city and country.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'street1' => 'Teststraat 10',
    'city' => 'Eindhoven',
    'postalCode' => '5656 AE',
    'countryCode' => 'NL',
]), [
    'limit' => 10,
]);
```

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return, up to 100. Defaults to 10. DPD Belux returns at most 10. |
| `latitude`, `longitude` | Search around these coordinates in place of the address. |
| `hideClosed` | `true` to leave out parcel shops that are closed now. |
| `type` | `Parcelshop` or `Locker` for only that kind of point. Searches by address only. |

Each point's ID is DPD's parcel shop ID. The distance is DPD's distance from the address searched, and opening hours are listed for each day the parcel shop opens.

When the customer chooses a point, create a `Shop` label with it as the `pickupPoint` option. DPD tells the customer when their parcel arrives, so DPD Shop labels also need an email address or phone number in the shipment's `to` address. A DPD Shop label without either returns a `configuration` failure without contacting DPD.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => $pickupPoint,
]);
```

## Tracking
Tracking uses 14-digit DPD parcel numbers. A number that isn't 14 digits returns a `configuration` failure without contacting DPD.

```php
$response = $carrier->getTrackingStatus(['05220000000001']);
```

DPD reports each step a parcel has reached, such as picked up, at the depot, out for delivery, at a parcel shop and delivered. Tracking details are listed newest first, with the depot or parcel shop as the location where DPD gives one. DPD Belux only offers tracking on its live system, so tracking with test credentials for DPD Belux returns an error from DPD.
