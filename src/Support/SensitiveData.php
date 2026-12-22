<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Support;

/**
 * Detects and redacts content that must never reach a response or a CI log: password hashes, private keys, stack
 * traces, PHP error output, SQL error states, DSNs carrying credentials and bearer tokens. Failure messages built
 * by the toolkit pass through redact(), so a failing assertion does not print the secret it found.
 */
final class SensitiveData
{
    /** @var array<string, string> detector name => PCRE pattern */
    private const PATTERNS = [
        'password_hash' => '/\$2[abxy]\$\d{2}\$[.\/A-Za-z0-9]{53}|\$argon2(?:id|i|d)\$[^\s"\'<>]{20,}/',
        'private_key' => '/-----BEGIN (?:[A-Z]+ )*PRIVATE KEY-----/',
        'stack_trace' => '/Stack trace:|#\d+ [^\n]{0,200}\.php\(\d+\)/',
        'php_error' => '/(?:Fatal error|Parse error|Warning|Notice|Deprecated)(?:<\/b>)?:\s[^\n]{0,300}? on line (?:<b>)?\d+/',
        'sql_error' => '/SQLSTATE\[[0-9A-Z]{5}\]/',
        'credential_dsn' => '/\b(?:mysql|pgsql|sqlsrv|oci|redis|amqp|postgres(?:ql)?):\/?\/?[^\s"\'<>]*(?:password=|:[^\s"\'<>@\/]+@)/i',
        'bearer_token' => '/\bBearer\s+[A-Za-z0-9\-._~+\/]{16,}=*/',
    ];

    /** @return list<string> names of every detector that matched */
    public static function detect(string $content): array
    {
        $found = [];
        foreach (self::PATTERNS as $name => $pattern) {
            if (preg_match($pattern, $content) === 1) {
                $found[] = $name;
            }
        }

        return $found;
    }

    /** @return list<string> */
    public static function detectorNames(): array
    {
        return array_keys(self::PATTERNS);
    }

    /**
     * Replace detected content and every given literal secret (and its common encodings) with a marker.
     *
     * @param list<string> $secrets
     */
    public static function redact(string $content, array $secrets = []): string
    {
        foreach (self::PATTERNS as $name => $pattern) {
            $content = (string) preg_replace($pattern, '[redacted:' . $name . ']', $content);
        }
        foreach ($secrets as $secret) {
            foreach (self::encodings($secret) as $encoded) {
                $content = str_replace($encoded, '[redacted:secret]', $content);
            }
        }

        return $content;
    }

    /**
     * The forms a literal secret commonly takes in a response: raw, JSON-escaped, URL-encoded (both styles),
     * HTML-escaped and base64.
     *
     * @return list<string>
     */
    public static function encodings(string $secret): array
    {
        if ($secret === '') {
            return [];
        }

        $forms = [$secret];
        // Every flag combination a server is likely to use: PHP escapes "/" and non-ASCII by default.
        foreach ([0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES] as $flags) {
            $json = json_encode($secret, $flags | JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_string($json)) {
                $forms[] = substr($json, 1, -1);
            }
        }
        $forms = [
            ...$forms,
            rawurlencode($secret),
            urlencode($secret),
            htmlspecialchars($secret, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            base64_encode($secret),
        ];

        return array_values(array_unique(array_filter($forms, static fn (string $form): bool => $form !== '')));
    }

    /** A short, redacted excerpt for failure messages. */
    public static function excerpt(string $content, int $limit = 600): string
    {
        $redacted = self::redact($content);
        if (strlen($redacted) <= $limit) {
            return $redacted;
        }

        return substr($redacted, 0, $limit) . sprintf('... [%d more bytes]', strlen($redacted) - $limit);
    }
}
