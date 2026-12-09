<?php
namespace verbb\shippy\tests\Unit;

use PHPUnit\Framework\TestCase;
use verbb\shippy\models\Response;

class ResponseTest extends TestCase
{
    public function testValidXmlIsDecoded(): void
    {
        $response = new Response(['content' => '<rates><rate><code>express</code></rate></rates>']);

        $this->assertSame(['rate' => ['code' => 'express']], $response->xml());
        $this->assertNull($response->getParseError());
    }

    public function testMalformedXmlRecordsAParseError(): void
    {
        $response = new Response(['content' => '<rates><rate>']);

        $this->assertSame([], $response->xml());
        $this->assertStringStartsWith('Unable to parse the XML response', $response->getParseError());
    }

    public function testEmptyXmlRootsAreEmptyRatherThanMalformed(): void
    {
        foreach (['<price-quotes xmlns="http://www.canadapost.ca/ws/ship/rate-v4"/>', '<rates></rates>', '<status>OK</status>'] as $content) {
            $response = new Response(['content' => $content]);

            $this->assertSame([], $response->xml(), $content);
            $this->assertNull($response->getParseError(), $content);
        }
    }

    public function testJsonWithoutStructureIsEmptyRatherThanMalformed(): void
    {
        foreach (['null', '"OK"'] as $content) {
            $response = new Response(['content' => $content]);

            $this->assertSame([], $response->json(), $content);
            $this->assertNull($response->getParseError(), $content);
        }
    }
}
