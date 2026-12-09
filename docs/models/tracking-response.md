# Tracking Response
The Tracking Response model represents the response from a shipment-creation request.

## Properties
Properties are `protected` and can be accessed with their `getPropertyName()` getter method or set via `setPropertyName(value)` setter method.

| Property              | Type          | Description
| --------------------- | ------------- | --------------------------------- |
| `content`             | `string`      | The body content of the response. Typically a JSON string, but this depends entirely on the carriers API.
| `response`            | `mixed`       | The raw response from the carrier API.
| `statusCode`          | `?int`        | The HTTP status code for the response.
| `errorMessage`        | `string`      | The error message for the response, if applicable.
| `errors`              | `array`       | Any errors encountered, as strings.
| `failures`            | `array`       | Any errors encountered, as [Failure](docs:models/failure) models. Use `getFailures()` to read them.
| `tracking`            | `array`       | A collection of [Tracking](docs:models/tracking) models.
