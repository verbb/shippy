# Pickup Point
A Pickup Point model represents a place a carrier delivers to for the customer to collect from, such as a parcel locker, shop or post office. [Pickup Points](docs:get-started/pickup-points) explains how to look them up and deliver to one.

## Properties
Properties are `protected` and can be accessed with their `getPropertyName()` getter method or set via `setPropertyName(value)` setter method.

| Property              | Type          | Description
| --------------------- | ------------- | --------------------------------- |
| `carrier`             | `?Carrier`    | The carrier the point belongs to.
| `id`                  | `string`      | The carrier's ID for the point, which labels send to the carrier.
| `name`                | `?string`     | The point's name, such as the shop's name.
| `type`                | `?string`     | `locker`, `shop`, `postOffice` or `depot` where the carrier says, available as constants such as `PickupPoint::TYPE_LOCKER`.
| `address`             | `?Address`    | The point's [Address](docs:models/address).
| `latitude`            | `?float`      | The point's latitude, where the carrier gives it.
| `longitude`           | `?float`      | The point's longitude, where the carrier gives it.
| `distance`            | `?int`        | The distance in metres from the address the points were looked up for, where the carrier gives it.
| `openingHours`        | `array`       | The point's opening hours. See below.
| `response`            | `array`       | The raw response from the carrier for this point.

## Opening Hours
Opening hours are a list of periods, each with a `day` from `1` for Monday to `7` for Sunday, and `open` and `close` times in 24-hour `HH:MM` format. A day with a lunch break has two periods, and a day the point is closed has none.

```php
[
    ['day' => 1, 'open' => '09:00', 'close' => '12:30'],
    ['day' => 1, 'open' => '14:00', 'close' => '18:00'],
    ['day' => 6, 'open' => '09:00', 'close' => '13:00'],
]
```
