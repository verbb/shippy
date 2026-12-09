<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\Aramex;
use verbb\shippy\carriers\RoyalMail;
use verbb\shippy\carriers\UPS;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\TestCarrier;

class CarrierTest extends TestCase
{
    public function testInstanceCapabilitiesFollowTheStaticFlagsByDefault(): void
    {
        $ups = new UPS();
        $this->assertTrue($ups->canFetchRates());
        $this->assertTrue($ups->canFetchTrackingStatus());
        $this->assertTrue($ups->canCreateLabels());
        $this->assertSame(UPS::getSupportedLabelFormats(), $ups->getAvailableLabelFormats());

        $aramex = new Aramex();
        $this->assertFalse($aramex->canCreateLabels());
        $this->assertSame([], $aramex->getAvailableLabelFormats());
    }

    public function testRoyalMailOnlyCreatesLabelsWithClickAndDrop(): void
    {
        $carrier = new RoyalMail();
        $this->assertFalse($carrier->canCreateLabels());
        $this->assertSame([], $carrier->getAvailableLabelFormats());

        $carrier->setUseClickAndDropLabels(true);
        $this->assertFalse($carrier->canCreateLabels());

        $carrier->setClickAndDropApiKey('key');
        $this->assertTrue($carrier->canCreateLabels());
        $this->assertSame(RoyalMail::getSupportedLabelFormats(), $carrier->getAvailableLabelFormats());
    }

    public function testHandlesDefaultToTheClassName(): void
    {
        $this->assertSame('UPS', (new UPS())->getHandle());
        $this->assertSame('ups-contract', (new UPS(['handle' => 'ups-contract']))->getHandle());
    }

    public function testInjectedHandlersAreNotSerialized(): void
    {
        $carrier = new TestCarrier(['handle' => 'retail', 'httpHandler' => (new FakeTransport())->handler()]);

        $this->assertArrayNotHasKey('httpHandler', $carrier->toArray());

        $restored = unserialize(serialize($carrier));
        $this->assertSame('retail', $restored->getHandle());
        $this->assertNull($restored->getHttpHandler());
    }

    public function testCarriersBuildHttpClientsThroughTheInjectableHelper(): void
    {
        // Clients built directly would bypass an injected handler and reach the network
        foreach (glob(dirname(__DIR__, 2) . '/src/carriers/*.php') as $file) {
            if (basename($file) === 'AbstractCarrier.php') {
                continue;
            }

            $this->assertStringNotContainsString('new HttpClient(', file_get_contents($file), basename($file));
        }
    }
}
