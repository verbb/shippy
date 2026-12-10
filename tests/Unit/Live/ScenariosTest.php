<?php
namespace verbb\shippy\tests\Unit\Live;

use PHPUnit\Framework\TestCase;
use verbb\shippy\tests\Live\Support\Config;
use verbb\shippy\tests\Live\Support\Scenarios;

class ScenariosTest extends TestCase
{
    private Scenarios $scenarios;

    protected function setUp(): void
    {
        $this->scenarios = Scenarios::load(dirname(__DIR__, 2) . '/Live/scenarios.php');
    }

    public function testScenariosAreDomesticOrInternationalFromTheOrigin(): void
    {
        $all = $this->scenarios->all('au-melbourne');

        $this->assertArrayHasKey('domestic-au-sydney-small', $all);
        $this->assertArrayHasKey('intl-nz-auckland-small', $all);
        $this->assertArrayNotHasKey('domestic-au-melbourne-small', $all);
    }

    public function testGroupsAndGlobsSelectScenarios(): void
    {
        $quick = array_keys($this->scenarios->select('au-melbourne', ['quick']));

        $this->assertSame(['domestic-au-sydney-small', 'domestic-au-darwin-small', 'domestic-au-hobart-small'], $quick);
        $this->assertSame(['intl-gb-london-heavy'], array_keys($this->scenarios->select('au-melbourne', ['intl-gb-london-heavy'])));
    }

    public function testEveryCarrierHasAnOrigin(): void
    {
        foreach (glob(dirname(__DIR__, 3) . '/src/carriers/*.php') as $file) {
            $class = 'verbb\\shippy\\carriers\\' . basename($file, '.php');

            if (!class_exists($class) || (new \ReflectionClass($class))->isAbstract() || str_ends_with($class, 'Rates')) {
                continue;
            }

            $profile = Config::profiles([basename($file, '.php') => ['default' => []]])[0];

            $this->assertNotEmpty($this->scenarios->origin($profile), $class);
        }
    }
}
