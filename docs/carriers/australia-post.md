# Australia Post
Shippy provides the following feature support for Australia Post.

- Rates
- Tracking
- Labels

## API Credentials
To use Australia Post, you'll need to connect to their API. There are two different APIs to pick from, depending on your requirements.

### Postage Assessment Calculator (Rates only)
If you want to just fetch rates for shipments, you can use the Postage Assessment Calculator (PAC) API.

1. Go to <a href="https://developers.auspost.com.au/apis/pacpcs-registration" target="_blank">Australia Post Developers website</a> and register for an API Key.
1. Use the **API Key** from Australia Post as the `apiKey` with the Shippy carrier.

```php
use verbb\shippy\carriers\AustraliaPost;

new AustraliaPost([
    'isProduction' => false,
    'apiKey' => '•••••••••••••••••••••••••••••••••••',
]);
```

### Shipping and Tracking (All)
A more involved API that handles all features. You will be required to have an Australia Post account.

1. Go to <a href="https://developers.auspost.com.au/apis/st-registration" target="_blank">Australia Post Developers website</a> and register for an API Key.
1. Provide your Australia Post (eParcel) account number and complete the registration process.
1. Use the **API Key** from Australia Post as the `apiKey` with the Shippy carrier.
1. Use the **Password** from Australia Post as the `password` with the Shippy carrier.
1. Use the **Account Number** from Australia Post as the `accountNumber` with the Shippy carrier.

```php
use verbb\shippy\carriers\AustraliaPost;

new AustraliaPost([
    'isProduction' => false,
    'apiKey' => '•••••••••••••••••••••••••••••••••••',
    'password' => '•••••••••••••••',
    'accountNumber' => '•••••••••',
]);
```

With `isProduction` set to `false`, Shippy uses Australia Post’s test environment, which needs your test credentials. The Postage Assessment Calculator has no test environment, so it always returns live prices.

Tracking and labels need the Shipping and Tracking API. Rates from this API are for destinations in Australia only. A shipment to another country returns a configuration error.

### Rates With Surcharges
By default, Shipping and Tracking rates are each product’s price for every package in the shipment, without surcharges such as fuel. Set `useShipmentPrices` to `true` to quote the total Australia Post charges for the shipment instead, including its surcharges and GST.

```php
use verbb\shippy\carriers\AustraliaPost;

new AustraliaPost([
    'apiKey' => '•••••••••••••••••••••••••••••••••••',
    'password' => '•••••••••••••••',
    'accountNumber' => '•••••••••',
    'useShipmentPrices' => true,
]);
```

Australia Post doesn’t return product names with these prices, so each rate’s service name is its product ID, such as `7E55`.

### StarTrack
StarTrack contracts use the same Shipping and Tracking API, with a StarTrack account number in place of an Australia Post one. StarTrack account numbers are 8 digits and are sent as you enter them. Set `isStarTrack` to `true` for a StarTrack account, so Shippy sends the details StarTrack products need.

```php
use verbb\shippy\carriers\AustraliaPost;

new AustraliaPost([
    'apiKey' => '•••••••••••••••••••••••••••••••••••',
    'password' => '•••••••••••••••',
    'accountNumber' => '••••••••',
    'isStarTrack' => true,
    'starTrackPackagingType' => 'CTN',
]);
```

StarTrack prices whole shipments rather than single items, so StarTrack rates always come from Get Shipment Price, as they do with `useShipmentPrices`. Rates are returned for every product on your contract. Road Express (`EXP`), Premium (`PRM`) and Fixed Price Premium (`FPP`) are named after their StarTrack product, and any other product is named by its product ID.

Every StarTrack item needs a packaging type, which StarTrack calls a unit type. When a package’s type is one of StarTrack’s own (`CTN` for a carton, `PAL` for a pallet, `SAT` for a satchel, `BAG`, `ENV` for an envelope, `ITM` for an item, `JIF` for a jiffy bag or `SKI` for a skid), Shippy sends it. Other packages use `starTrackPackagingType`, which is `CTN` by default. Your contract may allow other packaging types.

StarTrack normally adds a new shipment to a matching shipment that hasn’t been despatched yet. Shippy turns this off, so each label request books its own shipment and its label covers only that shipment’s items. To let StarTrack consolidate shipments, pass the `consolidate` label option.

```php
$labelResponse = $shipment->getLabels($rate, [
    'consolidate' => true,
]);
```

### Lodging Labels
Shippy creates shipments and their labels, but doesn’t add them to an order (manifest). Australia Post only accepts the parcels once their shipments are in an order, and shipments created through the Shipping and Tracking API can only be added to one through that API, with its Create Order From Shipments request. Each label’s `getResponse()` includes the `shipment_ids` that request needs.

## Label Formats
Australia Post creates labels as PDFs by default. You can request ZPL output with the carrier-independent label options.

```php
$labelResponse = $shipment->getLabels($rate, [
    'format' => 'zpl',
]);
```

Australia Post supports `PDF` and `ZPL`. ZPL label requests are limited to 50 labels per request.

## Label Layouts
Australia Post prints each product’s labels with the settings for its print group, such as Parcel Post, Express Post or StarTrack. Shippy sends settings for every group, so labels print whichever products a shipment uses. The groups are Parcel Post, Express Post, International, Commercial, StarTrack, Startrack Courier and On Demand. Startrack Courier and On Demand have no ZPL labels, so they’re left out of ZPL requests.

The `layoutType` option sets the page layout for every group, and is `A4-1pp` (one label on an A4 page) by default. Each group only accepts some layouts, and Australia Post rejects the whole request when a group gets one it doesn’t accept. So a group that doesn’t accept the requested layout gets its own A6 thermal layout when you asked for an A6 layout, and `A4-1pp` otherwise. ZPL labels are always A6.

| Group | PDF layouts | ZPL layouts |
| --- | --- | --- |
| Parcel Post, Express Post | `A4-1pp`, `A4-3pp`, `A4-4pp`, `THERMAL-LABEL-A6-1PP`, `A6-1pp` | `THERMAL-LABEL-A6-1PP`, `A6-1pp` |
| International | `A4-1pp`, `A4-4pp`, `THERMAL-LABEL-A6-1PP` | `THERMAL-LABEL-A6-1PP` |
| Commercial | `A4-1pp`, `A4-4pp`, `THERMAL-LABEL-A6-1PP`, `A6-1pp` | `THERMAL-LABEL-A6-1PP`, `A6-1pp` |
| StarTrack | `A4-1pp`, `A4-2pp`, `A4-4pp`, `A6-1pp`, `A4-1pp landscape`, `A4-2pp landscape` | `A6-1pp` |
| Startrack Courier, On Demand | `A4-1pp`, `A4-4pp`, `A6-1pp` | None |

To choose a layout for one group, pass `layoutTypes` with the layout for each group you want to change, keyed by the group’s name. Other groups use `layoutType`.

```php
$labelResponse = $shipment->getLabels($rate, [
    'layoutType' => 'A4-4pp',
    'layoutTypes' => [
        'Express Post' => 'A4-3pp',
        'StarTrack' => 'A4-2pp landscape',
    ],
]);
```

The `branded` option (`true` by default) adds Australia Post branding for plain paper, and `leftOffset` and `topOffset` move the label on the page. They apply to every group.
