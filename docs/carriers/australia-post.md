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
