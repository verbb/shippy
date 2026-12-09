<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use verbb\shippy\carriers\NewZealandPost;
use verbb\shippy\tests\Support\FakeTransport;

class NewZealandPostTest extends TestCase
{
    public function testLabelDownloadsSendTheBearerToken(): void
    {
        $transport = new FakeTransport();

        // Access tokens are cached per client ID, so use a unique one to consume the queued token
        $carrier = new NewZealandPost([
            'clientId' => uniqid('nzpost-test-', true),
            'clientSecret' => 'secret',
            'accountNumber' => '123456',
            'httpHandler' => $transport->handler(),
        ]);

        $transport->queueJson(['access_token' => 'nz-token', 'token_type' => 'Bearer', 'expires_in' => 86399]);
        $transport->queue(200, '%PDF-1.4');

        // Called directly, as `getLabels()` waits five seconds before checking the label status
        $download = new ReflectionMethod(NewZealandPost::class, '_getLabelData');
        $download->setAccessible(true);
        $labelData = $download->invoke($carrier, 'https://api.uat.nzpost.co.nz/parcellabel/v3/labels/8MCD12345/consignment');

        $request = $transport->lastRequest();
        $this->assertSame('https://api.uat.nzpost.co.nz/parcellabel/v3/labels/8MCD12345/consignment', (string)$request->getUri());
        $this->assertSame('Bearer nz-token', $request->getHeaderLine('Authorization'));
        $this->assertSame(base64_encode('%PDF-1.4'), $labelData);
    }
}
