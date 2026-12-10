<?php
namespace verbb\shippy\tests\Live\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Utils;
use Psr\Http\Message\RequestInterface;
use Throwable;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\ResourceResponse;
use verbb\shippy\models\Shipment;

/**
 * Runs carrier profiles against real carrier APIs and writes what came back.
 */
class Runner
{
    public const OPERATIONS = ['rates', 'tracking', 'labels'];

    /** @var callable */
    private $output;

    public function __construct(
        private Scenarios $scenarios,
        private string $runDirectory,
        private bool $record = true,
        ?callable $output = null,
        private $handler = null,
        private bool $otherSource = false,
        private ?array $sandboxes = null,
    ) {
        $this->output = $output ?? fn(string $line) => print($line . PHP_EOL);
        $this->sandboxes ??= require dirname(__DIR__) . '/sandboxes.php';
    }

    /**
     * @param Profile[] $profiles
     */
    public function run(array $profiles, array $operations, array $scenarioPatterns = []): array
    {
        $summary = [];

        foreach ($profiles as $profile) {
            // Live tests never touch production. Its labels are billed, and its rates and tracking aren't needed
            if ($profile->mode !== 'sandbox') {
                $this->line(sprintf('%-34s skipped, live tests only run against sandboxes', $profile->id()));
                $summary[] = ['profile' => $profile->id(), 'skipped' => 'production'];

                continue;
            }

            if ($missing = $profile->missingSettings()) {
                $this->line(sprintf('%-34s skipped, missing %s', $profile->id(), implode(', ', $missing)));
                $summary[] = ['profile' => $profile->id(), 'skipped' => 'missing ' . implode(', ', $missing)];

                continue;
            }

            $origin = $this->scenarios->origin($profile);
            $selected = $this->scenarios->select($origin, $scenarioPatterns ?: $profile->scenarios);

            $this->line('');
            $this->line(sprintf('%s (%s, from %s)', $profile->id(), $profile->mode, $origin));

            if (in_array('rates', $operations, true)) {
                foreach ($selected as $name => $scenario) {
                    $summary[] = $this->rates($profile, $origin, $name, $scenario);
                }
            }

            if (in_array('tracking', $operations, true)) {
                $summary[] = $this->tracking($profile);
            }

            if (in_array('labels', $operations, true)) {
                foreach ($this->labelScenarios($profile, $origin, $selected) as $name => $scenario) {
                    $summary[] = $this->labels($profile, $origin, $name, $scenario);
                }
            }
        }

        return array_values(array_filter($summary));
    }

    private function rates(Profile $profile, string $origin, string $name, array $scenario): array
    {
        $recorder = new Recorder($this->guard($profile));
        $started = microtime(true);

        try {
            $carrier = $this->carrier($profile, $recorder);
            $response = $this->shipment($origin, $scenario)->addCarrier($carrier)->getRates();
        } catch (Throwable $exception) {
            return $this->write($profile, 'rates', $name, $recorder, $started, ['exception' => $this->exception($exception)]);
        }

        $rates = array_map(fn(Rate $rate) => [
            'serviceCode' => $rate->getServiceCode(),
            'serviceName' => $rate->getServiceName(),
            'rate' => $rate->getRate(),
            'currency' => $rate->getCurrency(),
            'deliveryDays' => $rate->getDeliveryDays(),
        ], $response->getRates());

        return $this->write($profile, 'rates', $name, $recorder, $started, ['rates' => $rates] + $this->problems($response));
    }

    private function tracking(Profile $profile): ?array
    {
        if (!$profile->trackingNumbers) {
            return null;
        }

        $recorder = new Recorder($this->guard($profile));
        $started = microtime(true);

        try {
            $carrier = $this->carrier($profile, $recorder);
            $response = $carrier->getTrackingStatus($profile->trackingNumbers);
        } catch (Throwable $exception) {
            return $this->write($profile, 'tracking', 'numbers', $recorder, $started, ['exception' => $this->exception($exception)]);
        }

        $tracking = array_map(fn($tracking) => [
            'trackingNumber' => $tracking->getTrackingNumber(),
            'status' => $tracking->getStatus(),
            'statusDetail' => $tracking->getStatusDetail(),
            'estimatedDelivery' => $tracking->getEstimatedDelivery()?->format('c'),
            'details' => count($tracking->getDetails()),
            'errors' => $tracking->getErrors(),
        ], $response?->getTracking() ?? []);

        return $this->write($profile, 'tracking', 'numbers', $recorder, $started, ['tracking' => $tracking] + ($response ? $this->problems($response) : []));
    }

    private function labelScenarios(Profile $profile, string $origin, array $selected): array
    {
        if (!$profile->labels) {
            $this->line('  labels: no `labels` settings in this profile');

            return [];
        }

        if (!$profile->labelsAreSafe()) {
            $this->line('  labels: skipped, this sandbox could bill them');

            return [];
        }

        // Older versions may send sandbox labels to production, as USPS did before 1.5.0
        if ($this->otherSource) {
            $this->line('  labels: skipped for --ref and --source, because older versions may bill sandbox labels');

            return [];
        }

        $patterns = (array)($profile->labels['scenarios'] ?? ['domestic-*-small']);

        return array_slice($this->scenarios->select($origin, $patterns), 0, (int)($profile->labels['limit'] ?? 3), true);
    }

    private function labels(Profile $profile, string $origin, string $name, array $scenario): array
    {
        $recorder = new Recorder($this->guard($profile));
        $started = microtime(true);

        try {
            $carrier = $this->carrier($profile, $recorder);
            $shipment = $this->shipment($origin, $scenario)->addCarrier($carrier);
            $rates = $shipment->getRates();
            $serviceCode = $profile->labels['serviceCode'] ?? null;

            $rate = current(array_filter($rates->getRates(), fn(Rate $rate) => $serviceCode === null || (string)$rate->getServiceCode() === (string)$serviceCode))
                ?: ($serviceCode !== null ? new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]) : null);

            if (!$rate) {
                return $this->write($profile, 'labels', $name, $recorder, $started, ['skipped' => 'no rate to create a label for'] + $this->problems($rates));
            }

            $response = $shipment->getLabels($rate, $profile->labels['options'] ?? []);
        } catch (Throwable $exception) {
            return $this->write($profile, 'labels', $name, $recorder, $started, ['exception' => $this->exception($exception)]);
        }

        $labels = array_map(fn($label) => [
            'trackingNumber' => $label->getTrackingNumber(),
            'labelId' => $label->getLabelId(),
            'labelMime' => $label->getLabelMime(),
            'labelBytes' => strlen(base64_decode($label->getLabelData() ?: '')),
        ], $response->getLabels());

        return $this->write($profile, 'labels', $name, $recorder, $started, ['serviceCode' => $rate->getServiceCode(), 'labels' => $labels] + $this->problems($response));
    }

    /**
     * Sends a request only when its URL is one of the carrier's sandbox URLs, so live tests can't reach production.
     */
    private function guard(Profile $profile): callable
    {
        $allowed = $this->sandboxes[$profile->carrier] ?? [];
        $handler = $this->handler ?? Utils::chooseHandler();

        return function(RequestInterface $request, array $options) use ($allowed, $handler, $profile) {
            $url = (string)$request->getUri();

            foreach ($allowed as $prefix) {
                if (str_starts_with($url, $prefix)) {
                    return $handler($request, $options);
                }
            }

            $where = $request->getUri()->getScheme() . '://' . $request->getUri()->getHost() . $request->getUri()->getPath();

            return Create::rejectionFor(new ConnectException("Blocked by the live-test guard: {$where} isn’t a sandbox URL for {$profile->carrier} in tests/Live/sandboxes.php.", $request));
        };
    }

    private function carrier(Profile $profile, Recorder $recorder): object
    {
        $class = $profile->class;
        $carrier = new $class($profile->settings);
        $carrier->setIsProduction($profile->mode === 'production');
        $carrier->setHttpHandler($recorder->handler());

        return $carrier;
    }

    private function shipment(string $origin, array $scenario): Shipment
    {
        $from = $this->scenarios->address($origin);

        return new Shipment([
            'from' => new Address($from),
            'to' => new Address($this->scenarios->address($scenario['to'])),
            'currency' => $this->scenarios->currency($from['countryCode']),
            'packages' => array_map(fn(array $package) => new Package($package + ['weightUnit' => 'kg', 'dimensionUnit' => 'cm']), $this->scenarios->packages($scenario['packages'])),
        ]);
    }

    private function problems(ResourceResponse $response): array
    {
        // Versions before 1.4.0 only report error strings
        if (!method_exists($response, 'getFailures')) {
            return ['errors' => $response->getErrors()];
        }

        return [
            'errors' => $response->getErrors(),
            'failures' => array_map(fn(Failure $failure) => array_filter([
                'category' => $failure->getCategory(),
                'operation' => $failure->getOperation(),
                'statusCode' => $failure->getStatusCode(),
                'code' => $failure->getCode(),
                'reference' => method_exists($failure, 'getReference') ? $failure->getReference() : null,
                'message' => $failure->getMessage(),
            ], fn($value) => $value !== null), $response->getFailures()),
        ];
    }

    private function exception(Throwable $exception): array
    {
        return ['class' => get_class($exception), 'message' => $exception->getMessage(), 'at' => basename($exception->getFile()) . ':' . $exception->getLine()];
    }

    private function write(Profile $profile, string $operation, string $name, Recorder $recorder, float $started, array $result): array
    {
        $redactor = new Redactor($profile->secrets);
        $key = sprintf('%s--%s--%s--%s', $profile->carrier, $profile->name, $operation, $name);

        $result = [
            'profile' => $profile->id(),
            'mode' => $profile->mode,
            'operation' => $operation,
            'scenario' => $name,
            'requests' => $recorder->count(),
            'milliseconds' => (int)round((microtime(true) - $started) * 1000),
        ] + $result;

        // Carrier messages can quote credentials back
        $result = json_decode($redactor->text(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), true);

        $this->save("results/{$key}.json", $result);

        if ($this->record && $recorder->count()) {
            $this->save("recordings/{$key}.json", $recorder->export($redactor));
        }

        $this->line('  ' . $this->describe($result));

        return $result;
    }

    private function describe(array $result): string
    {
        $label = str_pad("{$result['operation']} {$result['scenario']}", 44);

        if (isset($result['exception'])) {
            return "{$label} EXCEPTION {$result['exception']['class']}: {$result['exception']['message']}";
        }

        $parts = [];

        if (isset($result['rates'])) {
            $prices = array_map(fn($rate) => "{$rate['serviceCode']} {$rate['rate']}", array_slice($result['rates'], 0, 4));
            $parts[] = count($result['rates']) . ' rates' . ($prices ? ' (' . implode(', ', $prices) . (count($result['rates']) > 4 ? ', …' : '') . ')' : '');
        }

        if (isset($result['tracking'])) {
            $parts[] = implode(', ', array_map(fn($tracking) => "{$tracking['trackingNumber']} {$tracking['status']}", $result['tracking'])) ?: 'no tracking';
        }

        if (isset($result['labels'])) {
            $parts[] = count($result['labels']) . ' labels';
        }

        if (isset($result['skipped'])) {
            $parts[] = "skipped, {$result['skipped']}";
        }

        if ($failures = $result['failures'] ?? []) {
            $categories = array_count_values(array_column($failures, 'category'));
            $parts[] = 'failures: ' . implode(', ', array_map(fn($category, $count) => $count > 1 ? "{$category} ×{$count}" : $category, array_keys($categories), $categories));
            $parts[] = '“' . $this->shorten((string)$failures[0]['message']) . '”';
        }

        return $label . implode('  ', $parts) . "  {$result['milliseconds']} ms";
    }

    private function shorten(string $text): string
    {
        $text = preg_replace('/\s+/', ' ', $text);

        return strlen($text) > 90 ? substr($text, 0, 89) . '…' : $text;
    }

    private function save(string $path, array $data): void
    {
        $file = "{$this->runDirectory}/{$path}";

        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }

        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
    }

    private function line(string $line): void
    {
        ($this->output)($line);
    }
}
