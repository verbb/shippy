<?php
namespace verbb\shippy\models;

use verbb\shippy\Shippy;
use verbb\shippy\helpers\Json;
use verbb\shippy\helpers\Xml;

use Throwable;

class Response extends Model
{
    // Properties
    // =========================================================================

    protected string $content = '';
    protected mixed $response = null;
    protected ?int $statusCode = null;
    protected ?string $errorMessage = null;
    protected ?string $parseError = null;


    // Public Methods
    // =========================================================================

    public function getContent(): string
    {
        return $this->content;
    }

    public function setContent(string $content): Response
    {
        $this->content = $content;
        return $this;
    }

    public function getResponse(): mixed
    {
        return $this->response;
    }

    public function setResponse(mixed $response): Response
    {
        $this->response = $response;
        return $this;
    }

    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    public function setStatusCode(?int $statusCode): Response
    {
        $this->statusCode = $statusCode;
        return $this;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function setErrorMessage(?string $errorMessage): Response
    {
        $this->errorMessage = $errorMessage;
        return $this;
    }

    public function getParseError(): ?string
    {
        return $this->parseError;
    }

    public function setParseError(?string $parseError): Response
    {
        $this->parseError = $parseError;
        return $this;
    }

    public function json(): array
    {
        return $this->_decode('JSON', fn() => Json::getJsonEncoder()->decode($this->content, 'json'));
    }

    public function xml(): array
    {
        return $this->_decode('XML', fn() => Xml::getXmlEncoder()->decode($this->content, 'xml'));
    }


    // Private Methods
    // =========================================================================

    private function _decode(string $format, callable $decoder): array
    {
        // An empty body isn't malformed, there's just nothing to parse
        if (trim($this->content) === '') {
            return [];
        }

        try {
            $data = $decoder();
        } catch (Throwable $exception) {
            $this->parseError = "Unable to parse the {$format} response: {$exception->getMessage()}";

            Shippy::error('{format} Decode Error: “{message}” {file}:{line}', [
                'format' => $format,
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            return [];
        }

        if (!is_array($data)) {
            $this->parseError = "Unable to parse the {$format} response: expected an object or list.";

            return [];
        }

        return $data;
    }
}
