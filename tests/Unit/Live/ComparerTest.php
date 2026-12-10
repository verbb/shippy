<?php
namespace verbb\shippy\tests\Unit\Live;

use PHPUnit\Framework\TestCase;
use verbb\shippy\tests\Live\Support\Comparer;

class ComparerTest extends TestCase
{
    public function testChangedRatesErrorsAndFailuresAreListed(): void
    {
        $before = [
            'AustraliaPost--pac--rates--domestic-au-sydney-small' => [
                'rates' => [['serviceCode' => 'AUS_PARCEL_REGULAR', 'rate' => '10.95', 'currency' => 'AUD'], ['serviceCode' => 'AUS_PARCEL_EXPRESS', 'rate' => '14.20', 'currency' => 'AUD']],
                'errors' => [],
                'failures' => [],
            ],
            'AustraliaPost--pac--rates--intl-gb-london-small' => ['rates' => [], 'errors' => ['404 Not Found'], 'failures' => [['category' => 'http', 'statusCode' => 404]]],
        ];

        $after = [
            'AustraliaPost--pac--rates--domestic-au-sydney-small' => [
                'rates' => [['serviceCode' => 'AUS_PARCEL_REGULAR', 'rate' => '11.30', 'currency' => 'AUD'], ['serviceCode' => 'AUS_PARCEL_COURIER', 'rate' => '30.00', 'currency' => 'AUD']],
                'errors' => [],
                'failures' => [],
            ],
            'AustraliaPost--pac--rates--intl-gb-london-small' => ['rates' => [['serviceCode' => 'INT_PARCEL_STD_OWN_PACKAGING', 'rate' => '41.00', 'currency' => 'AUD']], 'errors' => [], 'failures' => []],
        ];

        $this->assertSame([
            'AustraliaPost pac rates domestic-au-sydney-small: rate AUS_PARCEL_REGULAR 10.95 AUD → 11.30 AUD',
            'AustraliaPost pac rates domestic-au-sydney-small: rate AUS_PARCEL_EXPRESS removed (was 14.20 AUD)',
            'AustraliaPost pac rates domestic-au-sydney-small: rate AUS_PARCEL_COURIER added (30.00 AUD)',
            'AustraliaPost pac rates intl-gb-london-small: rate INT_PARCEL_STD_OWN_PACKAGING added (41.00 AUD)',
            'AustraliaPost pac rates intl-gb-london-small: error gone: 404 Not Found',
            'AustraliaPost pac rates intl-gb-london-small: failure gone: http 404',
        ], Comparer::compare($before, $after));
    }

    public function testErrorsGroupedByCarrierAreCompared(): void
    {
        $before = ['USPS--sandbox--rates--intl-au-sydney-oversize' => ['errors' => ['USPS' => ['400 Bad Request', 'Too heavy']]]];
        $after = ['USPS--sandbox--rates--intl-au-sydney-oversize' => ['errors' => ['USPS' => ['400 Bad Request']]]];

        $this->assertSame(['USPS sandbox rates intl-au-sydney-oversize: error gone: Too heavy'], Comparer::compare($before, $after));
    }

    public function testDuplicateRatesShowEveryPrice(): void
    {
        $before = ['USPS--sandbox--rates--domestic-us-honolulu-heavy' => ['rates' => [['serviceCode' => 'PRIORITY_MAIL', 'rate' => '32.65'], ['serviceCode' => 'PRIORITY_MAIL', 'rate' => '36.6']]]];
        $after = ['USPS--sandbox--rates--domestic-us-honolulu-heavy' => ['rates' => [['serviceCode' => 'PRIORITY_MAIL', 'rate' => '32.65']]]];

        $this->assertSame(['USPS sandbox rates domestic-us-honolulu-heavy: rate PRIORITY_MAIL 32.65 | 36.6 (2 rates) → 32.65'], Comparer::compare($before, $after));
    }

    public function testIdenticalRunsHaveNoDifferences(): void
    {
        $run = ['USPS--sandbox--tracking--numbers' => ['tracking' => [['trackingNumber' => '9400', 'status' => 'delivered']], 'errors' => []]];

        $this->assertSame([], Comparer::compare($run, $run));
    }
}
