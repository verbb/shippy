# UPS
Shippy provides the following feature support for UPS.

- Rates
- Tracking
- Labels

## API Credentials
To use UPS, you'll need to connect to their API. 

1. Go to <a href="https://developer.ups.com" target="_blank">UPS</a> and login to your account.
1. From the **Apps** section, follow the prompts to create a new app.
1. Copy the **Client ID** from UPS as the `clientId` with the Shippy carrier.
1. Copy the **Client Secret** from UPS as the `clientSecret` with the Shippy carrier.

To create labels, you'll be required to supply a few more details.

```php
use verbb\shippy\carriers\UPS;

new UPS([
    'isProduction' => false,
    'clientId' => '••••••••••••••••',
    'clientSecret' => '••••••••••••••••',

    // Required for labels
    'accountNumber' => '••••••••••••••••',
]);
```

## Signatures and Insurance
These settings are off by default. Each adds UPS's charge for it to rates and labels.

```php
use verbb\shippy\carriers\UPS;

new UPS([
    'clientId' => '••••••••••••••••',
    'clientSecret' => '••••••••••••••••',

    // `required` or `adult`, or `null` for no signature
    'requireSignature' => 'required',

    // Sends each package's price as its declared value, which UPS insures it for
    'addDeclaredValue' => true,
]);
```

UPS asks for the signature on each package for shipments within the United States and Puerto Rico, and on the whole shipment everywhere else. Shippy picks the right one from the origin and destination.

`includeInsurance` does the same as `addDeclaredValue`, because a parcel's declared value is how UPS insures it.

The `pickupType` setting is the UPS pickup type code sent with rates, such as `01` (Daily Pickup) or `03` (Customer Counter). It defaults to `01`.

## Labels for International Shipments
UPS requires a description of the goods when a shipment crosses a border. Shippy sends each package's `description`, or its `content` when it has no description, joined and trimmed to UPS's 50-character limit. Without either, no description is sent, and UPS may reject the label.

Shippy doesn't send customs forms (a commercial invoice) with UPS labels.

A shipment with several packages returns one label for each package, each with its own tracking number. They share the shipment's identification number as their label ID.

Label requests send package dimensions rounded to the nearest whole number, as UPS's Shipping API expects. Rates use dimensions to two decimal places, and UPS rounds them the same way for billing.

## Label Formats
UPS creates labels as GIF images by default. You can request another output type with the carrier-independent label options. Shippy selects 4 × 6 stock for printer-command formats automatically.

```php
$labelResponse = $shipment->getLabels($rate, [
    'format' => 'zpl',
]);
```

UPS supports `GIF`, `ZPL`, `EPL`, and `SPL`. UPS uses the `EPL` code for EPL2 output.
