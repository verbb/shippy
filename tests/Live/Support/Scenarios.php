<?php
namespace verbb\shippy\tests\Live\Support;

use RuntimeException;

/**
 * Builds the scenarios a profile runs from the shared addresses and package sets.
 */
class Scenarios
{
    public function __construct(private array $data)
    {
    }

    public static function load(string $path): self
    {
        return new self(require $path);
    }

    public function origin(Profile $profile): string
    {
        $origin = $profile->from ?? $this->data['origins'][$profile->carrier] ?? null;

        if (!$origin || !isset($this->data['addresses'][$origin])) {
            throw new RuntimeException("{$profile->id()}: set `from` to one of the addresses in scenarios.php.");
        }

        return $origin;
    }

    public function address(string $key): array
    {
        return $this->data['addresses'][$key] ?? throw new RuntimeException("Unknown address `{$key}`.");
    }

    public function packages(string $set): array
    {
        return $this->data['packages'][$set] ?? throw new RuntimeException("Unknown package set `{$set}`.");
    }

    public function currency(string $countryCode): ?string
    {
        return $this->data['currencies'][$countryCode] ?? null;
    }

    /**
     * Every scenario for an origin, keyed by name, with its destination and package set.
     */
    public function all(string $origin): array
    {
        $country = $this->address($origin)['countryCode'];
        $scenarios = [];

        foreach ($this->data['addresses'] as $key => $address) {
            if ($key === $origin) {
                continue;
            }

            $scope = $address['countryCode'] === $country ? 'domestic' : 'intl';

            foreach (array_keys($this->data['packages']) as $set) {
                $scenarios["{$scope}-{$key}-{$set}"] = ['to' => $key, 'packages' => $set];
            }
        }

        return $scenarios;
    }

    /**
     * Scenarios matching globs or group names, in a stable order.
     */
    public function select(string $origin, array $patterns): array
    {
        $globs = [];

        foreach ($patterns as $pattern) {
            array_push($globs, ...($this->data['groups'][$pattern] ?? [$pattern]));
        }

        return array_filter($this->all($origin), function($name) use ($globs) {
            foreach ($globs as $glob) {
                if (fnmatch($glob, $name)) {
                    return true;
                }
            }

            return false;
        }, ARRAY_FILTER_USE_KEY);
    }
}
