# Price Table
A Price Table model holds a business's own prices for a carrier, and a Price Table Row model holds each of its rows. [Price Tables](docs:get-started/price-tables) explains how prices are worked out and how to import a table from CSV.

## Price Table Properties
Properties are `protected` and can be accessed with their `getPropertyName()` getter method or set via `setPropertyName(value)` setter method.

| Property              | Type          | Description
| --------------------- | ------------- | --------------------------------- |
| `rows`                | `array`       | A collection of Price Table Row models. Rows can be set as arrays of their properties.
| `currency`            | `?string`     | The three-letter currency code for the table's prices. When it isn't set, rates use the carrier's own currency.
| `weightUnit`          | `string`      | The unit of each row's maximum weight and extra weight price, `kg` by default.

## Price Table Methods

| Method                | Description
| --------------------- | --------------------------------- |
| `PriceTable::fromCsv($csv, $config)` | Creates a price table from CSV, with any other properties in `$config`.
| `toCsv($delimiter)`   | Returns the table as CSV, separated by commas unless another delimiter is given.
| `getServiceCodes()`   | Returns the services the table prices.
| `getRates($shipment, $carrier, $currency)` | Returns a [Rate](docs:models/rate) for each service that can carry the shipment.

## Price Table Row Properties

| Property              | Type          | Description
| --------------------- | ------------- | --------------------------------- |
| `service`             | `string`      | The carrier's service code.
| `countries`           | `array`       | Two-letter destination country codes, and `domestic` for shipments within the origin's country. Can be set as a string, such as `'domestic, AT BE'`.
| `maxWeight`           | `float`       | The heaviest package the row prices, in the table's weight unit.
| `price`               | `float`       | The price for a package up to the maximum weight.
| `extraWeightPrice`    | `?float`      | The price added for each started unit of weight above the maximum weight. When it isn't set, the row doesn't cover heavier packages.
