# FedEx Freight
Shippy provides the following feature support for FedEx Freight LTL (less-than-truckload) shipments.

- Rates
- Tracking
- Labels

FedEx Freight carries palletised freight within and between the United States (including Puerto Rico and the US Virgin Islands), Canada and Mexico. It's quoted for shipments of 150 lb (68 kg) or more, and returns no rates for lighter shipments, so you can use it alongside the [FedEx](fedex.md) carrier for parcels.

## API Credentials
FedEx Freight uses the same keys and shipping account as [FedEx](fedex.md), plus your FedEx Freight account.

1. Follow the [FedEx](fedex.md) steps to create a **Project** and copy its keys and shipping account.
1. Copy your **FedEx Freight** account number as the `freightAccountNumber` with the Shippy carrier.
1. Set the `shipper` address to the address your freight is collected from.
1. Set the `billing` address to the billing address of your FedEx Freight account.

```php
use verbb\shippy\carriers\FedExFreight;
use verbb\shippy\models\Address;

new FedExFreight([
    'isProduction' => false,
    'clientId' => '••••••••••••••••',
    'clientSecret' => '•••••••••••••••••••••••••••••••••••',
    'accountNumber' => '••••••••••',
    'freightAccountNumber' => '••••••••••',

    'shipper' => new Address([
        'companyName' => 'My Store',
        'street1' => '1202 Chalet Ln',
        'city' => 'Harrison',
        'stateProvince' => 'AR',
        'postalCode' => '72601',
        'countryCode' => 'US',
        'phone' => '8705550100',
    ]),

    'billing' => new Address([
        'companyName' => 'My Store',
        'street1' => '2000 Freight LTL Testing',
        'city' => 'Harrison',
        'stateProvince' => 'AR',
        'postalCode' => '72601',
        'countryCode' => 'US',
        'phone' => '8705550100',
    ]),
]);
```

Rates and labels return a configuration error when the freight account number, shipper or billing address is missing. Labels also need a name and phone number for the shipper. When the `shipper` address doesn't have them, Shippy uses the shipment's sender's.

## Freight Class and Packaging
Each package is sent to FedEx as one handling unit, with its own freight line item. Line items use freight class 50 by default, which is FedEx's lowest class, so quotes for denser or more fragile freight will be too low. Set `freightClass` to the class of your freight, such as `CLASS_085`.

Rates describe each package as a bag, and labels as a pallet, because FedEx Freight labels don't accept bags. Set `subPackagingType` to send another FedEx packaging type for both, such as `PALLET`, `SKID` or `CRATE`.

```php
use verbb\shippy\carriers\FedExFreight;

new FedExFreight([
    // ...
    'freightClass' => 'CLASS_085',
    'subPackagingType' => 'PALLET',
]);
```

## Labels
Labels are created with FedEx's Freight LTL API, with one label for each package. Each line item's description is the package's `description`, or its `content`, or "Freight" when it has neither.

FedEx can also return a bill of lading. Request it with the `shippingDocumentSpecification` label option, and read it from the label's response.

```php
$labelResponse = $shipment->getLabels($rate, [
    'shippingDocumentSpecification' => [
        'shippingDocumentTypes' => ['FEDEX_FREIGHT_STRAIGHT_BILL_OF_LADING'],
        'freightBillOfLadingDetail' => [
            'format' => ['stockType' => 'PAPER_LETTER', 'docType' => 'PDF'],
        ],
    ],
]);
```

Shippy doesn't send customs details with FedEx Freight labels.
