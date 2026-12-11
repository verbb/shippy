# Logging
Shippy includes [PSR-3](https://www.php-fig.org/psr/psr-3/) logging throughout the various requests to APIs. You can use the interface to add your own application's logging to Shippy, to have logging routed through there.

For example, we might like to use the popular [Monolog](https://github.com/Seldaek/monolog) package for logging. Maybe our application already uses it.

```php
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use verbb\shippy\Shippy;

$logger = new Logger('Shippy');
$logger->pushHandler(new StreamHandler('shippy.log'));

Shippy::setLogger($logger);
```

With this in place, all logging that Shippy does will be routed through your Monolog logger, and into a `shippy.log` file within your application. This will include debug and error logging, which is configurable through your Monolog `Logger` instance.


## Credentials
Debug logging records each request a carrier sends and the response it gets back, but never the credentials in them. Shippy replaces these with `[redacted]` before anything is logged:

- Guzzle's `auth` option.
- Any header, field or XML element whose name contains `password`, `passphrase`, `secret`, `token`, `apiKey` (or `api_key`) or `authorization`, in the request or the response, such as a token a login returns.
- The value of any carrier setting whose name ends in `password`, `passphrase`, `secret`, `token` or `key`, wherever it appears, including the URL and the response.

Those setting values are also replaced in the errors and failures a carrier returns when a request fails, as Guzzle's error messages include the request URL.

A [custom carrier](../carriers/custom-carrier.md) can hide other values, such as an access token it fetches itself, by overriding `getLogSecrets()`.

```php
protected function getLogSecrets(): array
{
    return array_merge(parent::getLogSecrets(), [$this->accessToken]);
}
```
