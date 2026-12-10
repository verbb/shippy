# FedEx
Shippy provides the following feature support for FedEx.

- Rates
- Tracking
- Labels

## API Credentials
To use FedEx, you'll need to connect to their API. 

1. Go to <a href="https://developer.fedex.com/api/en-us/home.html" target="_blank">FedEx</a> and login to your account.
1. Follow the <a href="https://developer.fedex.com/api/en-us/get-started.html" target="_blank">Get Started</a> guide to create a **Project**.
1. Copy the **API Key** from FedEx as the `clientId` with the Shippy carrier.
1. Copy the **Secret Key** from FedEx as the `clientSecret` with the Shippy carrier.
1. Copy the **Shipping Account** from FedEx as the `accountNumber` with the Shippy carrier.

```php
use verbb\shippy\carriers\FedEx;

new FedEx([
    'isProduction' => false,
    'clientId' => '••••••••••••••••',
    'clientSecret' => '•••••••••••••••••••••••••••••••••••',
    'accountNumber' => '••••••••••',
]);
```

### Tracking Credentials
FedEx only offers its Track API (now called Basic Integrated Visibility) in a project of its own, which can't include other APIs. If your rates and labels project doesn't include tracking, create a second project for the Track API, and copy its **API Key** and **Secret Key** as the `trackingClientId` and `trackingClientSecret`. Tracking uses them when they're set, and the `clientId` and `clientSecret` when they aren't.

```php
use verbb\shippy\carriers\FedEx;

new FedEx([
    'clientId' => '••••••••••••••••',
    'clientSecret' => '•••••••••••••••••••••••••••••••••••',
    'accountNumber' => '••••••••••',

    // From the Track API project
    'trackingClientId' => '••••••••••••••••',
    'trackingClientSecret' => '•••••••••••••••••••••••••••••••••••',
]);
```

FedEx tracks up to 30 numbers in each request, so Shippy splits longer lists into several requests.

## Rates
FedEx returns your account's rate, which includes any discounts FedEx has agreed with you, alongside its published list rate. Shippy uses the account rate by default. Set `rateType` to `LIST` to quote the list rate instead.

```php
use verbb\shippy\carriers\FedEx;

new FedEx([
    // ...
    'rateType' => FedEx::RATE_TYPE_LIST,
]);
```

FedEx only needs a state or province for the United States, Canada and Puerto Rico, and only accepts two-letter codes. Shippy leaves out longer codes from other countries, such as `NSW`, rather than shortening them to an invalid code.

## Labels
A shipment with several packages is created as one FedEx shipment, and returns one label for each package, each with its own tracking number.

FedEx can process shipments of more than 40 packages in the background. Shippy doesn't wait for these, so it asks FedEx to process every shipment straight away. If you pass `'processingOptionType' => 'ALLOW_ASYNCHRONOUS'` in the label options and FedEx processes the shipment in the background, the response has no labels and an error with FedEx's job ID.

### International Shipments
FedEx needs a description of the goods for shipments that cross a border. Each package is sent as one item, with the package's `description`, or its `content` when it has no description, trimmed to FedEx's 450-character limit. A package with neither is described as "Products", which FedEx rejects as too vague when creating a label, so give each package a specific description, such as "Cotton T-shirts".

Shippy doesn't send customs documents with FedEx labels yet. FedEx still creates the label, but expects a commercial invoice (or a pro forma invoice) to travel with the shipment, so print your own and attach it to the package.

## Label Formats
FedEx creates labels as PDFs by default. You can request another output type with the carrier-independent label options. Shippy selects a 4 × 6 stock type for thermal formats automatically.

```php
$labelResponse = $shipment->getLabels($rate, [
    'format' => 'zpl',
]);
```

FedEx supports `PDF`, `PNG`, `ZPLII`, and `EPL2`. Available label stock types and format combinations can depend on the selected service.
