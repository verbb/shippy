<?php
namespace verbb\shippy\tests\Unit\Spec;

use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\DHLExpress;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Rate;
use verbb\shippy\models\Shipment;
use verbb\shippy\models\Tracking;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\Spec;
use verbb\shippy\tests\Support\SpecAssertions;

/**
 * DHL Express requests and DHL's own response examples, checked against the MyDHL API spec
 * (`dhl-express/mydhl-api.json`, version 3.4.1) and the Shipment Tracking - Unified spec
 * (`dhl-express/tracking-unified.json`, version 1.5.8), both from developer.dhl.com.
 */
class DHLExpressSpecTest extends TestCase
{
    use SpecAssertions;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testRateRequestsMatchTheSpec(): void
    {
        $spec = $this->myDhl();
        $carrier = $this->carrier();

        foreach ([$this->international(), $this->domestic(), $this->withoutPostcode()] as $shipment) {
            $this->transport->queueJson(['products' => []]);
            $carrier->getRates($shipment);

            $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
        }
    }

    public function testRateResponseExampleIsParsed(): void
    {
        $spec = $this->myDhl();
        $carrier = $this->carrier();
        $spec->queueExample($this->transport, 'post', '/rates', 200);

        $response = $carrier->getRates($this->international());
        $rates = $response->getRates();

        $this->assertCount(1, $rates);
        $this->assertSame('P', $rates[0]->getServiceCode());
        $this->assertSame('EXPRESS WORLDWIDE NONDOC', $rates[0]->getServiceName());
        $this->assertSame(157.95, (float)$rates[0]->getRate());
        $this->assertSame('GBP', $rates[0]->getCurrency());
        $this->assertSame([], $response->getErrors());
    }

    public function testRateErrorExampleIsReported(): void
    {
        $spec = $this->myDhl();
        $carrier = $this->carrier();
        $spec->queueExample($this->transport, 'post', '/rates', 400);

        $response = $carrier->getRates($this->international());

        $this->assertSame([], $response->getRates());
        $this->assertCount(1, $response->getFailures());
        $this->assertSame(400, $response->getFailures()[0]->getStatusCode());
    }

    public function testLabelRequestsMatchTheSpec(): void
    {
        $spec = $this->myDhl();
        $carrier = $this->carrier();

        foreach ([$this->international(), $this->domestic(), $this->withoutPostcode()] as $shipment) {
            $this->transport->queueJson(['shipmentTrackingNumber' => '1234567890', 'documents' => []], 201);
            $carrier->getLabels($shipment, new Rate(['carrier' => $carrier, 'serviceCode' => 'P']));

            $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());
        }
    }

    public function testLabelResponseExamplesAreParsed(): void
    {
        $spec = $this->myDhl();
        $carrier = $this->carrier();

        foreach ($spec->responseExamples('post', '/shipments', 201) as $name => $example) {
            if (!isset($example->shipmentTrackingNumber)) {
                continue;
            }

            $spec->queueExample($this->transport, 'post', '/shipments', 201, $name);
            $response = $carrier->getLabels($this->international(), new Rate(['carrier' => $carrier, 'serviceCode' => 'P']));
            $labels = $response->getLabels();

            // One label for each label document, such as one per piece, or one without documents
            $labelDocuments = array_values(array_filter($example->documents ?? [], fn($document) => $document->typeCode === 'label'));

            $this->assertCount(max(1, count($labelDocuments)), $labels, $name);

            foreach ($labelDocuments as $index => $labelDocument) {
                $this->assertSame($example->shipmentTrackingNumber, $labels[$index]->getTrackingNumber(), $name);
                $this->assertSame($labelDocument->content, $labels[$index]->getLabelData(), $name);
                $this->assertSame('application/pdf', $labels[$index]->getLabelMime(), $name);
            }

            $this->assertSame([], $response->getErrors(), $name);
        }
    }

    public function testLabelValidationErrorExampleIsReported(): void
    {
        $spec = $this->myDhl();
        $carrier = $this->carrier();
        $spec->queueExample($this->transport, 'post', '/shipments', 422);

        $response = $carrier->getLabels($this->international(), new Rate(['carrier' => $carrier, 'serviceCode' => 'P']));

        $this->assertSame([], $response->getLabels());
        $this->assertSame(422, $response->getFailures()[0]->getStatusCode());
    }

    public function testMyDhlTrackingRequestMatchesTheSpec(): void
    {
        $spec = $this->myDhl();
        $carrier = $this->carrier();

        // The `/shipments/{shipmentTrackingNumber}/tracking` example has the same schema as `/tracking`
        $spec->queueExample($this->transport, 'get', '/shipments/{shipmentTrackingNumber}/tracking', 200);
        $response = $carrier->getTrackingStatus(['1234567890', '1234567891']);

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());

        $tracking = $response->getTracking();
        $this->assertSame(Tracking::STATUS_DELIVERED, $tracking[0]->getStatus());
        $this->assertCount(13, $tracking[0]->getDetails());
        $this->assertSame('AUCKLAND-NZ', $tracking[0]->getDetails()[0]->getLocation());
        $this->assertSame(Tracking::STATUS_NOT_FOUND, $tracking[1]->getStatus());
    }

    public function testMyDhlTrackingNotFoundExampleIsReported(): void
    {
        $spec = $this->myDhl();
        $carrier = $this->carrier();
        $spec->queueExample($this->transport, 'get', '/tracking', 404);

        $response = $carrier->getTrackingStatus(['1234567890']);

        $this->assertSame(Tracking::STATUS_NOT_FOUND, $response->getTracking()[0]->getStatus());
        $this->assertSame(404, $response->getFailures()[0]->getStatusCode());
    }

    public function testUnifiedTrackingRequestMatchesTheSpec(): void
    {
        $spec = Spec::load('dhl-express/tracking-unified.json', 'https://developer.dhl.com/api-reference/shipment-tracking');
        $carrier = $this->carrier(['clientId' => 'unified-key']);

        $spec->queueExample($this->transport, 'get', '/shipments', 200);
        $tracking = $carrier->getTrackingStatus(['GMDBD8E9CCE94842E495B7'])->getTracking();

        $this->assertRequestMatchesSpec($spec, $this->transport->lastRequest());

        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking[0]->getStatus());
        $this->assertSame('ARRIVED AT CUSTOMS', $tracking[0]->getStatusDetail());
        $this->assertCount(8, $tracking[0]->getDetails());
        $this->assertSame('ARRIVED AT CUSTOMS', $tracking[0]->getDetails()[0]->getDescription());
        $this->assertSame(Tracking::STATUS_IN_TRANSIT, $tracking[0]->getDetails()[0]->getStatus());
    }


    // Private Methods
    // =========================================================================

    private function myDhl(): Spec
    {
        return Spec::load('dhl-express/mydhl-api.json', 'https://developer.dhl.com/api-reference/dhl-express-mydhl-api');
    }

    private function carrier(array $config = []): DHLExpress
    {
        return new DHLExpress(array_merge([
            'username' => 'test-key',
            'password' => 'test-secret',
            'accountNumber' => '123456789',
            'httpHandler' => $this->transport->handler(),
        ], $config));
    }

    private function international(): Shipment
    {
        return new Shipment([
            'from' => new Address(['companyName' => 'Acme Pty Ltd', 'firstName' => 'Sam', 'lastName' => 'Seller', 'email' => 'shop@example.com', 'phone' => '0390000000', 'street1' => '1 Main St', 'street2' => 'Level 2', 'city' => 'Melbourne', 'stateProvince' => 'VIC', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['firstName' => 'Jane', 'lastName' => 'Buyer', 'email' => 'jane@example.com', 'phone' => '+44 20 7946 0000', 'street1' => '1 High St', 'city' => 'London', 'postalCode' => 'SW1A 1AA', 'countryCode' => 'GB']),
            'packages' => [
                new Package(['weight' => '1.4', 'width' => '10.5', 'length' => '20', 'height' => '5', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
                new Package(['weight' => '0.25', 'width' => '10', 'length' => '15', 'height' => '2', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }

    private function domestic(): Shipment
    {
        return new Shipment([
            'from' => new Address(['companyName' => 'Acme Pty Ltd', 'phone' => '0390000000', 'street1' => '1 Main St', 'city' => 'Melbourne', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['firstName' => 'Jo', 'lastName' => 'Buyer', 'phone' => '0400000000', 'street1' => '1 George St', 'city' => 'Sydney', 'postalCode' => '2000', 'countryCode' => 'AU']),
            'packages' => [
                new Package(['weight' => '3', 'width' => '30', 'length' => '40', 'height' => '20', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }

    private function withoutPostcode(): Shipment
    {
        return new Shipment([
            'from' => new Address(['companyName' => 'Acme Pty Ltd', 'phone' => '0390000000', 'street1' => '1 Main St', 'city' => 'Melbourne', 'postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['companyName' => 'Harbour Trading', 'phone' => '+852 2000 0000', 'street1' => '1 Queen\'s Road Central', 'city' => 'Hong Kong', 'countryCode' => 'HK']),
            'packages' => [
                new Package(['weight' => '0.5', 'width' => '10', 'length' => '10', 'height' => '10', 'weightUnit' => 'kg', 'dimensionUnit' => 'cm']),
            ],
        ]);
    }
}
