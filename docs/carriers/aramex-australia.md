# Aramex Australia
Shippy provides the following feature support for Aramex Australia.

- Rates
- Tracking
- Labels

Aramex Australia uses the aramexConnect API. For Aramex outside Australia and New Zealand, use [Aramex](aramex.md).

## API Credentials
To use Aramex Australia, you'll need an aramexConnect account.

1. Log in to <a href="https://www.aramexconnect.com.au/" target="_blank">aramexConnect</a> and go to **Admin** → **API**.
1. Copy the **Client ID** as the `clientId` with the Shippy carrier.
1. Copy the **Secret** as the `clientSecret` with the Shippy carrier.

```php
use verbb\shippy\carriers\AramexAustralia;

new AramexAustralia([
    'clientId' => '••••••••••••••••',
    'clientSecret' => '••••••••••••••••',
]);
```

## Rates
aramexConnect returns one quote for the whole consignment, as a single rate with the service code `Postage`. Errors such as an unknown suburb are returned with aramexConnect's error code, and any suburbs it suggests.

## Labels
Creating a label creates and pays for a consignment, then downloads its labels as a PDF. The receiver's email is sent when the address has one.
