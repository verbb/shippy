<?php
namespace verbb\shippy\tests\Live\Support;

/**
 * Removes credentials and tokens from recorded requests and responses, so recordings can be kept and shared as fixtures.
 */
class Redactor
{
    public const MASK = '[REDACTED]';

    // Header, query, form, JSON and XML names whose values are always removed
    private const SENSITIVE_NAME = '/authorization|token|secret|password|passwd|api[-_]?key|apikey|client[-_]?id|cookie|signature|account[-_]?(number|pin)|x-interparcel-auth|^key$/i';

    // Response fields that hold tokens used in later requests
    private const TOKEN_FIELDS = ['access_token', 'id_token', 'refresh_token', 'token', 'accessToken'];

    private array $secrets = [];

    public function __construct(array $secrets = [])
    {
        foreach ($secrets as $secret) {
            $this->addSecret($secret);
        }
    }

    public function addSecret(mixed $secret): void
    {
        // Very short values would mask ordinary text
        if (is_string($secret) && strlen($secret) >= 4) {
            $this->secrets[$secret] = true;

            // Basic auth and some carriers send credentials base64 or URL encoded
            $this->secrets[rawurlencode($secret)] = true;
        }
    }

    /**
     * Learns tokens from a response body, so they're removed wherever they appear later.
     */
    public function learnTokens(string $body): void
    {
        $data = json_decode($body, true);

        if (!is_array($data)) {
            return;
        }

        array_walk_recursive($data, function($value, $key) {
            if (in_array($key, self::TOKEN_FIELDS, true)) {
                $this->addSecret((string)$value);
            }
        });
    }

    public function headers(array $headers): array
    {
        $redacted = [];

        foreach ($headers as $name => $values) {
            $values = (array)$values;

            if (preg_match(self::SENSITIVE_NAME, (string)$name)) {
                $redacted[$name] = array_fill(0, count($values), self::MASK);
            } else {
                $redacted[$name] = array_map(fn($value) => $this->text((string)$value), $values);
            }
        }

        return $redacted;
    }

    public function url(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false) {
            return $this->text($url);
        }

        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
            $parts['query'] = http_build_query($this->redactNames($query));
        }

        $redacted = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        $redacted .= isset($parts['port']) ? ':' . $parts['port'] : '';
        $redacted .= $parts['path'] ?? '';
        $redacted .= isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';

        return $this->text($redacted);
    }

    /**
     * Redacts a request or response body. Binary bodies, such as label files, are replaced by their size.
     */
    public function body(string $body, string $contentType = ''): string
    {
        if ($body === '') {
            return '';
        }

        if (!preg_match('//u', $body)) {
            return '[binary, ' . strlen($body) . ' bytes]';
        }

        $data = json_decode($body, true);

        if (is_array($data)) {
            return $this->text(json_encode($this->redactNames($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        if (str_contains($contentType, 'x-www-form-urlencoded')) {
            parse_str($body, $form);

            return $this->text(http_build_query($this->redactNames($form)));
        }

        // XML elements named like credentials, such as <password> or <apiKey>
        $body = preg_replace_callback('/<([\w:-]+)(\s[^>]*)?>([^<]*)<\/\1>/', function($match) {
            $local = preg_replace('/^.*:/', '', $match[1]);

            return preg_match(self::SENSITIVE_NAME, $local) ? "<{$match[1]}{$match[2]}>" . self::MASK . "</{$match[1]}>" : $match[0];
        }, $body) ?? $body;

        return $this->text($body);
    }

    public function text(string $text): string
    {
        // Longest first, so a secret containing another is masked whole
        $secrets = array_keys($this->secrets);
        usort($secrets, fn($a, $b) => strlen($b) <=> strlen($a));

        return $secrets ? str_replace($secrets, self::MASK, $text) : $text;
    }

    private function redactNames(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_NAME, $key) && !is_array($value)) {
                $data[$key] = self::MASK;
            } else if (is_array($value)) {
                $data[$key] = $this->redactNames($value);
            }
        }

        return $data;
    }
}
