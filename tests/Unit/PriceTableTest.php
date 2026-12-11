<?php
namespace verbb\shippy\tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use verbb\shippy\carriers\Colissimo;
use verbb\shippy\carriers\PostNL;
use verbb\shippy\carriers\RoyalMail;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Package;
use verbb\shippy\models\PriceTable;
use verbb\shippy\models\PriceTableRow;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\TestCarrier;

class PriceTableTest extends TestCase
{
    private const ROWS = [
        ['service' => 'standard', 'countries' => 'domestic', 'maxWeight' => 2, 'price' => 5],
        ['service' => 'standard', 'countries' => 'domestic', 'maxWeight' => 10, 'price' => 9, 'extraWeightPrice' => 1.5],
        ['service' => 'standard', 'countries' => 'AT, BE FR', 'maxWeight' => 5, 'price' => 14],
        ['service' => 'locker', 'countries' => ['de'], 'maxWeight' => 25, 'price' => 3.95],
    ];

    public function testRowsParseCountryListsAndTheDomesticShortcut(): void
    {
        $row = new PriceTableRow(['service' => 'standard', 'countries' => 'at;Domestic | be  fr,DE', 'maxWeight' => '2,5', 'price' => '4,90']);

        $this->assertSame(['AT', PriceTable::DOMESTIC, 'BE', 'FR', 'DE'], $row->getCountries());
        $this->assertSame(2.5, $row->getMaxWeight());
        $this->assertSame(4.9, $row->getPrice());
        $this->assertNull($row->getExtraWeightPrice());

        $this->assertTrue($row->matchesDestination('fr'));
        $this->assertTrue($row->matchesDestination('NL', 'NL'));
        $this->assertFalse($row->matchesDestination('NL', 'DE'));
        $this->assertFalse($row->matchesDestination('NL'));
    }

    public function testExtraWeightIsChargedPerStartedUnitAboveTheMaximum(): void
    {
        $row = new PriceTableRow(['service' => 'standard', 'countries' => 'DE', 'maxWeight' => 10, 'price' => 9, 'extraWeightPrice' => 1.5]);

        $this->assertSame(9.0, $row->getPriceForWeight(10));
        $this->assertSame(10.5, $row->getPriceForWeight(10.2));
        $this->assertSame(12.0, $row->getPriceForWeight(12));
        $this->assertSame(9.0, $row->getPriceForWeight(10.0000000001));

        $capped = new PriceTableRow(['service' => 'standard', 'countries' => 'DE', 'maxWeight' => 10, 'price' => 9]);
        $this->assertNull($capped->getPriceForWeight(10.2));
    }

    public function testEachPackageIsPricedAtTheCheapestRowThatCoversIt(): void
    {
        $table = new PriceTable(['currency' => 'eur', 'rows' => self::ROWS]);
        $shipment = $this->shipment('DE', 'DE', [1.5, 12.2]);

        $rate = $table->getRate($shipment, new TestCarrier(), 'standard');

        // 5 for the 1.5 kg package, and 9 plus three started extra kilograms for the 12.2 kg package
        $this->assertSame('18.5', $rate->getRate());
        $this->assertSame('EUR', $rate->getCurrency());
        $this->assertSame('Standard', $rate->getServiceName());
        $this->assertSame('standard', $rate->getServiceCode());
    }

    public function testPackagesAreConvertedToTheTablesWeightUnit(): void
    {
        $table = new PriceTable(['rows' => self::ROWS]);
        $shipment = $this->shipment('DE', 'DE', []);

        $shipment->addPackage(new Package([
            'length' => '20', 'width' => '15', 'height' => '10', 'weight' => '1800', 'price' => '10',
            'dimensionUnit' => 'cm', 'weightUnit' => 'g',
        ]));

        $this->assertSame('5', $table->getRate($shipment, new TestCarrier(), 'standard')->getRate());
    }

    public function testServicesThatCantCarryEveryPackageHaveNoRate(): void
    {
        $table = new PriceTable(['rows' => self::ROWS]);

        // The 6 kg package is over the 5 kg limit to France
        $this->assertNull($table->getRate($this->shipment('DE', 'FR', [1, 6]), new TestCarrier(), 'standard'));

        // No row covers the Netherlands
        $this->assertNull($table->getRate($this->shipment('DE', 'NL', [1]), new TestCarrier(), 'standard'));

        $rates = $table->getRates($this->shipment('DE', 'DE', [1]), new TestCarrier(), 'EUR');

        $this->assertSame(['standard', 'locker'], array_map(fn($rate) => $rate->getServiceCode(), $rates));
        $this->assertSame('EUR', $rates[0]->getCurrency());
    }

    public function testInvalidRowsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('“DEU” isn’t a two-letter country code');

        new PriceTable(['rows' => [['service' => 'standard', 'countries' => 'DEU', 'maxWeight' => 2, 'price' => 5]]]);
    }

    public function testNonNumericPricesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('price must be a number');

        new PriceTableRow(['price' => '€5']);
    }

    public function testCsvRoundTrips(): void
    {
        $table = new PriceTable(['rows' => self::ROWS]);
        $csv = $table->toCsv();

        $this->assertStringStartsWith("service,countries,maxWeight,price,extraWeightPrice\n", $csv);
        $this->assertStringContainsString("standard,domestic,10,9,1.5\n", $csv);
        $this->assertStringContainsString("standard,\"AT BE FR\",5,14,\n", $csv);

        $imported = PriceTable::fromCsv($csv, ['currency' => 'EUR']);

        $this->assertSame('EUR', $imported->getCurrency());
        $this->assertEquals($table->getRows(), $imported->getRows());
    }

    public function testCsvFromSpreadsheetsIsRead(): void
    {
        // Semicolons, decimal commas, a byte order mark, friendly headers in another order and a blank last line
        $csv = "\xEF\xBB\xBFPrice;Max Weight;Service;Country;Notes\r\n4,90;2;standard;DE AT;home\r\n;;;;\r\n";

        $table = PriceTable::fromCsv($csv);

        $this->assertCount(1, $table->getRows());
        $this->assertSame(4.9, $table->getRows()[0]->getPrice());
        $this->assertSame(['DE', 'AT'], $table->getRows()[0]->getCountries());
    }

    public function testCsvErrorsNameTheLine(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Line 3: The price table row for “standard” needs a maximum weight above zero.');

        PriceTable::fromCsv("service,countries,maxWeight,price\nstandard,DE,2,5\nstandard,DE,0,5\n");
    }

    public function testCsvWithoutTheRequiredColumnsIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('needs the maxWeight, price columns');

        PriceTable::fromCsv("service,countries\nstandard,DE\n");
    }

    public function testCarriersWithoutATableReportAConfigurationFailure(): void
    {
        $response = (new TestCarrier())->priceTableRates($this->shipment('DE', 'DE', [1]));

        $this->assertSame([], $response->getRates());
        $this->assertSame(['Test Carrier has no public prices, so it needs a price table for rates.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, $response->getFailures()[0]->getCategory());
        $this->assertSame(Failure::OPERATION_RATES, $response->getFailures()[0]->getOperation());
    }

    public function testCarriersOnlyRateTheServicesTheyList(): void
    {
        $carrier = new TestCarrier(['priceTable' => ['rows' => [
            ['service' => 'standard', 'countries' => 'DE', 'maxWeight' => 5, 'price' => 5],
            ['service' => 'express', 'countries' => 'DE', 'maxWeight' => 5, 'price' => 9],
        ]]]);

        $rates = $carrier->priceTableRates($this->shipment('DE', 'DE', [1]))->getRates();

        $this->assertSame(['standard'], array_map(fn($rate) => $rate->getServiceCode(), $rates));
    }

    public function testCarriersAcceptATableAsConfig(): void
    {
        $carrier = new TestCarrier(['priceTable' => ['currency' => 'EUR', 'rows' => self::ROWS]]);

        $this->assertInstanceOf(PriceTable::class, $carrier->getPriceTable());
        $this->assertCount(2, $carrier->priceTableRates($this->shipment('DE', 'DE', [1]), 'GBP')->getRates());
    }

    public function testStaticCarriersUseATableInPlaceOfListPrices(): void
    {
        $table = ['rows' => [
            ['service' => 'tracked-24', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 3.1],
            ['service' => 'pakket', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 4.2],
            ['service' => 'france', 'countries' => 'domestic', 'maxWeight' => 20, 'price' => 5.3],
        ]];

        $cases = [
            [new RoyalMail(['priceTable' => $table]), 'GB', 'tracked-24', '3.1', 'GBP'],
            [new PostNL(['priceTable' => $table]), 'NL', 'pakket', '4.2', 'EUR'],
            [new Colissimo(['priceTable' => $table]), 'FR', 'france', '5.3', 'EUR'],
        ];

        foreach ($cases as [$carrier, $countryCode, $serviceCode, $price, $currency]) {
            $rates = $carrier->getRates($this->shipment($countryCode, $countryCode, [1]))->getRates();

            $this->assertCount(1, $rates, $carrier::getName());
            $this->assertSame($serviceCode, $rates[0]->getServiceCode());
            $this->assertSame($price, $rates[0]->getRate());
            $this->assertSame($currency, $rates[0]->getCurrency());
        }
    }

    private function shipment(string $from, string $to, array $weights): Shipment
    {
        $shipment = new Shipment([
            'from' => new Address(['countryCode' => $from]),
            'to' => new Address(['countryCode' => $to]),
        ]);

        foreach ($weights as $weight) {
            $shipment->addPackage(new Package([
                'length' => '20', 'width' => '15', 'height' => '10', 'weight' => (string)$weight, 'price' => '10',
                'dimensionUnit' => 'cm', 'weightUnit' => 'kg',
            ]));
        }

        return $shipment;
    }
}
