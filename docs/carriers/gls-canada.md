# GLS Canada
Shippy provides the following feature support for GLS Canada.

- Rates
- Tracking
- Labels

GLS Canada is a separate company from GLS in Europe, with its own API. Shippy connects to GLS Canada's Smart4Integration API for its parcel service.

## API Credentials
To use GLS Canada, you'll need a GLS Canada shipping login. GLS Canada's API uses the same username and password as your login.

1. Create or sign in to your login at <a href="https://ship.gls-canada.com/" target="_blank">GLS Canada</a>.
1. Copy your **username** as the `username` with the Shippy carrier.
1. Copy your **password** as the `password` with the Shippy carrier.
1. For labels, link your GLS Canada parcel billing account to your login, and copy its six-digit number as the `billingAccount` with the Shippy carrier. GLS Canada asks for proof that you hold the account, or are authorised to use it, before linking it.

```php
use verbb\shippy\carriers\GLSCanada;

new GLSCanada([
    'isProduction' => false,
    'username' => '••••••••••••••••',
    'password' => '••••••••••••••••',
    'billingAccount' => '••••••',
]);
```

## Rates
GLS Canada quotes its two parcel delivery types, `GRD` (Ground) and `AIR` (Air). Shippy sends one rate request for each, or only for the services in `allowedServiceCodes` when you've set them.

Rates don't need a billing account. With one, GLS Canada quotes your account's negotiated prices, as long as your login has permission to view that account's rates. Each rate is GLS Canada's total in Canadian dollars, including the fuel surcharge and sales taxes.

GLS Canada treats every address as a business unless it's told otherwise, so Shippy adds the residential delivery surcharge (`PHD`) when the destination address is residential.

```php
use verbb\shippy\models\Address;

$to = new Address([
    'street1' => '453 West 12th Avenue',
    'city' => 'Vancouver',
    'stateProvince' => 'BC',
    'postalCode' => 'V5Y 1V4',
    'countryCode' => 'CA',
    'isResidential' => true,
]);
```

Each package is sent as a box, with its weight in kilograms and its dimensions in centimetres. A shipment can have up to 99 packages. GLS Canada only takes addresses in Canada and the United States, so Shippy returns a configuration failure for other countries without sending a request.

## Labels
Shippy creates one GLS Canada shipment for all the packages, and downloads its label. The PDF has a label for each package, and the shipment's tracking number is the label's `trackingNumber`. The shipment's ID is the label's `labelId`.

Labels are only available for shipments within Canada, because Shippy doesn't send the customs details GLS Canada needs for shipments to the United States. A label for any other shipment returns a configuration failure.

You can choose the label size and rotation with label options. Other options are added to the shipment, such as a note for the driver, references, or extra surcharges from GLS Canada's surcharge list.

```php
$labelResponse = $shipment->getLabels($rate, [
    // FourByFive, FourByFivePeel or EightFiveByEleven
    'labelType' => 'FourByFive',

    // Default, RotateRight, RotateLeft or Rotate180
    'rotation' => 'Default',

    // Signature not required, and a declared value of $150
    'surcharges' => [
        'SNR',
        ['type' => 'DCV', 'value' => 150],
    ],

    'note' => 'Leave at reception',
    'references' => [
        ['type' => 'INV', 'code' => '1001', 'showOnLabel' => true],
    ],
]);
```

Creating a shipment doesn't ask GLS Canada to collect it. Book a pickup through your GLS Canada account, or arrange regular pickups with GLS Canada.

## Label Formats
GLS Canada labels are PDFs, which is the only format Shippy supports for GLS Canada.

## Tracking
Tracking looks up each number with its own request. When you set a `billingAccount`, Shippy sends it with each request, so GLS Canada returns every detail of shipments on that account. To track a shipment from another account, pass its billing account, or its pickup or delivery postal code, as the `property` option.

```php
$trackingResponse = $carrier->getTrackingStatus(['W1234567'], [
    'property' => 'V5Y1V4',
]);
```

Tracking details are listed newest first, with GLS Canada's terminal code as the location. A number GLS Canada has no activity for is returned with the `not_found` status, and a shipment that's been created but not yet scanned has the `pre_transit` status. When a delivery has a proof of delivery, the name on it is the tracking's `signedBy` value.

## Production Mode
With `isProduction` off, Shippy uses GLS Canada's sandbox, which GLS Canada asks you to use for all development and testing. Turn `isProduction` on to create real shipments, which GLS Canada bills to your billing account.
