<?php
namespace verbb\shippy\models;

use GuzzleHttp\BodySummarizer;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;

class HttpClient extends GuzzleClient
{
    // Static Methods
    // =========================================================================

    public static function createHandlerStack(?callable $handler = null): HandlerStack
    {
        $stack = HandlerStack::create($handler);

        // Remove error handling truncation
        // https://github.com/guzzle/guzzle/issues/2185#issuecomment-800293420
        $stack->push(Middleware::httpErrors(new BodySummarizer(99999)), 'http_errors');

        return $stack;
    }


    // Public Methods
    // =========================================================================

    public function __construct(array $config = [])
    {
        $config = array_replace([
            'connect_timeout' => 5,
            'timeout' => 15,
        ], $config);

        if (!isset($config['handler'])) {
            $config['handler'] = self::createHandlerStack();
        }

        parent::__construct($config);
    }
}
