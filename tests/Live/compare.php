<?php
/**
 * Lists what changed between two live-test runs.
 *
 *   php tests/Live/compare.php <first run folder> <second run folder>
 *
 * A run can also be named by its folder name inside SHIPPY_LIVE_DIR/runs.
 */

use verbb\shippy\tests\Live\Support\Comparer;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $first, $second] = $argv + [null, null, null];

if (!$first || !$second) {
    fwrite(STDERR, "Usage: php tests/Live/compare.php <first run> <second run>\n");
    exit(1);
}

$resolve = function(string $run): string {
    if (is_dir($run)) {
        return $run;
    }

    $directory = getenv('SHIPPY_LIVE_DIR');

    return $directory && is_dir("{$directory}/runs/{$run}") ? "{$directory}/runs/{$run}" : $run;
};

$before = Comparer::loadRun($resolve($first));
$after = Comparer::loadRun($resolve($second));

if (!$before || !$after) {
    fwrite(STDERR, "Both runs need a results folder.\n");
    exit(1);
}

$lines = Comparer::compare($before, $after);

echo $lines ? implode(PHP_EOL, $lines) . PHP_EOL : "No differences in rates, tracking, labels, errors or failures.\n";
echo PHP_EOL, count($before), ' and ', count($after), ' results compared, ', count($lines), " differences.\n";
