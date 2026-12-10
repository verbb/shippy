# Interparcel
Shippy provides the following feature support for Interparcel.

- Rates
- Tracking

## API Credentials
To use Interparcel, you'll need to connect to their API. 

1. Go to <a href="https://au.interparcel.com/business/shipping-tools" target="_blank">Interparcel</a> and request Developer API access.
1. Once approved, you'll receive an email from the Interparcel support team.
1. Copy the **API Key** from Interparcel as the `apiKey` with the Shippy carrier.
1. If your API key is limited to certain IP addresses, add your server's IP address to it in your Interparcel account. Requests from any other address fail with an “IP address is not authorised” error.

```php
use verbb\shippy\carriers\Interparcel;

new Interparcel([
    'apiKey' => '•••••••••••••••••••••••••••••••••••',
]);
```

Interparcel has no test environment, so `isProduction` has no effect. Quotes and tracking are free and don't create shipments.

## Rates
Interparcel quotes every courier service it offers between the two addresses. Each rate's service code is Interparcel's service code, such as `CPRO` for Couriers Please Road. Interparcel lists them in its <a href="https://au.interparcel.com/docs/appendix/service-codes" target="_blank">service codes</a>.

Package dimensions are sent in whole centimetres, rounded up.

You can limit the services Interparcel returns by courier, service level and pickup type. Each setting is optional, and leaving it empty returns every option.

```php
new Interparcel([
    'apiKey' => '•••••••••••••••••••••••••••••••••••',

    // Courier names, as listed in Interparcel's couriers appendix
    'carriers' => ['Couriers Please', 'Startrack'],

    // standard, express, timed, sameday or pallet
    'serviceLevels' => ['standard', 'express'],

    // collection or dropoff
    'pickupTypes' => ['collection'],
]);
```

A value of `*` in any of these settings also returns every option.

## Tracking
Tracking uses the 12-digit Interparcel tracking number. An unknown or invalid number is returned with the `not_found` status and Interparcel's message.
