# Failure
A Failure model describes one problem encountered while fetching rates, tracking, labels or pickup points. Every [RateResponse](docs:models/rate-response), [TrackingResponse](docs:models/tracking-response), [LabelResponse](docs:models/label-response) and [PickupPointResponse](docs:models/pickup-point-response) returns its failures from `getFailures()`, alongside the plain error strings from `getErrors()`.

## Properties
Properties are `protected` and can be accessed with their `getPropertyName()` getter method or set via `setPropertyName(value)` setter method.

| Property              | Type          | Description
| --------------------- | ------------- | --------------------------------- |
| `category`            | `string`      | What kind of problem this is. See the categories below.
| `message`             | `string`      | A description of the problem, from the carrier where it provided one.
| `code`                | `?string`     | The carrier's own error code, where the carrier provides one.
| `statusCode`          | `?int`        | The HTTP status code of the carrier's response, or `null` when no response was received.
| `carrier`             | `?string`     | The handle of the carrier that reported the problem, where known.
| `operation`           | `?string`     | The operation that failed: `rates`, `tracking`, `labels` or `pickupPoints`, where known.
| `reference`           | `?string`     | What the failure relates to, such as the tracking number when several are fetched at once, where known.
| `exception`           | `?Throwable`  | The original exception, where one was thrown. It isn't kept when the failure is serialized.

## Categories

| Category              | Description
| --------------------- | --------------------------------- |
| `configuration`       | The carrier is missing a required setting, or was asked for something it doesn't support, such as an unsupported label format.
| `transport`           | No response was received, such as a connection error or timeout.
| `http`                | The carrier responded with an HTTP error status.
| `authentication`      | The carrier rejected the credentials, with a `401` or `403` status.
| `parse`               | The carrier's response couldn't be read, such as malformed JSON or XML.
| `carrier`             | The carrier reported an error in its response, such as an invalid postcode.
| `unknown`             | Any other exception.

Each category is available as a constant, such as `Failure::CATEGORY_AUTHENTICATION`.

Casting a failure to a string returns the same text that appears in `getErrors()`.

Failures from a [Shipment](docs:models/shipment) always say which carrier and operation they came from. When you call a carrier directly, an error the carrier added after its request was sent may not have them.
