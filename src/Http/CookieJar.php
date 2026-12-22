<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/** The cookies of one test client: received from responses, sent back to matching requests, never shared. */
final class CookieJar
{
    /** @var array<string, Cookie> keyed by domain, path and name */
    private array $cookies = [];

    public function store(Cookie $cookie, int $now): void
    {
        $key = $cookie->domain . "\0" . $cookie->path . "\0" . $cookie->name;
        if ($cookie->isExpired($now)) {
            unset($this->cookies[$key]);

            return;
        }
        $this->cookies[$key] = $cookie;
    }

    public function receive(ResponseInterface $response, UriInterface $uri, int $now): void
    {
        foreach ($response->getHeader('Set-Cookie') as $header) {
            $cookie = Cookie::fromSetCookieHeader($header, $uri->getHost(), $uri->getPath(), $now);
            if ($cookie !== null) {
                $this->store($cookie, $now);
            }
        }
    }

    /**
     * Cookies to send to `$uri`, longest path first, as the Cookie header orders them.
     *
     * @return array<string, string>
     */
    public function forUri(UriInterface $uri, int $now): array
    {
        $matching = [];
        foreach ($this->cookies as $key => $cookie) {
            if ($cookie->isExpired($now)) {
                unset($this->cookies[$key]);
                continue;
            }
            if ($cookie->matches($uri->getScheme(), $uri->getHost(), $uri->getPath(), $now)) {
                $matching[] = $cookie;
            }
        }
        usort($matching, static fn (Cookie $a, Cookie $b): int => strlen($b->path) <=> strlen($a->path));

        $values = [];
        foreach ($matching as $cookie) {
            $values[$cookie->name] ??= $cookie->value;
        }

        return $values;
    }

    /** The first stored cookie with this name (any domain or path), or null. */
    public function get(string $name): ?Cookie
    {
        foreach ($this->cookies as $cookie) {
            if ($cookie->name === $name) {
                return $cookie;
            }
        }

        return null;
    }

    public function has(string $name): bool
    {
        return $this->get($name) !== null;
    }

    public function remove(string $name): void
    {
        foreach ($this->cookies as $key => $cookie) {
            if ($cookie->name === $name) {
                unset($this->cookies[$key]);
            }
        }
    }

    public function clear(): void
    {
        $this->cookies = [];
    }

    /** @return list<Cookie> */
    public function all(): array
    {
        return array_values($this->cookies);
    }
}
