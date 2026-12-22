<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Unit\Http;

use Closure;
use GouveaTech\Testing\Http\TestResponse;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

final class TestResponseTest extends TestCase
{
    /** @param array<string, string|list<string>> $headers */
    private static function response(int $status = 200, string $body = '', array $headers = [], string $uri = 'https://localhost/path'): TestResponse
    {
        return new TestResponse(new Response($status, $headers, $body), new ServerRequest('GET', $uri));
    }

    private static function json(mixed $data, int $status = 200): TestResponse
    {
        return self::response($status, json_encode($data, JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']);
    }

    /** @param Closure(): mixed $assertion */
    private static function assertFails(Closure $assertion, ?string $messageContains = null): string
    {
        try {
            $assertion();
        } catch (AssertionFailedError $failure) {
            if ($messageContains !== null) {
                self::assertStringContainsString($messageContains, $failure->getMessage());
            }

            return $failure->getMessage();
        }
        self::fail('The assertion was expected to fail.');
    }

    public function testStatusAssertions(): void
    {
        self::response(200)->assertOk()->assertSuccessful()->assertStatus(200);
        self::response(201)->assertCreated();
        self::response(204)->assertNoContent();
        self::response(400)->assertBadRequest()->assertClientError();
        self::response(401)->assertUnauthorized();
        self::response(403)->assertForbidden();
        self::response(404)->assertNotFound();
        self::response(405)->assertMethodNotAllowed();
        self::response(422)->assertUnprocessable();
        self::response(503)->assertServerError();

        self::assertFails(static fn () => self::response(500, 'boom')->assertOk(), 'Expected HTTP status 200, got 500');
        self::assertFails(static fn () => self::response(204, 'x')->assertNoContent(), 'empty body');
        self::assertFails(static fn () => self::response(302)->assertSuccessful());
        self::assertFails(static fn () => self::response(200)->assertClientError());
        self::assertFails(static fn () => self::response(404)->assertServerError());
    }

    public function testHeaderAssertions(): void
    {
        $response = self::response(200, '', ['Content-Type' => 'text/html; charset=utf-8']);
        $response->assertHeader('content-type')->assertHeader('Content-Type', 'text/html; charset=utf-8')
            ->assertHeaderContains('Content-Type', 'charset')->assertHeaderMissing('X-Missing');
        self::assertSame('text/html; charset=utf-8', $response->header('content-type'));

        self::assertFails(static fn () => $response->assertHeader('X-Missing'));
        self::assertFails(static fn () => $response->assertHeader('Content-Type', 'text/plain'));
        self::assertFails(static fn () => $response->assertHeaderContains('Content-Type', 'json'));
        self::assertFails(static fn () => $response->assertHeaderMissing('Content-Type'));
    }

    public function testCookieAssertions(): void
    {
        $response = self::response(200, '', ['Set-Cookie' => [
            'sid=abc; Path=/; Secure; HttpOnly; SameSite=Strict',
            'old=x; Expires=Thu, 01 Jan 1970 00:00:00 GMT',
        ]]);
        $response->assertCookie('sid')->assertCookie('sid', 'abc')
            ->assertCookieAttributes('sid', secure: true, httpOnly: true, sameSite: 'strict', path: '/')
            ->assertCookieExpired('old')->assertCookieMissing('none');

        self::assertFails(static fn () => $response->assertCookie('none'));
        self::assertFails(static fn () => $response->assertCookie('sid', 'other'));
        self::assertFails(static fn () => $response->assertCookieExpired('sid'));
        self::assertFails(static fn () => $response->assertCookieMissing('sid'));
        self::assertFails(static fn () => $response->assertCookieAttributes('sid', secure: false));
        self::assertFails(static fn () => $response->assertCookieAttributes('sid', httpOnly: false));
        self::assertFails(static fn () => $response->assertCookieAttributes('sid', sameSite: 'Lax'));
        self::assertFails(static fn () => $response->assertCookieAttributes('sid', path: '/x'));
        self::assertFails(static fn () => $response->assertCookieExpired('none'));
    }

    public function testTextAssertions(): void
    {
        $response = self::response(200, '<p>Olá &amp; bem-vindo</p><script>var hidden = "x";</script>');
        $response->assertSee('<p>Olá')->assertDontSee('Adeus')
            ->assertSeeText('Olá & bem-vindo')->assertDontSeeText('hidden')
            ->assertBodySame('<p>Olá &amp; bem-vindo</p><script>var hidden = "x";</script>');

        self::assertFails(static fn () => $response->assertSee('Adeus'));
        self::assertFails(static fn () => $response->assertDontSee('Olá'));
        self::assertFails(static fn () => $response->assertSeeText('<p>'));
        self::assertFails(static fn () => $response->assertDontSeeText('bem-vindo'));
        self::assertFails(static fn () => $response->assertBodySame('other'));
    }

    public function testJsonAssertions(): void
    {
        $response = self::json(['data' => ['items' => [['id' => 1, 'name' => 'A'], ['id' => 2, 'name' => 'B']], 'meta' => ['total' => 2]], 'a.b' => true]);
        $response->assertJson()
            ->assertJson(['data' => ['meta' => ['total' => 2]]])
            ->assertJsonPath('data.items.1.name', 'B')
            ->assertJsonPath('a\.b', true)
            ->assertJsonPath('data.meta', ['total' => 2])
            ->assertJsonMissingPath('data.items.2')
            ->assertJsonCount(2, 'data.items')
            ->assertJsonCount(2)
            ->assertExactJson(['a.b' => true, 'data' => ['meta' => ['total' => 2], 'items' => [['name' => 'A', 'id' => 1], ['id' => 2, 'name' => 'B']]]]);
        self::assertSame('A', $response->json('data.items.0.name'));
        self::assertNull($response->json('missing'));

        self::assertFails(static fn () => $response->assertJson(['data' => ['meta' => ['total' => 3]]]));
        self::assertFails(static fn () => $response->assertJson(['missing' => 1]));
        self::assertFails(static fn () => $response->assertJsonPath('data.items.1.name', 'C'));
        self::assertFails(static fn () => $response->assertJsonPath('data.meta.total', '2'), 'unexpected value');
        self::assertFails(static fn () => $response->assertJsonPath('nope', null), 'does not exist');
        self::assertFails(static fn () => $response->assertJsonMissingPath('data'));
        self::assertFails(static fn () => $response->assertJsonCount(3, 'data.items'));
        self::assertFails(static fn () => $response->assertJsonCount(1, 'a\.b'));
        self::assertFails(static fn () => $response->assertExactJson(['data' => []]));
        self::assertFails(static fn () => self::response(200, 'not json')->assertJson(), 'not valid JSON');
        self::assertFails(static fn () => self::json('scalar')->assertJson(['a' => 1]));
    }

    public function testRedirectAssertions(): void
    {
        $response = self::response(302, '', ['Location' => 'https://localhost/next?x=1']);
        $response->assertRedirect()->assertRedirect('/next?x=1')->assertRedirect('https://localhost/next?x=1')->assertRedirectContains('next');
        self::response(303, '', ['Location' => '/'])->assertRedirect('https://localhost');

        self::assertFails(static fn () => self::response(200)->assertRedirect());
        self::assertFails(static fn () => self::response(302)->assertRedirect(), 'Expected a redirect');
        self::assertFails(static fn () => $response->assertRedirect('/other'));
        self::assertFails(static fn () => $response->assertRedirectContains('elsewhere'));
    }

    public function testValidationErrorAssertionsAcceptBothValidatorShapes(): void
    {
        $messages = self::json(['errors' => ['email' => ['The email is invalid.'], 'name' => ['Required.']]], 422);
        $messages->assertValidationErrors(['email', 'name'])->assertValidationErrors(['email' => 'invalid'])->assertNoValidationErrors(['age']);

        $detailed = self::json(['problems' => ['email' => [['rule' => 'email', 'message' => 'Bad e-mail.', 'params' => []]]]], 400);
        $detailed->assertValidationErrors(['email' => 'Bad'], 'problems', 400)->assertValidationErrorRule('email', 'email', 'problems');

        self::assertFails(static fn () => $messages->assertValidationErrors(['age']), 'No validation error was reported for "age"');
        self::assertFails(static fn () => $messages->assertValidationErrors(['email' => 'missing text']));
        self::assertFails(static fn () => $messages->assertValidationErrors(['email'], status: 400));
        self::assertFails(static fn () => $messages->assertValidationErrorRule('email', 'email'));
        self::assertFails(static fn () => $messages->assertNoValidationErrors());
        self::assertFails(static fn () => $messages->assertNoValidationErrors(['email']));
        self::assertFails(static fn () => self::json(['ok' => true], 422)->assertValidationErrors(['x']), 'No validation error object');
        self::json(['ok' => true])->assertNoValidationErrors();
        self::json(['errors' => []])->assertNoValidationErrors();
        self::response(200, 'plain')->assertNoValidationErrors();
    }

    public function testSecretsAreDetectedInEveryCommonEncodingWithoutBeingPrinted(): void
    {
        $secret = 'synthetic s3cret/value';
        foreach ([
            $secret,
            json_encode(['v' => $secret], JSON_THROW_ON_ERROR),
            'q=' . rawurlencode($secret),
            'q=' . urlencode($secret),
            htmlspecialchars('<b>' . $secret . '"</b>'),
            base64_encode($secret),
        ] as $body) {
            $message = self::assertFails(static fn () => self::response(200, $body)->assertDoesNotExpose(['unrelated', $secret]), 'Secret #2');
            self::assertStringNotContainsString('s3cret', $message);
        }
        $message = self::assertFails(static fn () => self::response(200, '', ['X-Debug' => $secret])->assertDoesNotExpose([$secret]), 'header X-Debug');
        self::assertStringNotContainsString('s3cret', $message);
        self::response(200, 'clean')->assertDoesNotExpose([$secret, '']);
    }

    public function testSensitiveDataDetectionCoversBodyAndHeaders(): void
    {
        self::response(200, 'All good')->assertNoSensitiveData();
        $hash = password_hash('synthetic', PASSWORD_BCRYPT, ['cost' => 4]);
        $message = self::assertFails(static fn () => self::response(200, '{"hash":"' . $hash . '"}')->assertNoSensitiveData(), 'password_hash');
        self::assertStringNotContainsString($hash, $message);
        self::assertFails(static fn () => self::response(500, "Fatal error: Uncaught Exception in /srv/app.php:3\nStack trace:\n#0 /srv/app.php(3): f()")->assertNoSensitiveData(), 'stack_trace');
        self::assertFails(static fn () => self::response(500, '', ['X-Error' => 'SQLSTATE[42S02] table missing'])->assertNoSensitiveData(), 'header X-Error');
        self::response(200, 'SQLSTATE[42S02]')->assertNoSensitiveData(['sql_error']);
    }

    public function testFailureMessagesShowARedactedBodyExcerpt(): void
    {
        $hash = password_hash('synthetic', PASSWORD_BCRYPT, ['cost' => 4]);
        $message = self::assertFails(static fn () => self::response(500, 'error with ' . $hash . str_repeat('x', 2000))->assertOk());
        self::assertStringContainsString('[redacted:password_hash]', $message);
        self::assertStringNotContainsString($hash, $message);
        self::assertStringContainsString('more bytes', $message);
    }

    public function testAccessors(): void
    {
        $response = self::response(201, 'body', ['X' => '1']);
        self::assertSame(201, $response->status());
        self::assertSame('body', $response->body());
        self::assertSame('body', $response->body(), 'The body can be read more than once.');
        self::assertSame(201, $response->psrResponse()->getStatusCode());
        self::assertSame('GET', $response->request()->getMethod());
        self::assertSame([], $response->redirects());
        self::assertNull($response->cookie('none'));
    }
}
