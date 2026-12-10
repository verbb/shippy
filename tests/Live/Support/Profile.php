<?php
namespace verbb\shippy\tests\Live\Support;

/**
 * One way of connecting to a carrier, such as its sandbox with test credentials.
 */
class Profile
{
    public string $carrier;
    public string $name;
    public string $class;
    public string $mode;
    public ?string $from;
    public array $settings;
    public array $required;
    public array $secrets;
    public array $scenarios;
    public array $trackingNumbers;
    public ?array $labels;

    public function __construct(array $values)
    {
        foreach ($values as $key => $value) {
            $this->$key = $value;
        }
    }

    public function id(): string
    {
        return "{$this->carrier}/{$this->name}";
    }

    /**
     * Names of required settings with no value, so the profile can be skipped without showing any values.
     */
    public function missingSettings(): array
    {
        return array_values(array_filter($this->required, fn($key) => ($this->settings[$key] ?? null) === null || $this->settings[$key] === ''));
    }

    public function matches(array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $this->carrier) || fnmatch($pattern, $this->id())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Labels are only created where they can't be billed, unless the run explicitly allows it.
     */
    public function labelsAreSafe(): bool
    {
        return $this->mode === 'sandbox' && ($this->labels['safe'] ?? true) !== false;
    }
}
