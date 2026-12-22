<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Http;

/** One cookie as the test client stores it, following the RFC 6265 storage model. */
final class Cookie
{
    public function __construct(
        public readonly string $name,
        public readonly string $value,
        public readonly string $domain,
        public readonly bool $hostOnly = true,
        public readonly string $path = '/',
        public readonly ?int $expiresAt = null,
        public readonly bool $secure = false,
        public readonly bool $httpOnly = false,
        public readonly ?string $sameSite = null,
    ) {
    }

    /**
     * Parse a Set-Cookie header received for `$host` and `$requestPath`. Returns null for a header a user agent
     * must ignore (no name, invalid name, Domain attribute that does not cover the host).
     */
    public static function fromSetCookieHeader(string $header, string $host, string $requestPath, int $now): ?self
    {
        $parts = explode(';', $header);
        $pair = array_shift($parts);
        $equals = strpos($pair, '=');
        if ($equals === false) {
            return null;
        }
        $name = trim(substr($pair, 0, $equals));
        $value = trim(substr($pair, $equals + 1));
        if ($name === '' || preg_match('/\A[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/D', $name) !== 1) {
            return null;
        }
        if (strlen($value) >= 2 && $value[0] === '"' && $value[strlen($value) - 1] === '"') {
            $value = substr($value, 1, -1);
        }

        $host = strtolower($host);
        $domain = $host;
        $hostOnly = true;
        $path = self::defaultPath($requestPath);
        $expiresAt = null;
        $maxAgeSeen = false;
        $secure = false;
        $httpOnly = false;
        $sameSite = null;

        foreach ($parts as $attribute) {
            $attribute = trim($attribute);
            if ($attribute === '') {
                continue;
            }
            $attributeEquals = strpos($attribute, '=');
            $attributeName = strtolower(trim($attributeEquals === false ? $attribute : substr($attribute, 0, $attributeEquals)));
            $attributeValue = $attributeEquals === false ? '' : trim(substr($attribute, $attributeEquals + 1));

            switch ($attributeName) {
                case 'domain':
                    $candidate = strtolower(ltrim($attributeValue, '.'));
                    if ($candidate === '') {
                        break;
                    }
                    if ($candidate !== $host && !str_ends_with($host, '.' . $candidate)) {
                        return null;
                    }
                    $domain = $candidate;
                    $hostOnly = false;
                    break;
                case 'path':
                    if ($attributeValue !== '' && $attributeValue[0] === '/') {
                        $path = $attributeValue;
                    }
                    break;
                case 'max-age':
                    if (preg_match('/\A-?[0-9]+\z/D', $attributeValue) === 1) {
                        $seconds = (int) $attributeValue;
                        $expiresAt = $seconds <= 0
                            ? PHP_INT_MIN
                            : ($seconds > PHP_INT_MAX - $now ? PHP_INT_MAX : $now + $seconds);
                        $maxAgeSeen = true;
                    }
                    break;
                case 'expires':
                    if (!$maxAgeSeen) {
                        $parsed = strtotime($attributeValue);
                        if ($parsed !== false) {
                            $expiresAt = $parsed;
                        }
                    }
                    break;
                case 'secure':
                    $secure = true;
                    break;
                case 'httponly':
                    $httpOnly = true;
                    break;
                case 'samesite':
                    $sameSite = $attributeValue === '' ? null : ucfirst(strtolower($attributeValue));
                    break;
            }
        }

        return new self($name, $value, $domain, $hostOnly, $path, $expiresAt, $secure, $httpOnly, $sameSite);
    }

    public function isExpired(int $now): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= $now;
    }

    public function matches(string $scheme, string $host, string $path, int $now): bool
    {
        if ($this->isExpired($now)) {
            return false;
        }
        if ($this->secure && strtolower($scheme) !== 'https') {
            return false;
        }
        $host = strtolower($host);
        if ($this->hostOnly ? $host !== $this->domain : ($host !== $this->domain && !str_ends_with($host, '.' . $this->domain))) {
            return false;
        }

        return self::pathMatches($path === '' ? '/' : $path, $this->path);
    }

    private static function defaultPath(string $requestPath): string
    {
        if ($requestPath === '' || $requestPath[0] !== '/') {
            return '/';
        }
        $last = strrpos($requestPath, '/');

        return $last === 0 || $last === false ? '/' : substr($requestPath, 0, $last);
    }

    private static function pathMatches(string $requestPath, string $cookiePath): bool
    {
        if ($requestPath === $cookiePath) {
            return true;
        }
        if (!str_starts_with($requestPath, $cookiePath)) {
            return false;
        }

        return str_ends_with($cookiePath, '/') || ($requestPath[strlen($cookiePath)] ?? '') === '/';
    }
}
