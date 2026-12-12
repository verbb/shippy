# DHL Parcel Germany
Shippy provides the following feature support for DHL Parcel Germany.

- Rates (from your own [price table](docs:get-started/price-tables))
- Tracking
- Labels
- Pickup points

Shippy connects to DHL Parcel Germany (DHL Paket) through the APIs on the DHL Developer Portal. It's for businesses with a DHL business customer account (an EKP number) sending parcels from Germany, within Germany or abroad.

DHL don't offer rates through their API, and business customers' prices are agreed with DHL rather than published. To quote rates, set a price table with your DHL prices and the service codes below. Without one, `getRates()` returns a `configuration` failure and `canFetchRates()` returns `false`.

## API Credentials
DHL Parcel Germany needs an app on the DHL Developer Portal, and the login for your DHL business customer portal.

1. Go to <a href="https://developer.dhl.com/" target="_blank">DHL Developer Portal</a> and create an account.
1. Create an app, and add the **Parcel DE Shipping (Post & Parcel Germany)** and **Parcel DE Tracking (Post & Parcel Germany)** APIs to it. Add **Location Finder - Unified** too if you want pickup points.
1. Copy the app's **API Key** as the `apiKey` with the Shippy carrier, and its **API Secret** as the `apiSecret`.
1. Use the username and password of your DHL business customer portal as the `username` and `password`. In the sandbox, use the username `user-valid` and the sandbox password from DHL's Parcel DE Shipping documentation.
1. Copy your 10-digit DHL customer number (EKP) as the `accountNumber`.

```php
use verbb\shippy\carriers\DHLParcelGermany;

new DHLParcelGermany([
    'isProduction' => false,
    'apiKey' => '••••••••••••••••••••••••••••••••',
    'apiSecret' => '••••••••••••••••',
    'username' => '••••••••••••',
    'password' => '••••••••••••',
    'accountNumber' => '••••••••••',
]);
```

These settings are also available.

| Setting | Description |
| --- | --- |
| `participation` | The two-character participation number added to your EKP number for each product. Defaults to `01`. |
| `billingNumbers` | Your full 14-character billing numbers, keyed by service code, such as `['V01PAK' => '33333333330102']`. A billing number set here is used in place of the one built from `accountNumber` and `participation`. |
| `profile` | Your DHL group profile. Defaults to `STANDARD_GRUPPENPROFIL`. |
| `trackingUsername`, `trackingPassword` | The login for Parcel DE Tracking, if DHL gave you one apart from your business customer portal login. |
| `locationFinderApiKey` | The API key of an app with Location Finder - Unified, if it's not the same app as `apiKey`. |

Shippy gets an access token with your app and portal login before creating labels, and keeps it until it expires. Rejected credentials are `authentication` failures.

`canCreateLabels()` returns `false` until the API key and secret, the portal login, and an `accountNumber` or `billingNumbers` are set. `canFetchTrackingStatus()` needs the API key and secret with a tracking login, and `canFetchPickupPoints()` needs `locationFinderApiKey` or `apiKey`.

## Services
Use these service codes in your price table and for the rate you create a label with.

| Service code | Service |
| --- | --- |
| `V01PAK` | DHL Paket, within Germany. |
| `V62KP` | DHL Kleinpaket, small parcels within Germany. |
| `V53WPAK` | DHL Paket International. |
| `V54EPAK` | DHL Europaket, business to business within Europe. |
| `V66WPI` | Warenpost International, small goods abroad. |

DHL checks each product's weight and size limits and returns an error for a parcel outside them. No service is only for pickup points, so `isPickupPointService()` returns `false` for each of them.

## Prices
Here's a price table for DHL Paket and DHL Kleinpaket within Germany, and DHL Paket International to Austria and France. Rates are in euros unless you set the table's `currency`.

```php
use verbb\shippy\carriers\DHLParcelGermany;

new DHLParcelGermany([
    // ...
    'priceTable' => [
        'currency' => 'EUR',
        'rows' => [
            ['service' => 'V62KP', 'countries' => 'domestic', 'maxWeight' => 1, 'price' => 3.90],
            ['service' => 'V01PAK', 'countries' => 'domestic', 'maxWeight' => 5, 'price' => 5.20],
            ['service' => 'V01PAK', 'countries' => 'domestic', 'maxWeight' => 31.5, 'price' => 8.40],
            ['service' => 'V53WPAK', 'countries' => 'AT FR', 'maxWeight' => 31.5, 'price' => 14.50],
        ],
    ],
]);
```

The [price tables](docs:get-started/price-tables) guide explains how packages are priced and how to import a table from a spreadsheet.

## Labels
DHL creates a shipment for each package, with its own shipment number and label. Shippy sends up to 30 packages in each request, and each label's tracking number is its DHL shipment number. When some packages are rejected, the others still get labels, and each rejected package has an error with its position in the shipment as the failure's reference.

```php
$labelResponse = $shipment->getLabels($rate);
```

The shipment's `from` address is sent as the shipper, and its `to` address as the recipient. DHL takes the street and house number together, and the second and third address lines are sent as extra address information. The recipient's phone number is sent for shipments outside Germany when it's up to 20 characters. A package's `reference` is printed on the label when it's between 8 and 35 characters, which is DHL's limit.

Packages are sent in grams, and in millimetres when the package has a length, width and height.

### Billing Numbers
DHL bills each shipment to a billing number made from your EKP number, the product's procedure and your participation number. For example, DHL Paket with the EKP number `3333333333` is billed to `33333333330101`. If you've booked a product with another participation number, set it in `billingNumbers`. A label for a product with no billing number returns a `configuration` failure without contacting DHL.

### Label Formats
Labels are PDF files by default. Pass `'format' => 'zpl'` for ZPL labels, which DHL returns as printer commands and Shippy encodes in base64 like other labels.

These label options are sent to DHL as they are.

| Option | Description |
| --- | --- |
| `printFormat` | The label size, such as `A4`, `910-300-700` or `910-300-400`. |
| `retourePrintFormat` | The size of return labels. |
| `combine` | `true` to put the shipping and return label in one file. |
| `mustEncode` | `true` to only create a label if DHL can confirm the address is deliverable. |

### Other Options
Any other label option is added to each package's shipment in DHL's format. Use `services` for DHL's additional services, `customs` for international customs details, and `shipDate` for a later posting date.

```php
$labelResponse = $shipment->getLabels($rate, [
    'shipDate' => '2027-01-15',
    'services' => [
        'preferredNeighbour' => 'Nachbar Hausnummer 4',
        'dhlRetoure' => [
            'billingNumber' => '33333333330701',
            'refNo' => 'Return 1234',
            'returnAddress' => [
                'name1' => 'My Online Shop GmbH',
                'addressStreet' => 'Sträßchensweg',
                'addressHouse' => '10',
                'postalCode' => '53113',
                'city' => 'Bonn',
                'country' => 'DEU',
            ],
        ],
    ],
]);
```

With `dhlRetoure`, DHL also creates a return label, billed to the Retoure billing number and addressed to `returnAddress` in DHL's format. It's in the label's response, as `returnShipmentNo` and `returnLabel`.

## Pickup Points
`getPickupPoints()` finds Packstations, post offices and DHL parcel shops in Germany near an address, using the Location Finder - Unified API. It uses the address's street, postcode, city and country, and returns a `configuration` failure for an address outside Germany.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'street1' => 'Charles-de-Gaulle-Str. 20',
    'city' => 'Bonn',
    'postalCode' => '53113',
    'countryCode' => 'DE',
]), [
    'limit' => 10,
]);
```

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return. |
| `radius` | How far to search, in metres. |
| `locationTypes` | The types of point to return, from `locker` (Packstations), `postoffice`, `postbank` and `servicepoint` (DHL parcel shops). Defaults to all four. |

Location Finder - Unified only has a production API, so pickup points are always looked up there, even with `isProduction` set to `false`. DHL allows 500 lookups a day on its standard plan.

Each point's ID is its type and number, such as `packstation-145` or `postfiliale-502`, because Packstations and post offices can share a number. Packstations have the `locker` type, post offices the `postOffice` type and DHL parcel shops the `shop` type.

When the customer chooses a point, create the label with it as the `pickupPoint` option. A Packstation also needs the customer's DHL PostNumber, which you'll need to ask for at checkout, passed as the `postNumber` option. A post office or parcel shop uses the PostNumber when there is one, and the customer's email address otherwise. A pickup point without them returns a `configuration` failure without contacting DHL.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => $pickupPoint,
    'postNumber' => '12345678',
]);
```

## Tracking
Tracking uses DHL shipment numbers, with the Parcel DE Tracking API. Shippy sends one request for each number.

```php
$response = $carrier->getTrackingStatus(['00340434161094015902'], [
    // The language of DHL's messages, `en` (the default) or `de`
    'language' => 'en',
]);
```

Tracking uses your API key and secret with `trackingUsername` and `trackingPassword`, or with your business customer portal login when those aren't set. A number DHL doesn't know is returned with the `not_found` status, and DHL's error code is the failure's code.

Tracking details are listed newest first, with the place and country of each event. A shipment returned to the sender has the `return_to_sender` status, and the name of the person who signed for a delivered parcel is its `signedBy`.
