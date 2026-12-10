<?php
namespace verbb\shippy\tests\Live\Support;

use RuntimeException;

/**
 * Reads the private live-test folder: a `.env` file with credentials and a `config.php` that maps them to carrier
 * profiles. The folder must sit outside the repository, so credentials can't be committed by accident.
 */
class Config
{
    // Settings that hold no credential, so they stay readable in recordings
    private const PUBLIC_SETTINGS = ['pickupType', 'packagingType', 'ratesType', 'apiVersion', 'priceType', 'version', 'source', 'clientUrl', 'useLegacyApi', 'useShipmentPrices', 'acceptTerms', 'checkCompensation', 'includeVat', 'useClickAndDropLabels', 'requireSignature', 'includeInsurance', 'addDeclaredValue'];

    public const MODES = ['sandbox', 'production'];

    public static function resolveDirectory(?string $directory, string $repositoryRoot): string
    {
        $directory = $directory ?: (getenv('SHIPPY_LIVE_DIR') ?: null);

        if (!$directory) {
            throw new RuntimeException('Set SHIPPY_LIVE_DIR, or pass --dir, to the private folder holding config.php and .env. See tests/Live/README.md.');
        }

        $real = realpath($directory);

        if ($real === false || !is_dir($real)) {
            throw new RuntimeException("The live-test folder doesn’t exist: {$directory}");
        }

        $root = realpath($repositoryRoot) ?: $repositoryRoot;

        if ($real === $root || str_starts_with($real . '/', rtrim($root, '/') . '/')) {
            throw new RuntimeException('Keep the live-test folder outside the repository, so credentials can’t be committed.');
        }

        return $real;
    }

    /**
     * Parses a `.env` file of `KEY=value` lines. Values can be quoted, and `#` starts a comment line.
     */
    public static function parseEnv(string $contents): array
    {
        $values = [];

        foreach (preg_split('/\R/', $contents) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$name, $value] = array_map('trim', explode('=', $line, 2));
            $name = preg_replace('/^export\s+/', '', $name);

            if (preg_match('/^([\'"])(.*)\1$/s', $value, $match)) {
                $value = $match[2];
            }

            $values[$name] = $value;
        }

        return $values;
    }

    /**
     * @return Profile[]
     */
    public static function load(string $directory): array
    {
        $env = is_file("$directory/.env") ? self::parseEnv((string)file_get_contents("$directory/.env")) : [];

        $lookup = function(string $name) use ($env): ?string {
            $value = $env[$name] ?? getenv($name);

            return $value === false || $value === '' ? null : (string)$value;
        };

        if (!is_file("$directory/config.php")) {
            throw new RuntimeException("No config.php in {$directory}. Copy tests/Live/config.example.php there to start.");
        }

        $config = require "$directory/config.php";

        if ($config instanceof \Closure) {
            $config = $config($lookup);
        }

        if (!is_array($config)) {
            throw new RuntimeException('config.php must return an array of carriers, or a function that returns one.');
        }

        return self::profiles($config);
    }

    /**
     * @return Profile[]
     */
    public static function profiles(array $config): array
    {
        $profiles = [];

        foreach ($config as $carrier => $carrierProfiles) {
            foreach ($carrierProfiles as $name => $profile) {
                $mode = $profile['mode'] ?? 'sandbox';

                if (!in_array($mode, self::MODES, true)) {
                    throw new RuntimeException("{$carrier}/{$name}: mode must be sandbox or production.");
                }

                $class = $profile['class'] ?? 'verbb\\shippy\\carriers\\' . $carrier;
                $settings = $profile['settings'] ?? [];

                $profiles[] = new Profile([
                    'carrier' => $carrier,
                    'name' => (string)$name,
                    'class' => $class,
                    'mode' => $mode,
                    'from' => $profile['from'] ?? null,
                    'settings' => $settings,
                    'required' => $profile['required'] ?? array_keys(array_filter($settings, fn($value) => !is_bool($value) && !is_array($value))),
                    'secrets' => array_values(array_filter($settings, fn($value, $key) => is_string($value) && !in_array($key, self::PUBLIC_SETTINGS, true), ARRAY_FILTER_USE_BOTH)),
                    'scenarios' => (array)($profile['scenarios'] ?? ['*']),
                    'trackingNumbers' => (array)($profile['trackingNumbers'] ?? []),
                    'labels' => $profile['labels'] ?? null,
                ]);
            }
        }

        return $profiles;
    }
}
