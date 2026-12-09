<?php
namespace verbb\shippy\tests\Support;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Replays queued responses for a carrier and records the requests it sends, so carrier tests never touch the network.
 */
class FakeTransport
{
    private MockHandler $mock;
    private HandlerStack $stack;
    private array $history = [];

    public function __construct()
    {
        $this->mock = new MockHandler();
        $this->stack = new HandlerStack($this->mock);
        $this->stack->push(Middleware::history($this->history));
    }

    public function handler(): callable
    {
        return $this->stack;
    }

    public function queue(int $status = 200, string $body = '', array $headers = []): self
    {
        $this->mock->append(new Response($status, $headers, $body));

        return $this;
    }

    public function queueJson(array $data, int $status = 200): self
    {
        return $this->queue($status, json_encode($data), ['Content-Type' => 'application/json']);
    }

    public function queueFixture(string $path, int $status = 200, array $headers = []): self
    {
        return $this->queue($status, file_get_contents(dirname(__DIR__) . '/fixtures/' . $path), $headers);
    }

    public function queueException(Throwable $exception): self
    {
        $this->mock->append($exception);

        return $this;
    }

    /**
     * @return RequestInterface[]
     */
    public function requests(): array
    {
        return array_map(fn(array $transaction) => $transaction['request'], $this->history);
    }

    public function lastRequest(): ?RequestInterface
    {
        $requests = $this->requests();

        return $requests ? end($requests) : null;
    }
}
