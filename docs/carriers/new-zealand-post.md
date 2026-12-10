# New Zealand Post
Shippy provides the following feature support for New Zealand Post.

- Rates
- Tracking
- Labels

## API Credentials
To use New Zealand Post, you'll need to connect to their API. 

1. Go to <a href="https://www.nzpost.co.nz/" target="_blank">New Zealand Post</a> and login to your account. Complete the <a href="https://www.nzpost.co.nz/user/developer-centre/register/commercial/shipping" target="_blank">commercial access form</a>.
1. Request API access for an <a href="https://www.nzpost.co.nz/business/developer-centre" target="_blank">application</a>.
1. Once access have been granted, click “add a new application”.
1. Include OAuth 2.0 grant type "Client Credentials Grant".
1. Navigate to <a href="https://anypoint.mulesoft.com/exchange/portals/nz-post-group/applications/
" target="_blank">your application</a>.
1. Copy the **Client ID** from New Zealand Post as the `clientId` with the Shippy carrier.
1. Copy the **Client Secret** from New Zealand Post as the `clientSecret` with the Shippy carrier.
1. Copy your New Zealand Post **Account Number** as the `accountNumber` with the Shippy carrier. Rates and labels need it.
1. For labels, copy your sender **Site Code** as the `siteCode` with the Shippy carrier. It's the site New Zealand Post picks your parcels up from, set up by your account manager. Labels need it, and return a configuration error without it.

New Zealand Post’s test environment (UAT) needs its own access, which you can request from [api@nzpost.co.nz](mailto:api@nzpost.co.nz) with your application’s name. Set `isProduction` to `true` to use the production API, once New Zealand Post has approved your go-live.

```php
use verbb\shippy\carriers\NewZealandPost;

new NewZealandPost([
    'isProduction' => false,
    'clientId' => '••••••••••••••••',
    'clientSecret' => '•••••••••••••••••••••••••••••••••••',
    'accountNumber' => '••••••••••••••••',

    // Required for labels
    'siteCode' => '••••••••••••••••',
]);
```

## Rates
Rates are your account’s prices, including GST, in New Zealand dollars. Each package is quoted on its own and the prices are added together, and a service is only offered when it can carry every package. Domestic rates include any add-on New Zealand Post says is mandatory, such as rural delivery.

International rates are quoted for each package’s price as its value, or $100 when it doesn’t have one.

## Tracking
Each tracking number’s status comes from its latest event. Tracking numbers New Zealand Post can’t find return the `not_found` status, alongside New Zealand Post’s error.

## Labels
Labels are created as a CourierPost consignment for domestic shipments, and as ParcelPost for international ones. New Zealand Post creates the label files after accepting the request, so Shippy checks the consignment once a second, for up to 30 seconds, before downloading them. Each package gets a label with its own tracking number. For PDF labels, every label holds the consignment’s PDF, which has a page for each package.

If New Zealand Post can’t create a label, or takes longer than 30 seconds, the label response has its errors, and the response data keeps the consignment ID and tracking numbers.

Labels for Pace and Fliway services aren’t supported, as Pace needs a job number from a pickup booking.

## Label Formats
New Zealand Post creates labels as PDFs by default. You can request PNG output with the carrier-independent label options.

```php
$labelResponse = $shipment->getLabels($rate, [
    'format' => 'png',
]);
```

New Zealand Post supports `PDF` and `PNG` formats.
