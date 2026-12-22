<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Http;

use GouveaTech\Testing\Clock\TestClock;
use GouveaTech\Testing\Exception\ExternalRedirectException;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;
use GouveaTech\Testing\Exception\TooManyRedirectsException;
use JsonException;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * In-process HTTP client for any PSR-15 request handler (the official HttpKernel, a middleware pipeline or a
 * single handler). It builds PSR-7 server requests the way the SAPI would, keeps a cookie jar like a browser and
 * never opens a socket: the base URI only names the virtual host. Redirects are followed only when enabled and
 * only to the base host or to hosts explicitly allowed; any other redirect fails without being requested.
 *
 * Configuration methods (`with*`) return a new client; requests update this client's own cookie jar.
 */
final class TestClient
{
    private const OPTION_KEYS = ['query', 'headers', 'cookies', 'form', 'json', 'files', 'body', 'server'];

    private ServerRequestFactoryInterface $requests;
    private StreamFactoryInterface $streams;
    private UploadedFileFactoryInterface $uploads;
    private UriFactoryInterface $uris;
    private UriInterface $baseUri;
    private CookieJar $cookies;

    /** @var array<string, list<string>> */
    private array $defaultHeaders = [];

    /** @var array<string, mixed> */
    private array $attributes = [];

    /** @var array<string, mixed> */
    private array $serverParams = [];

    private int $maxRedirects = 0;

    /** @var list<string> lowercase hosts redirects may go to, besides the base host */
    private array $allowedRedirectHosts = [];

    public function __construct(
        private readonly RequestHandlerInterface $handler,
        ?ServerRequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?UploadedFileFactoryInterface $uploadedFileFactory = null,
        ?UriFactoryInterface $uriFactory = null,
        string $baseUri = 'https://localhost',
        private readonly ?TestClock $clock = null,
    ) {
        if ($requestFactory === null || $streamFactory === null || $uploadedFileFactory === null || $uriFactory === null) {
            $default = self::defaultFactory();
            $requestFactory ??= $default;
            $streamFactory ??= $default;
            $uploadedFileFactory ??= $default;
            $uriFactory ??= $default;
        }
        $this->requests = $requestFactory;
        $this->streams = $streamFactory;
        $this->uploads = $uploadedFileFactory;
        $this->uris = $uriFactory;

        $base = $this->uris->createUri($baseUri);
        if (!in_array(strtolower($base->getScheme()), ['http', 'https'], true) || $base->getHost() === '') {
            throw new InvalidTestConfigurationException('The base URI must be an absolute http(s) URI with a host.');
        }
        if ($base->getQuery() !== '' || $base->getFragment() !== '' || $base->getUserInfo() !== '') {
            throw new InvalidTestConfigurationException('The base URI must not carry a query, fragment or user info.');
        }
        $this->baseUri = $base->withPath(rtrim($base->getPath(), '/'));
        $this->cookies = new CookieJar();
    }

    public function __clone()
    {
        $this->cookies = clone $this->cookies;
    }

    public function cookies(): CookieJar
    {
        return $this->cookies;
    }

    public function baseUri(): UriInterface
    {
        return $this->baseUri;
    }

    public function withHeader(string $name, string $value): self
    {
        self::assertHeaderName($name);
        $clone = clone $this;
        $clone->defaultHeaders[$name] = [$value];

        return $clone;
    }

    public function withoutHeader(string $name): self
    {
        $clone = clone $this;
        foreach (array_keys($clone->defaultHeaders) as $existing) {
            if (strcasecmp($existing, $name) === 0) {
                unset($clone->defaultHeaders[$existing]);
            }
        }

        return $clone;
    }

    /** Store a cookie for the base host, as if the application had set it. */
    public function withCookie(string $name, string $value, string $path = '/', bool $secure = false): self
    {
        $clone = clone $this;
        $clone->cookies->store(new Cookie($name, $value, strtolower($this->baseUri->getHost()), true, $path, null, $secure), $this->now());

        return $clone;
    }

    public function withoutCookie(string $name): self
    {
        $clone = clone $this;
        $clone->cookies->remove($name);

        return $clone;
    }

    public function withoutCookies(): self
    {
        $clone = clone $this;
        $clone->cookies->clear();

        return $clone;
    }

    /**
     * A request attribute added to every request. Attributes bypass the HTTP layer that would normally set them,
     * so they suit handler-level tests only; see the authentication helpers for the difference.
     */
    public function withAttribute(string $name, mixed $value): self
    {
        $clone = clone $this;
        $clone->attributes[$name] = $value;

        return $clone;
    }

    public function withoutAttribute(string $name): self
    {
        $clone = clone $this;
        unset($clone->attributes[$name]);

        return $clone;
    }

    /** @param array<string, mixed> $serverParams */
    public function withServerParams(array $serverParams): self
    {
        $clone = clone $this;
        $clone->serverParams = array_replace($clone->serverParams, $serverParams);

        return $clone;
    }

    /**
     * Follow up to `$maxRedirects` redirects to the base host or to `$allowedHosts`. A redirect anywhere else
     * throws ExternalRedirectException before anything is requested.
     *
     * @param array<array-key, string> $allowedHosts
     */
    public function followingRedirects(int $maxRedirects = 5, array $allowedHosts = []): self
    {
        if ($maxRedirects < 1 || $maxRedirects > 20) {
            throw new InvalidTestConfigurationException('The redirect limit must be between 1 and 20.');
        }
        $clone = clone $this;
        $clone->maxRedirects = $maxRedirects;
        $clone->allowedRedirectHosts = array_values(array_map('strtolower', $allowedHosts));

        return $clone;
    }

    public function withoutFollowingRedirects(): self
    {
        $clone = clone $this;
        $clone->maxRedirects = 0;
        $clone->allowedRedirectHosts = [];

        return $clone;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string|list<string>> $headers
     */
    public function get(string $uri, array $query = [], array $headers = []): TestResponse
    {
        return $this->request('GET', $uri, ['query' => $query, 'headers' => $headers]);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string|list<string>> $headers
     */
    public function head(string $uri, array $query = [], array $headers = []): TestResponse
    {
        return $this->request('HEAD', $uri, ['query' => $query, 'headers' => $headers]);
    }

    /** @param array<string, string|list<string>> $headers */
    public function options(string $uri, array $headers = []): TestResponse
    {
        return $this->request('OPTIONS', $uri, ['headers' => $headers]);
    }

    /**
     * A form submission (application/x-www-form-urlencoded, or multipart/form-data when files are given).
     *
     * @param array<string, mixed> $form
     * @param array<string, string|list<string>> $headers
     * @param array<string, mixed> $files SyntheticUpload values, possibly nested in arrays
     */
    public function post(string $uri, array $form = [], array $headers = [], array $files = []): TestResponse
    {
        return $this->request('POST', $uri, ['form' => $form, 'headers' => $headers, 'files' => $files]);
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, string|list<string>> $headers
     * @param array<string, mixed> $files
     */
    public function put(string $uri, array $form = [], array $headers = [], array $files = []): TestResponse
    {
        return $this->request('PUT', $uri, ['form' => $form, 'headers' => $headers, 'files' => $files]);
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, string|list<string>> $headers
     * @param array<string, mixed> $files
     */
    public function patch(string $uri, array $form = [], array $headers = [], array $files = []): TestResponse
    {
        return $this->request('PATCH', $uri, ['form' => $form, 'headers' => $headers, 'files' => $files]);
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, string|list<string>> $headers
     */
    public function delete(string $uri, array $form = [], array $headers = []): TestResponse
    {
        return $this->request('DELETE', $uri, ['form' => $form, 'headers' => $headers]);
    }

    /**
     * A JSON request: the body is the encoded data, Content-Type and Accept are application/json, and the parsed
     * body stays null, as the SAPI leaves it.
     *
     * @param array<string, string|list<string>> $headers
     */
    public function json(string $method, string $uri, mixed $data = [], array $headers = []): TestResponse
    {
        return $this->request($method, $uri, ['json' => $data, 'headers' => $headers]);
    }

    /** @param array<string, string|list<string>> $headers */
    public function getJson(string $uri, array $headers = []): TestResponse
    {
        return $this->request('GET', $uri, ['headers' => ['Accept' => 'application/json'] + $headers]);
    }

    /** @param array<string, string|list<string>> $headers */
    public function postJson(string $uri, mixed $data = [], array $headers = []): TestResponse
    {
        return $this->json('POST', $uri, $data, $headers);
    }

    /** @param array<string, string|list<string>> $headers */
    public function putJson(string $uri, mixed $data = [], array $headers = []): TestResponse
    {
        return $this->json('PUT', $uri, $data, $headers);
    }

    /** @param array<string, string|list<string>> $headers */
    public function patchJson(string $uri, mixed $data = [], array $headers = []): TestResponse
    {
        return $this->json('PATCH', $uri, $data, $headers);
    }

    /** @param array<string, string|list<string>> $headers */
    public function deleteJson(string $uri, mixed $data = [], array $headers = []): TestResponse
    {
        return $this->json('DELETE', $uri, $data, $headers);
    }

    /**
     * Send any request. Options: query, headers, cookies (extra, for this request only), form, json, files,
     * body (raw string) and server (extra server params). form/json/body are mutually exclusive.
     *
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $uri, array $options = []): TestResponse
    {
        $request = $this->buildRequest($method, $uri, $options);
        $chain = [];
        $hops = 0;
        $credentialsStripped = false;

        while (true) {
            $response = $this->handler->handle($request);
            $this->cookies->receive($response, $request->getUri(), $this->now());

            $status = $response->getStatusCode();
            $location = $response->getHeaderLine('Location');
            if ($this->maxRedirects === 0 || !in_array($status, [301, 302, 303, 307, 308], true) || $location === '') {
                return new TestResponse($response, $request, $chain, $this->clock);
            }

            if ($hops >= $this->maxRedirects) {
                throw new TooManyRedirectsException(sprintf('More than %d redirects were followed.', $this->maxRedirects));
            }
            $target = $this->resolveLocation($request->getUri(), $location);
            if (!$this->mayFollow($target, $request->getUri())) {
                throw new ExternalRedirectException(sprintf(
                    'Refusing to follow a redirect to the host "%s"; allow it with followingRedirects(..., allowedHosts: [...]).',
                    $target->getHost(),
                ));
            }

            $chain[] = new RedirectHop($request->getMethod(), (string) $request->getUri(), $status, $location);
            $hops++;
            $keepsMethod = $status === 307 || $status === 308;
            $nextMethod = $keepsMethod ? $request->getMethod() : ($request->getMethod() === 'HEAD' ? 'HEAD' : 'GET');
            $nextOptions = $keepsMethod ? $options : ['headers' => $options['headers'] ?? [], 'server' => $options['server'] ?? []];
            unset($nextOptions['query']);
            $previousUri = $request->getUri();
            $request = $this->buildRequest($nextMethod, (string) $target, $nextOptions);
            if (!$this->sameOrigin($previousUri, $target)) {
                $credentialsStripped = true;
            }
            if ($credentialsStripped) {
                $request = $this->sanitizeRedirectCredentials($request, $target);
            }
        }
    }

    /** @param array<string, mixed> $options */
    public function buildRequest(string $method, string $uri, array $options = []): ServerRequestInterface
    {
        $method = strtoupper($method);
        if (preg_match('/\A[A-Z]{1,20}\z/D', $method) !== 1) {
            throw new InvalidTestConfigurationException('The HTTP method is invalid.');
        }
        $unknown = array_diff(array_keys($options), self::OPTION_KEYS);
        if ($unknown !== []) {
            throw new InvalidTestConfigurationException('Unknown request option(s): ' . implode(', ', $unknown) . '.');
        }
        $bodyKinds = array_filter(
            ['form' => $options['form'] ?? [], 'json' => array_key_exists('json', $options), 'body' => $options['body'] ?? null],
            static fn (mixed $value): bool => $value !== [] && $value !== null && $value !== false,
        );
        if (count($bodyKinds) > 1) {
            throw new InvalidTestConfigurationException('Use only one of form, json or body in one request.');
        }

        $target = $this->resolveTarget($uri);
        $query = self::arrayOption($options, 'query');
        $queryParams = [];
        parse_str($target->getQuery(), $queryParams);
        if ($query !== []) {
            $queryParams = array_replace_recursive($queryParams, $query);
            $target = $target->withQuery(http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986));
        }

        $https = strtolower($target->getScheme()) === 'https';
        $port = $target->getPort() ?? ($https ? 443 : 80);
        $server = array_replace([
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $target->getPath() . ($target->getQuery() === '' ? '' : '?' . $target->getQuery()),
            'QUERY_STRING' => $target->getQuery(),
            'SERVER_NAME' => $target->getHost(),
            'SERVER_PORT' => (string) $port,
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_TIME' => $this->now(),
            'REQUEST_TIME_FLOAT' => (float) $this->now(),
        ] + ($https ? ['HTTPS' => 'on'] : []), $this->serverParams, self::arrayOption($options, 'server'));

        $request = $this->requests->createServerRequest($method, $target, $server)
            ->withProtocolVersion('1.1')
            ->withQueryParams($queryParams)
            ->withHeader('Host', $target->getHost() . ($target->getPort() === null ? '' : ':' . $target->getPort()));

        foreach ($this->defaultHeaders as $name => $values) {
            $request = $request->withHeader($name, $values);
        }
        foreach (self::arrayOption($options, 'headers') as $name => $value) {
            if (!is_string($name)) {
                throw new InvalidTestConfigurationException('Header names must be strings.');
            }
            self::assertHeaderName($name);
            $request = $request->withHeader($name, self::headerValue($value));
        }

        $cookies = $this->cookies->forUri($target, $this->now());
        foreach (self::arrayOption($options, 'cookies') as $name => $value) {
            if (!is_string($name) || !is_scalar($value)) {
                throw new InvalidTestConfigurationException('Request cookies must map names to scalar values.');
            }
            $cookies[$name] = (string) $value;
        }
        if ($cookies !== []) {
            $pairs = [];
            foreach ($cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $request = $request->withCookieParams($cookies)->withHeader('Cookie', implode('; ', $pairs));
        }

        $files = self::arrayOption($options, 'files');
        if (array_key_exists('json', $options)) {
            try {
                $encoded = json_encode($options['json'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            } catch (JsonException $failure) {
                throw new InvalidTestConfigurationException('The JSON request data cannot be encoded.', 0, $failure);
            }
            $request = $request->withBody($this->streams->createStream($encoded))
                ->withHeader('Content-Type', 'application/json');
            if (!$request->hasHeader('Accept')) {
                $request = $request->withHeader('Accept', 'application/json');
            }
        } elseif (isset($options['body'])) {
            if (!is_string($options['body'])) {
                throw new InvalidTestConfigurationException('The raw body must be a string.');
            }
            $request = $request->withBody($this->streams->createStream($options['body']));
        } elseif ($files !== []) {
            $boundary = 'gouveatech-testing-' . bin2hex(random_bytes(8));
            // As with the SAPI, a multipart body is exposed only as parsed fields and uploaded files.
            $request = $request->withParsedBody(self::arrayOption($options, 'form'))
                ->withUploadedFiles($this->uploadedFiles($files))
                ->withHeader('Content-Type', 'multipart/form-data; boundary=' . $boundary);
        } elseif (isset($options['form']) && $options['form'] !== []) {
            $form = self::arrayOption($options, 'form');
            $request = $request->withParsedBody($form)
                ->withBody($this->streams->createStream(http_build_query($form, '', '&')))
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded');
        }

        foreach ($this->attributes as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return $request;
    }

    private function now(): int
    {
        return $this->clock?->timestamp() ?? time();
    }

    private function resolveTarget(string $uri): UriInterface
    {
        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $uri) === 1) {
            $absolute = $this->uris->createUri($uri);
            if (!in_array(strtolower($absolute->getScheme()), ['http', 'https'], true) || $absolute->getHost() === '') {
                throw new InvalidTestConfigurationException('Absolute request URIs must be http(s) with a host.');
            }

            return $absolute->withFragment('');
        }
        if (str_starts_with($uri, '//')) {
            return $this->uris->createUri($this->baseUri->getScheme() . ':' . $uri)->withFragment('');
        }

        $relative = $this->uris->createUri($uri);
        $path = $relative->getPath();
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }

        return $this->baseUri
            ->withPath($this->baseUri->getPath() . $path)
            ->withQuery($relative->getQuery());
    }

    private function resolveLocation(UriInterface $current, string $location): UriInterface
    {
        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $location) === 1) {
            return $this->uris->createUri($location)->withFragment('');
        }
        if (str_starts_with($location, '//')) {
            return $this->uris->createUri($current->getScheme() . ':' . $location)->withFragment('');
        }
        $relative = $this->uris->createUri($location);
        $path = $relative->getPath();
        if ($path === '') {
            $path = $current->getPath();
        } elseif ($path[0] !== '/') {
            $directory = substr($current->getPath(), 0, (int) strrpos($current->getPath(), '/') + 1);
            $path = ($directory === '' ? '/' : $directory) . $path;
        }

        return $current->withPath($path)->withQuery($relative->getQuery())->withFragment('');
    }

    private function mayFollow(UriInterface $target, UriInterface $current): bool
    {
        $scheme = strtolower($target->getScheme());
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        $host = strtolower($target->getHost());
        if ($this->sameOrigin($current, $target) || $this->sameOrigin($this->baseUri, $target)) {
            return true;
        }

        return in_array($host, $this->allowedRedirectHosts, true);
    }

    private function sameOrigin(UriInterface $left, UriInterface $right): bool
    {
        return strtolower($left->getScheme()) === strtolower($right->getScheme())
            && strtolower($left->getHost()) === strtolower($right->getHost())
            && $this->effectivePort($left) === $this->effectivePort($right);
    }

    private function effectivePort(UriInterface $uri): ?int
    {
        if ($uri->getPort() !== null) {
            return $uri->getPort();
        }

        return match (strtolower($uri->getScheme())) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
    }

    private function sanitizeRedirectCredentials(ServerRequestInterface $request, UriInterface $target): ServerRequestInterface
    {
        foreach (['Authorization', 'Proxy-Authorization', 'Cookie', 'Cookie2', 'Host'] as $header) {
            $request = $request->withoutHeader($header);
        }

        // Only cookies scoped by the jar to the destination URI may cross an origin boundary. Per-request cookie
        // options and raw Cookie headers belong to the original origin and are intentionally discarded.
        $cookies = $this->cookies->forUri($target, $this->now());
        $request = $request->withCookieParams($cookies);
        if ($cookies !== []) {
            $pairs = [];
            foreach ($cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $request = $request->withHeader('Cookie', implode('; ', $pairs));
        }
        $request = $request->withHeader('Host', $this->hostHeader($target));

        return $request;
    }

    private function hostHeader(UriInterface $uri): string
    {
        $host = trim($uri->getHost(), '[]');
        if (str_contains($host, ':')) {
            $host = '[' . $host . ']';
        }
        $port = $uri->getPort();
        $defaultPort = match (strtolower($uri->getScheme())) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
        if ($port !== null && $port !== $defaultPort) {
            $host .= ':' . $port;
        }

        return $host;
    }

    /**
     * @param array<array-key, mixed> $files
     * @return array<array-key, mixed>
     */
    private function uploadedFiles(array $files): array
    {
        $result = [];
        foreach ($files as $key => $file) {
            if (is_array($file)) {
                $result[$key] = $this->uploadedFiles($file);
            } elseif ($file instanceof SyntheticUpload) {
                $result[$key] = $this->uploadedFile($file);
            } else {
                throw new InvalidTestConfigurationException('Uploaded files must be SyntheticUpload instances.');
            }
        }

        return $result;
    }

    private function uploadedFile(SyntheticUpload $file): UploadedFileInterface
    {
        return $this->uploads->createUploadedFile(
            $this->streams->createStream($file->content),
            strlen($file->content),
            $file->error,
            $file->clientFilename,
            $file->clientMediaType,
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return array<array-key, mixed>
     */
    private static function arrayOption(array $options, string $name): array
    {
        $value = $options[$name] ?? [];
        if (!is_array($value)) {
            throw new InvalidTestConfigurationException(sprintf('The "%s" request option must be an array.', $name));
        }

        return $value;
    }

    /** @return string|list<string> */
    private static function headerValue(mixed $value): string|array
    {
        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_array($value) && $value !== []) {
            $values = [];
            foreach ($value as $item) {
                if (!is_string($item) && !is_int($item) && !is_float($item)) {
                    throw new InvalidTestConfigurationException('Header values must be strings or numbers.');
                }
                $values[] = (string) $item;
            }

            return $values;
        }

        throw new InvalidTestConfigurationException('Header values must be strings, numbers or non-empty lists of them.');
    }

    private static function assertHeaderName(string $name): void
    {
        if (preg_match('/\A[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/D', $name) !== 1) {
            throw new InvalidTestConfigurationException('The header name is invalid.');
        }
    }

    private static function defaultFactory(): ServerRequestFactoryInterface&StreamFactoryInterface&UploadedFileFactoryInterface&UriFactoryInterface
    {
        if (!class_exists(\Nyholm\Psr7\Factory\Psr17Factory::class)) {
            throw new InvalidTestConfigurationException(
                'No PSR-17 factories were given and nyholm/psr7 is not installed; pass factories or require nyholm/psr7.',
            );
        }

        return new \Nyholm\Psr7\Factory\Psr17Factory();
    }
}
