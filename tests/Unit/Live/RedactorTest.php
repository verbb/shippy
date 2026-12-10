<?php
namespace verbb\shippy\tests\Unit\Live;

use PHPUnit\Framework\TestCase;
use verbb\shippy\tests\Live\Support\Redactor;

class RedactorTest extends TestCase
{
    public function testKnownSecretsAreRemovedFromText(): void
    {
        $redactor = new Redactor(['live-secret-123', 'ab']);

        $this->assertSame('key=[REDACTED] ab', $redactor->text('key=live-secret-123 ab'));
    }

    public function testSensitiveHeadersAreRemoved(): void
    {
        $headers = (new Redactor())->headers([
            'Authorization' => ['Bearer abc.def'],
            'X-Api-Key' => ['k1'],
            'Account-Number' => ['123'],
            'Content-Type' => ['application/json'],
        ]);

        $this->assertSame(['[REDACTED]'], $headers['Authorization']);
        $this->assertSame(['[REDACTED]'], $headers['X-Api-Key']);
        $this->assertSame(['[REDACTED]'], $headers['Account-Number']);
        $this->assertSame(['application/json'], $headers['Content-Type']);
    }

    public function testJsonFieldsNamedLikeCredentialsAreRemoved(): void
    {
        $body = (new Redactor())->body(json_encode(['client_secret' => 's', 'nested' => ['accountNumber' => '0012345678', 'weight' => 2]]), 'application/json');

        $data = json_decode($body, true);
        $this->assertSame('[REDACTED]', $data['client_secret']);
        $this->assertSame('[REDACTED]', $data['nested']['accountNumber']);
        $this->assertSame(2, $data['nested']['weight']);
    }

    public function testFormAndXmlCredentialsAreRemoved(): void
    {
        $redactor = new Redactor();

        $this->assertSame('grant_type=client_credentials&client_secret=%5BREDACTED%5D', $redactor->body('grant_type=client_credentials&client_secret=s3', 'application/x-www-form-urlencoded'));
        $this->assertSame('<auth><password>[REDACTED]</password><weight>2</weight></auth>', $redactor->body('<auth><password>hunter22</password><weight>2</weight></auth>', 'application/xml'));
    }

    public function testTokensLearnedFromResponsesAreRemovedEverywhere(): void
    {
        $redactor = new Redactor();
        $redactor->learnTokens('{"access_token":"tok-98765","expires_in":3600}');

        $this->assertSame('/track?ref=[REDACTED]', $redactor->text('/track?ref=tok-98765'));
    }

    public function testUrlsLoseSensitiveQueryValuesAndUserInfo(): void
    {
        $url = (new Redactor())->url('https://user:pass@api.test/v4/psc/lookup?api_key=abc&postcode=3000');

        $this->assertSame('https://api.test/v4/psc/lookup?api_key=%5BREDACTED%5D&postcode=3000', $url);
    }

    public function testBinaryBodiesAreReplacedByTheirSize(): void
    {
        $this->assertSame('[binary, 6 bytes]', (new Redactor())->body("%PDF\xe2\xe3"));
    }
}
