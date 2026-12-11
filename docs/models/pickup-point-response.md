# Pickup Point Response
The Pickup Point Response model represents the response from looking up pickup points.

## Properties
Properties are `protected` and can be accessed with their `getPropertyName()` getter method or set via `setPropertyName(value)` setter method.

| Property              | Type          | Description
| --------------------- | ------------- | --------------------------------- |
| `response`            | `array`       | The raw response from the carrier API.
| `errors`              | `array`       | Any errors encountered, as strings.
| `failures`            | `array`       | Any errors encountered, as [Failure](docs:models/failure) models. Use `getFailures()` to read them.
| `pickupPoints`        | `array`       | A collection of [PickupPoint](docs:models/pickup-point) models.
