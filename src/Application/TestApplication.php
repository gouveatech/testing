<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Application;

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Application\ApplicationState;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Lifecycle\ExecutionScope;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\Testing\Clock\TestClock;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;
use GouveaTech\Testing\Exception\StateLeakException;
use GouveaTech\Testing\Http\TestClient;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A booted application owned by one test. shutdown() is idempotent and refuses to hide leaked scopes. */
final class TestApplication
{
    /** @param list<ServiceProvider> $providers */
    public function __construct(
        private readonly Application $application,
        private readonly array $providers,
    ) {
    }

    public function application(): Application
    {
        return $this->application;
    }

    public function container(): Container
    {
        return $this->application->container();
    }

    /**
     * Run `$operation` in a fresh Core execution scope of type TEST. Scoped services resolved inside belong to this
     * scope and are disposed when it closes, also when the operation throws.
     *
     * @template TResult
     * @param callable(ExecutionScope): TResult $operation
     * @return TResult
     */
    public function run(callable $operation, string $label = 'test'): mixed
    {
        return $this->application->run(WorkUnitType::TEST, $operation, $label);
    }

    /**
     * The registered provider instance of this class (the first one), for providers that expose services after
     * boot, such as HttpServiceProvider::kernel().
     *
     * @template TProvider of ServiceProvider
     * @param class-string<TProvider> $class
     * @return TProvider
     */
    public function provider(string $class): ServiceProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider instanceof $class) {
                return $provider;
            }
        }

        throw new InvalidTestConfigurationException(sprintf('No provider of class "%s" was registered.', $class));
    }

    /** The official HTTP kernel, when gouveatech/http's HttpServiceProvider is registered. */
    public function httpKernel(): RequestHandlerInterface
    {
        if (!class_exists(\GouveaTech\Http\Provider\HttpServiceProvider::class)) {
            throw new InvalidTestConfigurationException('gouveatech/http is not installed.');
        }

        return $this->provider(\GouveaTech\Http\Provider\HttpServiceProvider::class)->kernel();
    }

    /**
     * A test client for the HTTP kernel (or `$handler`), using the application's PSR-17 factories when the
     * container has them.
     */
    public function client(?RequestHandlerInterface $handler = null, string $baseUri = 'https://localhost', ?TestClock $clock = null): TestClient
    {
        $container = $this->container();
        $factory = static function (string $id) use ($container): ?object {
            if (!$container->has($id)) {
                return null;
            }
            $service = $container->get($id);

            return is_object($service) ? $service : null;
        };
        $requests = $factory(ServerRequestFactoryInterface::class);
        $streams = $factory(StreamFactoryInterface::class);
        $uploads = $factory(UploadedFileFactoryInterface::class);
        $uris = $factory(UriFactoryInterface::class);

        return new TestClient(
            $handler ?? $this->httpKernel(),
            $requests instanceof ServerRequestFactoryInterface ? $requests : null,
            $streams instanceof StreamFactoryInterface ? $streams : null,
            $uploads instanceof UploadedFileFactoryInterface ? $uploads : null,
            $uris instanceof UriFactoryInterface ? $uris : null,
            $baseUri,
            $clock,
        );
    }

    public function isRunning(): bool
    {
        return $this->application->state() === ApplicationState::RUNNING;
    }

    /** Fails when an execution scope is still open (for example inside a suspended Fiber). */
    public function assertNoActiveScopes(): void
    {
        $active = $this->container()->activeScopeCount();
        if ($active > 0) {
            throw new StateLeakException(sprintf('%d execution scope(s) are still active; close Fiber scopes before the test ends.', $active));
        }
    }

    public function shutdown(): void
    {
        if (!$this->isRunning()) {
            return;
        }
        $this->assertNoActiveScopes();
        $this->application->shutdown();
    }
}
