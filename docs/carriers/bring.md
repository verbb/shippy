# Bring
Shippy provides the following feature support for Bring.

- Rates
- Tracking
- Labels

## API Credentials
To use Bring, you'll need to connect to their API with a Mybring user.

1. Go to <a href="https://www.mybring.com/" target="_blank">Mybring</a> and log in to your account.
1. Visit **My profile** and then **API** to generate an API key.
1. Use your Mybring login email as the `username` with the Shippy carrier.
1. Copy the **API Key** from Mybring as the `apiKey` with the Shippy carrier.
1. Set `clientUrl` to your site's URL. Bring asks every request to identify where its APIs are used.

To create labels, you'll also need your Bring customer number.

```php
use verbb\shippy\carriers\Bring;

new Bring([
    'isProduction' => false,
    'username' => 'you@example.com',
    'apiKey' => '•••••••••••••••••••••••••••••••••••',
    'clientUrl' => 'https://verbb.io',

    // Required for labels
    'customerNumber' => '••••••••••',
]);
```

When `isProduction` is off, labels are booked with Bring's test indicator, so Bring treats them as test bookings. Bring also provides test customer numbers for trying the Booking API, which you can request from Bring.

## Rates
Rates are Bring's list prices including VAT, in the currency Bring returns for the route, such as NOK, SEK or DKK. Each rate has its currency set, so convert it if your store uses another currency. When you've restricted the allowed service codes, only those services are quoted.

Set `includeVat` to `false` to quote prices without VAT.

```php
new Bring([
    // ...
    'includeVat' => false,
]);
```

### Agreement Prices
Set `useNetPrices` to `true` to quote the net prices of your Bring customer agreement instead of list prices. Rates are requested with your `customerNumber`, which `useNetPrices` requires, and your Mybring user needs access to prices for that customer number. Services Bring can't calculate a net price for use the list price.

```php
new Bring([
    // ...
    'customerNumber' => '••••••••••',
    'useNetPrices' => true,
]);
```

## Label Formats
Bring normally creates PDF labels and does not provide a general format selector. Tracked Mailbox Parcel (`3570`) shipments use ZPL automatically because the printer commands also program the RFID label. Shippy reports the format returned by Bring for either case.
