# Packeta
Shippy provides the following feature support for Packeta.

- Rates (from your own price table)
- Tracking
- Labels
- Pickup points

Shippy connects to the Packeta API, which covers Packeta's (Zásilkovna's) pick-up points and Z-BOXes in Czechia, Slovakia, Hungary, Romania and the rest of Packeta's network, and home delivery through Packeta's own couriers and its partner carriers.

Packeta support is at Spec level. Shippy's requests are checked against Packeta's published WSDL and API reference, and its handling of responses follows Packeta's documented examples, but they haven't yet been checked against a Packeta account. Packeta has no separate test environment, so it'll move up a level once it has been run against a merchant's own account.

## API Credentials
Packeta issues API credentials with every Packeta business account.

1. Log in to Packeta's [client section](https://client.packeta.com).
1. Go to **Client support** and copy your **API password**. Pass it as `apiPassword`.
1. If you use more than one sender, copy the sender's label from **Senders** and pass it as `senderLabel`.

```php
use verbb\shippy\carriers\Packeta;

new Packeta([
    'apiPassword' => '••••••••••••••••••••••••••••••••',
    'senderLabel' => 'my-eshop',
]);
```

Pick-up point lookups use your API key, which is the first 16 characters of your API password, so Shippy works it out for you. If Packeta has given you a different API key, pass it as `apiKey`.

Packeta has no test environment. Packets you create are only charged once they're handed to Packeta, so you can test on your own account, or on a second account from the client section. The `isProduction` setting makes no difference.

## Prices
Packeta doesn't quote prices through its API, and its prices for businesses depend on your volume and agreement, so Shippy quotes Packeta rates from a [price table](docs:get-started/price-tables) you set with your own prices. Without one, `canFetchRates()` returns `false`, and `getRates()` returns a `configuration` failure explaining that a price table is needed.

Use the service codes below in the table's rows. Prices are in the table's currency, or in koruna for shipments from Czechia, forint from Hungary, lei from Romania, złoty from Poland and euros from anywhere else when the table doesn't set one.

```php
use verbb\shippy\carriers\Packeta;

new Packeta([
    'apiPassword' => '••••••••••••••••••••••••••••••••',
    'priceTable' => [
        'currency' => 'CZK',
        'rows' => [
            ['service' => 'pickup-point', 'countries' => ['domestic'], 'maxWeight' => 5, 'price' => 79],
            ['service' => 'pickup-point', 'countries' => ['domestic'], 'maxWeight' => 15, 'price' => 99],
            ['service' => 'home-delivery', 'countries' => ['domestic'], 'maxWeight' => 15, 'price' => 119],
            ['service' => 'pickup-point', 'countries' => ['SK'], 'maxWeight' => 15, 'price' => 129],
        ],
    ],
]);
```

## Services
Packeta has no service codes of its own. A packet goes to whichever pick-up point or carrier it's sent to, so Shippy's services describe how it's delivered.

| Service code | What it books |
| --- | --- |
| `pickup-point` | Delivery to the Packeta pick-up point or Z-BOX the customer chooses. |
| `home-delivery` | Delivery to the customer's address, through Packeta's home delivery carrier for the destination country. |

`pickup-point` delivers only to a pickup point, so `isPickupPointService('pickup-point')` returns `true`, and a label for it needs the point the customer chose.

### Home Delivery Carriers
Packeta delivers to addresses through a carrier for each country, and each carrier has its own ID. Shippy knows the IDs for Packeta's own home delivery in Czechia (`106`) and Slovakia (`131`). For other countries, find the carrier you want in Packeta's carrier feed at `https://pickup-point.api.packeta.com/v5/{apiKey}/carrier.json?lang=en`, and add its ID by destination country with `homeDeliveryCarrierIds`.

```php
new Packeta([
    // ...
    'homeDeliveryCarrierIds' => [
        'PL' => '4162',
    ],
]);
```

The ID above is an example, so check it against your carrier feed. An ID you set for Czechia or Slovakia replaces Shippy's. Without an ID for the destination country, a `home-delivery` label returns a `configuration` failure.

## Pickup Points
Look up the Packeta pick-up points and Z-BOXes near the customer's address with `getPickupPoints()`. Read [Pickup Points](docs:get-started/pickup-points) for how a customer chooses one and how it's sent with the label.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'postalCode' => '140 00',
    'city' => 'Praha',
    'countryCode' => 'CZ',
]), [
    'limit' => 10,
]);
```

Packeta has no search, so Shippy downloads Packeta's feed of every point and picks the points in the address's country. With `latitude` and `longitude`, points are returned nearest first, with their distance in metres. Otherwise points in the address's postcode come first, then points in its city, then the points with the nearest postcodes, which in Packeta's countries are usually nearby.

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return. Defaults to 10. |
| `type` | `branch` for pick-up points only, or `box` for Z-BOXes and other boxes only. Both are returned by default. |
| `latitude`, `longitude` | Search from these coordinates, such as the customer's geocoded address, and return the nearest points first. |
| `maxDistance` | How far from `latitude` and `longitude` to search, in metres. |
| `weight` | The packet's weight in kilograms, to leave out points that can't take it. |
| `language` | The language for point details, as a two-letter code such as `cs` or `en`. Defaults to `en`. |

Each point's ID is Packeta's ID for it, such as `4021`. Z-BOXes and other boxes have the `locker` type and pick-up points the `shop` type. Points Packeta hides from customers, and points not taking packets at the moment, such as those closed for a holiday, are left out.

Packeta's feeds list every point in its network, so each lookup downloads a large file. Packeta asks that feed data is refreshed every hour, so cache the points where you can rather than looking them up for every customer. For checkout, Packeta recommends its own pick-up point widget, described in [Packeta's API documentation](https://docs.packetery.com), which returns the ID of the point the customer chooses. You can pass that ID as the `pickupPoint` label option.

## Labels
Pass the chosen point as the `pickupPoint` label option for the `pickup-point` service. It can be a `PickupPoint`, its properties as an array, or its ID. `home-delivery` ignores it and delivers to the shipment's `to` address.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => '4021',
]);
```

Shippy creates a Packeta packet for each package, then fetches its label. Each packet has its own tracking number, which is its barcode, such as `Z4154090000`. The label's ID is the packet's ID, the same number without the `Z`.

Packeta needs an order number for each packet. Shippy sends the package's reference, shortened to 24 characters, and makes a number up when the package has none. Packeta also needs the packet's value, which Shippy takes from the package's price, in the shipment's currency.

The recipient needs a first name and surname, and an email address or phone number. When an address has its full name in one field, Shippy splits off the last word as the surname. When it has only a company name, that's used as the name. Phone numbers are best given with their international prefix, such as `+420777123456`.

For home delivery, Shippy sends the house number apart from the street when the first address line ends with one, as in `Na Pankráci 969/97`, as some of Packeta's partner carriers need it. Packeta splits other addresses itself.

### Carrier Labels
When Packeta hands a home delivery packet to another carrier, Packeta asks for that carrier's own label, because a parcel with Packeta's label is relabelled at Packeta's depot, which costs more and takes longer. Shippy fetches the carrier's label for `home-delivery` packets, and uses Packeta's own label when the carrier doesn't offer one. To always print Packeta's label, pass `'labelType' => 'packeta'`.

### Label Formats
Labels are PDF by default, as an A6 label on an A6 page. Pass the `format` label option to choose another, with `size` or `resolution` where they apply.

| Format | Options |
| --- | --- |
| `pdf` | `size` of `A6` (the default), or `A4`, which prints the A6 label on the first quarter of an A4 page. |
| `zpl` | `resolution` of `203` (the default) or `300` dpi. |

Carrier labels for home delivery follow the same format where the carrier offers it, and Shippy uses Packeta's label in that format otherwise. To use another of Packeta's PDF formats, pass it as `labelFormat`, such as `'labelFormat' => 'A7 on A4'` or `'labelFormat' => '105x35mm on A4'`.

### Label Options
Other label options are added to each packet's attributes, and replace Shippy's own values. You can use them for any of Packeta's packet attributes, such as cash on delivery, a note for the label, adult content checks or a delivery date.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => '4021',
    'number' => 'ORDER-1001',
    'cod' => 1250,
    'currency' => 'CZK',
    'note' => 'Fragile',
]);
```

Cash on delivery must suit the destination's cash, such as a whole number of koruna, or a multiple of 5 forint.

To send to a partner carrier's own pick-up point or locker, which Packeta lists in its carrier pick-up point feed, use the `home-delivery` service and pass the carrier's ID as `addressId` and the point's code as `carrierPickupPoint`.

```php
$labelResponse = $shipment->getLabels($rate, [
    'addressId' => '3060',
    'carrierPickupPoint' => 'KRA010',
]);
```

## Tracking
Tracking returns each packet's Packeta records, newest first, with their dates and Packeta's description, which is in the language of your Packeta account. Packeta's statuses are mapped to Shippy's, so a packet waiting at a pick-up point or Z-BOX is `available_for_pickup` and a collected one is `delivered`. A tracking number Packeta doesn't know is returned with the `not_found` status.

Pass the packet's barcode, such as `Z4154090000`, or its ID. Spaces, as in the printed `Z 415 4090 000`, are ignored.

Packeta's tracking covers the packet while it's in Packeta's network. Once a packet is handed to another carrier for delivery, its last Packeta status is "handed to carrier" (`in_transit`), and the carrier's own tracking takes over. Packeta checks other carriers for updates three times a day, so a delivered packet can take a few hours to show as delivered.
