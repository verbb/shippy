# DHL Express
Shippy provides the following feature support for DHL Express.

- Rates
- Tracking
- Labels

## API Credentials
To use DHL Express, you'll need to connect to their API. 

Rates and labels use the MyDHL API, which needs a DHL Express account. Tracking uses the Shipment Tracking - Unified API when a `clientId` is set, and the MyDHL API's tracking otherwise.

1. Go to <a href="https://developer.dhl.com/api-catalog/" target="_blank">DHL Developer Portal</a> and log in to your account.
1. For rates and labels, request access to **DHL Express - MyDHL API**. DHL Express creates an app for your account once access is approved.
1. Copy that app's **API Key** as the `username` with the Shippy carrier.
1. Copy that app's **API Secret** as the `password` with the Shippy carrier.
1. Copy your DHL Express **Account Number** as the `accountNumber` with the Shippy carrier.
1. For tracking, create an app subscribed to **Shipment Tracking - Unified**, and copy its **API Key** as the `clientId` with the Shippy carrier. Leave `clientId` blank to track with your MyDHL API credentials instead.

```php
use verbb\shippy\carriers\DHLExpress;

new DHLExpress([
    'isProduction' => false,
    'clientId' => '•••••••••••••••••••••••••••••••••••',
    'username' => '••••••••••••••••',
    'password' => '••••••••••••••••',
    'accountNumber' => '••••••••••••••••',
]);
```

## Label Formats
DHL Express creates labels as PDFs by default. You can request a thermal printer format with the carrier-independent label options.

```php
$labelResponse = $shipment->getLabels($rate, [
    'format' => 'zpl',
]);
```

DHL supports `pdf`, `zpl`, `lp2`, and `epl2`; `epl` is accepted as an alias. The label's `labelData` value contains DHL's base64-encoded output. Thermal printer formats use the `application/octet-stream` MIME type because ZPL, LP2, and EPL don't have registered media types. Invoices and shipment receipts are always returned as PDFs.

## Tracking
With a `clientId`, tracking uses the Shipment Tracking - Unified API, which can track any DHL shipment. Without one, tracking uses the MyDHL API with your `username` and `password`, which tracks DHL Express shipments only. MyDHL tracking looks up to 200 numbers per request, and a number DHL doesn't know is returned with the `not_found` status.
