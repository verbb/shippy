# PostNord
Shippy provides the following feature support for PostNord.

- Rates, from your own [price table](docs:get-started/price-tables)
- Tracking
- Labels
- Pickup points

PostNord delivers parcels in Sweden, Denmark, Finland and Norway, much of it to service points where the recipient collects their parcel. Shippy books shipments through PostNord's Booking API, tracks them with Track & Trace, and looks up service points for a customer to choose from at checkout.

## API Credentials
To use PostNord, you'll need an API key from the PostNord Developer Portal.

1. Go to the <a href="https://atdeveloper.postnord.com/" target="_blank">PostNord Developer Portal Sandbox</a> and sign up.
1. Copy the test API key from your sandbox account as the `apiKey` with the Shippy carrier.
1. When you're ready to go live, sign up for a Customer or Partner plan on the <a href="https://developer.postnord.com/" target="_blank">PostNord Developer Portal</a> for a production API key.

Tracking and service points need only the API key. To create labels, you'll also need your PostNord customer number, which bookings are invoiced to, and an application ID, which PostNord's API support gives each integration.

```php
use verbb\shippy\carriers\PostNord;

new PostNord([
    'isProduction' => false,
    'apiKey' => '••••••••••••••••••••••••••••••••',

    // Required for labels
    'customerNumber' => '••••••••••',
    'applicationId' => '••••',
]);
```

When `isProduction` is off, Shippy uses PostNord's sandbox, so bookings aren't sent to PostNord for real.

## Services
These are PostNord's basic service codes, which rates and labels use.

| Service code | Service |
| --- | --- |
| `17` | MyPack Home, delivered to the recipient's door. |
| `18` | Parcel, delivered to a business address. |
| `19` | MyPack Collect, delivered to a service point or parcel locker. |
| `86` | Varubrev, a letter parcel delivered to the recipient's mailbox in Sweden. |

## Rates
PostNord doesn't offer rates through its API, and businesses ship at the prices in their PostNord agreement. Set a [price table](docs:get-started/price-tables) with your prices and the service codes above, and Shippy quotes rates from it. Without a price table, `canFetchRates()` returns `false` and rates return a `configuration` failure.

```php
use verbb\shippy\carriers\PostNord;
use verbb\shippy\models\PriceTable;

new PostNord([
    'apiKey' => '••••••••••••••••••••••••••••••••',
    'priceTable' => new PriceTable([
        'rows' => [
            ['service' => '19', 'countries' => 'domestic', 'maxWeight' => 5, 'price' => 69],
            ['service' => '19', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 99],
            ['service' => '17', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 129],
            ['service' => '18', 'countries' => 'DK FI NO', 'maxWeight' => 20, 'price' => 189, 'extraWeightPrice' => 8],
        ],
    ]),
]);
```

When the table doesn't set a currency, rates use the currency of the country you send from, which is SEK from Sweden, DKK from Denmark, EUR from Finland and NOK from Norway.

## Tracking
Pass PostNord item IDs or shipment IDs. An item ID tracks that parcel, and a shipment ID tracks the shipment, with the events of all its parcels. Events come in English unless you set the `locale` option to `sv`, `da`, `no` or `fi`.

```php
$response = $carrier->getTrackingStatus(['00373501093057988987'], [
    'locale' => 'sv',
]);
```

## Pickup Points
PostNord's MyPack Collect (`19`) delivers to a service point, such as a shop or a parcel locker. `getPickupPoints()` returns the service points nearest the customer's address, so they can choose one at checkout.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'street1' => 'Holmengatan 14',
    'city' => 'Gislaved',
    'postalCode' => '33234',
    'countryCode' => 'SE',
]), [
    'limit' => 5,
    'agreementCountry' => 'SE',
]);
```

PostNord finds the nearest points by route, so a full street address gives the best results. These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return, 10 by default. |
| `agreementCountry` | The country you send from, so only points your PostNord agreement can deliver to are returned. |
| `context` | Which points to return. `optionalservicepoint`, the default, returns points a customer can choose for MyPack Collect. |
| `typeId` | PostNord's service point type IDs to limit the results to, such as `2` for parcel lockers. |

Pass the chosen point as the `pickupPoint` label option with MyPack Collect, and Shippy books the parcel to it with PostNord's Optional Service Point add-on. Pass the whole point from `getPickupPoints()` where you can. If you pass only its ID, Shippy looks up the point first, because PostNord needs its name and address. In Sweden, PostNord delivers to the default service point for the customer's postcode if they don't choose one. PostNord needs a chosen point for MyPack Collect to any other country.

```php
$response = $shipment->getLabels($rate, [
    'pickupPoint' => $pickupPoint,
]);
```

Other services ignore the `pickupPoint` option.

## Labels
Labels are booked through PostNord's Booking API, which creates the shipment and returns a label for each parcel. Labels are PDFs on A4 paper unless you choose otherwise. Each label's tracking number is the parcel's item ID.

Bookings are made in the name of the PostNord company your customer number belongs to, which Shippy works out from the country you send from (Sweden, Denmark, Finland or Norway). If you send from elsewhere, set the `issuerCode` option to `Z11` for Denmark, `Z12` for Sweden, `Z13` for Norway or `Z14` for Finland.

The recipient's phone number and email are sent with the booking, which PostNord uses for delivery notifications. Package dimensions are rounded up to whole centimetres.

These label options are available.

| Option | Description |
| --- | --- |
| `format` | `pdf` or `zpl`. |
| `paperSize` | The paper size for PDF labels, such as `A4`, `A5` or `LABEL`. |
| `pickupPoint` | The service point for a MyPack Collect parcel. |
| `additionalServiceCodes` | PostNord additional service codes to book, such as `A3` for a text message notification. |
| `reference` | Your reference, such as an order number, printed on the label. |
| `issuerCode` | The PostNord company your customer number belongs to, when you send from outside the Nordics. |
| `query` | PostNord's own label query parameters, which replace Shippy's, such as `['labelLength' => 210]` for ZPL. |

```php
$response = $shipment->getLabels($rate, [
    'format' => 'zpl',
    'reference' => 'ORDER-1001',
    'additionalServiceCodes' => ['A3'],
]);
```

## Label Formats
PostNord creates PDF and ZPL labels. ZPL labels are 190 mm long, for 8 dots per millimetre (203 dpi) printers.
