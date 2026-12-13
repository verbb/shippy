# USPS
Shippy provides the following feature support for USPS.

- Rates
- Tracking
- Labels

## API Credentials
To use USPS, you'll need to connect to their API. 

1. Go to the <a href="https://developers.usps.com/getting-started" target="_blank">USPS Developer Portal</a> and log in with your USPS Business Account.
1. From the **Apps** section, follow the prompts to create a new app.
1. Copy the **Consumer Key** from USPS as the `clientId` with the Shippy carrier.
1. Copy the **Consumer Secret** from USPS as the `clientSecret` with the Shippy carrier.

To create labels, your USPS account must also be enrolled in USPS Ship with an Enterprise Payment Account, and approved for the Labels API. You'll be required to supply a few more details.

```php
use verbb\shippy\carriers\USPS;

new USPS([
    'isProduction' => true,
    'clientId' => '••••••••••••••••',
    'clientSecret' => '••••••••••••••••',
    'accountNumber' => '••••••••••••••••',

    // Required for labels
    'customerRegistrationId' => '••••••••••••••••',
    'mailerId' => '••••••••••••••••',
]);
```

## Rates
USPS rates are the total USPS charges for a package, including fees such as the nonstandard length and volume fees, and pound postage for services priced by weight, such as Heavy Printed Matter.

For a shipment with several packages, Shippy quotes each one and adds the prices together. Packages with the same size and weight share a request. A service is only returned when USPS offers it for every package.

USPS returns several options for some services, such as machinable and nonstandard, or dropped off at a destination facility. Shippy returns one rate for each service code: the cheapest option that doesn't need a drop-off at a destination facility, or the cheapest drop-off option for a service that's only offered that way.

## Sandbox and Production
USPS doesn't issue separate sandbox credentials. Its Testing Environment for Mailers (TEM) takes the same Consumer Key and Consumer Secret as production.

When `isProduction` is `false`, Shippy sends rate, payment authorisation and label requests to TEM at `apis-tem.usps.com`, so you can test labels without creating real ones. Rates from TEM are for testing, so set `isProduction` to `true` on a live store. With `isProduction` set to `true`, Shippy uses USPS's production API, and labels you create are real and charged to your account.

USPS has no test environment for tracking, so tracking always uses the production API, whatever `isProduction` is set to.

## International Labels
USPS needs a customs form for every international label, and Shippy doesn't build one yet. Without one, `getLabels()` returns a configuration failure for international shipments and doesn't send the label request.

To create international labels now, add the customs form to the label request in the `beforeFetchLabels` event. Shippy checks for it after the event runs. The form's fields are described in USPS's International Labels API.

```php
use verbb\shippy\carriers\USPS;
use verbb\shippy\events\LabelEvent;

$carrier->on(USPS::EVENT_BEFORE_FETCH_LABELS, function(LabelEvent $event) {
    $request = $event->getRequest();

    // Only international label requests need a customs form
    if (!str_starts_with($request->getEndpoint(), 'international-labels/')) {
        return;
    }

    $payload = $request->getPayload();
    $payload['json']['customsForm'] = [
        'customsContentType' => 'MERCHANDISE',
        'AESITN' => 'NO EEI 30.37(a)',
        'contents' => [
            [
                'itemDescription' => 'Cotton T-shirt',
                'itemQuantity' => 1,
                'itemTotalValue' => 25,
                'itemTotalWeight' => 0.5,
                'countryofOrigin' => 'US',
            ],
        ],
    ];

    $request->setPayload($payload);
});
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
