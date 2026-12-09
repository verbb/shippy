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

    public function testJsonScalarsAreNotTreatedAsData(): void
    {
        $response = new Response(['content' => '"OK"']);

        $this->assertSame([], $response->json());
        $this->assertSame('Unable to parse the JSON response: expected an object or list.', $response->getParseError());
    }
}
