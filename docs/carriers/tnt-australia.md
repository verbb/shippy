# TNT Australia
Shippy provides the following feature support for TNT Australia.

- Rates

## API Credentials
To use TNT Australia, you'll need a TNT Australia business account with access to TNT's Rated Transit Time (RTT) service. TNT doesn't offer self-serve API sign-up, so ask your TNT account manager to activate RTT for your account.

1. Copy the **Account Number** from TNT Australia as the `accountNumber` with the Shippy carrier.
1. Copy the **Username** from TNT Australia as the `username` with the Shippy carrier.
1. Copy the **Password** from TNT Australia as the `password` with the Shippy carrier.

```php
use verbb\shippy\carriers\TNTAustralia;

new TNTAustralia([
    'isProduction' => false,
    'accountNumber' => '•••••••••••••••••••••••••••••••••••',
    'username' => '••••••••••••••••',
    'password' => '••••••••••••••••',
]);
```

## Rates
TNT Australia only quotes shipments within Australia, so rates for other destinations return an error. Rates are quoted for collection on the next working day, and include TNT's estimated delivery date.

## Production Mode
With `isProduction` off, Shippy uses TNT's UAT (test) environment, which returns test prices. TNT may issue separate UAT credentials. Turn `isProduction` on to get your account's real prices.
