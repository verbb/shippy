<?php
/**
 * Runs carrier profiles against real carrier APIs. See README.md.
 *
 *   php tests/Live/run.php [--carrier=AustraliaPost,USPS] [--scenario=core] [--operation=rates,tracking,labels]
 *                          [--name=label] [--ref=1.4.1 | --source=/path/to/src] [--dir=/private/folder] [--list]
 */

use verbb\shippy\tests\Live\Support\Config;
use verbb\shippy\tests\Live\Support\Profile;
use verbb\shippy\tests\Live\Support\Runner;
use verbb\shippy\tests\Live\Support\Scenarios;
use verbb\shippy\tests\Live\Support\SourceLoader;

$root = dirname(__DIR__, 2);
require "{$root}/vendor/autoload.php";

$options = getopt('', ['carrier:', 'profile:', 'scenario:', 'operation:', 'labels', 'name:', 'ref:', 'source:', 'dir:', 'no-record', 'list', 'help']);
$list = fn(?string $value) => $value === null ? [] : array_values(array_filter(array_map('trim', explode(',', $value))));

if (isset($options['help'])) {
    echo file_get_contents(__DIR__ . '/README.md');
    exit(0);
}

try {
    $directory = Config::resolveDirectory($options['dir'] ?? null, $root);

    // Another version's classes must be registered before any Shippy class loads
    $source = null;

    if (isset($options['ref'])) {
        $source = SourceLoader::fromRef($root, $options['ref']);
    } else if (isset($options['source'])) {
        $source = $options['source'];
    }

    if ($source) {
        SourceLoader::register($source);
    }

    $scenarios = Scenarios::load(__DIR__ . '/scenarios.php');
    $profiles = Config::load($directory);

    $filters = array_merge($list($options['carrier'] ?? null), $list($options['profile'] ?? null));
    $profiles = array_values(array_filter($profiles, fn(Profile $profile) => !$filters || $profile->matches($filters)));

    if (isset($options['list'])) {
        foreach ($profiles as $profile) {
            $missing = $profile->missingSettings();
            $sandboxes ??= require __DIR__ . '/sandboxes.php';
            $status = match (true) {
                $profile->mode !== 'sandbox' => 'disabled, production',
                !isset($sandboxes[$profile->carrier]) => 'disabled, no sandbox URLs in sandboxes.php',
                (bool)$missing => 'missing ' . implode(', ', $missing),
                default => 'ready',
            };
            printf("%-34s %-10s %s\n", $profile->id(), $profile->mode, $status);
        }

        exit(0);
    }

    if (!$profiles) {
        throw new RuntimeException('No profiles match. Run with --list to see them.');
    }

    $operations = $list($options['operation'] ?? null) ?: ['rates', 'tracking'];

    if (isset($options['labels']) && !in_array('labels', $operations, true)) {
        $operations[] = 'labels';
    }

    if ($unknown = array_diff($operations, Runner::OPERATIONS)) {
        throw new RuntimeException('Unknown operation: ' . implode(', ', $unknown));
    }

    $name = date('Y-m-d-His') . (isset($options['name']) ? '-' . preg_replace('/[^\w.-]+/', '-', $options['name']) : '');
    $runDirectory = "{$directory}/runs/{$name}";
    mkdir($runDirectory, 0700, true);

    $head = trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse --short HEAD 2>/dev/null'));
    $dirty = trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain -- src 2>/dev/null')) !== '';

    file_put_contents("{$runDirectory}/meta.json", json_encode([
        'started' => date('c'),
        'source' => $options['ref'] ?? ($source ? 'custom source' : ($head . ($dirty ? ' with uncommitted changes' : ''))),
        'php' => PHP_VERSION,
        'operations' => $operations,
        'profiles' => array_map(fn(Profile $profile) => $profile->id(), $profiles),
        'scenarios' => $list($options['scenario'] ?? null),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);

    $runner = new Runner($scenarios, $runDirectory, !isset($options['no-record']), null, null, $source !== null);
    $results = $runner->run($profiles, $operations, $list($options['scenario'] ?? null));

    echo PHP_EOL, count($results), " results written to {$runDirectory}", PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
