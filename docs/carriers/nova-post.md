# Nova Post
Shippy provides the following feature support for Nova Post.

- Rates
- Tracking
- Labels
- Pickup points

Shippy connects to Nova Post's European API, for sending from Poland and Nova Post's other European countries to its branches, parcel lockers, partner points and addresses across Europe and to Ukraine. It doesn't connect to Nova Poshta's separate API for shipments within Ukraine.

Nova Post support is at Spec level. Shippy's requests are checked against the OpenAPI document for Nova Post's European API, and its handling of responses follows that document's examples, but they haven't yet been checked against a Nova Post account. Nova Post has a separate test environment, so it'll move up a level once it has been run there.

## API Credentials
Nova Post's API uses an API key, which Shippy exchanges for a token that lasts an hour.

1. Register in Nova Post's <a href="https://my.novapost.com/" target="_blank">client portal</a> with your phone number.
1. For the test environment, request a test API key for that phone number, as Nova Post's <a href="https://api-portal.novapost.com/en/api-nova-post/start/api-keys" target="_blank">API key guide</a> describes. Test keys are for the test environment only.
1. For production, ask your Nova Post manager for your API key, or email Nova Post's service desk to register for the API.
1. Pass the key as `apiKey`.

```php
use verbb\shippy\carriers\NovaPost;

new NovaPost([
    'isProduction' => false,
    'apiKey' => '••••••••••••••••••••••••••••••••',
]);
```

With `isProduction` set to `false`, Shippy connects to Nova Post's test environment. Shippy fetches a token before its first request and reuses it until a minute before it expires. If Nova Post refuses the key, the request returns a failure, which is an `authentication` failure when Nova Post answers 401 or 403, and Shippy doesn't send the key again for the rest of the request. If Nova Post stops accepting a token Shippy has kept, Shippy fetches a new one and sends the request again once. A token Nova Post refuses as soon as it's issued isn't replaced for every later request.

### Payment
These settings decide who pays for delivery and how parcels reach Nova Post.

| Setting | Description |
| --- | --- |
| `payerType` | Who pays for delivery: `Sender` (the default), `Recipient` or `ThirdPerson`. The `NovaPost::PAYER_*` constants hold the same values. |
| `payerContractNumber` | The contract number delivery is billed to, such as `CNPP-00001797`. It's required when `payerType` is `ThirdPerson`, and isn't sent when the recipient pays. |
| `senderDivision` | The branch or locker you hand parcels in at, as Nova Post's ID for it or its number, such as `32521/1`. Without it, parcels are sent from the shipment's `from` address. |
| `companyTin` | Your company's tax number, such as its NIP in Poland. Shippy sends it with the `from` address's company name for rates and labels, so Nova Post bills shipments to your company and applies your company's discount to rates. |

## Services
Nova Post has no service codes of its own. It prices a parcel by where it's delivered, so Shippy's services are the two places it can deliver.

| Service code | What it books |
| --- | --- |
| `division` | Delivery to a Nova Post branch, parcel locker or partner point the customer chooses. |
| `address` | Courier delivery to the customer's address. |

`division` delivers only to a pickup point, so `isPickupPointService('division')` returns `true`, and a label for it needs the point the customer chose.

## Rates
Shippy asks Nova Post to calculate the delivery cost of each service. For `division`, it looks up the divisions near the customer's address and prices the first one that takes the parcels, by weight and by size. The point the customer chooses later may cost a little more or less. If no division near the address takes the parcels, `division` isn't quoted.

A rate is Nova Post's total for the delivery and any extra service it prices, such as cash on delivery. It's in the currency Nova Post gives, or in the sender's currency when Nova Post doesn't give one, such as złoty from Poland, koruna from the Czech Republic and euros from the eurozone.

## Pickup Points
Look up the branches, lockers and partner points near the customer's address with `getPickupPoints()`. Shippy searches by the address's city, then by its postcode if the city finds nothing, and returns only divisions that are open and can hand parcels to recipients. Read [Pickup Points](docs:get-started/pickup-points) for how a customer chooses one and how it's sent with the label.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'city' => 'Wrocław',
    'postalCode' => '50-106',
    'countryCode' => 'PL',
]), [
    'limit' => 10,
]);
```

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return. Defaults to 10, and can be up to 100. |
| `latitude`, `longitude` | Search near these coordinates in place of the address, such as from a point on a map. Each point's distance from them is given in metres. |
| `search` | Your own search text, such as a street or a division's name, in place of the city. |
| `categories` | Only these kinds of division: `Postomat` for parcel lockers, `PostBranch` for branches, `CargoBranch` for cargo branches and `PUDO` for partner points. The `NovaPost::DIVISION_*` constants hold the same values. |
| `language` | The language for division names, such as `en`, `pl` or `uk`. Nova Post uses `cz` for Czech. |

Each point's ID is Nova Post's ID for the division. Lockers have the `locker` type, branches the `postOffice` type, cargo branches the `depot` type and partner points the `shop` type. A day with a break has two opening periods.

## Labels
Shippy creates one Nova Post shipment for all the packages, each as a parcel in it, and fetches its 100 × 100 mm label as a PDF. The label's tracking number and ID are the shipment's number, such as `SHPL4009860665`.

Pass the chosen point as the `pickupPoint` label option for the `division` service. It can be a `PickupPoint`, its properties as an array, Nova Post's ID for it, or its number, such as `50/1`. The `address` service ignores it and delivers to the shipment's `to` address.

```php
$labelResponse = $shipment->getLabels($rate, [
    'pickupPoint' => '1834946',
]);
```

The sender and recipient each need a name and phone number. Phone numbers are best given in international form, such as `+48 512 345 678`, which Shippy sends as Nova Post asks, as `48512345678`. Deliveries to partner points and addresses in another country need a mobile number from the recipient's country.

Nova Post wants the building and flat apart from the street. Shippy takes them from the end of the first address line, as in `Marszałkowska 10/5`, or from its start, as in `10 Downing Street`, and sends the second address line as the flat. A word before the flat number, such as `Apartment 12`, `m. 3` or `Wohnung 7`, is left out, as Nova Post takes 10 characters for a flat. A second address line that's longer, or that follows a flat from the first line, is sent as the address's note.

Nova Post counts weight in steps of 10 g, so Shippy rounds each parcel's weight up to the next 10 g. Each parcel is insured for its package's price, and for 1.01 in the sender's currency without one, as Nova Post needs more than 1. A parcel is described by the package's description, or `Goods` without one. A package's reference becomes the shipment's `clientOrder`.

### Label Options
Other label options are added to the Nova Post shipment request, and replace any of its own values. You can use them for Nova Post's shipment fields, such as your order number, a note, cash on delivery or a customs invoice. For cash on delivery, `bankAccountId` is your company's tax number and `bankAccountName` is the IBAN Nova Post pays the money into.

```php
$labelResponse = $shipment->getLabels($rate, [
    'clientOrder' => 'ORDER-1001',
    'note' => 'Fragile',
    'services' => [
        [
            'serviceCode' => 'COD',
            'amount' => 120,
            'payerType' => 'Recipient',
            'additionalParameters' => [
                'cod' => [
                    'bankAccount' => [
                        'amount' => 120,
                        'currencyCode' => 'PLN',
                        'bankAccountId' => '••••••••••',
                        'bankAccountName' => 'PL••••••••••••••••••••••••••',
                        'commissionPayer' => 'Recipient',
                    ],
                ],
            ],
        ],
    ],
]);
```

Nova Post offers cash on delivery on some routes only, such as within Poland, the Czech Republic and Germany, and from those countries to Ukraine. Shipments to Ukraine and other countries outside the EU need an `invoice` option with the customs details, which Nova Post documents in its API reference.

## Tracking
Tracking returns each shipment's Nova Post status, its expected delivery date, and its events, newest first, with their places. Nova Post's statuses are mapped to Shippy's, so a parcel waiting at a branch or locker is `available_for_pickup` and a collected one is `delivered`. Events for a redirect or return, which Nova Post lists under their own numbers, are included. A shipment number Nova Post doesn't know is returned with the `not_found` status, and a number in a request that failed has the `error` status.
