<?php
namespace verbb\shippy\tests\Live\Support;

use GuzzleHttp\Middleware;
use GuzzleHttp\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Sends real requests and keeps each request and response, for recordings and timing.
 */
class Recorder
{
    private array $transactions = [];

    /**
     * @param callable|null $handler The handler that sends requests. Tests pass a mock one
     */
    public function __construct(private $handler = null)
    {
    }

    /**
     * A Guzzle handler for a carrier's `httpHandler` setting.
     */
    public function handler(): callable
    {
        $history = Middleware::history($this->transactions);

        return $history($this->handler ?? Utils::chooseHandler());
    }

    public function reset(): void
    {
        $this->transactions = [];
    }

    public function count(): int
    {
        return count($this->transactions);
    }

    /**
     * The recorded transactions with credentials and tokens removed.
     */
    public function export(Redactor $redactor): array
    {
        // Learn every token first, as a token response comes before the requests that use it
        foreach ($this->transactions as $transaction) {
            if (($response = $transaction['response'] ?? null) instanceof ResponseInterface) {
                $redactor->learnTokens((string)$response->getBody());
            }
        }

        return array_map(function(array $transaction) use ($redactor) {
            /** @var RequestInterface $request */
            $request = $transaction['request'];
            $response = $transaction['response'] ?? null;
            $error = $transaction['error'] ?? null;

            return [
                'request' => [
                    'method' => $request->getMethod(),
                    'url' => $redactor->url((string)$request->getUri()),
                    'headers' => $redactor->headers($request->getHeaders()),
                    'body' => $redactor->body((string)$request->getBody(), $request->getHeaderLine('Content-Type')),
                ],
                'response' => $response instanceof ResponseInterface ? [
                    'status' => $response->getStatusCode(),
                    'headers' => $redactor->headers($response->getHeaders()),
                    'body' => $redactor->body((string)$response->getBody(), $response->getHeaderLine('Content-Type')),
                ] : null,
                'error' => $error instanceof Throwable ? $redactor->text(get_class($error) . ': ' . $error->getMessage()) : null,
            ];
        }, $this->transactions);
    }
}
