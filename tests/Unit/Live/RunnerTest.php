<?php
namespace verbb\shippy\tests\Unit\Live;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use verbb\shippy\tests\Live\Support\Config;
use verbb\shippy\tests\Live\Support\Runner;
use verbb\shippy\tests\Live\Support\Scenarios;
use verbb\shippy\tests\Support\TestCarrier;

class RunnerTest extends TestCase
{
    private string $directory;
    private array $output = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/shippy-live-run-' . uniqid();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->directory)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }

            rmdir($this->directory);
        }
    }

    public function testResultsAndRedactedRecordingsAreWritten(): void
    {
        $handler = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['rates' => [['code' => 'express', 'name' => 'Express', 'amount' => '12.50']], 'account' => 'acct-secret-1'])),
            new Response(500, [], 'Server error for acct-secret-1'),
        ]);

        $profiles = Config::profiles([
            'TestCarrier' => [
                'sandbox' => [
                    'class' => TestCarrier::class,
                    'from' => 'au-melbourne',
                    'settings' => ['handle' => 'acct-secret-1'],
                    'required' => [],
                    'scenarios' => ['domestic-au-sydney-small', 'domestic-au-hobart-small'],
                ],
            ],
        ]);

        $runner = new Runner(Scenarios::load(dirname(__DIR__, 2) . '/Live/scenarios.php'), $this->directory, true, function($line) {
            $this->output[] = $line;
        }, $handler, false, ['TestCarrier' => ['https://carrier.test/']]);

        $results = $runner->run($profiles, ['rates']);

        $this->assertCount(2, $results);
        $this->assertSame('12.50', $results[0]['rates'][0]['rate']);
        $this->assertSame('http', $results[1]['failures'][0]['category']);

        $recording = file_get_contents("{$this->directory}/recordings/TestCarrier--sandbox--rates--domestic-au-sydney-small.json");
        $this->assertStringNotContainsString('acct-secret-1', $recording);
        $this->assertStringContainsString('[REDACTED]', $recording);
        $this->assertFileExists("{$this->directory}/results/TestCarrier--sandbox--rates--domestic-au-hobart-small.json");
        $this->assertStringNotContainsString('acct-secret-1', implode("\n", $this->output));
    }

    public function testRequestsOutsideTheSandboxAreBlocked(): void
    {
        $handler = new MockHandler([new Response(200, [], '{}')]);

        $profiles = Config::profiles([
            'TestCarrier' => [
                'sandbox' => ['class' => TestCarrier::class, 'from' => 'au-melbourne', 'required' => [], 'scenarios' => ['domestic-au-sydney-small']],
            ],
        ]);

        $runner = new Runner(Scenarios::load(dirname(__DIR__, 2) . '/Live/scenarios.php'), $this->directory, true, function($line) {
            $this->output[] = $line;
        }, $handler, false, ['TestCarrier' => ['https://sandbox.carrier.test/']]);

        $results = $runner->run($profiles, ['rates']);

        $this->assertSame('transport', $results[0]['failures'][0]['category']);
        $this->assertStringContainsString('Blocked by the live-test guard', $results[0]['failures'][0]['message']);
        $this->assertCount(1, $handler, 'The blocked request was never sent');
    }

    public function testLabelsAreSkippedForOtherVersions(): void
    {
        $profiles = Config::profiles([
            'TestCarrier' => [
                'sandbox' => ['class' => TestCarrier::class, 'from' => 'au-melbourne', 'labels' => ['serviceCode' => 'express']],
            ],
        ]);

        $runner = new Runner(Scenarios::load(dirname(__DIR__, 2) . '/Live/scenarios.php'), $this->directory, true, function($line) {
            $this->output[] = $line;
        }, new MockHandler([]), true);

        $this->assertSame([], $runner->run($profiles, ['labels']));
        $this->assertStringContainsString('older versions may bill', implode("\n", $this->output));
    }

    public function testProductionProfilesNeverRun(): void
    {
        $profiles = Config::profiles([
            'TestCarrier' => [
                'production' => ['class' => TestCarrier::class, 'mode' => 'production', 'from' => 'au-melbourne', 'labels' => ['serviceCode' => 'express']],
            ],
        ]);

        $runner = new Runner(Scenarios::load(dirname(__DIR__, 2) . '/Live/scenarios.php'), $this->directory, true, function($line) {
            $this->output[] = $line;
        }, new MockHandler([]));

        $this->assertSame([['profile' => 'TestCarrier/production', 'skipped' => 'production']], $runner->run($profiles, ['rates', 'labels']));
        $this->assertStringContainsString('only run against sandboxes', implode("\n", $this->output));
    }
}
