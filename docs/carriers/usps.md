# USPS
Shippy provides the following feature support for USPS.

- Rates
- Tracking
- Labels

## API Credentials
To use USPS, you'll need to connect to their API. 

1. Go to <a href="https://developer.usps.com/apis" target="_blank">USPS</a> and login to your account.
1. From the **Apps** section, follow the prompts to create a new app.
1. Copy the **Consumer Key** from USPS as the `clientId` with the Shippy carrier.
1. Copy the **Consumer Secret** from USPS as the `clientSecret` with the Shippy carrier.

To create labels, your USPS account must also be enrolled in USPS Ship with an Enterprise Payment Account, and approved for the Labels API. You'll be required to supply a few more details.

Shippy always connects to USPS's production API, so `isProduction` has no effect, and any labels you create are real and charged to your account.

```php
use verbb\shippy\carriers\USPS;

new USPS([
    'isProduction' => false,
    'clientId' => '••••••••••••••••',
    'clientSecret' => '••••••••••••••••',
    'accountNumber' => '••••••••••••••••',

    // Required for labels
    'customerRegistrationId' => '••••••••••••••••',
    'mailerId' => '••••••••••••••••',
]);
```

## Label Formats
USPS creates labels as PDFs by default. You can request another output type with the carrier-independent label options. Set `resolution` to `203` or `300` for ZPL output.

```php
$labelResponse = $shipment->getLabels($rate, [
    'format' => 'zpl',
    'resolution' => 203,
    'labelType' => '4X6LABEL',
]);
```

USPS supports raster, vector, and printer-command formats including `PDF`, `TIFF`, `JPG`, `SVG`, `ZPL203DPI`, and `ZPL300DPI`. Availability can depend on the label endpoint, mail class, and USPS account permissions.
