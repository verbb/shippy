# Purolator
Shippy provides the following feature support for Purolator.

- Rates
- Tracking
- Labels

Shippy connects to Purolator's REST shipping API for its courier services. It's for businesses with a Purolator account sending from Canada.

Purolator support is at Spec level. Shippy's requests are checked against the OpenAPI documents in Purolator's API portal and the shapes Purolator's sandbox is known to return, but they haven't yet been checked against a Purolator account. Purolator has a separate sandbox, so it'll move up a level once it has been run there.

## API Credentials
Purolator's API needs a Purolator account. To get credentials:

1. Sign in to the <a href="https://ship.purolator.com/developer" target="_blank">Purolator API portal</a> with your Purolator login.
1. Create an application. Purolator gives you sandbox credentials first, and production credentials once your application is approved.
1. Copy the application's **client ID** as the `clientId` with the Shippy carrier.
1. Copy the application's **client secret** as the `clientSecret` with the Shippy carrier.
1. Copy the application's **API key** as the `apiKey` with the Shippy carrier.
1. Copy your Purolator **account number** as the `accountNumber` with the Shippy carrier. In the sandbox, use the test account Purolator gives you, as the sandbox doesn't know real account numbers.

```php
use verbb\shippy\carriers\Purolator;

new Purolator([
    'isProduction' => false,
    'clientId' => '••••••••••••••••',
    'clientSecret' => '••••••••••••••••',
    'apiKey' => '••••••••••••••••',
    'accountNumber' => '••••••••••',
]);
```

Shippy fetches an access token with your client ID and secret before its first request, and reuses it until shortly before it expires.

## Rates
Shippy sends one estimate request for each shipment, and Purolator returns every service it offers between the two addresses at your account's prices. Set `allowedServiceCodes` to return only some of them.

Each rate is Purolator's total in Canadian dollars, including the fuel surcharge, any option prices and Canadian sales taxes. A rate's `deliveryDays` and `deliveryDate` are Purolator's estimated transit days and expected delivery date.

Shipments must leave from Canada. They can go to Canada, the United States or Purolator's international destinations, and Shippy returns a configuration failure for an origin outside Canada without sending a request.

Packages are sent in pounds and inches. Purolator bills decimal weights and dimensions rounded up to the next whole unit, so Shippy rounds them up before sending, and every package weighs at least a pound.

## Labels
Shippy creates one Purolator shipment for all the packages, and fetches its label. The PDF has a label for each package, and the shipment's tracking number is the label's `trackingNumber` and `labelId`.

Labels are only available for shipments within Canada, because Shippy doesn't send the customs details Purolator needs for shipments that leave Canada. A label for any other shipment returns a configuration failure. Shipments are billed to your account number and dropped off at Purolator.

Labels are letter-size by default. Set the `size` option to `4x6`, or `printerFormat` to `Thermal`, for 4x6 labels. Purolator options go in `shipmentOptions`, by their Purolator option ID. Any other option is added to Purolator's shipment request, such as a shipment date or your references.

```php
$labelResponse = $shipment->getLabels($rate, [
    'size' => '4x6',

    // Purolator option IDs and their values
    'shipmentOptions' => [
        'SaturdayDelivery' => true,
        'ResidentialSignatureDomestic' => true,
    ],

    'shipmentDate' => '2026-12-14',
    'outboundShipment' => [
        'pickupType' => 'PRESCHEDULED',
        'customerReferenceInformation' => [
            'shipmentReference1' => 'ORDER-1001',
        ],
    ],
]);
```

Each package's `reference` is printed on its label. Purolator doesn't accept a slash in references, so Shippy replaces one with a hyphen. A package `description` is sent as the description of goods.

Creating a shipment doesn't ask Purolator to collect it. Drop it off at a Purolator location, or book a pickup with Purolator.

## Label Formats
Purolator labels are PDFs, which is the only format Shippy supports for Purolator.

## Tracking
Tracking looks up to 25 numbers in each request. Purolator tracks both a shipment's tracking number and each of its package numbers. A shipment's number lists the events of all its packages, and it's delivered once every package has been.

Tracking details are listed newest first, with the city and province as the location. A number Purolator doesn't know is returned with the `not_found` status, and the name on the proof of delivery is the tracking's `signedBy` value.

Purolator's sandbox returns the same sample shipment for every tracking number, so test tracking with real numbers in production.

## Pickup Points
Purolator customers can collect parcels from Purolator locations with its Hold for Pickup option, but Shippy doesn't look up Purolator locations yet. Purolator's location search isn't fully documented, and its shipping API doesn't document how to send a parcel to a chosen location.

## Production Mode
With `isProduction` off, Shippy uses Purolator's sandbox at `shipapi-sandbox.purolator.com`, with your sandbox credentials. Turn `isProduction` on to create real shipments, which Purolator bills to your account.
