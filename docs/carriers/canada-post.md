# Canada Post
Shippy provides the following feature support for Canada Post.

- Rates
- Tracking
- Labels

## API Credentials
To use Canada Post, you'll need to connect to their API. 

Shippy uses Canada Post's web services with the development or production key pair from the Canada Post Developer Program. Canada Post moved new registrations to its new Developer Portal on 30 April 2026. Existing Developer Program accounts can still manage their keys there. Shippy doesn't support the Developer Portal's APIs yet.

1. Go to <a href="https://www.canadapost.ca/cpo/mc/business/productsservices/developers/services/gettingstarted.jsf" target="_blank">Canada Post Developers Centre</a> and log in to your account.
1. Copy the **Customer Number** from Canada Post as the `customerNumber` with the Shippy carrier.
1. Copy the **Username** from Canada Post as the `username` with the Shippy carrier.
1. Copy the **Password** from Canada Post as the `password` with the Shippy carrier.
1. Copy the **Contract ID** from Canada Post as the `contractId` with the Shippy carrier.

To create labels, you'll be required to supply a few more details.

```php
use verbb\shippy\carriers\CanadaPost;

new CanadaPost([
    'isProduction' => false,
    'username' => '••••••••••••••••',
    'password' => '••••••••••••••••',
    'customerNumber' => '•••••••••••••••••••••••••••••••••••',

    // Required for labels
    'contractId' => '•••••••••••••••••••••••••••••••••••',
]);
```

With `isProduction` set to `false`, Shippy uses Canada Post's development environment, which needs your development key pair.

## Rates
Canada Post quotes one parcel at a time, so Shippy quotes each package on its own and adds the prices together. A service is only offered when it can carry every package. Package dimensions are sent with the weight, so Canada Post can apply its size limits and volumetric pricing.

When `contractId` is set, rates are your contract prices, which match what your labels are billed at. Without it, rates are your customer number's commercial prices.

## Labels
Each package is created as its own Canada Post shipment, with its own label and tracking number. Labels are created for pickup by Canada Post from the sender's postal code. You can change these with label options.

```php
$labelResponse = $shipment->getLabels($rate, [
    // The group shipments are added to, ready for Transmit Shipments
    'groupId' => 'store-orders',

    // The postal code Canada Post picks shipments up from, which it prices them from
    'requestedShippingPoint' => 'K1A0B1',
]);
```

Shippy doesn't transmit grouped shipments. Canada Post bills shipments that are never transmitted at full rates, so transmit each group with Canada Post's Transmit Shipments service. Alternatively, set `transmitShipment` to transmit each shipment as it's created, instead of adding it to a group. A transmitted shipment is billed straight away and can't be voided.

```php
$labelResponse = $shipment->getLabels($rate, [
    'transmitShipment' => true,
]);
```

Canada Post requires the recipient's phone number on labels to the United States and other countries. If the recipient's address has no phone number, Shippy returns a configuration failure without sending the shipment to Canada Post. Labels within Canada don't need one.

## Label Formats
Canada Post creates labels as PDFs by default. You can request ZPL II output with the carrier-independent label options.

```php
$labelResponse = $shipment->getLabels($rate, [
    'format' => 'zpl',
]);
```

Canada Post supports `PDF` and `ZPL` encodings, with `8.5x11` and `4x6` output formats. ZPL requires the `4x6` output format, which Shippy selects automatically if `outputFormat` is omitted.
