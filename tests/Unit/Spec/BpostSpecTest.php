<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\Bpost;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\PickupPoint;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\XsdSchema;

/**
 * bpost Shipping Manager orders, checked against bpost's v5 order schema from its XSD and XML examples download. The
 * schema's four files are saved as `bpost/xsd0.xsd` (the order), `xsd1.xsd` (common), `xsd2.xsd` (national) and
 * `xsd3.xsd` (international). bpost's example product configuration is saved as
 * `bpost/product-configuration-example.xml`.
 *
 * The label responses aren't checked, since bpost's label schema doesn't match the responses its manual shows.
 */
class BpostSpecTest extends TestCase
{
    private const SOURCE = 'https://bpost.freshdesk.com/support/solutions/articles/4000037653';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testOrdersMatchTheSchema(): void
    {
        $xsd = $this->schema();
        $carrier = $this->carrier();

        $destinations = [
            'BE' => [],
            'FR' => ['countryCode' => 'FR', 'street1' => '5 Rue de Lobau', 'city' => 'Paris', 'postalCode' => '75004'],
            'US' => ['countryCode' => 'US', 'street1' => '350 5th Avenue', 'city' => 'New York', 'postalCode' => '10118', 'stateProvince' => 'NY', 'companyName' => 'Shippy Test Inc'],
        ];

        foreach ($destinations as $country => $to) {
            foreach (array_keys(Bpost::getServiceCodes()) as $serviceCode) {
                $options = [
                    'pickupPoint' => $this->pickupPoint($serviceCode),
                    'signed' => true,
                    'insured' => 2,
                    'infoDistributed' => true,
                ];

                if ($country === 'US') {
                    $options['parcelContents'] = [
                        ['numberOfItemType' => 2, 'valueOfItem' => 18000, 'itemDescription' => 'Jeans', 'nettoWeight' => 800, 'hsTariffCode' => '62034990', 'originOfGoods' => 'IT'],
                        ['numberOfItemType' => 1, 'valueOfItem' => 2500, 'itemDescription' => 'Books', 'nettoWeight' => 450, 'hsTariffCode' => '490199', 'originOfGoods' => 'BE'],
                    ];
                }

                $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');

                $response = $carrier->getLabels($this->shipment($to), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options);

                $this->assertSame([], $response->getErrors(), "{$country} {$serviceCode}");
                $this->assertSame([], $this->validateOrder($xsd), "{$country} {$serviceCode}");
            }
        }
    }

    public function testOrderOptionsMatchTheSchema(): void
    {
        $xsd = $this->schema();
        $carrier = $this->carrier(['costCenter' => 'Webshop', 'language' => 'NL']);

        $optionSets = [
            'BPACK_24H_PRO' => [
                'infoNextDay' => ['mobilePhone' => '0470123456'],
                'infoReminder' => true,
                'keepMeInformed' => ['emailAddress' => 'jan@example.com'],
                'saturdayDelivery' => true,
                'automaticSecondPresentation' => true,
                'fragile' => true,
                'insured' => true,
                'cod' => ['amount' => 12.5, 'iban' => 'BE68 5390 0754 7034', 'bic' => 'GEBABEBB'],
                'requestedDeliveryDate' => new \DateTime('2026-12-14'),
                'remark' => 'Leave with the neighbour',
                'additionalCustomerReference' => 'Shop 2',
            ],
            'BPACK_XL' => ['insured' => 3],
            'BPACK_WORLD_EXPRESS_PRO' => [
                'customsInfo' => ['shipmentType' => 'GIFT', 'parcelReturnInstructions' => 'ABANDONED', 'privateAddress' => false, 'amtPostagePaidByAddresse' => 0],
            ],
        ];

        foreach ($optionSets as $serviceCode => $options) {
            $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');

            $response = $carrier->getLabels($this->shipment(), new Rate(['carrier' => $carrier, 'serviceCode' => $serviceCode]), $options);

            $this->assertSame([], $response->getErrors(), $serviceCode);
            $this->assertSame([], $this->validateOrder($xsd), $serviceCode);
        }

        // A sender with no street is left out, so bpost prints the sender set in Shipping Manager
        $this->transport->queue(201)->queueFixture('bpost/label-pdf.xml');

        $shipment = $this->shipment();
        $shipment->setFrom(new Address(['countryCode' => 'BE']));
        $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'BPACK_24H_BUSINESS']));

        $this->assertSame([], $this->validateOrder($xsd));
        $this->assertStringNotContainsString('sender', $this->orderBody());
    }

    public function testProductNamesAreBpostProducts(): void
    {
        $path = Spec::locateFile('bpost/product-configuration-example.xml');

        if ($path === null) {
            throw Spec::missing('bpost/product-configuration-example.xml', self::SOURCE);
        }

        // bpost's example isn't well-formed XML, since an option name has unescaped quotes, so the names are read as text
        preg_match_all('/<product name="([^"]+)"/', (string)file_get_contents($path), $matches);
        $products = $matches[1];

        // bpost's example account doesn't have bpack XL or bpack@bpost international, which its manual lists
        foreach (['BPACK_24H_PRO', 'BPACK_24H_BUSINESS', 'BPACK_AT_BPOST', 'BPACK_247', 'BPACK_EUROPE_BUSINESS', 'BPACK_WORLD_BUSINESS', 'BPACK_WORLD_EXPRESS_PRO'] as $serviceCode) {
            $this->assertContains(substr(Bpost::getServiceCodes()[$serviceCode], 6), $products, $serviceCode);
        }
    }

    /**
     * The last order's schema errors. libxml before 2.9.13 rejects valid addresses against bpost's email pattern, so
     * those errors are ignored there.
     */
    private function validateOrder(XsdSchema $xsd): array
    {
        $errors = $xsd->validateXml($this->orderBody(), 'order');

        if (LIBXML_VERSION < 20913) {
            $errors = array_values(array_filter($errors, fn(string $error) => !str_contains($error, '}emailAddress\'')));
        }

        return $errors;
    }

    private function orderBody(): string
    {
        foreach (array_reverse($this->transport->requests()) as $request) {
            if ($request->getMethod() === 'POST') {
                return (string)$request->getBody();
            }
        }

        return '';
    }

    private function schema(): XsdSchema
    {
        return XsdSchema::load('bpost', self::SOURCE);
    }

    private function carrier(array $config = []): Bpost
    {
        return new Bpost(array_replace([
            'accountId' => '123456',
            'passphrase' => 'shm-passphrase',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function pickupPoint(string $serviceCode): ?PickupPoint
    {
        return match ($serviceCode) {
            'BPACK_AT_BPOST' => new PickupPoint([
                'id' => '100003',
                'name' => 'Dagbladhandel Het Park',
                'address' => ['street1' => 'Koningsstraat 101 bus 2', 'postalCode' => '1000', 'city' => 'Brussel', 'countryCode' => 'BE'],
            ]),
            'BPACK_247' => new PickupPoint([
                'id' => '042599',
                'name' => 'Pakjesautomaat Wetstraat',
                'type' => PickupPoint::TYPE_LOCKER,
                'address' => ['street1' => 'Wetstraat 20-22', 'postalCode' => '1000', 'city' => 'Brussel', 'countryCode' => 'BE'],
            ]),
            'BPACK_AT_BPOST_INTERNATIONAL' => new PickupPoint([
                'id' => '34439',
                'name' => 'Ars Informatique',
                'address' => ['street1' => 'Rue Mauconseil 38', 'postalCode' => '75001', 'city' => 'Paris', 'countryCode' => 'FR'],
            ]),
            default => null,
        };
    }

    private function shipment(array $to = []): Shipment
    {
        return new Shipment([
            'currency' => 'EUR',
            'from' => new Address([
                'companyName' => 'Shippy Test BV',
                'email' => 'shop@example.com',
                'phone' => '+32 3 123 45 67',
                'street1' => 'Kerkstraat 12 bus 3',
                'city' => 'Antwerpen',
                'postalCode' => '2000',
                'countryCode' => 'BE',
            ]),
            'to' => new Address(array_replace([
                'firstName' => 'Jan',
                'lastName' => 'Peeters',
                'email' => 'jan@example.com',
                'phone' => '+32 470 12 34 56',
                'street1' => 'Rue de la Loi 16',
                'street2' => 'Appartement Zuid',
                'city' => 'Bruxelles',
                'postalCode' => '1000',
                'countryCode' => 'BE',
            ], $to)),
            'packages' => [
                new Package(['weight' => '1.25', 'length' => '30', 'width' => '20', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm', 'reference' => 'ORDER-1001-1', 'description' => 'Books', 'price' => '45.50']),
                new Package(['weight' => '750', 'length' => '200', 'width' => '150', 'height' => '100', 'weightUnit' => 'g', 'dimensionUnit' => 'mm']),
            ],
        ]);
    }
}
