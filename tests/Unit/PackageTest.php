<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\models\Package;

class PackageTest extends TestCase
{
    public function testMissingAndBlankDimensionsUseTheMinimumValue(): void
    {
        $package = new Package(['width' => '', 'length' => ' ']);

        $this->assertSame('0.01', $package->getWeight());
        $this->assertSame('0.01', $package->getWidth());
        $this->assertSame('0.01', $package->getLength());
        $this->assertSame('0.001', $package->getHeight(3));
        $this->assertSame('0', $package->getPrice());
    }

    public function testNumericValuesAreRounded(): void
    {
        $package = new Package(['weight' => ' 1.236', 'price' => '1e1']);

        $this->assertSame('1.24', $package->getWeight());
        $this->assertSame('10', $package->getPrice());
    }

    public function testNonNumericValuesAreReportedClearly(): void
    {
        $package = new Package(['weight' => '0,5']);

        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('The package weight “0,5” isn’t a number.');

        $package->getWeight();
    }
}
