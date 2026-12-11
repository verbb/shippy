# PostNL
Shippy provides the following feature support for PostNL.

- Rates
- Tracking
- Labels
- Pickup points

PostNL don't offer live rates via their API, so Shippy calculates rates from PostNL's published consumer prices with online franking. Rates are in euros and assume the parcel is sent from the Netherlands.

With API credentials from PostNL, Shippy also creates labels with PostNL's Shipment API v4, tracks parcels with its ShippingStatus API and looks up PostNL points and parcel lockers with its Locations API v4. Labels, tracking and pickup points are built and tested against PostNL's published API specifications, and haven't yet been tested with a PostNL account.

## API Credentials
Rates need no credentials. For labels, tracking and pickup points, you'll need a PostNL business account in the Netherlands or Belgium.

1. Log in to <a href="https://mijn.postnl.nl/" target="_blank">Mijn PostNL Zakelijk</a> and open the API management module.
1. Create an API key for the sandbox to test with, and another for production when you're ready to go live. Pass it as `apiKey`.
1. Copy your **customer number** (such as `11223344`) as `customerNumber` and your **customer code** (four letters, such as `DEVC`) as `customerCode`.

PostNL gives access to the v4 APIs on request. If your key isn't accepted for the Shipment API v4, ask PostNL's integration team for access through the <a href="https://developer.postnl.nl/support/" target="_blank">developer support form</a>.

```php
use verbb\shippy\carriers\PostNL;

new PostNL([
    'isProduction' => false,
    'apiKey' => '••••••••••••••••••••••••••••••••',
    'customerNumber' => '••••••••',
    'customerCode' => '••••',
]);
```

Tracking needs only the API key, and labels and pickup points need all three. Without them, `canFetchTrackingStatus()`, `canCreateLabels()` and `canFetchPickupPoints()` return `false`, and rates work as before. When `isProduction` is off, Shippy uses PostNL's sandbox, so shipments aren't sent to PostNL for real.

## Prices
Domestic letters, Brievenbuspakje+ and parcels, and international letters, use PostNL's prices from 1 January 2027, from [Tarieven en diensten 1 januari 2027](https://www.postnl.nl/api/assets/blt43aa441bfc1e29f2/bltbbf1c4a1222d298d/tarievenboekje-januari-2027.pdf).

PostNL prices international parcels and buspakjes per country, but has only published its 2027 parcel prices for Belgium, Germany, France, Spain, Italy, the United Kingdom and the United States. Parcels to those countries use the 2027 prices from the same booklet. Parcels to every other country, and buspakjes and small parcels abroad, use PostNL's prices per country from January 2026, from [Basisprijzen buspakjes en pakketten buitenland](https://www.postnl.nl/api/assets/blt43aa441bfc1e29f2/bltc1e6e2122987d099/landentarieven-consument-2026v2.pdf), until PostNL publishes its 2027 prices per country. A country PostNL doesn't list is quoted at PostNL's price for other European countries, or for the rest of the world.

If you have your own prices from PostNL, set a [price table](docs:get-started/price-tables) with the service codes below, and Shippy quotes from it in place of the built-in prices.

## Services
| Service code | What it quotes | What a label books |
| --- | --- | --- |
| `brief` | Letters, up to 2 kg and 38 x 26.5 x 3.2 cm. | No label. Letters are sent with stamps. |
| `brievenbuspakje` | Brievenbuspakje+ in the Netherlands, up to 2 kg. Buspakje with track & trace abroad, up to 1 kg. | A letterbox parcel, with track & trace abroad. |
| `pakket` | Parcels to the home address, up to 23 kg. Some countries stop at 20 kg. Domestic parcels up to 3 kg and 34 x 28 x 15 cm get the Klein pakket price. | A parcel, with track & trace abroad. |
| `pakket-no-track-and-trace` | Klein pakket without track & trace abroad, up to 2 kg, 60 cm long and 90 cm in length + width + height. | An untracked packet abroad, or a parcel within the Netherlands and Belgium. |
| `aangetekend` | Registered letters and parcels. | A registered parcel, or an insured parcel abroad. |
| `verzekerservice` | Letters and parcels with Verzekerservice in the Netherlands, and insured parcels abroad. | A parcel insured for the package's value, up to €5,000, or an insured plus parcel abroad. |
| `betaalservice` | Nothing. PostNL no longer offers Betaalservice (cash on delivery) at consumer prices. | No label. |
| `pakket-pickup-point` | Nothing from the built-in prices. Add it to a price table to offer it. | A parcel delivered to the PostNL point or parcel locker the customer chose. |

`pakket-pickup-point` delivers only to a pickup point, so `isPickupPointService('pakket-pickup-point')` returns `true`, and a label for it needs the point the customer chose. The built-in prices don't quote it, so existing rates don't change. To offer it, set a price table with a row for it, such as PostNL's €7.15 consumer price for a parcel up to 10 kg to a PostNL point.

Shipments within the Netherlands and Belgium are domestic for labels. Shipments anywhere else are international, which PostNL books with its international product bundles.

## Pickup Points
Look up the PostNL points and parcel lockers near the customer's address with `getPickupPoints()`. PostNL searches from the postcode and country, and uses the street, house number and city where they're given. Read [Pickup Points](docs:get-started/pickup-points) for how a customer chooses one and how it's sent with the label.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'street1' => 'Waldorpstraat 3',
    'postalCode' => '2521 CA',
    'countryCode' => 'NL',
]), [
    'limit' => 5,
]);
```

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return. PostNL returns at most 10, which is the default. |
| `type` | `retail` for PostNL points in shops only, or `parcel_locker` for parcel lockers only. Both are returned by default. |
| `pickupDate` | The date the parcel arrives at the point, as `Y-m-d`. Defaults to tomorrow, as PostNL suggests when the date isn't known. |
| `latitude`, `longitude` | Search from these coordinates in place of the address, such as from a point on a map. The address's country limits the results. |

Points have PostNL's location ID. Parcel lockers have the `locker` type and PostNL points the `shop` type.

## Labels
Shippy creates and pre-announces (manifests) a PostNL shipment for each package with the Shipment API v4, so each package gets its own barcode and label in one request. The label's ID and tracking number are its barcode.

Pass the chosen point as the `pickupPoint` label option for the `pakket-pickup-point` service. It can be a `PickupPoint`, its properties as an array, or its ID. The `pakket` service also accepts one, to send a parcel to a point in place of the address.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => '204732',
]);
```

PostNL wants the house number and its addition apart from the street. Shippy takes them from the end of the first address line, as in `Waldorpstraat 3 bis`, or from its start, as in `10 Downing Street`. When the line has a house number but no addition, a short second address line is sent as the addition.

### Label Formats
Labels are PDF by default. Pass the `format` label option for `zpl`, `gif`, `jpg` or `png`, and `resolution` for `200` (the default), `300` or `600` dpi.

### Label Options
Other label options are added to each shipment request, and replace any of Shippy's own values. You can use them for PostNL's other services and settings.

```php
$labelResponse = $shipment->getLabels($rate, [
    'handoverDate' => '2027-01-04',
    'services' => [
        'deliveryConfirmation' => 'signature',
        'statedAddressOnly' => true,
    ],
    'labelSettings' => [
        'pageOrientation' => 'landscape',
    ],
]);
```

Some examples are `services.minimalAgeCheck` for an 18+ check, `services.deliveryWindow` for evening delivery or a guaranteed time, `services.insuredValue` for the value to insure, and `returnOptions` for a label-in-the-box return. Shipments outside the EU need customs details as `internationalShipmentData.customs`, as PostNL's Shipment API v4 documents them.

## Tracking
Tracking returns each parcel's PostNL statuses, newest first, with their dates. PostNL's status codes are mapped to Shippy's statuses, so a parcel waiting at a PostNL point is `available_for_pickup` and a collected one is `delivered`. A barcode PostNL doesn't know is returned with the `not_found` status.

Descriptions are in English by default. Pass the `language` option for `NL`, `DE`, `FR` or `CN`, and `maxDays` to limit how far back PostNL searches.

```php
$trackingResponse = $carrier->getTrackingStatus(['3SDEVC2001234'], [
    'language' => 'NL',
]);
```
