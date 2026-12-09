# HTTP Client
The HTTP Client that Shippy uses is a thin layer over [Guzzle](https://docs.guzzlephp.org) and is used to perform API requests and handle API responses. Each carrier should perform requests using this client.

## Providing Your Own Handler
Every request a carrier makes, including authentication and label downloads, can be sent through a [Guzzle handler](https://docs.guzzlephp.org/en/stable/handlers-and-middleware.html) you provide. This lets you add your own middleware, such as logging, retries or tracing, or replay saved responses in tests without reaching the carrier.

```php
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use verbb\shippy\carriers\UPS;

$history = [];

$handler = new HandlerStack(new MockHandler([
    new Response(200, [], '{"access_token": "test", "expires_in": 3600}'),
    new Response(200, [], file_get_contents('ups-rates.json')),
]));

$handler->push(Middleware::history($history));

$carrier = new UPS([
    'clientId' => '•••••••••••••••••••••••••••••••••••',
    'clientSecret' => '•••••••••••••••••••••••••••••••••••',
    'accountNumber' => '••••••',
    'httpHandler' => $handler,
]);
```

The handler can also be set with `setHttpHandler()`. Shippy still adds its own default middleware and timeouts around your handler. The handler isn't kept when a carrier is serialized.

Carriers that use OAuth, such as UPS, FedEx and USPS, keep access tokens for the rest of the PHP process and only request a new one when it expires. When replaying responses, only queue a token response for the first request a carrier makes with those credentials.
