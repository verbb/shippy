# CouriersPlease
Shippy provides the following feature support for CouriersPlease.

- Rates

## API Credentials
To use CouriersPlease, you'll need a CouriersPlease account with API access. Contact CouriersPlease API support to request access to the API Developer Portal.

1. Copy your CouriersPlease **Account Number** as the `accountNumber` with the Shippy carrier.
1. Copy the **Sandbox** or **Production** token from the API Developer Portal as the `apiKey` with the Shippy carrier.

```php
use verbb\shippy\carriers\CouriersPlease;

new CouriersPlease([
    'isProduction' => false,
    'accountNumber' => '••••••',
    'apiKey' => '••••••••••••••••',
]);
```

## Rates
CouriersPlease quotes domestic shipments within Australia, and returns a rate for each rate card on your account. The rate is CouriersPlease's freight and fuel charges, plus 10% GST.

Each package is sent with its weight in kilograms to two decimal places, and its dimensions in whole centimetres, rounded up.

## Production Mode
With `isProduction` off, Shippy uses CouriersPlease's sandbox, which needs your sandbox token. Turn `isProduction` on and use your production token for your account's real rates.
