<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\AramexAustralia;
use verbb\shippy\carriers\AramexNewZealand;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;

class AramexTest extends TestCase
{
    public static function carrierProvider(): array
    {
        return [
            'Australia' => [AramexAustralia::class],
            'New Zealand' => [AramexNewZealand::class],
        ];
    }

    /**
     * @dataProvider carrierProvider
     */
    public function testFailedLabelDownloadsAreReportedInsteadOfReturnedAsLabels(string $carrierClass): void
    {
        $transport = new FakeTransport();

        // Access tokens are cached per client ID, so use a unique one to consume the queued token
        $carrier = new $carrierClass([
            'clientId' => uniqid('aramex-test-', true),
            'clientSecret' => 'secret',
            'httpHandler' => $transport->handler(),
        ]);

        $transport->queueJson(['access_token' => 'token', 'expires_in' => 3600, 'token_type' => 'Bearer']);
        $transport->queueJson(['data' => ['conId' => 4321, 'items' => [['label' => 'MP0012345678']]]]);
        $transport->queueJson(['errors' => [['code' => 'NotFound', 'message' => 'Consignment labels not found.']]], 404);

        $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => 'P']));

        $this->assertSame([], $response->getLabels());
        $this->assertCount(1, $response->getErrors());
        $this->assertStringStartsWith('404 Client error', $response->getErrors()[0]);
        $this->assertSame(Failure::CATEGORY_HTTP, $response->getFailures()[0]->getCategory());
        $this->assertSame(4321, $response->getResponse()['data']['conId']);
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address(['street1' => '1 Main St', 'city' => 'Melbourne', 'stateProvince' => 'VIC', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'phone' => '0400000000', 'street1' => '1 High St', 'city' => 'Sydney', 'stateProvince' => 'NSW', 'postalCode' => '2000', 'countryCode' => 'AU']),
            'packages' => [
                new Package(['weight' => '2', 'width' => '10', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
