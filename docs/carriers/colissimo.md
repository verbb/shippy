# Colissimo
Shippy provides the following feature support for Colissimo.

- Rates
- Tracking
- Labels
- Pickup points

Colissimo don't offer live rates via their API, so Shippy calculates rates from La Poste's public [Colissimo prices from 1 January 2027](https://www.laposte.fr/tarif-colissimo), for home delivery. Rates are in euros and assume the parcel is sent from mainland France.

With credentials from Colissimo, Shippy also creates labels with Colissimo's Shipping Web Service, looks up post offices, partner shops and lockers with its Point Retrait web service, and tracks parcels with La Poste's Suivi API.

Labels, tracking and pickup points are at Spec level. Shippy's label requests are checked against the OpenAPI document Colissimo's Shipping Web Service publishes, and its pickup point requests against the Point Retrait web service's WSDL, but they haven't yet been checked against a Colissimo account. Tracking follows La Poste's documented Suivi responses. Colissimo has no separate test environment, so these will move up a level once they've been run against a merchant's own account.

## API Credentials
Rates need no credentials. Labels and pickup points need a Colissimo business contract, and tracking needs a key from La Poste's developer portal.

1. In your Colissimo business customer area, generate an API key for the web services, and pass it as `apiKey`. Colissimo also accepts your contract number and password, as `contractNumber` and `password`, but is replacing them with API keys.
1. For tracking, create an account on the [La Poste developer portal](https://developer.laposte.fr/), subscribe to the Suivi API, and pass its key as `okapiKey`.

```php
use verbb\shippy\carriers\Colissimo;

new Colissimo([
    'apiKey' => '••••••••••••••••••••••••••••••••',
    'okapiKey' => '••••••••••••••••••••••••••••••••',
]);
```

Labels and pickup points need the API key, or the contract number and password, and tracking needs the Suivi key. Without them, `canCreateLabels()`, `canFetchPickupPoints()` and `canFetchTrackingStatus()` return `false`, the methods return a `configuration` failure, and rates work as before.

Colissimo has no test environment, so `isProduction` makes no difference. Every label Shippy creates is a real Colissimo label. Colissimo only charges for a label once the parcel is scanned in its network, so a label you don't send isn't billed.

## Prices
Parcels can weigh up to 30 kg, be up to 100 cm long and measure up to 150 cm in length + width + height. Parcels outside the European Union, Switzerland and the United Kingdom stop at 20 kg.

If you have your own prices from Colissimo, set a [price table](docs:get-started/price-tables) with the service codes below, and Shippy quotes from it in place of the built-in prices.

## Services
| Service code | What it quotes |
| --- | --- |
| `france` | France, Monaco and Andorra. |
| `emballage-france` | Prêt-à-Envoyer packs to France, Monaco and Andorra. |
| `outremer` | Outre-mer zones OM1 (Guadeloupe, Martinique, French Guiana, Réunion, Mayotte, Saint-Pierre-et-Miquelon, Saint-Martin and Saint-Barthélemy) and OM2 (New Caledonia, French Polynesia, Wallis and Futuna, and the French Southern Territories). |
| `economique-outremer` | Colissimo ECO Outre-mer, which La Poste only offers to zone OM1. |
| `europe` | The European Union, Switzerland, Liechtenstein, San Marino, the Vatican and the United Kingdom, which has its own price. |
| `international` | Zone B (Eastern Europe outside the European Union, Norway and the Maghreb) and zone C (everywhere else). |
| `emballage-international` | Prêt-à-Envoyer Monde packs to zones B and C. |
| `pickup-point` | Colissimo Point Retrait, delivery to a post office, partner shop or locker the customer chooses. |

The built-in prices don't cover `pickup-point`, so it's only quoted from a price table. `isPickupPointService('pickup-point')` returns `true`, and a label for it needs the point the customer chose.

## Pickup Points
Look up the post offices, partner shops and Pickup Station lockers near the customer's address with `getPickupPoints()`. Shippy searches from the address's street, postcode, city and country, and returns the nearest points first. Read [Pickup Points](docs:get-started/pickup-points) for how a customer chooses one and how it's sent with the label.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'street1' => '5 rue du Bellay',
    'city' => 'Paris',
    'postalCode' => '75004',
    'countryCode' => 'FR',
]), [
    'limit' => 10,
]);
```

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return. Every point Colissimo returns is kept by default. |
| `weight` | The parcel's weight in grams, so only points that accept it are returned. Defaults to 1000. |
| `shippingDate` | The date the parcel is sent, as a `DateTime` or `d/m/Y`, so only points open around its delivery are returned. Defaults to tomorrow. |
| `filterRelay` | `1` for every type of point (the default), or `0` for post offices only. |
| `lang` | The language for the response, such as `FR` (the default) or `EN`. |

Each point's ID is Colissimo's ID for it, such as `001234`. Lockers have the `locker` type, partner shops the `shop` type and post offices the `post_office` type.

## Labels
Shippy creates a label for each package, and each label's ID is its parcel number, which is also its tracking number.

Colissimo chooses the product from the service and the destination. Home delivery is sent without a signature by default. Set `requireSignature` to `true` to send every parcel with one.

```php
new Colissimo([
    // ...
    'requireSignature' => true,
]);
```

Pass the chosen point as the `pickupPoint` label option for the `pickup-point` service. It can be a `PickupPoint`, its properties as an array, or its ID. Colissimo needs the recipient's mobile number and email address for these parcels, and the name of your shop, which it shows in its messages to the customer. Shippy uses the sender's company name, or set `commercialName` to use another.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => '001234',
]);
```

### Label Formats
Labels are PDF by default, 10 × 15 cm at 300 dpi. Pass the `format` label option to choose another, with `size` or `resolution` where they apply.

| Format | Options |
| --- | --- |
| `pdf` | `size` of `10x15` (the default) or `A4`. |
| `zpl` | `resolution` of `203` (the default) or `300` dpi. |

To ask for one of Colissimo's other formats, such as DPL for Datamax printers or a 10 × 10 cm label, pass its `outputPrintingType` in the label options.

```php
$labelResponse = $shipment->getLabels($rate, [
    'outputFormat' => ['outputPrintingType' => 'DPL_10x15_203dpi'],
]);
```

### Label Options
Other label options are merged into each Colissimo label request, and replace any of its own values. You can use them for Colissimo's request fields, such as your own reference, insurance or the customs declaration Colissimo needs for parcels leaving the European Union.

```php
$labelResponse = $shipment->getLabels($rate, [
    'letter' => [
        'service' => ['orderNumber' => 'ORDER-1001'],
        'parcel' => ['insuranceValue' => 15000],
        'customsDeclarations' => [
            'includeCustomsDeclarations' => true,
            'contents' => [
                'article' => [
                    ['description' => 'T-shirt', 'quantity' => 2, 'weight' => 0.4, 'value' => 30, 'originCountry' => 'FR', 'hsCode' => '610910', 'currency' => 'EUR'],
                ],
                'category' => ['value' => 3],
            ],
        ],
    ],
]);
```

Colissimo returns the CN23 customs form as its own PDF when it creates one. Shippy keeps it, base64-encoded, as `cn23` in the label's response data, so you can print it with the label.

```php
$cn23 = $labelResponse->getLabels()[0]->getResponse()['cn23'] ?? null;
```

## Tracking
Tracking returns each parcel's events from La Poste's Suivi API, newest first, with their dates and descriptions, and the expected delivery date when La Poste gives one. La Poste's event codes are mapped to Shippy's statuses, so a parcel waiting at a post office is `available_for_pickup` and a delivered one is `delivered`. A tracking number La Poste doesn't know is returned with the `not_found` status.

Event descriptions are in French by default. Set `trackingLanguage` to `en_GB`, `de_DE`, `es_ES`, `it_IT` or `nl_NL` for another language.

The Suivi API also tracks Chronopost parcels and tracked letters, so the same key works for them.
