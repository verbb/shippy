<?php
namespace verbb\shippy\models;

use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\exceptions\UnsupportedLabelFormatException;

use Throwable;

class Failure extends Model
{
    // Constants
    // =========================================================================

    public const CATEGORY_CONFIGURATION = 'configuration';
    public const CATEGORY_TRANSPORT = 'transport';
    public const CATEGORY_HTTP = 'http';
    public const CATEGORY_AUTHENTICATION = 'authentication';
    public const CATEGORY_PARSE = 'parse';
    public const CATEGORY_CARRIER = 'carrier';
    public const CATEGORY_UNKNOWN = 'unknown';

    public const OPERATION_RATES = 'rates';
    public const OPERATION_TRACKING = 'tracking';
    public const OPERATION_LABELS = 'labels';
    public const OPERATION_PICKUP_POINTS = 'pickupPoints';


    // Static Methods
    // =========================================================================

    public static function fromException(Throwable $exception, array $config = []): Failure
    {
        $category = match (true) {
            $exception instanceof InvalidRequestException, $exception instanceof UnsupportedLabelFormatException => self::CATEGORY_CONFIGURATION,
            default => self::CATEGORY_UNKNOWN,
        };

        return new Failure(array_replace([
            'category' => $category,
            'message' => $exception->getMessage(),
            'exception' => $exception,
        ], $config));
    }

    /**
     * Combine structured failures with legacy error strings. Each error string that a failure already
     * describes is matched to it, and any other string becomes a failure using the given config.
     */
    public static function reconcile(array $failures, array $errors, array $config = []): array
    {
        $failures = array_values(array_filter($failures, fn($failure) => $failure instanceof Failure));
        $unmatched = [];

        foreach ($failures as $failure) {
            $unmatched[(string)$failure] = ($unmatched[(string)$failure] ?? 0) + 1;
        }

        foreach ($errors as $key => $error) {
            // Aggregated responses group errors by carrier handle
            $messages = is_array($error) ? $error : [$error];
            $carrier = is_array($error) && is_string($key) ? $key : null;

            foreach ($messages as $message) {
                if (!is_scalar($message)) {
                    continue;
                }

                $message = (string)$message;

                if (($unmatched[$message] ?? 0) > 0) {
                    $unmatched[$message]--;

                    continue;
                }

                $failures[] = new Failure(array_replace([
                    'category' => self::CATEGORY_CARRIER,
                    'message' => $message,
                ], $config, array_filter(['carrier' => $carrier])));
            }
        }

        return $failures;
    }


    // Properties
    // =========================================================================

    protected string $category = self::CATEGORY_UNKNOWN;
    protected string $message = '';
    protected ?string $code = null;
    protected ?int $statusCode = null;
    protected ?string $carrier = null;
    protected ?string $operation = null;
    protected ?string $reference = null;
    protected ?Throwable $exception = null;


    // Public Methods
    // =========================================================================

    public function __toString(): string
    {
        // Matches the error strings Shippy has always reported for HTTP errors
        if ($this->statusCode && in_array($this->category, [self::CATEGORY_HTTP, self::CATEGORY_AUTHENTICATION], true)) {
            return "{$this->statusCode} {$this->message}";
        }

        return $this->message;
    }

    public function getCategory(): string
    {
        return $this->category;
    }

    public function setCategory(string $category): Failure
    {
        $this->category = $category;

        return $this;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function setMessage(string $message): Failure
    {
        $this->message = $message;

        return $this;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(?string $code): Failure
    {
        $this->code = $code;

        return $this;
    }

    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    public function setStatusCode(?int $statusCode): Failure
    {
        $this->statusCode = $statusCode;

        return $this;
    }

    public function getCarrier(): ?string
    {
        return $this->carrier;
    }

    public function setCarrier(?string $carrier): Failure
    {
        $this->carrier = $carrier;

        return $this;
    }

    public function getOperation(): ?string
    {
        return $this->operation;
    }

    public function setOperation(?string $operation): Failure
    {
        $this->operation = $operation;

        return $this;
    }

    /**
     * What the failure relates to, such as a tracking number, when an operation covers several.
     */
    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function setReference(?string $reference): Failure
    {
        $this->reference = $reference;

        return $this;
    }

    public function getException(): ?Throwable
    {
        return $this->exception;
    }

    public function setException(?Throwable $exception): Failure
    {
        $this->exception = $exception;

        return $this;
    }

    public function __sleep(): array
    {
        return array_values(array_diff(parent::__sleep(), ['exception']));
    }

    public function toArray(): array
    {
        $vars = parent::toArray();

        // Exceptions can hold unserializable state, so only describe them
        $vars['exception'] = $this->exception ? [
            'class' => get_class($this->exception),
            'message' => $this->exception->getMessage(),
        ] : null;

        return $vars;
    }
}
