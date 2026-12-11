# Price Tables
Some carriers don't offer live rates through their API, and charge each business its own contract prices. A price table holds those prices, so Shippy can quote rates from them. Carriers that ship with public list prices, such as [Royal Mail](docs:carriers/royal-mail), [PostNL](docs:carriers/post-nl) and [Colissimo](docs:carriers/colissimo), use a price table in place of their list prices when you set one, which suits a business with negotiated prices.

## How Prices Are Worked Out
Each row in a price table prices one service to a set of destination countries, up to a maximum weight. A row can also have an extra weight price, which is added for each started kilogram above the maximum weight.

| Service | Countries | Max weight | Price | Extra weight price |
| --- | --- | --- | --- | --- |
| `standard` | `domestic` | 2 | 5.00 | |
| `standard` | `domestic` | 10 | 9.00 | 1.50 |
| `standard` | `AT BE FR` | 5 | 14.00 | |

Countries are two-letter ISO country codes. The `domestic` shortcut matches any shipment to the same country it's sent from, so a business shipping from Germany doesn't need to repeat `DE` for its domestic rows.

Shippy prices each package in a shipment separately, at the cheapest row for the service that covers the package's destination and weight. With the table above, a domestic 1.5 kg package costs 5.00, and a domestic 12.2 kg package costs 9.00 plus three started kilograms at 1.50, so 13.50. A shipment of both is quoted at 18.50. When any package isn't covered by a service, such as a 6 kg package to France, Shippy returns no rate for that service, because it can't carry the whole shipment.

Use the carrier's own service codes, which are listed on each carrier's page, because labels are booked on the rate's service. Rows for a service the carrier doesn't list are ignored.

## Setting a Price Table
Pass the table to the carrier as its `priceTable`. Rows can be [PriceTableRow](docs:models/price-table) models or arrays of their properties.

```php
use verbb\shippy\carriers\PostNL;
use verbb\shippy\models\PriceTable;

$carrier = new PostNL([
    'priceTable' => new PriceTable([
        'currency' => 'EUR',
        'rows' => [
            ['service' => 'pakket', 'countries' => 'domestic', 'maxWeight' => 10, 'price' => 6.25],
            ['service' => 'pakket', 'countries' => 'domestic', 'maxWeight' => 23, 'price' => 12.95],
            ['service' => 'pakket', 'countries' => 'BE DE', 'maxWeight' => 23, 'price' => 11.40, 'extraWeightPrice' => 0.5],
        ],
    ]),
]);
```

The table's `currency` is used for its rates. When it isn't set, rates use the carrier's own currency, such as euros for PostNL. Weights are in kilograms unless you set the table's `weightUnit`, such as `lb`, and packages are converted to it before they're priced.

## Importing and Exporting CSV
Rate cards often arrive as spreadsheets, so a price table can be read from and written to CSV. The first line names the columns, which are `service`, `countries`, `maxWeight`, `price` and the optional `extraWeightPrice`. Columns can be in any order, headers such as `Max Weight` work too, and other columns are ignored.

```csv
service,countries,maxWeight,price,extraWeightPrice
pakket,domestic,10,6.25,
pakket,domestic,23,12.95,
pakket,"BE DE",23,11.40,0.5
```

`PriceTable::fromCsv()` reads it, along with any other properties for the table.

```php
use verbb\shippy\models\PriceTable;

$priceTable = PriceTable::fromCsv(file_get_contents('rate-card.csv'), [
    'currency' => 'EUR',
]);

$csv = $priceTable->toCsv();
```

Spreadsheets saved with semicolons or tabs between columns, or with decimal commas such as `12,50`, are read as well. Countries in one cell can be separated by spaces, commas, semicolons or pipes. An invalid row throws an `InvalidArgumentException` whose message starts with its line number, such as `Line 3: The price table row for “pakket” needs a maximum weight above zero.`
