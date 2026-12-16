# Chilexpress
Shippy provides the following feature support for Chilexpress.

- Rates
- Tracking
- Labels
- Pickup points

Shippy connects to Chilexpress through its developer APIs. Chilexpress is Chile's largest courier, and delivers to the customer's address or to a Chilexpress office or Pick Up shop. It prices shipments within Chile, between the communes it calls coverage areas. Chilexpress only ships within Chile, so Shippy refuses an address in any other country without sending a request.

Chilexpress support is at Spec level. Shippy's requests are checked against the OpenAPI files Chilexpress publishes on its developer portal, and its handling of responses follows the examples in those files, but they haven't yet been checked against Chilexpress's test system. Chilexpress has a separate test system, so it'll move up a level once it has been run there.

## API Credentials
Chilexpress has three APIs, and each has its own subscription key. To get them:

1. Sign up on the <a href="https://developers.wschilexpress.com/" target="_blank">Chilexpress developer portal</a>.
1. Subscribe to the **Coberturas**, **Cotizador** and **Envíos** products.
1. Copy each product's primary key as `coverageApiKey`, `ratesApiKey` and `shipmentsApiKey` with the Shippy carrier.
1. Set `customerCardNumber` to your Chilexpress customer card number (TCC), which labels are billed to.
1. Set `rut` to your company's RUT, which tracking needs. Shippy sends its number without dots or the check digit, so `96.756.430-3` and `96756430` both work. Keep the hyphen before the check digit, as Shippy can't tell a check digit from the number without it.

```php
use verbb\shippy\carriers\Chilexpress;

new Chilexpress([
    'isProduction' => true,
    'coverageApiKey' => '••••••••••••••••',
    'ratesApiKey' => '••••••••••••••••',
    'shipmentsApiKey' => '••••••••••••••••',
    'customerCardNumber' => '••••••••',
    'rut' => '••••••••',
]);
```

With `isProduction` set to `false`, Shippy connects to Chilexpress's test system at `testservices.wschilexpress.com`. Chilexpress publishes a test customer card number and RUT in its API reference, so you can create test labels before you have a customer card of your own. Turn `isProduction` on to create real transport orders, which Chilexpress bills to your customer card.

The portal's keys are only for the test system. To ship live, email <a href="mailto:soporteintegraciones@chilexpress.cl">soporteintegraciones@chilexpress.cl</a> to ask for your production credentials (“credenciales productivas”). You'll need a TCC, and Chilexpress can open one for you as part of the same request.

Rates need the Coberturas and Cotizador keys, tracking needs the Envíos key, labels need the Coberturas and Envíos keys, and pickup points need the Coberturas key.

When Chilexpress refuses a key, Shippy doesn't send it again from the same carrier, so a wrong key gives one error rather than one for each package or tracking number. A timeout or server error is still tried again.

## Communes
Chilexpress prices and delivers between communes, which it identifies by its own coverage codes, such as `STGO` for Santiago Centro and `PROV` for Providencia. Shippy finds each address's coverage code from its city, so put the commune in the address's `city`, such as `Providencia` or `Ñuñoa`. Accents and letter case don't matter, and `Santiago` is taken as Santiago Centro.

Chilexpress lists coverage codes by region, so also give the region as the address's state or province. Shippy reads the region's ISO code, with or without `CL-` (such as `RM` or `CL-VS`), Chilexpress's own code (such as `R5`), the region's number, or its name (such as `Región de Valparaíso`). Without a region Shippy recognises, Shippy searches every region until it finds the commune, which takes more requests.

To skip the lookup for your own address, set `originCountyCode` to your commune's coverage code.

```php
new Chilexpress([
    // ...
    'originCountyCode' => 'STGO',
]);
```

## Services
Chilexpress's services are delivery speeds, identified by the code its rates and transport orders use.

| Service code | Service |
| --- | --- |
| `2` | Prioritario (PREX) |
| `3` | Express (CHEX) |
| `4` | Extendido (XTEN) |
| `5` | Extremos (XTRE) |
| `8` | AM/PM (AMPM) |
| `41` | Encomiendas Grandes (BIGT1) |
| `42` | Encomiendas Grandes Extendido (BIGT3) |

Every service can deliver to the customer's address or to a Chilexpress office, so none is a pickup point service.

Chilexpress also quotes its return services beside these, such as Express LDEV (`14`) and Log Dev Enc. Grandes (`43`). Shippy leaves them out of rates, as they're for sending parcels back to you. Any other service Chilexpress quotes is returned with Chilexpress's own name, so only offer the services you want customers to choose.

## Rates
Chilexpress prices one package at a time, so Shippy prices each package and adds them up. A service is only returned when Chilexpress offers it for every package. Prices are in Chilean pesos (CLP), including VAT, and are Chilexpress's list prices.

To get your account's business prices instead, set `businessRates` to `true`. Shippy then prices shipments for your customer card number.

```php
new Chilexpress([
    // ...
    'businessRates' => true,
]);
```

Packages are priced as parcels, or as documents when every package is marked as a document. Chilexpress takes weights in kilograms and sides in whole centimetres, so Shippy rounds sides up. Each package's price is its declared value, which Chilexpress takes in pesos, so give prices in pesos.

## Pickup Points
Look up Chilexpress offices and Pick Up shops near the customer's address with `getPickupPoints()`. Read [Pickup Points](docs:get-started/pickup-points) for how a customer chooses one and how it's sent with the label.

```php
use verbb\shippy\models\Address;

$response = $carrier->getPickupPoints(new Address([
    'street1' => 'Avenida Providencia 1245',
    'city' => 'Providencia',
    'stateProvince' => 'RM',
    'countryCode' => 'CL',
]), [
    'limit' => 10,
]);
```

When the address has a street and number, Shippy asks Chilexpress to place it and returns the points nearest it, nearest first, with their distance. Otherwise, or when Chilexpress can't place it or has no points near it in the same region, Shippy returns the points in the address's commune.

These options are available.

| Option | Description |
| --- | --- |
| `limit` | The most points to return. Defaults to 10. Set it to `0` for every point. |
| `type` | `office` for Chilexpress's own offices, or `shop` for its Pick Up shops. Both are returned by default. |
| `radius` | How far from a placed address to search, in whole kilometres. |

Each point's ID is its Chilexpress office code, such as `706`. Offices have the `postOffice` type and Pick Up shops the `shop` type. A point's address has its commune as the city and its Chilexpress region code as the state, so the point can be sent with a label as it is. Opening hours list each day's morning and afternoon opening separately, unless one runs straight into the other.

## Labels
Shippy creates a Chilexpress transport order for each package, each with its own tracking number and label. The packages in one shipment are grouped as one delivery. The label's ID is the transport order number.

```php
$labelResponse = $shipment->getLabels($rate, [
    'reference' => 'ORDER-1001',
]);
```

Every transport order needs a reference. Pass your order number as the `reference` option. Without one, Shippy uses the first package's reference, or a reference made from the date and time.

To deliver to a Chilexpress office or Pick Up shop, pass the chosen point as the `pickupPoint` option. It can be a `PickupPoint`, its properties as an array, or its office code. Pass the point Shippy returned, rather than its code, so Shippy can use the point's own commune.

```php
$labelResponse = $shipment->getLabels($rate, [
    'reference' => 'ORDER-1001',
    'pickupPoint' => $pickupPoint,
]);
```

Shippy sends the street name and number separately, with anything after the number, such as `Depto 301`, and the second address line as a supplement. A word such as `Torre` or `Casa` only starts the supplement after the number, so a street such as `Camino La Torre 1450` keeps its name and number. Each package is sent as a document when it's marked as one, and otherwise as a parcel. Returned parcels go back to the shipment's `from` address. Chilexpress takes phone numbers of up to 15 characters, so Shippy removes spaces and cuts longer numbers.

Labels are JPEG images by default. Pass `'format' => 'epl'` for EPL labels for Zebra printers. Shippy takes the EPL commands out of the XML Chilexpress sends them in, so the label can go straight to a printer.

### Label Options
These options are also available.

| Option | Description |
| --- | --- |
| `declaredContent` | What's being sent, as Chilexpress's code. `1` is personal items, `2` education, `4` clothing, `5` other (the default), `7` technology and `10000331` a mobile phone. |
| `receivableAmountInDelivery` | An amount Chilexpress collects on delivery, where your account allows it. |
| `observation` | A note for the delivery. |
| `certificateNumber` | A Chilexpress certificate to add the transport orders to. Chilexpress creates one when it's left out. |
| `header` | Chilexpress's own header fields, such as `marketplaceRut`, which replace Shippy's. |
| `package` | Chilexpress's own package fields, which replace Shippy's for every package. |

## Tracking
Tracking returns each transport order's events, newest first. Chilexpress looks an order up by its number and your RUT, and you can also pass the reference you created the label with.

```php
$trackingResponse = $carrier->getTrackingStatus(['712100833404'], [
    'reference' => 'ORDER-1001',
]);
```

For several orders with different references, pass `references` keyed by tracking number. Without a reference, Shippy sends the tracking number as the reference. Chilexpress's test system finds orders either way.

Chilexpress's event descriptions are mapped to Shippy's statuses. A parcel on its way back or returned to the sender is `return_to_sender`, and the latest event's description is the tracking's status detail. Event times are in Chilean time. A delivered order has the name of the person who received it. An order Chilexpress can't find is returned with the `not_found` status.

Chilexpress doesn't publish a tracking page address, so `getTrackingUrl()` returns `null`.
