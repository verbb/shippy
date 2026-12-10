<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\USPS;
use verbb\shippy\events\LabelEvent;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * USPS requests and USPS's own response examples, checked against the OpenAPI specs from developers.usps.com:
 * Domestic Prices 3.4.32, International Prices 3.3.12, Payments 3.1.20, Domestic Labels 3.9.19,
 * International Labels 3.4.2 and Tracking 3.2.9 (`usps/*.json`).
 */
class USPSSpecTest extends TestCase
{
    use SpecAssertions;

    private const SOURCE = 'https://developers.usps.com/apis';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRateRequestsMatchTheSpec(): void
    {
        $domestic = $this->spec('domestic-prices.json');
        $international = $this->spec('international-prices.json');

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => []]);
        $this->carrier()->getRates($this->shipment('US'));
        $this->assertRequestMatchesSpec($domestic, $this->transport->lastRequest());

        $this->queueToken();
        $this->transport->queueJson(['rateOptions' => []]);
        $this->carrier()->getRates($this->shipment('CA'));
        $this->assertRequestMatchesSpec($international, $this->transport->lastRequest());
    }

    public function testRateResponseExamplesAreParsed(): void
    {
        $this->queueToken();
        $this->spec('domestic-prices.json')->queueExample($this->transport, 'post', '/base-rates-list/search', 200);
        $response = $this->carrier()->getRates($this->shipment('US'));

        $this->assertSame([], $response->getErrors());
        $this->assertNotEmpty($response->getRates());

        foreach ($response->getRates() as $rate) {
            $this->assertMatchesRegularExpression('/^[A-Z_]+__[A-Z0-9]+$/', $rate->getServiceCode());
            $this->assertGreaterThan(0, (float)$rate->getRate());
        }

        $this->queueToken();
        $this->spec('international-prices.json')->queueExample($this->transport, 'post', '/base-rates-list/search', 200);
        $response = $this->carrier()->getRates($this->shipment('CA'));

        $this->assertSame([], $response->getErrors());
        $this->assertNotEmpty($response->getRates());
    }

    public function testLabelRequestsMatchTheSpec(): void
    {
        $payments = $this->spec('payments.json');

        foreach (['US' => 'labels.json', 'CA' => 'international-labels.json'] as $country => $file) {
            $carrier = $this->carrier();

            // Shippy doesn't build customs forms yet, so international labels need one added in the event
            if ($country !== 'US') {
                $this->addCustomsFormInEvent($carrier);
            }

            $this->queueToken();
            $payments->queueExample($this->transport, 'post', '/payment-authorization', 200);
            $this->transport->queueJson(['error' => ['code' => '400', 'message' => 'Stop after the request']], 400);

            $carrier->getLabels($this->shipment($country), new Rate(['carrier' => $carrier, 'serviceCode' => $country === 'US' ? 'USPS_GROUND_ADVANTAGE__SP' : 'PRIORITY_MAIL_INTERNATIONAL__SP']));
            [, $payment, $label] = array_slice($this->transport->requests(), -3);

            $this->assertRequestMatchesSpec($payments, $payment);
            $this->assertRequestMatchesSpec($this->spec($file), $label, $this->knownLabelMismatches($country));
        }
    }

    public function testTrackRequestMatchesTheSpec(): void
    {
        $this->queueToken();
        $this->transport->queueJson([['trackingNumber' => '9400100000000000000001', 'statusCategory' => 'Delivered', 'trackingEvents' => []]]);
        $this->carrier()->getTrackingStatus(['9400100000000000000001', '9400100000000000000002']);

        $this->assertRequestMatchesSpec($this->spec('tracking-v3r2.json'), $this->transport->lastRequest());
    }

    /**
     * Label requests Shippy sends today that the spec doesn't allow, listed so new mismatches fail and fixed ones
     * can be removed. International customs is a separate project.
     */
    private function knownLabelMismatches(string $country): array
    {
        if ($country === 'US') {
            return [];
        }

        return [
            // The spec is too strict. `InternationalPackageDescription` extends `PackageDescription`, which defines
            // these fields, but its second `allOf` branch sets `additionalProperties: false` without listing them,
            // while also requiring `length`, `width`, `height` and `weight`. USPS's own "3.0 International Label"
            // example (USPS/api-examples Postman collection) sends all six.
            '$.packageDescription.weightUOM: is not allowed.',
            '$.packageDescription.dimensionsUOM: is not allowed.',
            '$.packageDescription.length: is not allowed.',
            '$.packageDescription.width: is not allowed.',
            '$.packageDescription.height: is not allowed.',
            '$.packageDescription.weight: is not allowed.',
        ];
    }

    private function addCustomsFormInEvent(USPS $carrier): void
    {
        $carrier->on(USPS::EVENT_BEFORE_FETCH_LABELS, function(LabelEvent $event) {
            $payload = $event->getRequest()->getPayload();
            $payload['json']['customsForm'] = [
                'customsContentType' => 'MERCHANDISE',
                'AESITN' => 'NO EEI 30.37(a)',
                'contents' => [
                    ['itemDescription' => 'Cotton T-shirt', 'itemQuantity' => 1, 'itemTotalValue' => 25, 'itemTotalWeight' => 2, 'countryofOrigin' => 'US'],
                ],
            ];

            $event->getRequest()->setPayload($payload);
        });
    }

    private function spec(string $file): Spec
    {
        return Spec::load('usps/' . $file, self::SOURCE);
    }

    private function carrier(): USPS
    {
        return new USPS([
            'clientId' => uniqid('usps-spec-', true),
            'clientSecret' => 'test-secret',
            'accountNumber' => '1000000000',
            'customerRegistrationId' => '12345678',
            'mailerId' => '900000000',
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function queueToken(): void
    {
        $this->transport->queueJson(['access_token' => 'test-token', 'token_type' => 'Bearer', 'expires_in' => 28799]);
    }

    private function shipment(string $countryCode): Shipment
    {
        $to = $countryCode === 'US'
            ? new Address(['firstName' => 'Jane', 'lastName' => 'Customer', 'phone' => '2025550100', 'email' => 'jane@example.com', 'street1' => '1600 Pennsylvania Ave NW', 'city' => 'Washington', 'stateProvince' => 'DC', 'postalCode' => '20500', 'countryCode' => 'US'])
            : new Address(['firstName' => 'Jane', 'lastName' => 'Customer', 'phone' => '6135550100', 'email' => 'jane@example.com', 'street1' => '111 Wellington St', 'city' => 'Ottawa', 'stateProvince' => 'ON', 'postalCode' => 'K1A 0A9', 'countryCode' => $countryCode]);

        return new Shipment([
            'from' => new Address(['firstName' => 'Store', 'lastName' => 'Owner', 'companyName' => 'Acme', 'phone' => '2025550199', 'email' => 'store@example.com', 'street1' => '475 L Enfant Plz SW', 'city' => 'Washington', 'stateProvince' => 'DC', 'postalCode' => '20260', 'countryCode' => 'US']),
            'to' => $to,
            'packages' => [
                new Package(['length' => '10', 'width' => '8', 'height' => '4', 'weight' => '2', 'price' => '25', 'dimensionUnit' => 'in', 'weightUnit' => 'lb']),
            ],
        ]);
    }
}
