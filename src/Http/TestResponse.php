<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Http;

use GouveaTech\Testing\Clock\TestClock;
use GouveaTech\Testing\Support\JsonPath;
use GouveaTech\Testing\Support\SensitiveData;
use JsonException;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A PSR-7 response with PHPUnit assertions. Every assertion returns the response for chaining, and failure
 * messages carry a short, redacted excerpt of the body so a failing test never prints a detected secret.
 */
final class TestResponse
{
    private ?string $body = null;

    private bool $jsonDecoded = false;

    private mixed $json = null;

    private ?string $jsonError = null;

    /** @param list<RedirectHop> $redirects */
    public function __construct(
        private readonly ResponseInterface $response,
        private readonly ServerRequestInterface $request,
        private readonly array $redirects = [],
        private readonly ?TestClock $clock = null,
    ) {
    }

    public function psrResponse(): ResponseInterface
    {
        return $this->response;
    }

    /** The last request sent (after any redirect that was followed). */
    public function request(): ServerRequestInterface
    {
        return $this->request;
    }

    /** @return list<RedirectHop> */
    public function redirects(): array
    {
        return $this->redirects;
    }

    public function status(): int
    {
        return $this->response->getStatusCode();
    }

    public function header(string $name): string
    {
        return $this->response->getHeaderLine($name);
    }

    public function body(): string
    {
        if ($this->body === null) {
            $stream = $this->response->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $this->body = $stream->getContents();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
        }

        return $this->body;
    }

    /** The decoded JSON body, or the value at a dot path. Fails the test when the body is not JSON. */
    public function json(?string $path = null): mixed
    {
        $document = $this->decodedJson();
        if ($path === null) {
            return $document;
        }
        [, $value] = JsonPath::find($document, $path);

        return $value;
    }

    // ---- Status -------------------------------------------------------------------------------------------

    public function assertStatus(int $expected): self
    {
        Assert::assertSame($expected, $this->status(), $this->describe(sprintf('Expected HTTP status %d, got %d.', $expected, $this->status())));

        return $this;
    }

    public function assertOk(): self
    {
        return $this->assertStatus(200);
    }

    public function assertCreated(): self
    {
        return $this->assertStatus(201);
    }

    public function assertNoContent(): self
    {
        $this->assertStatus(204);
        Assert::assertSame('', $this->body(), $this->describe('A 204 response must have an empty body.'));

        return $this;
    }

    public function assertBadRequest(): self
    {
        return $this->assertStatus(400);
    }

    public function assertUnauthorized(): self
    {
        return $this->assertStatus(401);
    }

    public function assertForbidden(): self
    {
        return $this->assertStatus(403);
    }

    public function assertNotFound(): self
    {
        return $this->assertStatus(404);
    }

    public function assertMethodNotAllowed(): self
    {
        return $this->assertStatus(405);
    }

    public function assertUnprocessable(): self
    {
        return $this->assertStatus(422);
    }

    public function assertSuccessful(): self
    {
        Assert::assertTrue(
            $this->status() >= 200 && $this->status() < 300,
            $this->describe(sprintf('Expected a 2xx status, got %d.', $this->status())),
        );

        return $this;
    }

    public function assertClientError(): self
    {
        Assert::assertTrue(
            $this->status() >= 400 && $this->status() < 500,
            $this->describe(sprintf('Expected a 4xx status, got %d.', $this->status())),
        );

        return $this;
    }

    public function assertServerError(): self
    {
        Assert::assertTrue(
            $this->status() >= 500 && $this->status() < 600,
            $this->describe(sprintf('Expected a 5xx status, got %d.', $this->status())),
        );

        return $this;
    }

    // ---- Headers ------------------------------------------------------------------------------------------

    public function assertHeader(string $name, ?string $expected = null): self
    {
        Assert::assertTrue($this->response->hasHeader($name), $this->describe(sprintf('Header "%s" is missing.', $name)));
        if ($expected !== null) {
            Assert::assertSame($expected, $this->header($name), sprintf('Header "%s" has an unexpected value.', $name));
        }

        return $this;
    }

    public function assertHeaderContains(string $name, string $fragment): self
    {
        $this->assertHeader($name);
        Assert::assertStringContainsString($fragment, $this->header($name), sprintf('Header "%s" does not contain the expected text.', $name));

        return $this;
    }

    public function assertHeaderMissing(string $name): self
    {
        Assert::assertFalse($this->response->hasHeader($name), sprintf('Header "%s" should not be present.', $name));

        return $this;
    }

    // ---- Cookies ------------------------------------------------------------------------------------------

    /** The cookie this response sets, parsed from its Set-Cookie header, or null. */
    public function cookie(string $name): ?Cookie
    {
        $uri = $this->request->getUri();
        foreach (array_reverse($this->response->getHeader('Set-Cookie')) as $header) {
            $cookie = Cookie::fromSetCookieHeader($header, $uri->getHost(), $uri->getPath(), $this->now());
            if ($cookie !== null && $cookie->name === $name) {
                return $cookie;
            }
        }

        return null;
    }

    public function assertCookie(string $name, ?string $value = null): self
    {
        $cookie = $this->cookie($name);
        Assert::assertNotNull($cookie, sprintf('The response does not set the cookie "%s".', $name));
        if ($value !== null) {
            Assert::assertSame($value, $cookie->value, sprintf('Cookie "%s" has an unexpected value.', $name));
        }

        return $this;
    }

    public function assertCookieMissing(string $name): self
    {
        Assert::assertNull($this->cookie($name), sprintf('The response should not set the cookie "%s".', $name));

        return $this;
    }

    /** The response deletes the cookie (Max-Age <= 0 or an Expires date in the past). */
    public function assertCookieExpired(string $name): self
    {
        $cookie = $this->cookie($name);
        Assert::assertNotNull($cookie, sprintf('The response does not touch the cookie "%s".', $name));
        Assert::assertTrue($cookie->isExpired($this->now()), sprintf('Cookie "%s" is not expired by the response.', $name));

        return $this;
    }

    public function assertCookieAttributes(string $name, ?bool $secure = null, ?bool $httpOnly = null, ?string $sameSite = null, ?string $path = null): self
    {
        $cookie = $this->cookie($name);
        Assert::assertNotNull($cookie, sprintf('The response does not set the cookie "%s".', $name));
        if ($secure !== null) {
            Assert::assertSame($secure, $cookie->secure, sprintf('Cookie "%s" Secure attribute mismatch.', $name));
        }
        if ($httpOnly !== null) {
            Assert::assertSame($httpOnly, $cookie->httpOnly, sprintf('Cookie "%s" HttpOnly attribute mismatch.', $name));
        }
        if ($sameSite !== null) {
            Assert::assertSame(ucfirst(strtolower($sameSite)), $cookie->sameSite, sprintf('Cookie "%s" SameSite attribute mismatch.', $name));
        }
        if ($path !== null) {
            Assert::assertSame($path, $cookie->path, sprintf('Cookie "%s" Path attribute mismatch.', $name));
        }

        return $this;
    }

    private function now(): int
    {
        return $this->clock?->timestamp() ?? time();
    }

    // ---- Text content -------------------------------------------------------------------------------------

    public function assertSee(string $text): self
    {
        Assert::assertStringContainsString($text, $this->body(), $this->describe('The body does not contain the expected text.'));

        return $this;
    }

    public function assertDontSee(string $text): self
    {
        Assert::assertStringNotContainsString($text, $this->body(), 'The body contains text it should not contain.');

        return $this;
    }

    /** Like assertSee, against the body with HTML tags removed and entities decoded. */
    public function assertSeeText(string $text): self
    {
        Assert::assertStringContainsString($text, $this->plainText(), $this->describe('The visible text does not contain the expected text.'));

        return $this;
    }

    public function assertDontSeeText(string $text): self
    {
        Assert::assertStringNotContainsString($text, $this->plainText(), 'The visible text contains text it should not contain.');

        return $this;
    }

    public function assertBodySame(string $expected): self
    {
        Assert::assertSame($expected, $this->body(), 'The body differs from the expected content.');

        return $this;
    }

    // ---- JSON ---------------------------------------------------------------------------------------------

    /**
     * The body is JSON and, when `$subset` is given, contains it: every key of the subset exists with an equal
     * value (lists are compared by position).
     *
     * @param array<array-key, mixed>|null $subset
     */
    public function assertJson(?array $subset = null): self
    {
        $document = $this->decodedJson();
        if ($subset !== null) {
            Assert::assertTrue(is_array($document), $this->describe('The JSON body is not an object or array.'));
            self::assertSubset($subset, $document, '');
        }

        return $this;
    }

    public function assertExactJson(mixed $expected): self
    {
        Assert::assertSame(self::canonical($expected), self::canonical($this->decodedJson()), 'The JSON body differs from the expected document.');

        return $this;
    }

    public function assertJsonPath(string $path, mixed $expected): self
    {
        [$found, $value] = JsonPath::find($this->decodedJson(), $path);
        Assert::assertTrue($found, $this->describe(sprintf('The JSON path "%s" does not exist.', $path)));
        Assert::assertSame(self::canonical($expected), self::canonical($value), sprintf('The JSON path "%s" has an unexpected value.', $path));

        return $this;
    }

    public function assertJsonMissingPath(string $path): self
    {
        [$found] = JsonPath::find($this->decodedJson(), $path);
        Assert::assertFalse($found, sprintf('The JSON path "%s" should not exist.', $path));

        return $this;
    }

    public function assertJsonCount(int $count, string $path = ''): self
    {
        [$found, $value] = JsonPath::find($this->decodedJson(), $path);
        Assert::assertTrue($found && is_array($value), $this->describe(sprintf('The JSON path "%s" is not an array.', $path)));
        Assert::assertCount($count, $value, sprintf('The JSON path "%s" has an unexpected number of items.', $path));

        return $this;
    }

    // ---- Redirects ----------------------------------------------------------------------------------------

    /** The response is a redirect (3xx with Location) and, when given, points to `$location`. */
    public function assertRedirect(?string $location = null): self
    {
        Assert::assertTrue(
            in_array($this->status(), [301, 302, 303, 307, 308], true) && $this->response->hasHeader('Location'),
            $this->describe(sprintf('Expected a redirect, got status %d.', $this->status())),
        );
        if ($location !== null) {
            Assert::assertSame($this->normalizeLocation($location), $this->normalizeLocation($this->header('Location')), 'The redirect points elsewhere.');
        }

        return $this;
    }

    public function assertRedirectContains(string $fragment): self
    {
        $this->assertRedirect();
        Assert::assertStringContainsString($fragment, $this->header('Location'), 'The redirect location does not contain the expected text.');

        return $this;
    }

    // ---- Validation errors --------------------------------------------------------------------------------

    /**
     * The response reports validation errors for every given field: the status (422 by default) and a JSON object
     * at `$path` (default `errors`) keyed by field. Works with ValidationResult::messages() and ::toArray().
     * A field given as `field => text` also requires an error message containing the text.
     *
     * @param array<array-key, string> $fields
     */
    public function assertValidationErrors(array $fields, string $path = 'errors', ?int $status = 422): self
    {
        if ($status !== null) {
            $this->assertStatus($status);
        }
        $errors = $this->validationErrors($path);
        foreach ($fields as $key => $value) {
            $field = is_int($key) ? $value : $key;
            Assert::assertArrayHasKey($field, $errors, sprintf('No validation error was reported for "%s".', $field));
            if (!is_int($key)) {
                $messages = self::messagesOf($errors[$field]);
                $matched = array_filter($messages, static fn (string $message): bool => str_contains($message, $value));
                Assert::assertNotSame([], $matched, sprintf('No validation error for "%s" contains the expected text.', $field));
            }
        }

        return $this;
    }

    /** The field failed exactly this validator rule code (requires the ValidationResult::toArray() shape). */
    public function assertValidationErrorRule(string $field, string $rule, string $path = 'errors'): self
    {
        $errors = $this->validationErrors($path);
        Assert::assertArrayHasKey($field, $errors, sprintf('No validation error was reported for "%s".', $field));
        $rules = [];
        foreach (is_array($errors[$field]) ? $errors[$field] : [] as $entry) {
            if (is_array($entry) && isset($entry['rule']) && is_string($entry['rule'])) {
                $rules[] = $entry['rule'];
            }
        }
        Assert::assertContains($rule, $rules, sprintf('Field "%s" did not fail the rule "%s".', $field, $rule));

        return $this;
    }

    /** @param list<string> $fields */
    public function assertNoValidationErrors(array $fields = [], string $path = 'errors'): self
    {
        $isJson = $this->tryDecodeJson();
        if (!$isJson) {
            return $this;
        }
        [$found, $errors] = JsonPath::find($this->decodedJson(), $path);
        if (!$found || $errors === [] || $errors === null) {
            return $this;
        }
        Assert::assertIsArray($errors, sprintf('The JSON path "%s" is not an object.', $path));
        if ($fields === []) {
            Assert::assertSame([], array_keys($errors), 'Validation errors were reported.');
        }
        foreach ($fields as $field) {
            Assert::assertArrayNotHasKey($field, $errors, sprintf('A validation error was reported for "%s".', $field));
        }

        return $this;
    }

    // ---- Sensitive content --------------------------------------------------------------------------------

    /**
     * Neither the body nor any header contains one of the given secrets, in raw, JSON-escaped, URL-encoded,
     * HTML-escaped or base64 form. The failure message never prints the secret.
     *
     * @param list<string> $secrets
     */
    public function assertDoesNotExpose(array $secrets): self
    {
        $haystacks = ['body' => $this->body()];
        foreach ($this->response->getHeaders() as $name => $values) {
            $haystacks['header ' . $name] = implode("\n", $values);
        }
        foreach ($secrets as $index => $secret) {
            foreach (SensitiveData::encodings($secret) as $form) {
                foreach ($haystacks as $where => $content) {
                    if (str_contains($content, $form)) {
                        Assert::fail(sprintf('Secret #%d (%d bytes) is exposed in the %s.', $index + 1, strlen($secret), $where));
                    }
                }
            }
        }

        return $this;
    }

    /**
     * Neither the body nor any header shows content that should never leave the server: password hashes,
     * private keys, stack traces, PHP errors, SQL error states, DSNs with credentials or bearer tokens.
     *
     * @param list<string> $ignore detector names to skip, for an endpoint that legitimately returns one
     */
    public function assertNoSensitiveData(array $ignore = []): self
    {
        $haystacks = ['body' => $this->body()];
        foreach ($this->response->getHeaders() as $name => $values) {
            $haystacks['header ' . $name] = implode("\n", $values);
        }
        foreach ($haystacks as $where => $content) {
            $found = array_values(array_diff(SensitiveData::detect($content), $ignore));
            Assert::assertSame([], $found, sprintf('Sensitive content (%s) is exposed in the %s.', implode(', ', $found), $where));
        }

        return $this;
    }

    // ---- Internals ----------------------------------------------------------------------------------------

    private function decodedJson(): mixed
    {
        if (!$this->tryDecodeJson()) {
            Assert::fail($this->describe('The body is not valid JSON: ' . ($this->jsonError ?? 'unknown error') . '.'));
        }

        return $this->json;
    }

    private function tryDecodeJson(): bool
    {
        if (!$this->jsonDecoded) {
            $this->jsonDecoded = true;
            try {
                $this->json = json_decode($this->body(), true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (JsonException $failure) {
                $this->jsonError = $failure->getMessage();
            }
        }

        return $this->jsonError === null;
    }

    /** @return array<array-key, mixed> */
    private function validationErrors(string $path): array
    {
        [$found, $errors] = JsonPath::find($this->decodedJson(), $path);
        Assert::assertTrue($found && is_array($errors), $this->describe(sprintf('No validation error object at the JSON path "%s".', $path)));

        return $errors;
    }

    /** @return list<string> */
    private static function messagesOf(mixed $entries): array
    {
        $messages = [];
        foreach (is_array($entries) ? $entries : [$entries] as $entry) {
            if (is_string($entry)) {
                $messages[] = $entry;
            } elseif (is_array($entry) && isset($entry['message']) && is_string($entry['message'])) {
                $messages[] = $entry['message'];
            }
        }

        return $messages;
    }

    /**
     * @param array<array-key, mixed> $subset
     * @param array<array-key, mixed> $document
     */
    private static function assertSubset(array $subset, array $document, string $prefix): void
    {
        foreach ($subset as $key => $expected) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            Assert::assertArrayHasKey($key, $document, sprintf('The JSON body has no key "%s".', $path));
            if (is_array($expected) && is_array($document[$key]) && !array_is_list($expected)) {
                self::assertSubset($expected, $document[$key], $path);
                continue;
            }
            Assert::assertSame(self::canonical($expected), self::canonical($document[$key]), sprintf('The JSON key "%s" has an unexpected value.', $path));
        }
    }

    /** Normalize a value the way it round-trips through JSON (objects become arrays, keys sorted for objects). */
    private static function canonical(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = json_decode((string) json_encode($value), true);
        }
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value);
            }

            return array_map(self::canonical(...), $value);
        }

        return $value;
    }

    private function normalizeLocation(string $location): string
    {
        $uri = $this->request->getUri();
        $origin = $uri->getScheme() . '://' . $uri->getAuthority();
        if (str_starts_with($location, $origin . '/') || $location === $origin) {
            $location = substr($location, strlen($origin));
        }

        return $location === '' ? '/' : $location;
    }

    private function plainText(): string
    {
        $text = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $this->body());

        return html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function describe(string $message): string
    {
        return sprintf(
            "%s\nRequest: %s %s\nStatus: %d\nBody: %s",
            $message,
            $this->request->getMethod(),
            $this->request->getUri()->getPath(),
            $this->status(),
            SensitiveData::excerpt($this->body()),
        );
    }
}
