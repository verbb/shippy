<?php
namespace verbb\shippy\tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use verbb\shippy\Shippy;
use verbb\shippy\carriers\Packeta;
use verbb\shippy\models\Address;
use verbb\shippy\models\Package;
use verbb\shippy\models\Shipment;
use verbb\shippy\tests\Support\FakeTransport;
use verbb\shippy\tests\Support\TestCarrier;

/**
 * Credentials sent to carriers never reach Shippy's log, whether they're in a header, Guzzle's `auth` option, a JSON or
 * form field, an XML body or the URL.
 */
class LogRedactionTest extends TestCase
{
    private const PASSWORD = 'pa$$w0rd/with&odd<chars>';

    private FakeTransport $transport;
    private AbstractLogger $logger;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();

        $this->logger = new class () extends AbstractLogger {
            public array $lines = [];

            public function log($level, $message, array $context = []): void
            {
                $this->lines[] = (string)$message;
            }
        };

        Shippy::setLogger($this->logger);
    }

    protected function tearDown(): void
    {
        Shippy::setLogger(new NullLogger());
    }

    public function testCredentialsInARequestPayloadAreHidden(): void
    {
        $this->transport->queueJson(['rates' => []]);

        $carrier = $this->carrier([
            'headers' => ['Authorization' => 'Bearer header-token-value', 'X-Api-Key' => 'header-api-key', 'Accept' => 'application/json'],
            'auth' => ['account-user', 'basic-auth-password'],
            'json' => ['login' => ['username' => 'shop', 'password' => self::PASSWORD], 'reference' => 'ORDER-1'],
            'form_params' => ['client_secret' => 'form-client-secret', 'grant_type' => 'client_credentials'],
            'query' => ['access_token' => 'query-access-token'],
        ]);

        $carrier->getRates($this->shipment());

        $log = $this->log();

        foreach (['header-token-value', 'header-api-key', 'account-user', 'basic-auth-password', 'form-client-secret', 'query-access-token', self::PASSWORD] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }

        // Everything else is still logged, so the log stays useful
        $this->assertStringContainsString('ORDER-1', $log);
        $this->assertStringContainsString('client_credentials', $log);
        $this->assertStringContainsString('application\/json', $log);
        $this->assertStringContainsString('[redacted]', $log);
    }

    public function testSettingValuesAreHiddenWhereverTheyAppear(): void
    {
        $this->transport->queueJson(['rates' => [], 'echo' => 'received ' . self::PASSWORD]);

        $carrier = $this->carrier([
            'body' => 'login=shop&pw=' . urlencode(self::PASSWORD) . '&note=' . self::PASSWORD,
        ]);

        $carrier->getRates($this->shipment());

        $log = $this->log();

        $this->assertStringNotContainsString(self::PASSWORD, $log);
        $this->assertStringNotContainsString(urlencode(self::PASSWORD), $log);
        $this->assertStringNotContainsString(substr(json_encode(self::PASSWORD), 1, -1), $log);
        $this->assertStringContainsString('login=shop', $log);
        $this->assertStringContainsString('received [redacted]', $log);
    }

    public function testCredentialsInAnXmlBodyAreHidden(): void
    {
        $this->transport->queueJson(['rates' => []]);

        $carrier = $this->carrier([
            'body' => '<request><auth:apiPassword xmlns:auth="urn:a">not-a-setting</auth:apiPassword><Token>xml-token</Token><name>Shop</name></request>',
        ]);

        $carrier->getRates($this->shipment());

        $log = $this->log();

        $this->assertStringNotContainsString('not-a-setting', $log);
        $this->assertStringNotContainsString('xml-token', $log);
        $this->assertStringContainsString('<name>Shop<\/name>', $log);
    }

    public function testShortValuesAreLeftAlone(): void
    {
        $this->transport->queueJson(['rates' => [], 'count' => 'abc']);

        $carrier = new TestCarrier([
            'apiPassword' => 'abc',
            'httpHandler' => $this->transport->handler(),
        ]);

        $carrier->getRates($this->shipment());

        $this->assertStringContainsString('"count":"abc"', $this->log());
    }

    public function testPacketaApiPasswordIsHidden(): void
    {
        $password = '0123456789abcdef0123456789abcdef';
        $this->transport->queueFixture('packeta/tracking-received.xml');

        $carrier = new Packeta([
            'apiPassword' => $password,
            'httpHandler' => $this->transport->handler(),
        ]);

        $carrier->getTrackingStatus(['Z4154090000']);

        // The request really carries the password, and the log shows the request without it
        $this->assertStringContainsString($password, (string)$this->transport->lastRequest()->getBody());
        $this->assertStringContainsString('<packetId>4154090000', $this->log());
        $this->assertStringNotContainsString($password, $this->log());
        $this->assertStringNotContainsString(substr($password, 0, 16), $this->log());
    }

    public function testPacketaDerivedApiKeyIsHiddenInFeedUrls(): void
    {
        $password = '0123456789abcdef0123456789abcdef';
        $this->transport->queueJson(['items' => []]);
        $this->transport->queueJson(['items' => []]);

        $carrier = new Packeta([
            'apiPassword' => $password,
            'httpHandler' => $this->transport->handler(),
        ]);

        $carrier->getPickupPoints(new Address(['countryCode' => 'CZ', 'city' => 'Praha', 'postalCode' => '110 00']));

        $this->assertStringContainsString(substr($password, 0, 16), (string)$this->transport->lastRequest()->getUri());
        $this->assertStringContainsString('[redacted]/box.json', $this->log());
        $this->assertStringNotContainsString(substr($password, 0, 16), $this->log());
    }

    public function testRequestErrorsAreHidden(): void
    {
        $this->transport->queue(500, 'Login failed for ' . self::PASSWORD);

        $this->carrier([])->getRates($this->shipment());

        $log = $this->log();

        $this->assertStringContainsString('Login failed for [redacted]', $log);
        $this->assertStringNotContainsString(self::PASSWORD, $log);
    }

    public function testCredentialsInTheUrlAreHiddenInReturnedErrors(): void
    {
        $this->transport->queue(401, 'Unauthorized');

        // As DHL Parcel Germany's tracking sends its password inside XML in the query string
        $response = $this->carrier(['query' => [
            'apikey' => self::PASSWORD,
            'xml' => '<data password="' . htmlspecialchars(self::PASSWORD, ENT_QUOTES | ENT_XML1) . '"/>',
        ]])->getRates($this->shipment());

        $this->assertStringContainsString(rawurlencode(self::PASSWORD), (string)$this->transport->lastRequest()->getUri());
        $this->assertNotEmpty($response->getErrors());
        $this->assertReturnedErrorsHidePassword($response->getErrors(), $response->getFailures());
        $this->assertStringContainsString('apikey=[redacted]', $response->getErrors()[0]);
    }

    public function testCredentialsInTheUrlAreHiddenInConnectionErrors(): void
    {
        $this->transport->queueException(new ConnectException(
            'cURL error 7: Failed to connect for https://carrier.test/track?apikey=' . rawurlencode(self::PASSWORD),
            new GuzzleRequest('GET', 'https://carrier.test/track'),
        ));

        $response = $this->carrier([])->getRates($this->shipment());

        $this->assertNotEmpty($response->getFailures());
        $this->assertReturnedErrorsHidePassword($response->getErrors(), $response->getFailures());
        $this->assertStringContainsString('apikey=[redacted]', $response->getFailures()[0]->getMessage());
        $this->assertStringNotContainsString(rawurlencode(self::PASSWORD), $this->log());
    }

    public function testTokensInAResponseAreHidden(): void
    {
        // As a login that returns a token the carrier doesn't know yet
        $this->transport->queue(200, '<login><authToken>tok-0123456789abcdef</authToken><depot>0522</depot></login>');

        $this->carrier([])->getRates($this->shipment());

        $log = $this->log();

        $this->assertStringContainsString('<authToken>[redacted]</authToken>', $log);
        $this->assertStringContainsString('<depot>0522</depot>', $log);
        $this->assertStringNotContainsString('tok-0123456789abcdef', $log);
    }

    private function assertReturnedErrorsHidePassword(array $errors, array $failures): void
    {
        $text = implode("\n", array_merge($errors, array_map(fn($failure) => $failure->getMessage(), $failures)));

        foreach ([self::PASSWORD, rawurlencode(self::PASSWORD), urlencode(self::PASSWORD), rawurlencode(htmlspecialchars(self::PASSWORD, ENT_QUOTES | ENT_XML1))] as $form) {
            $this->assertStringNotContainsString($form, $text);
        }
    }

    private function carrier(array $payload): TestCarrier
    {
        return new TestCarrier([
            'apiPassword' => self::PASSWORD,
            'ratePayload' => $payload,
            'httpHandler' => $this->transport->handler(),
        ]);
    }

    private function log(): string
    {
        return implode("\n", $this->logger->lines);
    }

    private function shipment(): Shipment
    {
        return new Shipment([
            'from' => new Address(['countryCode' => 'AU', 'postalCode' => '3000']),
            'to' => new Address(['countryCode' => 'AU', 'postalCode' => '2000']),
            'packages' => [new Package(['weight' => 1, 'length' => 10, 'width' => 10, 'height' => 10])],
        ]);
    }
}
