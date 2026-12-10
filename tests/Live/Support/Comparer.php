<?php
namespace verbb\shippy\tests\Live\Support;

/**
 * Lists what changed between two runs: rates added, removed or repriced, and changed errors and failures.
 */
class Comparer
{
    public static function loadRun(string $directory): array
    {
        $results = [];

        foreach (glob(rtrim($directory, '/') . '/results/*.json') ?: [] as $file) {
            $results[basename($file, '.json')] = json_decode((string)file_get_contents($file), true);
        }

        return $results;
    }

    /**
     * @return string[] One line for each difference
     */
    public static function compare(array $before, array $after): array
    {
        $lines = [];

        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $a = $before[$key] ?? null;
            $b = $after[$key] ?? null;
            $name = str_replace('--', ' ', $key);

            if (!$a || !$b) {
                $lines[] = $a ? "{$name}: only in the first run" : "{$name}: only in the second run";

                continue;
            }

            $changes = array_merge(
                self::compareRates($a['rates'] ?? [], $b['rates'] ?? []),
                self::compareList('tracking', array_map('json_encode', $a['tracking'] ?? []), array_map('json_encode', $b['tracking'] ?? [])),
                self::compareList('label', array_map(fn($label) => $label['labelMime'] ?? '', $a['labels'] ?? []), array_map(fn($label) => $label['labelMime'] ?? '', $b['labels'] ?? [])),
                self::compareList('error', self::flatten($a['errors'] ?? []), self::flatten($b['errors'] ?? [])),
                self::compareList('failure', self::failureKeys($a), self::failureKeys($b)),
                self::compareList('exception', isset($a['exception']) ? [$a['exception']['class'] . ': ' . $a['exception']['message']] : [], isset($b['exception']) ? [$b['exception']['class'] . ': ' . $b['exception']['message']] : []),
            );

            foreach ($changes as $change) {
                $lines[] = "{$name}: {$change}";
            }
        }

        return $lines;
    }

    private static function compareRates(array $before, array $after): array
    {
        // A code returned more than once lists every price, so collapsing duplicates shows as a change
        $index = function(array $rates) {
            $prices = [];

            foreach ($rates as $rate) {
                $prices[(string)$rate['serviceCode']][] = trim(($rate['rate'] ?? '') . ' ' . ($rate['currency'] ?? ''));
            }

            return array_map(fn(array $list) => count($list) > 1 ? implode(' | ', $list) . ' (' . count($list) . ' rates)' : $list[0], $prices);
        };

        $a = $index($before);
        $b = $index($after);
        $changes = [];

        foreach ($a + $b as $code => $unused) {
            if (!isset($b[$code])) {
                $changes[] = "rate {$code} removed (was {$a[$code]})";
            } else if (!isset($a[$code])) {
                $changes[] = "rate {$code} added ({$b[$code]})";
            } else if ($a[$code] !== $b[$code]) {
                $changes[] = "rate {$code} {$a[$code]} → {$b[$code]}";
            }
        }

        return $changes;
    }

    private static function compareList(string $label, array $before, array $after): array
    {
        $changes = [];

        foreach (array_diff($before, $after) as $item) {
            $changes[] = "{$label} gone: {$item}";
        }

        foreach (array_diff($after, $before) as $item) {
            $changes[] = "{$label} new: {$item}";
        }

        return $changes;
    }

    /**
     * Shipment errors are grouped by carrier, and carriers can return nested ones.
     */
    private static function flatten(array $items): array
    {
        $flat = [];

        array_walk_recursive($items, function($item) use (&$flat) {
            $flat[] = preg_replace('/\s+/', ' ', trim((string)$item));
        });

        return $flat;
    }

    private static function failureKeys(array $result): array
    {
        return array_map(fn($failure) => trim(($failure['category'] ?? '') . ' ' . ($failure['statusCode'] ?? '')), $result['failures'] ?? []);
    }
}
