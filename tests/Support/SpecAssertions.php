<?php
namespace verbb\shippy\tests\Support;

use Psr\Http\Message\RequestInterface;

/**
 * Assertions for checking carrier requests and fixtures against published specs.
 */
trait SpecAssertions
{
    /**
     * Assert a request matches its operation in the spec.
     *
     * @param string[] $known Mismatches that are already known and reported, matched exactly. They're ignored so the
     * test still catches new ones, and nothing fails once they're fixed.
     * @param string[] $ignoreHeaders Required headers that are added outside the carrier, such as authorisation
     */
    protected function assertRequestMatchesSpec(Spec $spec, ?RequestInterface $request, array $known = [], array $ignoreHeaders = [], ?string $bodySchema = null): void
    {
        $this->assertNotNull($request, 'No request was sent.');

        $errors = array_values(array_diff($spec->validateRequest($request, $ignoreHeaders, $bodySchema), $known));

        $this->assertSame([], $errors, sprintf(
            "%s %s doesn't match %s %s:\n- %s",
            $request->getMethod(),
            $request->getUri(),
            $spec->getTitle(),
            $spec->getVersion(),
            implode("\n- ", $errors),
        ));
    }

    /**
     * Assert a fixture or example matches a response schema, so tests built on it reflect what the carrier sends.
     */
    protected function assertResponseMatchesSpec(Spec $spec, string $method, string $path, int|string $status, mixed $data, array $known = []): void
    {
        // Known mismatches are removed exactly, so a new one still fails
        $errors = array_values(array_diff($spec->validateResponse($method, $path, $status, $data), $known));

        $this->assertSame([], $errors, sprintf(
            "The %s response for %s %s doesn't match %s %s:\n- %s",
            $status,
            strtoupper($method),
            $path,
            $spec->getTitle(),
            $spec->getVersion(),
            implode("\n- ", $errors),
        ));
    }

    /**
     * Decode a request's JSON body with objects as `stdClass`, as the validator expects.
     */
    protected function requestBody(RequestInterface $request): mixed
    {
        return json_decode((string)$request->getBody());
    }

    /**
     * Decode a request's JSON body as arrays, for reading values.
     */
    protected function requestPayload(RequestInterface $request): array
    {
        return json_decode((string)$request->getBody(), true) ?? [];
    }
}
