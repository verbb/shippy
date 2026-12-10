# Aramex
Shippy provides the following feature support for Aramex.

- Rates
- Tracking

This is Aramex's global Shipping Services API. For aramexConnect in Australia and New Zealand, use [Aramex Australia](aramex-australia.md) or [Aramex New Zealand](aramex-new-zealand.md).

## API Credentials
To use Aramex, you'll need an Aramex account with API access. Ask your Aramex account manager for your API credentials.

1. Copy the **Username** and **Password** as the `username` and `password` with the Shippy carrier.
1. Copy the API **Version** as the `version` with the Shippy carrier.
1. Copy the **Account Number**, **Account PIN**, **Account Entity** and **Account Country Code** as the `accountNumber`, `accountPin`, `accountEntity` and `accountCountryCode` with the Shippy carrier.
1. If Aramex gave you a **Source** number, copy it as the `source` with the Shippy carrier. Leave it blank otherwise.

```php
use verbb\shippy\carriers\Aramex;

new Aramex([
    'isProduction' => true,
    'username' => '••••••••••••••••',
    'password' => '••••••••••••••••',
    'version' => 'v1.0',
    'accountNumber' => '••••••••',
    'accountPin' => '••••••',
    'accountEntity' => '•••',
    'accountCountryCode' => '••',
]);
```

## Rates
Aramex quotes one product at a time, and returns it as a single rate whose service code is the product type. By default every shipment is quoted as the express product `PPX` (Priority Parcel Express). Set `productType` to quote another express product.

Domestic shipments, where the origin and destination are in the same country, use the express product too unless you set `domesticProductType`. With it set, domestic shipments are quoted as that domestic (`DOM`) product. Ask Aramex which domestic products your account can use.

```php
new Aramex([
    // ...
    'productType' => 'PPX',
    'domesticProductType' => '•••',
]);
```

## Tracking
Several numbers are tracked in one request. A number Aramex doesn't recognise is returned with the `not_found` status.
