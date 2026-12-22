<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Support;

use Closure;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Describes every request it receives as JSON, or delegates to a route closure keyed by "METHOD /path". */
final class EchoHandler implements RequestHandlerInterface
{
    /** @var list<ServerRequestInterface> */
    public array $received = [];

    /** @param array<string, Closure(ServerRequestInterface): ResponseInterface> $routes */
    public function __construct(private readonly array $routes = [])
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->received[] = $request;
        $route = $this->routes[$request->getMethod() . ' ' . $request->getUri()->getPath()] ?? null;
        if ($route !== null) {
            return $route($request);
        }

        $files = [];
        $uploaded = $request->getUploadedFiles();
        array_walk_recursive($uploaded, static function (mixed $file, string|int $key) use (&$files): void {
            if ($file instanceof UploadedFileInterface) {
                $files[] = [
                    'key' => $key,
                    'name' => $file->getClientFilename(),
                    'type' => $file->getClientMediaType(),
                    'size' => $file->getSize(),
                    'error' => $file->getError(),
                    'content' => $file->getError() === UPLOAD_ERR_OK ? self::printable((string) $file->getStream()) : null,
                ];
            }
        });

        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'method' => $request->getMethod(),
            'uri' => (string) $request->getUri(),
            'target' => $request->getRequestTarget(),
            'query' => $request->getQueryParams(),
            'headers' => array_map(static fn (array $values): string => implode(', ', $values), $request->getHeaders()),
            'cookies' => $request->getCookieParams(),
            'parsed' => $request->getParsedBody(),
            'body' => (string) $request->getBody(),
            'files' => $files,
            'server' => array_intersect_key($request->getServerParams(), array_flip(['HTTPS', 'REQUEST_METHOD', 'SERVER_NAME', 'REMOTE_ADDR'])),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private static function printable(string $content): string
    {
        return preg_match('//u', $content) === 1 ? $content : 'base64:' . base64_encode($content);
    }
}
