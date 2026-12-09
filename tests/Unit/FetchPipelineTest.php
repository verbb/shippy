<?php
namespace verbb\shippy\tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Psr\Http\Message\ResponseInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use verbb\shippy\carriers\AbstractCarrier;
use verbb\shippy\events\RateEvent;
use verbb\shippy\models\Address;
use verbb\shippy\models\Failure;
use verbb\shippy\models\Request;
use verbb\shippy\models\Response;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\TestCarrier;

class FetchPipelineTest extends TestCase
{
    private FakeTransport $transport;
    private TestCarrier $carrier;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->carrier = new TestCarrier(['httpHandler' => $this->transport->handler()]);
    }

    public function testTrackingKeepsEveryNumbersErrors(): void
    {
        $this->transport->queueJson(['message' => 'Not found'], 404);
        $this->transport->queueJson(['message' => 'Server error'], 500);
        $this->transport->queueJson(['status' => 'delivered']);

        $response = $this->carrier->getTrackingStatus(['AAA111', 'BBB222', 'CCC333']);

        // The response data stays the last number's, as it always has been
        $this->assertSame(['status' => 'delivered'], $response->getResponse());
        $this->assertCount(2, $response->getErrors());
        $this->assertStringStartsWith('404 ', $response->getErrors()[0]);
        $this->assertStringStartsWith('500 ', $response->getErrors()[1]);

        $failures = $response->getFailures();
        $this->assertCount(2, $failures);
        $this->assertSame(['AAA111', 'BBB222'], array_map(fn(Failure $failure) => $failure->getReference(), $failures));
        $this->assertSame(Failure::OPERATION_TRACKING, $failures[0]->getOperation());
    }

    public function testTrackingWithoutErrorsHasNoFailures(): void
    {
        $this->transport->queueJson(['status' => 'in_transit']);

        $response = $this->carrier->getTrackingStatus(['AAA111']);

        $this->assertSame(['status' => 'in_transit'], $response->getResponse());
        $this->assertSame([], $response->getErrors());
        $this->assertSame([], $response->getFailures());
    }

    public function testLabelFilesAreDownloaded(): void
    {
        $this->transport->queue(200, '%PDF-1.4', ['Content-Type' => 'application/pdf']);

        $labelFile = $this->carrier->downloadLabelFile('https://files.carrier.test/label.pdf');

        $this->assertSame('https://files.carrier.test/label.pdf', (string)$this->transport->lastRequest()->getUri());
        $this->assertSame(['content' => '%PDF-1.4', 'contentType' => 'application/pdf'], $labelFile);
    }

    public function testFailedLabelDownloadsReturnFailures(): void
    {
        $this->transport->queue(403, 'Forbidden');

        $labelFile = $this->carrier->downloadLabelFile('https://files.carrier.test/label.pdf');

        $this->assertArrayNotHasKey('content', $labelFile);
        $this->assertCount(1, $labelFile['__failures']);
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $labelFile['__failures'][0]->getCategory());
        $this->assertSame(Failure::OPERATION_LABELS, $labelFile['__failures'][0]->getOperation());
    }

    public function testUnreachableLabelDownloadsReturnFailures(): void
    {
        $this->transport->queueException(new ConnectException('Could not resolve host', new PsrRequest('GET', 'https://files.carrier.test/label.pdf')));

        $labelFile = $this->carrier->downloadLabelFile('https://files.carrier.test/label.pdf');

        $this->assertArrayNotHasKey('content', $labelFile);
        $this->assertSame(Failure::CATEGORY_TRANSPORT, $labelFile['__failures'][0]->getCategory());
    }

    public function testEmptyLabelDownloadsReturnFailures(): void
    {
        $this->transport->queue(200, '');

        $labelFile = $this->carrier->downloadLabelFile('https://files.carrier.test/label.pdf');

        $this->assertArrayNotHasKey('content', $labelFile);
        $this->assertSame(['Test Carrier returned an empty label file.'], $labelFile['__errors']);
        $this->assertSame(Failure::CATEGORY_CARRIER, $labelFile['__failures'][0]->getCategory());
    }

    public function testMergedErrorsKeepBothSidesAndRecordTheReference(): void
    {
        $existing = new Failure(['category' => Failure::CATEGORY_HTTP, 'message' => 'Earlier problem.']);

        $data = $this->carrier->mergeErrors(
            ['id' => 1, '__errors' => ['Earlier problem.'], '__failures' => [$existing]],
            ['__errors' => ['Download failed.']],
            'TRACK123',
        );

        $this->assertSame(1, $data['id']);
        $this->assertSame(['Earlier problem.', 'Download failed.'], $data['__errors']);
        $this->assertCount(2, $data['__failures']);
        $this->assertNull($data['__failures'][0]->getReference());
        $this->assertSame('TRACK123', $data['__failures'][1]->getReference());
        $this->assertSame(Failure::CATEGORY_CARRIER, $data['__failures'][1]->getCategory());
    }

    public function testRequestsGoThroughTheInjectedHandler(): void
    {
        $this->transport->queueJson(['rates' => [['code' => 'express', 'name' => 'Express', 'amount' => '12.50']]]);

        $response = $this->carrier->getRates($this->shipment());

        $request = $this->transport->lastRequest();
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://carrier.test/rates', (string)$request->getUri());
        $this->assertCount(1, $response->getRates());
        $this->assertSame([], $response->getErrors());
        $this->assertSame([], $response->getFailures());
        $this->assertArrayNotHasKey('__failures', $response->getResponse());
    }

    public function testSuccessfulResponsesKeepTheirRealStatusCode(): void
    {
        $this->transport->queueJson(['rates' => []], 201);

        $this->carrier->getRates($this->shipment());

        $this->assertSame(201, $this->carrier->lastStatusCode);
    }

    public function testHttpErrorsKeepTheirErrorStringAndBecomeHttpFailures(): void
    {
        $this->transport->queueJson(['errors' => ['Invalid postcode.']], 422);

        $response = $this->carrier->getRates($this->shipment());

        $errors = $response->getErrors();
        $this->assertCount(2, $errors);
        $this->assertSame('Invalid postcode.', $errors[0]);
        $this->assertStringStartsWith('422 Client error: `GET https://carrier.test/rates`', $errors[1]);

        $failures = $response->getFailures();
        $this->assertCount(2, $failures);

        $this->assertSame(Failure::CATEGORY_CARRIER, $failures[0]->getCategory());
        $this->assertSame('Invalid postcode.', $failures[0]->getMessage());
        $this->assertSame(422, $failures[0]->getStatusCode());

        $this->assertSame(Failure::CATEGORY_HTTP, $failures[1]->getCategory());
        $this->assertSame(422, $failures[1]->getStatusCode());
        $this->assertSame($errors[1], (string)$failures[1]);

        foreach ($failures as $failure) {
            $this->assertSame('TestCarrier', $failure->getCarrier());
            $this->assertSame(Failure::OPERATION_RATES, $failure->getOperation());
        }
    }

    public function testRejectedCredentialsAreAuthenticationFailures(): void
    {
        $this->transport->queueJson(['message' => 'Unauthorized'], 401);

        $failures = $this->carrier->getRates($this->shipment())->getFailures();

        $this->assertCount(1, $failures);
        $this->assertSame(Failure::CATEGORY_AUTHENTICATION, $failures[0]->getCategory());
        $this->assertSame(401, $failures[0]->getStatusCode());
    }

    public function testConnectionErrorsAreTransportFailuresWithoutAStatusCode(): void
    {
        $this->transport->queueException(new ConnectException('Connection timed out', new PsrRequest('GET', 'https://carrier.test/rates')));

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame(['Connection timed out'], $response->getErrors());

        $failures = $response->getFailures();
        $this->assertCount(1, $failures);
        $this->assertSame(Failure::CATEGORY_TRANSPORT, $failures[0]->getCategory());
        $this->assertNull($failures[0]->getStatusCode());
    }

    public function testMalformedResponsesAreParseFailures(): void
    {
        $this->transport->queue(200, '{"rates": [');

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame([], $response->getRates());
        $this->assertCount(1, $response->getErrors());
        $this->assertStringStartsWith('Unable to parse the JSON response', $response->getErrors()[0]);

        $failures = $response->getFailures();
        $this->assertCount(1, $failures);
        $this->assertSame(Failure::CATEGORY_PARSE, $failures[0]->getCategory());
        $this->assertSame(200, $failures[0]->getStatusCode());
    }

    public function testEmptyResponsesAreNotFailures(): void
    {
        $this->transport->queue(204);

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame([], $response->getErrors());
        $this->assertSame([], $response->getFailures());
    }

    public function testExceptionsWhileParsingKeepTheOriginalException(): void
    {
        $this->carrier->throwWhileParsing = true;
        $this->transport->queueJson(['rates' => []]);

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame(['Unexpected rate structure.'], $response->getErrors());

        $failure = $response->getFailures()[0];
        $this->assertSame(Failure::CATEGORY_PARSE, $failure->getCategory());
        $this->assertInstanceOf(RuntimeException::class, $failure->getException());
        $this->assertSame(200, $failure->getStatusCode());
    }

    public function testErrorsAddedAfterTheRequestAreStillReportedOnce(): void
    {
        $this->carrier->errorsAfterFetch = ['Order created without a label.'];
        $this->transport->queueJson(['errors' => ['Invalid postcode.']], 422);

        $response = $this->carrier->getRates($this->shipment());

        $this->assertCount(3, $response->getErrors());

        $messages = array_map(fn(Failure $failure) => (string)$failure, $response->getFailures());
        $this->assertSame($response->getErrors(), $messages);
        $this->assertSame(Failure::CATEGORY_CARRIER, $response->getFailures()[2]->getCategory());
    }

    public function testEventsStillReceiveTheRequestAndProcessedData(): void
    {
        $this->transport->queueJson(['errors' => ['Invalid postcode.']], 422);

        $before = null;
        $after = null;

        $this->carrier->on(AbstractCarrier::EVENT_BEFORE_FETCH_RATES, function(RateEvent $event) use (&$before) {
            $before = $event->getRequest()->getEndpoint();
        });

        $this->carrier->on(AbstractCarrier::EVENT_AFTER_FETCH_RATES, function(RateEvent $event) use (&$after) {
            $after = $event->getData();
        });

        $this->carrier->getRates($this->shipment());

        $this->assertSame('rates', $before);
        $this->assertCount(2, $after['__errors']);
        $this->assertContainsOnlyInstancesOf(Failure::class, $after['__failures']);
    }

    public function testMiddlewareThatReadsTheBodyDoesNotEmptyTheResponse(): void
    {
        // Logging middleware reads the whole body, leaving the stream at its end
        $stack = new HandlerStack(new MockHandler([
            new PsrResponse(200, [], json_encode(['rates' => [['code' => 'express', 'name' => 'Express', 'amount' => '12.50']]])),
        ]));

        $stack->push(Middleware::mapResponse(function(ResponseInterface $response) {
            (string)$response->getBody();

            return $response;
        }));

        $carrier = new TestCarrier(['httpHandler' => $stack]);

        $this->assertCount(1, $carrier->getRates($this->shipment())->getRates());
    }

    public function testCustomRequestsWithAStatusButNoResponseAreHttpFailures(): void
    {
        $carrier = new class extends TestCarrier {
            protected function request(Request $request): ?Response
            {
                return new Response(['statusCode' => 400, 'errorMessage' => 'Bad request']);
            }
        };

        $response = $carrier->getRates($this->shipment());

        $this->assertSame(['400 Bad request'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_HTTP, $response->getFailures()[0]->getCategory());
        $this->assertSame(400, $response->getFailures()[0]->getStatusCode());
    }

    public function testRequestErrorsAreKeptWhenTheirResponseCannotBeProcessed(): void
    {
        $this->carrier->throwWhileParsing = true;
        $this->transport->queueException(new ConnectException('Connection timed out', new PsrRequest('GET', 'https://carrier.test/rates')));

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame(['Connection timed out', 'Unexpected rate structure.'], $response->getErrors());

        $failures = $response->getFailures();
        $this->assertSame(Failure::CATEGORY_TRANSPORT, $failures[0]->getCategory());
        $this->assertSame(Failure::CATEGORY_PARSE, $failures[1]->getCategory());
        $this->assertNull($failures[1]->getStatusCode());
    }

    public function testReturningNothingAfterASuccessfulRequestIsReported(): void
    {
        $this->carrier->returnNothing = true;
        $this->transport->queueJson(['rates' => []]);

        $response = $this->carrier->getRates($this->shipment());

        $this->assertSame(['Test Carrier returned null instead of an array when processing its response.'], $response->getErrors());
        $this->assertSame(Failure::CATEGORY_UNKNOWN, $response->getFailures()[0]->getCategory());
    }

    public function testReturningNothingAfterAFailedRequestReportsTheRequestError(): void
    {
        $this->carrier->returnNothing = true;
        $this->transport->queueJson(['message' => 'Unavailable'], 503);

        $failures = $this->carrier->getRates($this->shipment())->getFailures();

        $this->assertCount(1, $failures);
        $this->assertSame(Failure::CATEGORY_HTTP, $failures[0]->getCategory());
        $this->assertSame(503, $failures[0]->getStatusCode());
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address(['postalCode' => '3000', 'countryCode' => 'AU']),
            'to' => new Address(['postalCode' => '2000', 'countryCode' => 'AU']),
        ]);
    }
}
