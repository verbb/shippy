# Mondial Relay
Shippy provides the following feature support for Mondial Relay.

- Rates (from your own price table)
- Tracking
- Labels
- Pickup points

Mondial Relay, part of InPost, delivers to its Points Relais® and lockers, and to home addresses, in France, Belgium, Luxembourg, the Netherlands, Spain, Portugal and other European countries. Shippy connects to Mondial Relay's two APIs. Its SOAP web service (which Mondial Relay calls API1) finds Points Relais® and tracks parcels, and its Dual Carrier API (API2) creates shipments and labels.

Mondial Relay support is at Spec level. Shippy's requests are checked against the WSDL and XSD files Mondial Relay publishes, and its handling of responses follows Mondial Relay's documented examples, but they haven't yet been checked against a Mondial Relay account. It'll move up a level once it has been run against API2's sandbox with a merchant's credentials.

## API Credentials
Mondial Relay's two APIs have separate credentials, both found in Mondial Relay's Connect extranet once your account is set up. You only need the credentials for the features you use. Pickup points and tracking need API1's, and labels need API2's.

1. Log in to [Connect](https://connect.mondialrelay.com).
1. Your API1 merchant code (the "Enseigne", such as `BDTEST13`) and private key are in your web service settings. Pass them as `merchantId` and `privateKey`.
1. For API2, go to **Administration** → **Gestion des Utilisateurs**, select your user and add the **Configuration des API** right. Log out and back in, open **Configuration des API**, select **API Version V2.0** and generate your credentials. Pass the login, password and customer ID as `apiLogin`, `apiPassword` and `customerId`.

```php
use verbb\shippy\carriers\MondialRelay;

new MondialRelay([
    'merchantId' => 'BDTEST13',
    'privateKey' => '••••••••',
    'apiLogin' => 'shop@business-api.mondialrelay.com',
    'apiPassword' => '••••••••••••',
    'customerId' => 'BDTEST',
]);
```

API1's private key never leaves your server. Shippy signs each request with it, as Mondial Relay asks. `canFetchPickupPoints()` and `canFetchTrackingStatus()` return `false` without the API1 credentials, and `canCreateLabels()` returns `false` without all three API2 credentials.

Set `culture` for the language of labels and messages, such as `en-GB` or `nl-NL`. It defaults to `fr-FR`, and its language is also used for tracking events.

### Test Environment
API2 has a sandbox, which Shippy uses for labels until you set `isProduction`. Sandbox labels aren't recorded by Mondial Relay and can't be shipped.

API1 has no test environment, so pickup point lookups and tracking always use Mondial Relay's live service, whatever `isProduction` is set to. Both only read data, so nothing is created or charged.

## Prices
Mondial Relay doesn't quote prices through its APIs, and its prices for businesses depend on your agreement, so Shippy quotes Mondial Relay rates from a [price table](docs:get-started/price-tables) you set with your own prices. Without one, `canFetchRates()` returns `false`, and `getRates()` returns a `configuration` failure explaining that a price table is needed.

Use the service codes below in the table's rows. Prices are in the table's currency, or in euros when the table doesn't set one.

```php
use verbb\shippy\carriers\MondialRelay;

new MondialRelay([
    // ...
    'priceTable' => [
        'currency' => 'EUR',
        'rows' => [
            ['service' => 'point-relais', 'countries' => ['domestic'], 'maxWeight' => 1, 'price' => 4.40],
            ['service' => 'point-relais', 'countries' => ['domestic'], 'maxWeight' => 5, 'price' => 6.90],
            ['service' => 'point-relais', 'countries' => ['BE', 'LU', 'NL'], 'maxWeight' => 5, 'price' => 7.90],
            ['service' => 'home-delivery', 'countries' => ['domestic'], 'maxWeight' => 5, 'price' => 9.90],
        ],
    ],
]);
```

## Services
Each service is one of Mondial Relay's delivery modes.

| Service code | Delivery mode | What it books |
| --- | --- | --- |
| `point-relais` | `24R` | Delivery to the Point Relais® or locker the customer chooses, for parcels up to 25 kg. |
| `point-relais-xl` | `24L` | Delivery to an XL Point Relais®, for larger parcels. |
| `home-delivery` | `HOM` | Delivery to the customer's address, through Mondial Relay or its partner carrier in the destination country. |

`point-relais` and `point-relais-xl` deliver only to a pickup point, so `isPickupPointService()` returns `true` for them, and a label for either needs the point the customer chose. Which services and destinations you can use depends on your agreement with Mondial Relay.

## Pickup Points
Look up the Points Relais® and lockers near the customer's address with `getPickupPoints()`. Read [Pickup Points](docs:get-started/pickup-points) for how a customer chooses one and how it's sent with the label.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'postalCode' => '75004',
    'countryCode' => 'FR',
]), [
    'limit' => 10,
]);
```

Mondial Relay searches from the address's postcode and country, and returns points nearest first, with their distance in metres. Every point is in the address's country, and Mondial Relay returns 30 points at most.

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return, up to 30. Defaults to 10. |
| `latitude`, `longitude` | Search from these coordinates in place of the postcode, such as the customer's geocoded address. |
| `maxDistance` | How far to search, in kilometres. Mondial Relay searches 50 km by default, and 100 km at most. |
| `weight` | The parcel's weight in kilograms, for points that can take it. |
| `service` | `point-relais-xl` to find only XL points. Other services find the points for `point-relais`. |
| `action` | Mondial Relay's own search type, such as `SMA` for points that take small parcels or `APM` for lockers only. It replaces `service`. |
| `delay` | The number of days before you send the parcel, so only points open then (and for 8 days after) are returned. |
| `id` | A point's number, to check that one point, such as a customer's favourite, is still available. |

Each point's ID is its 6-digit Mondial Relay number, such as `020034`. Points come with their name, address, coordinates and opening hours, which can have two ranges a day. Mondial Relay doesn't say whether a point is a shop or a locker, so the point's type is `null`.

Mondial Relay asks that point searches are made as customers need them, not in batches, for example overnight.

## Labels
Pass the chosen point as the `pickupPoint` label option for the Point Relais® services. It can be a `PickupPoint`, its properties as an array, or its ID. `home-delivery` ignores it and delivers to the shipment's `to` address.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => '020034',
]);
```

Shippy sends the point to Mondial Relay with its country, as in `FR-020034`, using the point's own country or the recipient's when you pass only its number. An ID with its country already, such as `BE-123456`, is sent as it is.

Shippy creates a Mondial Relay shipment for each package. Each shipment has its own tracking number, Mondial Relay's 8-digit shipment number, such as `96408887`, which is also the label's ID. Mondial Relay's label already carries its partner carrier's details where a partner delivers, so print it as it is, without resizing.

Mondial Relay needs each parcel's weight, which Shippy sends in grams, 10 g at least, and its dimensions in centimetres when the package has them. The package's reference is sent as the order number, in capitals and shortened to 15 characters, and the package's price as the parcel's value in euros. Mondial Relay's text fields take plain letters, so Shippy writes accented letters without their accents and leaves out characters Mondial Relay doesn't accept, such as `&`.

Phone numbers are sent with their international dialling code, such as `+33612345678`. Shippy adds the code for the address's country to a national number, such as `06 12 34 56 78` for France, and leaves out a `(0)` written after the code, as in `+33 (0)6 12 34 56 78`. A number it can't write that way is left out. Home delivery needs the recipient's phone number.

### Label Formats
Labels are PDF by default, on a 10 x 15 cm page. Pass the `format` label option to choose another, with `size` where it applies.

| Format | Options |
| --- | --- |
| `pdf` | `size` of `10x15` (the default), `A5` or `A4`. |
| `zpl` | A ZPL label for a 200 dpi printer. |

For a PDF, Mondial Relay returns a link to the label, which Shippy downloads. To use one of Mondial Relay's other outputs, such as IPL, pass `outputType` and `outputFormat`, such as `'outputType' => 'IplCode'`.

### Label Options
These label options are available.

| Option | Description |
| --- | --- |
| `collectionMode` | `CCC` (the default) when Mondial Relay collects from you or you drop parcels at its hub, or `REL` when you drop them at a Point Relais®. |
| `collectionLocation` | The point you drop parcels at, for `REL`, such as `FR-020034`. |
| `content` | A short description of the parcel's contents, printed on the label. |
| `deliveryInstruction` | An instruction for the delivery, such as a door code, up to 30 characters. |
| `customerNo` | Your reference for the customer, up to 9 letters and numbers. |
| `options` | Mondial Relay's own options as keys and values, such as `['ASS' => '3']` for an insurance level. Mondial Relay gives you the options your agreement includes. |
| `deliveryMode` | Another Mondial Relay delivery mode, for services Shippy doesn't list. |

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => '020034',
    'content' => 'Books',
    'options' => ['ASS' => '3'],
]);
```

Mondial Relay reports problems with a request as errors or warnings. Errors stop the label and are returned as failures. Warnings, such as a mobile number it ignored, don't stop it and stay in the label's response.

## Tracking
Tracking returns Mondial Relay's status for the shipment, with its main stages newest first. Mondial Relay reports up to five stages, from the shipment being announced to its delivery, with their dates, places and the Point Relais® involved. A shipment number Mondial Relay doesn't know is returned with the `not_found` status.

| Mondial Relay status | Shippy status |
| --- | --- |
| Recorded parcel | `pre_transit` |
| Parcel in process | `in_transit` |
| Delivered parcel | `delivered` |
| Anomaly | `failure` |

Mondial Relay's tracking is meant for checking a parcel when someone asks, not for regular polling. Mondial Relay asks that each shipment is tracked no more than 4 to 6 times a day, and not at all once it's delivered or returned. Shippy makes one request per tracking number, so keep track of delivered shipments and leave them out of later checks.
