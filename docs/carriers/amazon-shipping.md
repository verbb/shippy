# Amazon Shipping
Shippy provides the following feature support for Amazon Shipping.

- Rates
- Tracking
- Labels
- Pickup Points

Amazon Shipping is Amazon's own delivery service, which also ships parcels for businesses that don't sell on Amazon. Shippy connects to it through the Shipping API in Amazon's Selling Partner API, for shippers in the United States, the United Kingdom, France, Italy and Spain.

## API Credentials
Amazon Shipping's API is only open to registered developers, and Amazon checks your identity before it approves you, which takes about five business days.

1. Go to the <a href="https://solutionproviderportal.amazon.com/" target="_blank">Amazon Solution Provider Portal</a> and register as a developer, choosing the **Amazon Logistics** role, and complete the identity verification.
1. Once you're approved, create a private app in the portal. Amazon suggests naming it `AmazonShipping_{YourBusinessName}`.
1. Copy the client identifier from the app's Login with Amazon credentials as the `clientId` with the Shippy carrier.
1. Copy the client secret from the same credentials as the `clientSecret` with the Shippy carrier.
1. Self-authorise the app for your own account in the portal, and copy the refresh token it gives you as the `refreshToken` with the Shippy carrier. The refresh token doesn't expire.
1. Choose your shipping business as the `shippingBusinessId`, as described below.

```php
use verbb\shippy\carriers\AmazonShipping;

new AmazonShipping([
    'isProduction' => false,
    'clientId' => 'amzn1.application-oa2-client.••••••••••••••••',
    'clientSecret' => '••••••••••••••••••••••••••••••••',
    'refreshToken' => 'Atzr|••••••••••••••••••••••••••••••••',
    'shippingBusinessId' => AmazonShipping::BUSINESS_US,
]);
```

Shippy exchanges the refresh token for an access token, which lasts an hour, and reuses it until shortly before it expires.

### Shipping Business
Amazon runs a separate shipping business in each country, and each one has its own services, prices and currency. Set `shippingBusinessId` to the business your account belongs to, which is usually the country you ship from. It also decides which of Amazon's regional servers Shippy connects to, and which Amazon carrier tracking looks up.

| Country | `shippingBusinessId` | Region | Tracking `carrierId` |
| --- | --- | --- | --- |
| United States | `AmazonShipping::BUSINESS_US` (`AmazonShipping_US`) | North America | `AMZN_US` |
| United Kingdom | `AmazonShipping::BUSINESS_UK` (`AmazonShipping_UK`) | Europe | `AMZN_UK` |
| France | `AmazonShipping::BUSINESS_FR` (`AmazonShipping_FR`) | Europe | `AMZN_FR` |
| Italy | `AmazonShipping::BUSINESS_IT` (`AmazonShipping_IT`) | Europe | `AMZN_IT` |
| Spain | `AmazonShipping::BUSINESS_ES` (`AmazonShipping_ES`) | Europe | `AMZN_ES` |

`AmazonShipping::getShippingBusinesses()` returns these as a list of options, such as for a settings field.

### Sandbox
With `isProduction` set to `false`, Shippy uses Amazon's Selling Partner API sandbox for the business's region, with the same credentials. The sandbox doesn't book real shipments, and Amazon notes that its service IDs can differ from the ones your live account offers.

## Rates
Amazon quotes and books one package at a time. For a shipment with several packages, Shippy asks Amazon for rates for each package and returns the services Amazon offers for all of them, priced at the total of each package's charge, with the delivery date of the last package to arrive.

```php
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Shipment;

$shipment = new Shipment([
    'from' => new Address([
        'firstName' => 'Jane',
        'lastName' => 'Smith',
        'street1' => '400 Broad Street',
        'city' => 'Seattle',
        'stateProvince' => 'WA',
        'postalCode' => '98109',
        'countryCode' => 'US',
        'phone' => '2065550100',
    ]),
    'to' => new Address([
        'firstName' => 'Sam',
        'lastName' => 'Jones',
        'street1' => '350 5th Avenue',
        'city' => 'New York',
        'stateProvince' => 'NY',
        'postalCode' => '10118',
        'countryCode' => 'US',
        'email' => 'sam@example.com',
    ]),
    'currency' => 'USD',
]);

$shipment->addPackage(new Package([
    'weight' => 1000,
    'length' => 30,
    'width' => 20,
    'height' => 10,
    'price' => 25,
    'weightUnit' => 'g',
    'dimensionUnit' => 'cm',
    'description' => 'Cotton T-shirts',
]));

$rateResponse = $shipment->getRates();
```

Rates use the service names Amazon returns. Amazon only offers its own services for shippers who don't sell on Amazon, such as `std-us-swa-mfn` (Amazon Shipping Ground) in the US, and `SWA-UK-PREM` (Amazon Shipping One Day) and `SWA-UK-2D` (Amazon Shipping Two Day) in the UK. `AmazonShipping::getServiceCodes()` lists the services for each business.

Each package is sent as a single item, with the package's price as its value and its `description`, or its `content` when it has no description. Amazon needs a value for every item, so give packages a price. Amazon also asks for a state or region on every address. Shippy sends the address's `stateProvince`, which can be empty for countries such as the UK.

Each rate's `getResponse()` holds Amazon's offer for every package, with the `rateId` and the `requestToken` it was made under, and the `carrierId` that tracking uses.

## Tracking
Amazon looks up a tracking number together with the carrier that delivered it. Shippy sends the Amazon carrier for your shipping business, shown in the table above. To track a shipment from another carrier, pass its ID as the `carrierId` option, or set `carrierId` on the carrier to change the default.

```php
$trackingResponse = $carrier->getTrackingStatus(['TBA000000000001'], [
    'carrierId' => 'AMZN_UK',
]);
```

Amazon keeps tracking details for 45 days after a shipment is created. When a parcel can't be delivered and Amazon returns it, the tracking status becomes `return_to_sender` once the return starts, including after the return is delivered to you.

## Labels
Amazon's offers expire ten minutes after it makes them, so Shippy doesn't reuse the rates from checkout. When you create a label, Shippy asks Amazon for fresh rates for each package and buys the service of the rate you pass. The label is charged at Amazon's current price, which can differ from the rate shown at checkout. If Amazon no longer offers the service for a package, such as when the package is too big for it, Shippy returns an error with Amazon's reason and buys nothing more.

```php
$labelResponse = $shipment->getLabels($rate);

foreach ($labelResponse->getLabels() as $label) {
    $trackingNumber = $label->getTrackingNumber();
    $shipmentId = $label->getLabelId();
}
```

Each package is bought as its own Amazon shipment, with its own tracking number, and the label's `getLabelId()` is Amazon's shipment ID. If a later package in the shipment can't be bought, the labels already bought are still returned alongside the error, as Amazon has charged for them. Shippy doesn't cancel shipments, so cancel any you don't need in your Amazon Shipping account.

Amazon offers extra services for some rates, such as signature confirmation, and lists them in each package's offer as `availableValueAddedServiceGroups`. Request them with the `requestedValueAddedServices` label option. Some services also need more details before Amazon will buy them, shown by `requiresAdditionalInputs` on the offer. Pass those with the `additionalInputs` option.

```php
$labelResponse = $shipment->getLabels($rate, [
    'requestedValueAddedServices' => [
        ['id' => 'CUST_SIG_VERIFICATION'],
    ],
]);
```

## Label Formats
Amazon creates 4 × 6 inch labels as PDF, PNG or ZPL. Shippy creates PDF labels by default, or the first format Amazon offers for the service when it doesn't offer PDF. You can request another format, and a resolution in dots per inch, with the carrier-independent label options.

```php
$labelResponse = $shipment->getLabels($rate, [
    'format' => 'zpl',
    'resolution' => 203,
]);
```

The format must be one Amazon offers for the service, or Shippy returns an error before buying anything. Amazon recommends ZPL, which it returns faster, if you print on a thermal printer. A resolution Amazon doesn't offer is replaced with the first one it does. Any document Amazon marks as required for the service, such as a customs form, is requested with the label. To set Amazon's document request yourself, pass it as the `requestedDocumentSpecification` option, which takes precedence over the format options.

## Pickup Points
Amazon can deliver to Amazon Hub Counters, which are shops where the customer collects their parcel, in the UK, Italy and Spain. Look up the counters near the customer's postcode, sorted with Amazon's recommendation first.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'postalCode' => 'WC2N 5DN',
    'countryCode' => 'GB',
]), [
    'limit' => 10,
]);
```

Each point has its distance in metres from the postcode, and its opening hours. Pass the customer's chosen counter as the `pickupPoint` option when you create the label, and Amazon delivers the shipment there. Amazon needs the customer's email address in the shipment's `to` address for counter delivery, so it can tell them when the parcel is ready to collect.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => $pickupPoint,
]);
```

Shippy looks up counters only, as they're the points Amazon delivers to. The `accessPointTypes` option looks up Amazon's other access point types, such as `CORE_LOCKER`, for display.
