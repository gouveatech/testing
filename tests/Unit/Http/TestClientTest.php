<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Unit\Http;

use GouveaTech\Testing\Clock\TestClock;
use GouveaTech\Testing\Exception\ExternalRedirectException;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;
use GouveaTech\Testing\Exception\TooManyRedirectsException;
use GouveaTech\Testing\Http\SyntheticUpload;
use GouveaTech\Testing\Http\TestClient;
use GouveaTech\Testing\Tests\Support\EchoHandler;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class TestClientTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function methods(): iterable
    {
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'] as $method) {
            yield $method => [$method];
        }
    }

    #[DataProvider('methods')]
    public function testEveryMethodReachesTheHandlerInProcess(string $method): void
    {
        $handler = new EchoHandler();
        $response = (new TestClient($handler, baseUri: 'https://app.invalid'))->request($method, '/resource');

        $response->assertOk();
        self::assertCount(1, $handler->received);
        $request = $handler->received[0];
        self::assertSame($method, $request->getMethod());
        self::assertSame('https://app.invalid/resource', (string) $request->getUri());
        self::assertSame('app.invalid', $request->getHeaderLine('Host'));
        self::assertSame('on', $request->getServerParams()['HTTPS'] ?? null);
        self::assertSame('127.0.0.1', $request->getServerParams()['REMOTE_ADDR'] ?? null);
    }

    public function testHeadersAndQueryParametersAreMerged(): void
    {
        $client = (new TestClient(new EchoHandler()))->withHeader('X-Trace', 'synthetic-1');
        $response = $client->get('/search?q=old&page=1', ['q' => 'new', 'tags' => ['a', 'b']], ['Accept-Language' => 'pt-BR']);

        $response->assertJsonPath('query.q', 'new')
            ->assertJsonPath('query.page', '1')
            ->assertJsonPath('query.tags', ['a', 'b'])
            ->assertJsonPath('headers.X-Trace', 'synthetic-1')
            ->assertJsonPath('headers.Accept-Language', 'pt-BR');
        $target = $response->json('target');
        self::assertIsString($target);
        self::assertStringContainsString('q=new', $target);
        $client->withoutHeader('x-trace')->get('/')->assertJsonMissingPath('headers.X-Trace');
    }

    public function testFormSubmissionsAreUrlEncodedWithAParsedBody(): void
    {
        $response = (new TestClient(new EchoHandler()))->post('/form', ['name' => 'Fulano Sintético', 'items' => ['1', '2']]);

        $response->assertJsonPath('parsed.name', 'Fulano Sintético')
            ->assertJsonPath('parsed.items', ['1', '2'])
            ->assertJsonPath('headers.Content-Type', 'application/x-www-form-urlencoded');
        self::assertSame('name=Fulano+Sint%C3%A9tico&items%5B0%5D=1&items%5B1%5D=2', $response->json('body'));
    }

    public function testJsonRequestsCarryABodyAndNoParsedBody(): void
    {
        $response = (new TestClient(new EchoHandler()))->postJson('/api', ['amount' => 1.0, 'name' => 'Ação']);

        $response->assertJsonPath('parsed', null)
            ->assertJsonPath('body', '{"amount":1.0,"name":"Ação"}')
            ->assertJsonPath('headers.Content-Type', 'application/json')
            ->assertJsonPath('headers.Accept', 'application/json');
        (new TestClient(new EchoHandler()))->getJson('/api')->assertJsonPath('headers.Accept', 'application/json');
        (new TestClient(new EchoHandler()))->putJson('/api', [1])->assertJsonPath('method', 'PUT');
        (new TestClient(new EchoHandler()))->patchJson('/api')->assertJsonPath('method', 'PATCH');
        (new TestClient(new EchoHandler()))->deleteJson('/api')->assertJsonPath('method', 'DELETE');
    }

    public function testUnencodableJsonIsRefused(): void
    {
        $this->expectException(InvalidTestConfigurationException::class);
        (new TestClient(new EchoHandler()))->postJson('/api', ['bad' => "\xB1\x31"]);
    }

    public function testSyntheticUploadsBecomePsr7UploadedFiles(): void
    {
        $response = (new TestClient(new EchoHandler()))->post(
            '/upload',
            ['title' => 'Relatório'],
            [],
            [
                'document' => SyntheticUpload::fromString('synthetic content', 'report.txt', 'text/plain'),
                'gallery' => [SyntheticUpload::fakeImage('a.png', 16), SyntheticUpload::failed(UPLOAD_ERR_INI_SIZE, 'big.png')],
            ],
        );

        $response->assertJsonPath('parsed.title', 'Relatório')->assertJsonPath('body', '');
        $contentType = $response->json('headers.Content-Type');
        self::assertIsString($contentType);
        self::assertStringStartsWith('multipart/form-data; boundary=', $contentType);
        $response->assertJsonCount(3, 'files')
            ->assertJsonPath('files.0.name', 'report.txt')
            ->assertJsonPath('files.0.content', 'synthetic content')
            ->assertJsonPath('files.0.size', 17)
            ->assertJsonPath('files.1.type', 'image/png')
            ->assertJsonPath('files.2.error', UPLOAD_ERR_INI_SIZE);
    }

    public function testUploadsMustBeSynthetic(): void
    {
        $this->expectException(InvalidTestConfigurationException::class);
        (new TestClient(new EchoHandler()))->post('/upload', [], [], ['file' => '/etc/passwd']);
    }

    public function testCookiesSetByTheApplicationAreSentBackLikeABrowser(): void
    {
        $handler = new EchoHandler([
            'GET /login' => static fn (): ResponseInterface => new Response(204, ['Set-Cookie' => [
                'sid=abc123; Path=/; Secure; HttpOnly; SameSite=Lax',
                'pref=dark; Path=/settings',
                'gone=1; Max-Age=0',
            ]]),
            'GET /logout' => static fn (): ResponseInterface => new Response(204, ['Set-Cookie' => 'sid=deleted; Path=/; Max-Age=0']),
        ]);
        $client = new TestClient($handler, clock: new TestClock());
        $client->get('/login')->assertCookie('sid', 'abc123')->assertCookieExpired('gone');

        $client->get('/home')->assertJsonPath('cookies', ['sid' => 'abc123'])->assertJsonPath('headers.Cookie', 'sid=abc123');
        $client->get('/settings/theme')->assertJsonPath('cookies.pref', 'dark');
        self::assertTrue($client->cookies()->has('sid'));

        $client->get('/logout');
        $client->get('/home')->assertJsonPath('cookies', []);
    }

    public function testResponseCookieAssertionsUseTheInjectedTestClock(): void
    {
        $handler = new EchoHandler([
            'GET /' => static fn (): ResponseInterface => new Response(204, [
                'Set-Cookie' => 'session=synthetic; Expires=Mon, 01 Jun 2020 00:00:00 GMT',
            ]),
        ]);
        $clock = new TestClock('2020-01-01T00:00:00+00:00');
        $response = (new TestClient($handler, clock: $clock))->get('/');

        $cookie = $response->cookie('session');
        self::assertNotNull($cookie);
        self::assertFalse($cookie->isExpired($clock->timestamp()));

        $this->expectException(AssertionFailedError::class);
        $response->assertCookieExpired('session');
    }

    public function testSecureCookiesAreNotSentOverPlainHttp(): void
    {
        $client = (new TestClient(new EchoHandler(), baseUri: 'http://localhost'))
            ->withCookie('plain', '1')
            ->withCookie('secure', '1', secure: true);

        $client->get('/')->assertJsonPath('cookies', ['plain' => '1']);
        $client->get('/', [], [])->assertJsonMissingPath('server.HTTPS');
    }

    public function testCookieConfigurationReturnsIndependentClients(): void
    {
        $base = new TestClient(new EchoHandler());
        $withCookie = $base->withCookie('a', '1');

        $base->get('/')->assertJsonPath('cookies', []);
        $withCookie->get('/')->assertJsonPath('cookies', ['a' => '1']);
        $withCookie->withoutCookies()->get('/')->assertJsonPath('cookies', []);
        $withCookie->get('/', [], [])->assertJsonPath('cookies', ['a' => '1']);
        $withCookie->request('GET', '/', ['cookies' => ['extra' => 'x']])->assertJsonPath('cookies', ['a' => '1', 'extra' => 'x']);
    }

    public function testRedirectsAreNotFollowedByDefault(): void
    {
        $client = new TestClient(new EchoHandler(['POST /save' => static fn (): ResponseInterface => new Response(303, ['Location' => '/done'])]));

        $client->post('/save', ['a' => '1'])->assertRedirect('/done')->assertRedirect('https://localhost/done');
    }

    public function testFollowedRedirectsChangeMethodAsBrowsersDo(): void
    {
        $handler = new EchoHandler([
            'POST /see-other' => static fn (): ResponseInterface => new Response(303, ['Location' => '/target?x=1']),
            'POST /temporary' => static fn (): ResponseInterface => new Response(307, ['Location' => 'relative']),
            'POST /relative' => static fn (ServerRequestInterface $request): ResponseInterface => new Response(200, [], 'kept ' . $request->getMethod() . ' ' . (string) $request->getBody()),
        ]);
        $client = (new TestClient($handler))->followingRedirects();

        $seeOther = $client->post('/see-other', ['a' => '1']);
        $seeOther->assertOk()->assertJsonPath('method', 'GET')->assertJsonPath('query.x', '1')->assertJsonPath('body', '');
        self::assertCount(1, $seeOther->redirects());
        self::assertSame(303, $seeOther->redirects()[0]->status);

        $client->post('/temporary', ['a' => '1'])->assertOk()->assertBodySame('kept POST a=1');
    }

    public function testRedirectsToOtherHostsAreRefusedWithoutBeingRequested(): void
    {
        $handler = new EchoHandler(['GET /out' => static fn (): ResponseInterface => new Response(302, ['Location' => 'https://evil.example/steal'])]);
        $client = (new TestClient($handler))->followingRedirects();

        try {
            $client->get('/out');
            self::fail('The external redirect was followed.');
        } catch (ExternalRedirectException) {
            self::assertCount(1, $handler->received, 'Nothing may be requested after an external redirect.');
        }

        $allowed = (new TestClient($handler))->followingRedirects(allowedHosts: ['evil.example']);
        $allowed->get('/out')->assertOk()->assertJsonPath('uri', 'https://evil.example/steal');
        self::assertSame('evil.example', $handler->received[2]->getUri()->getHost(), 'Allowed hosts are still served in-process.');
    }

    public function testAllowedCrossOriginRedirectDoesNotForwardOriginCredentials(): void
    {
        $handler = new EchoHandler([
            'GET /start' => static fn (): ResponseInterface => new Response(302, ['Location' => 'https://tenant-b.example.test/next']),
            'GET /next' => static fn (): ResponseInterface => new Response(302, ['Location' => '/collect']),
        ]);
        $client = (new TestClient($handler))
            ->withHeader('Authorization', 'Bearer synthetic-secret')
            ->withHeader('Proxy-Authorization', 'Basic synthetic-secret')
            ->withHeader('Host', 'tenant-a.example.test')
            ->withHeader('X-Trace', 'synthetic-trace')
            ->withCookie('sid', 'synthetic-session')
            ->followingRedirects(5, ['tenant-b.example.test']);

        $response = $client->get('/start');
        $response->assertOk()
            ->assertJsonMissingPath('headers.Authorization')
            ->assertJsonMissingPath('headers.Proxy-Authorization')
            ->assertJsonPath('headers.X-Trace', 'synthetic-trace')
            ->assertJsonPath('cookies', []);
        self::assertFalse($response->request()->hasHeader('Cookie'));
        self::assertSame('tenant-b.example.test', $response->request()->getHeaderLine('Host'));
        self::assertSame([], $response->request()->getCookieParams());
    }

    public function testSameOriginRedirectKeepsTheConfiguredCredentials(): void
    {
        $handler = new EchoHandler([
            'GET /start' => static fn (): ResponseInterface => new Response(302, ['Location' => '/finish']),
        ]);
        $client = (new TestClient($handler))
            ->withHeader('Authorization', 'Bearer synthetic-secret')
            ->withCookie('sid', 'synthetic-session')
            ->followingRedirects();

        $client->get('/start')
            ->assertOk()
            ->assertJsonPath('headers.Authorization', 'Bearer synthetic-secret')
            ->assertJsonPath('cookies.sid', 'synthetic-session');
    }

    public function testRelativeRedirectFromAnAbsoluteRequestKeepsItsCurrentOrigin(): void
    {
        $handler = new EchoHandler([
            'GET /start' => static fn (): ResponseInterface => new Response(302, ['Location' => '/finish']),
        ]);

        (new TestClient($handler))->followingRedirects()
            ->get('https://tenant-a.example.test/start')
            ->assertOk()
            ->assertJsonPath('uri', 'https://tenant-a.example.test/finish');
    }

    public function testRedirectLoopsStopAtTheLimit(): void
    {
        $handler = new EchoHandler(['GET /loop' => static fn (): ResponseInterface => new Response(302, ['Location' => '/loop'])]);

        $this->expectException(TooManyRedirectsException::class);
        (new TestClient($handler))->followingRedirects(3)->get('/loop');
    }

    public function testRedirectToAnotherSchemeIsExternal(): void
    {
        $handler = new EchoHandler(['GET /a' => static fn (): ResponseInterface => new Response(301, ['Location' => 'http://localhost/b'])]);

        $this->expectException(ExternalRedirectException::class);
        (new TestClient($handler))->followingRedirects()->get('/a');
    }

    public function testAttributesAndServerParamsAreAddedToEveryRequest(): void
    {
        $handler = new EchoHandler();
        $client = (new TestClient($handler))->withAttribute('custom', 'value')->withServerParams(['REMOTE_ADDR' => '10.0.0.1']);
        $client->get('/')->assertJsonPath('server.REMOTE_ADDR', '10.0.0.1');
        self::assertSame('value', $handler->received[0]->getAttribute('custom'));
        $client->withoutAttribute('custom')->get('/');
        self::assertNull($handler->received[1]->getAttribute('custom'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidOptions(): iterable
    {
        yield 'unknown option' => [['bogus' => 1]];
        yield 'form and json' => [['form' => ['a' => 1], 'json' => []]];
        yield 'json and body' => [['json' => [], 'body' => 'x']];
        yield 'non-array query' => [['query' => 'a=1']];
        yield 'header name' => [['headers' => ["Bad\nName" => 'x']]];
        yield 'header value' => [['headers' => ['X' => new \stdClass()]]];
        yield 'cookie value' => [['cookies' => ['a' => []]]];
        yield 'raw body type' => [['body' => 123]];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('invalidOptions')]
    public function testInvalidRequestOptionsAreRefused(array $options): void
    {
        $this->expectException(InvalidTestConfigurationException::class);
        (new TestClient(new EchoHandler()))->request('POST', '/', $options);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidBaseUris(): iterable
    {
        yield 'relative' => ['/path'];
        yield 'ftp' => ['ftp://host'];
        yield 'query' => ['https://host/?a=1'];
        yield 'user info' => ['https://user:pass@host'];
    }

    #[DataProvider('invalidBaseUris')]
    public function testInvalidBaseUrisAreRefused(string $uri): void
    {
        $this->expectException(InvalidTestConfigurationException::class);
        new TestClient(new EchoHandler(), baseUri: $uri);
    }

    public function testAbsoluteRequestUrisStayInProcessAndMustBeHttp(): void
    {
        $handler = new EchoHandler();
        (new TestClient($handler))->get('https://tenant-a.example.test/x')->assertJsonPath('server.SERVER_NAME', 'tenant-a.example.test');
        (new TestClient($handler))->get('//other.test/y')->assertJsonPath('uri', 'https://other.test/y');

        $this->expectException(InvalidTestConfigurationException::class);
        (new TestClient($handler))->get('file:///etc/passwd');
    }

    public function testInvalidMethodsAndRedirectLimitsAreRefused(): void
    {
        $client = new TestClient(new EchoHandler());
        try {
            $client->request('GET /x', '/');
            self::fail('An invalid method was accepted.');
        } catch (InvalidTestConfigurationException) {
        }

        $this->expectException(InvalidTestConfigurationException::class);
        $client->followingRedirects(0);
    }

    public function testBasePathIsPrefixedToRelativeUris(): void
    {
        (new TestClient(new EchoHandler(), baseUri: 'https://localhost/app/'))->get('users')->assertJsonPath('uri', 'https://localhost/app/users');
    }
}
