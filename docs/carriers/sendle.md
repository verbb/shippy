# Sendle

:::danger
Sendle closed its API in January 2026. The Sendle carrier is deprecated and will be removed in Shippy 2. Rates, tracking and labels now return a configuration failure without contacting Sendle.
:::

Shippy provides the following feature support for Sendle.

- Rates
- Tracking
- Labels

## API Credentials
To use Sendle, you'll need to connect to their API. 

1. Go to <a href="https://www.sendle.com/#signup-form" target="_blank">Sendle</a> and login to your account.
1. You might prefer to create a <a href="https://sandbox.sendle.com/#signup-form" target="_blank">Sandbox Sendle account</a> for testing.
1. From the **Dashboard** visit the **Settings** tab from the sidebar. Click on the **Integrations** tab.
1. Copy the **Sendle ID** from Sendle as the `sendleId` with the Shippy carrier.
1. Copy the **API Key** from Sendle as the `apiKey` with the Shippy carrier.

```php
use verbb\shippy\carriers\Sendle;

new Sendle([
    'isProduction' => false,
    'sendleId' => '••••••••••••••••',
    'apiKey' => '•••••••••••••••••••••••••••••••••••',
]);
```

## Label Formats
Sendle provides PDF labels in cropped and full-page sizes. You can select a label from the order response with the carrier-independent label options.

```php
$labelResponse = $shipment->getLabels($rate, [
    'format' => 'pdf',
    'size' => 'cropped',
]);
```

The full-page size is `a4` for Australian orders and `letter` for Canadian and United States orders.
