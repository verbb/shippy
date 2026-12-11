# Royal Mail
Shippy provides the following feature support for Royal Mail.

- Rates
- Tracking
- Labels (via [Click & Drop](https://www.royalmail.com/business/shipping/click-and-drop))

Royal Mail do not offer live rates via their API. Prices are calculated from built-in Royal Mail and Parcelforce Worldwide price tables. UK prices and Parcelforce's online prices are from 5 October 2026, and Royal Mail's international prices and Parcelforce's Post Office prices are from 7 April 2026.

## Prices
Set `ratesType` to `online` (the default) for Royal Mail's online prices, or `postOffice` for the prices at a Post Office counter.

If you have your own prices from Royal Mail, set a [price table](docs:get-started/price-tables) with the service codes below, and Shippy quotes from it in place of the built-in prices, whichever `ratesType` is set.

Jersey, Guernsey and the Isle of Man get Royal Mail's UK services at UK prices, because Royal Mail doesn't include them in any of its international zones. Parcelforce prices them in their own zone, so they're quoted Parcelforce's services for that zone. Goods sent to the Channel Islands still need a customs declaration.

## API Credentials
To use Royal Mail tracking, you'll need to connect to their developer API.

1. Go to <a href="https://developer.royalmail.net/api" target="_blank">Royal Mail</a> and login to your account.
1. From the **My Apps** section, follow the prompts to create a new app.
1. Copy the **API Key** from Royal Mail as the `clientId` with the Shippy carrier.
1. Copy the **API Secret** from Royal Mail as the `clientSecret` with the Shippy carrier.

```php
use verbb\shippy\carriers\RoyalMail;

new RoyalMail([
    'isProduction' => false,
    'clientId' => '••••••••••••••••',
    'clientSecret' => '••••••••••••••••',
]);
```

Royal Mail's own error description, such as an unrecognised tracking number, is included in the tracking response's errors.

## Click & Drop Labels
To create shipping labels via Click & Drop, set `useClickAndDropLabels` to `true` and provide your Click & Drop API key.

1. Log in to <a href="https://business.parcel.royalmail.com/" target="_blank">Royal Mail Click & Drop</a>.
1. Generate an API key from your Click & Drop account settings.
1. Pass it as `clickAndDropApiKey`. Shippy sends it with the `Bearer` prefix Click & Drop expects, so you can enter the key with or without it.

```php
use verbb\shippy\carriers\RoyalMail;

new RoyalMail([
    'isProduction' => true,
    'clientId' => '••••••••••••••••',
    'clientSecret' => '••••••••••••••••',
    'useClickAndDropLabels' => true,
    'clickAndDropApiKey' => '••••••••••••••••',

    // Your Click & Drop service codes, keyed by Shippy service code
    'clickAndDropServiceCodes' => [
        'tracked-24' => 'TPN24',
        'tracked-48' => 'TPN48',
    ],

    // Whether Click & Drop also creates a returns label. It's on by default.
    'includeReturnsLabel' => false,
]);
```

Click & Drop only returns labels to Online Business Account (OBA) customers. Other accounts create the order without a label, which Shippy reports as an error.

### Services
Click & Drop's service codes depend on your account and contract, so Shippy doesn't choose one for you. Map each Shippy service code you create labels for to your account's Click & Drop code with `clickAndDropServiceCodes`. Your account's codes are listed in Click & Drop, and by its API's `GET /services` endpoint. A service you haven't mapped is sent without a service code, and Click & Drop then can't create a label unless your account has a default.

### Shipping Accounts
A Click & Drop account can hold more than one shipping account, such as a Royal Mail account and a Parcelforce Worldwide account. Click & Drop then needs every order to name the shipping account it's booked on. Set `clickAndDropShippingAccountName` to your main account's name, and `parcelforceShippingAccountName` to your Parcelforce account's name, exactly as Click & Drop lists them. Your account names are listed by the Click & Drop API's `GET /carriers` endpoint.

```php
use verbb\shippy\carriers\RoyalMail;

new RoyalMail([
    'useClickAndDropLabels' => true,
    'clickAndDropApiKey' => '••••••••••••••••',
    'clickAndDropShippingAccountName' => 'Main Shipping Account',
    'parcelforceShippingAccountName' => 'My Parcelforce Account',
]);
```

Parcelforce services are booked on the Parcelforce account, and every other service on the main account. When `parcelforceShippingAccountName` isn't set, Parcelforce services use the main account too. Neither is set by default, and orders are then sent without a shipping account, which is all an account with a single shipping account needs.

### Package Formats
Each package is booked in the Royal Mail format its size and weight fit, using Royal Mail's limits.

| Format | Largest size | Heaviest |
| --- | --- | --- |
| `letter` | 240 x 165 x 5 mm | 100 g |
| `largeLetter` | 353 x 250 x 25 mm | 750 g |
| `smallParcel` | 450 x 350 x 160 mm | 2 kg |
| `mediumParcel` | 610 x 460 x 460 mm | 20 kg |
| `parcel` | Anything bigger | |

Small and medium parcels are UK formats, so parcels sent abroad are booked as `parcel`, as is everything sent with Parcelforce. To choose a package's format yourself, set its `packageType` to one of Click & Drop's formats, such as `largeLetter`.

### Label Options
Label options are added to the Click & Drop order, and replace any of the order's own values. You can use them for any of Click & Drop's order fields, such as an order reference, a service with its enhancements, or billing details.

```php
$labelResponse = $shipment->getLabels($rate, [
    'orderReference' => 'ORDER-1001',
    'postageDetails' => [
        'serviceCode' => 'TPS24',
        'receiveEmailNotification' => true,
    ],
    'label' => [
        'includeReturnsLabel' => false,
    ],
]);
```

Shippy doesn't send billing details, because Click & Drop only needs them for address book recipients. Pass `billing` as a label option if your account needs it.

### Parcelforce
Parcelforce Worldwide services, such as `parcelforce-express-24` and `parcelforce-globalpriority`, are booked through Click & Drop like Royal Mail's own. `RoyalMail::getParcelforceServiceCodes()` lists them. Parcelforce services on a Royal Mail Online Business Account are added to Click & Drop for you. If your account also has a separate Parcelforce shipping account, set `parcelforceShippingAccountName` as described in [Shipping Accounts](#shipping-accounts).

Map each Parcelforce service to your account's Click & Drop code with `clickAndDropServiceCodes`, as for Royal Mail services. Parcelforce codes differ between account types, so check the codes your account lists rather than copying them from elsewhere. For example, Click & Drop lists Parcelforce Express 24 as `PFE24` for Online Postage accounts, while Online Business Accounts have their own codes.

```php
use verbb\shippy\carriers\RoyalMail;

new RoyalMail([
    'useClickAndDropLabels' => true,
    'clickAndDropApiKey' => '••••••••••••••••',
    'clickAndDropServiceCodes' => [
        'tracked-24' => 'TPN24',
        'parcelforce-express-24' => 'PFE24',
    ],
]);
```

Parcelforce rates include extra cover for each package worth more than the £150 Parcelforce includes, when `checkCompensation` is on. Labels don't book that cover for you. Some accounts list extra cover, Saturday delivery and age checks as separate Parcelforce services, so map the service you want, or pass Click & Drop's `postageDetails` fields as label options.

```php
$labelResponse = $shipment->getLabels($rate, [
    'postageDetails' => [
        'sendNotificationsTo' => 'recipient',
        'receiveEmailNotification' => true,
        'receiveSmsNotification' => true,
        'requestSignatureUponDelivery' => true,
    ],
]);
```

Parcelforce uses the recipient's phone number and email for delivery notifications, so include them in the shipment's `to` address. Every package in a Parcelforce shipment gets its own tracking number, which you can read from the label response as described below. Parcelforce items are tracked on the <a href="https://www.parcelforce.com/track-trace" target="_blank">Parcelforce website</a>. Shippy's tracking uses Royal Mail's Tracking API, which may not return Parcelforce items.

Parcelforce labels are built and tested against Click & Drop's published API specification, and haven't been tested with a live Parcelforce account yet.

### Multiple Packages
Click & Drop creates one label file for the whole order, so a shipment with several packages returns one label. Its tracking number is the order's, and every package's tracking number is in the label response's `trackingNumbers`.

```php
foreach ($labelResponse->getLabels() as $label) {
    $trackingNumbers = $label->getResponse()['trackingNumbers'];
}
```
