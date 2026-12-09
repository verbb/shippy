<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use verbb\shippy\exceptions\InvalidRequestException;
use verbb\shippy\exceptions\UnsupportedLabelFormatException;
use verbb\shippy\models\Failure;
use verbb\shippy\models\RateResponse;

class FailureTest extends TestCase
{
    public function testHttpFailuresReadAsTheirStatusAndMessage(): void
    {
        $failure = new Failure(['category' => Failure::CATEGORY_HTTP, 'message' => 'Bad Request', 'statusCode' => 400]);
        $this->assertSame('400 Bad Request', (string)$failure);

        $failure = new Failure(['category' => Failure::CATEGORY_CARRIER, 'message' => 'Invalid postcode.', 'statusCode' => 400]);
        $this->assertSame('Invalid postcode.', (string)$failure);
    }

    public function testExceptionsAreCategorised(): void
    {
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, Failure::fromException(new InvalidRequestException('Missing key'))->getCategory());
        $this->assertSame(Failure::CATEGORY_CONFIGURATION, Failure::fromException(new UnsupportedLabelFormatException('No ZPL'))->getCategory());
        $this->assertSame(Failure::CATEGORY_UNKNOWN, Failure::fromException(new RuntimeException('Boom'))->getCategory());
    }

    public function testErrorsWithoutFailuresBecomeCarrierFailures(): void
    {
        $response = new RateResponse([
            'response' => [
                '__errors' => ['Invalid postcode.'],
            ],
        ]);

        $failures = $response->getFailures();

        $this->assertSame([], $response->getResponse());
        $this->assertCount(1, $failures);
        $this->assertSame(Failure::CATEGORY_CARRIER, $failures[0]->getCategory());
        $this->assertSame('Invalid postcode.', $failures[0]->getMessage());
    }

    public function testGroupedErrorsKeepTheirCarrier(): void
    {
        $failures = Failure::reconcile([], ['ups' => ['Invalid account.'], 'fedex' => ['Timeout.']]);

        $this->assertSame(['ups', 'fedex'], array_map(fn(Failure $failure) => $failure->getCarrier(), $failures));
    }

    public function testMatchingErrorsAreNotDuplicated(): void
    {
        $http = new Failure(['category' => Failure::CATEGORY_HTTP, 'message' => 'Bad Request', 'statusCode' => 400]);

        $failures = Failure::reconcile([$http], ['400 Bad Request', '400 Bad Request']);

        $this->assertCount(2, $failures);
        $this->assertSame($http, $failures[0]);
        $this->assertSame(Failure::CATEGORY_CARRIER, $failures[1]->getCategory());
    }

    public function testFailuresSerializeWithoutTheirException(): void
    {
        $failure = Failure::fromException(new RuntimeException('Boom'), ['carrier' => 'ups']);

        $data = json_decode(json_encode($failure), true);
        $this->assertSame(['class' => RuntimeException::class, 'message' => 'Boom'], $data['exception']);

        $restored = unserialize(serialize($failure));
        $this->assertSame('Boom', $restored->getMessage());
        $this->assertNull($restored->getException());
    }
}
