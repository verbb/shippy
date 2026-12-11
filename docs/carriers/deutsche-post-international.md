# Deutsche Post International
Shippy provides the following feature support for Deutsche Post International.

- Rates (from your own [price table](docs:get-started/price-tables))
- Tracking
- Labels

Shippy connects to Deutsche Post International through the Deutsche Post International (Post & Parcel Germany) API on the DHL Developer Portal. It's for business customers sending packets and business mail up to 2 kg from Germany to other countries.

:::warning
Deutsche Post no longer takes new customers for this API. Existing customers can keep using it until Deutsche Post tells them their migration date, and new integrations should use the DHL eCommerce eConnect API.
:::

Deutsche Post don't offer rates through their API, and business customers' prices are agreed with Deutsche Post rather than published. To quote rates, set a price table with your prices and the service codes below. Without one, `getRates()` returns a `configuration` failure and `canFetchRates()` returns `false`.

## API Credentials
Deutsche Post International gives each customer their own credentials, for the sandbox and for production. There are no shared sandbox credentials, so ask your Deutsche Post sales representative for both.

1. Copy the **Consumer Key** as the `apiKey` with the Shippy carrier.
1. Copy the **Consumer Secret** as the `apiSecret` with the Shippy carrier.
1. Copy your Deutsche Post customer number (EKP) as the `accountNumber`.
1. Set the `contactName` and `telephone` Deutsche Post should use for questions about your orders.

```php
use verbb\shippy\carriers\DeutschePostInternational;

new DeutschePostInternational([
    'isProduction' => false,
    'apiKey' => '••••••••••••••••••••••••••••••••',
    'apiSecret' => '••••••••••••••••',
    'accountNumber' => '••••••••••',
    'contactName' => 'Max Mustermann',
    'telephone' => '+49 228 1234567',
]);
```

Shippy gets an access token with your consumer key and secret, and keeps it until it expires. Rejected credentials are `authentication` failures.

`canFetchTrackingStatus()` returns `false` until the consumer key and secret are set, and `canCreateLabels()` also needs the `accountNumber` and `contactName`.

## Services
Use these service codes in your price table and for the rate you create a label with.

| Service code | Service |
| --- | --- |
| `GPT` | Packet Tracked, goods with tracking to the recipient. |
| `GMP` | Packet Priority, goods. |
| `GMM` | Business Mail Priority, documents. |
| `GMR` | Business Mail Registered, documents sent as registered mail. |

Items can weigh up to 2 kg. Which services and destinations you can use depends on your contract with Deutsche Post.

## Prices
Here's a price table for Packet Tracked and Packet Priority to France and the United Kingdom. Rates are in euros unless you set the table's `currency`.

```php
use verbb\shippy\carriers\DeutschePostInternational;

new DeutschePostInternational([
    // ...
    'priceTable' => [
        'currency' => 'EUR',
        'rows' => [
            ['service' => 'GPT', 'countries' => 'FR GB', 'maxWeight' => 0.5, 'price' => 6.20],
            ['service' => 'GPT', 'countries' => 'FR GB', 'maxWeight' => 2, 'price' => 9.80],
            ['service' => 'GMP', 'countries' => 'FR GB', 'maxWeight' => 2, 'price' => 7.10],
        ],
    ],
]);
```

The [price tables](docs:get-started/price-tables) guide explains how packages are priced and how to import a table from a spreadsheet.

## Labels
Shippy creates a finalised order with an item for each package, then downloads each item's label. Each label's tracking number is the item's barcode, and its `labelId` is Deutsche Post's item ID. A package over 2 kg returns a `configuration` failure without contacting Deutsche Post.

```php
$labelResponse = $shipment->getLabels($rate);
```

The shipment's `to` address is sent as the recipient, with up to three address lines. When the recipient has a name and a company, the company is added as an address line if there's room. The recipient's email address or phone number is sent when they have one, which some countries need for delivery notices. A package's `reference` is sent as the item's reference, up to 28 characters.

The sender is your Deutsche Post customer account, so the shipment's `from` address isn't sent.

### AWB Documents
Each order also has an air waybill (AWB). Print its document and hand it over with the items. Shippy downloads it after the labels, as a base64-encoded PDF in the label response, keyed by AWB number.

```php
$awbLabels = $labelResponse->getResponse()['awbLabels'];
```

Each label's response also has its `awb`. Pass `'awbLabel' => false` to skip the download.

### Label Formats
Labels are PDF files by default. Pass `'format' => 'zpl'` or `'format' => 'png'` for those formats. ZPL labels use the `application/octet-stream` MIME type, because ZPL doesn't have a registered media type.

For one of Deutsche Post's other label types, pass it as the `accept` option. They're `application/pdf`, `application/pdf+singlepage`, `application/pdf+singlepage+6x4`, `application/zpl`, `application/zpl+6x4`, `application/zpl+rotated`, `application/zpl+rotated+6x4`, `image/png` and `image/png+6x4`.

```php
$labelResponse = $shipment->getLabels($rate, [
    'accept' => 'application/pdf+singlepage+6x4',
]);
```

### Customs and Other Options
Deutsche Post needs customs details for items sent outside the EU. Pass them as the `item` option, in Deutsche Post's format, and they're added to every item. Use `paperwork` to change the order's paperwork, such as the number of AWB copies.

```php
$labelResponse = $shipment->getLabels($rate, [
    'item' => [
        'shipmentNaturetype' => 'SALE_GOODS',
        'shipmentAmount' => 45.00,
        'shipmentCurrency' => 'EUR',
        'contents' => [
            [
                'contentPieceHsCode' => '620342',
                'contentPieceDescription' => 'Trousers',
                'contentPieceValue' => '45.00',
                'contentPieceNetweight' => 400,
                'contentPieceOrigin' => 'DE',
                'contentPieceAmount' => 1,
            ],
        ],
    ],
    'paperwork' => [
        'awbCopyCount' => 2,
        'jobReference' => 'Batch 7',
    ],
]);
```

## Tracking
Tracking uses item barcodes or AWB numbers. Shippy sends one request for each number.

```php
$response = $carrier->getTrackingStatus(['LX123456785DE'], [
    // The language of Deutsche Post's status messages, `en` by default
    'language' => 'en',
]);
```

:::warning
Deutsche Post allows one tracking request for each barcode or AWB an hour. A second request within the hour returns HTTP 429, so cache tracking results rather than fetching them on every page view.
:::

Tracking details are listed newest first. Deutsche Post doesn't publish its list of tracking statuses, so Shippy reads each event's status from its text, such as "delivered" or "out for delivery". A number Deutsche Post doesn't know is returned with the `not_found` status.
