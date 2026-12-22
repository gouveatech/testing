<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Unit\Http;

use GouveaTech\Testing\Http\Cookie;
use GouveaTech\Testing\Http\CookieJar;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Uri;
use PHPUnit\Framework\TestCase;

final class CookieTest extends TestCase
{
    private const NOW = 1_767_225_600;

    public function testParsesAttributes(): void
    {
        $cookie = Cookie::fromSetCookieHeader('sid="abc"; Domain=.Example.Test; Path=/app; Max-Age=60; Secure; HttpOnly; SameSite=none', 'www.example.test', '/app/x', self::NOW);

        self::assertNotNull($cookie);
        self::assertSame(['sid', 'abc', 'example.test', false, '/app', self::NOW + 60, true, true, 'None'], [
            $cookie->name, $cookie->value, $cookie->domain, $cookie->hostOnly, $cookie->path, $cookie->expiresAt, $cookie->secure, $cookie->httpOnly, $cookie->sameSite,
        ]);
    }

    public function testDefaultsAndPrecedence(): void
    {
        $cookie = Cookie::fromSetCookieHeader('a=1; Expires=Thu, 01 Jan 2099 00:00:00 GMT; Max-Age=10; Path=relative', 'host.test', '/dir/page', self::NOW);
        self::assertNotNull($cookie);
        self::assertSame('/dir', $cookie->path, 'A relative Path falls back to the default path.');
        self::assertSame(self::NOW + 10, $cookie->expiresAt, 'Max-Age wins over Expires.');
        self::assertTrue($cookie->hostOnly);
        self::assertSame('/', Cookie::fromSetCookieHeader('a=1', 'h', '/page', self::NOW)?->path);
        self::assertSame('/', Cookie::fromSetCookieHeader('a=1', 'h', '', self::NOW)?->path);
    }

    public function testVeryLargeMaxAgeSaturatesWithoutIntegerOverflow(): void
    {
        $cookie = Cookie::fromSetCookieHeader('sid=x; Max-Age=999999999999999999999999999999', 'host.test', '/', self::NOW);

        self::assertNotNull($cookie);
        self::assertSame(PHP_INT_MAX, $cookie->expiresAt);
    }

    public function testRejectsCookiesAUserAgentMustIgnore(): void
    {
        self::assertNull(Cookie::fromSetCookieHeader('novalue', 'h', '/', self::NOW));
        self::assertNull(Cookie::fromSetCookieHeader('=x', 'h', '/', self::NOW));
        self::assertNull(Cookie::fromSetCookieHeader('bad name=x', 'h', '/', self::NOW));
        self::assertNull(Cookie::fromSetCookieHeader('a=1; Domain=other.test', 'app.example.test', '/', self::NOW), 'A cookie cannot be set for a foreign domain.');
        self::assertNull(Cookie::fromSetCookieHeader('a=1; Domain=ample.test', 'example.test', '/', self::NOW), 'Suffix match must align on a dot.');
    }

    public function testMatching(): void
    {
        $cookie = new Cookie('a', '1', 'example.test', false, '/docs', null, true);
        self::assertTrue($cookie->matches('https', 'sub.example.test', '/docs/x', self::NOW));
        self::assertTrue($cookie->matches('https', 'example.test', '/docs', self::NOW));
        self::assertFalse($cookie->matches('http', 'example.test', '/docs', self::NOW), 'Secure needs https.');
        self::assertFalse($cookie->matches('https', 'example.test', '/docsx', self::NOW), 'Path must match on a segment boundary.');
        self::assertFalse($cookie->matches('https', 'badexample.test', '/docs', self::NOW));
        $hostOnly = new Cookie('b', '1', 'example.test', true, '/');
        self::assertFalse($hostOnly->matches('https', 'sub.example.test', '/', self::NOW));
        self::assertTrue((new Cookie('c', '1', 'h', true, '/x/'))->matches('http', 'h', '/x/y', self::NOW));
        self::assertFalse((new Cookie('d', '1', 'h', true, '/', self::NOW))->matches('http', 'h', '/', self::NOW), 'Expired at now.');
    }

    public function testJarStoresReplacesAndExpires(): void
    {
        $jar = new CookieJar();
        $uri = new Uri('https://example.test/a/b');
        $jar->receive(new Response(200, ['Set-Cookie' => ['x=1; Path=/', 'x=2; Path=/a', 'y=1; Max-Age=5']]), $uri, self::NOW);
        self::assertSame(['x' => '2', 'y' => '1'], $jar->forUri($uri, self::NOW), 'The longest path wins for duplicate names.');
        self::assertSame(['x' => '2'], $jar->forUri($uri, self::NOW + 10), 'Expired cookies are dropped.');
        self::assertCount(2, $jar->all());

        $jar->receive(new Response(200, ['Set-Cookie' => 'x=gone; Path=/a; Max-Age=0']), $uri, self::NOW);
        self::assertSame(['x' => '1'], $jar->forUri($uri, self::NOW));
        $jar->remove('x');
        self::assertFalse($jar->has('x'));
        self::assertNull($jar->get('x'));
        $jar->receive(new Response(200, ['Set-Cookie' => 'bad cookie']), $uri, self::NOW);
        $jar->clear();
        self::assertSame([], $jar->all());
    }
}
