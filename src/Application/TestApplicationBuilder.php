<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Application;

use Closure;
use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Container\Lifetime;
use GouveaTech\Core\Environment\Environment;
use GouveaTech\Core\Module\Module;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;

/**
 * Builds a fresh GouveaTech Core application for one test. The environment is the explicit array given here
 * (never the process environment), APP_ENV defaults to `test`, and service substitutions go through the official
 * container API before the container freezes. Each boot() creates new Application, Container and Configuration
 * instances, so nothing a test registers or resolves is visible to the next test.
 */
final class TestApplicationBuilder
{
    /** @var array<string, string> */
    private array $environment;

    /** @var array<string, mixed> */
    private array $configuration;

    /** @var list<ServiceProvider> */
    private array $providers = [];

    /** @var list<Module> */
    private array $modules = [];

    /** @var array<string, array{kind: 'instance', value: mixed}|array{kind: 'factory', value: Closure, lifetime: Lifetime}> */
    private array $provided = [];

    /** @var array<string, array{kind: 'instance', value: mixed}|array{kind: 'factory', value: Closure, lifetime: Lifetime}> */
    private array $overrides = [];

    private bool $allowNonTestEnvironment = false;

    /**
     * @param array<string, string> $environment
     * @param array<string, mixed> $configuration
     */
    private function __construct(array $environment, array $configuration)
    {
        $this->environment = $environment + ['APP_ENV' => 'test'];
        $this->configuration = $configuration;
    }

    /**
     * @param array<string, string> $environment
     * @param array<string, mixed> $configuration
     */
    public static function create(array $environment = [], array $configuration = []): self
    {
        return new self($environment, $configuration);
    }

    /** @param array<string, string> $environment */
    public function withEnvironment(array $environment): self
    {
        $clone = clone $this;
        $clone->environment = array_replace($clone->environment, $environment);

        return $clone;
    }

    /** @param array<string, mixed> $configuration */
    public function withConfiguration(array $configuration): self
    {
        $clone = clone $this;
        $clone->configuration = array_replace($clone->configuration, $configuration);

        return $clone;
    }

    public function withProvider(ServiceProvider $provider): self
    {
        $clone = clone $this;
        $clone->providers[] = $provider;

        return $clone;
    }

    public function withModule(Module $module): self
    {
        $clone = clone $this;
        $clone->modules[] = $module;

        return $clone;
    }

    /** Register a new entry before the application providers run (providers that register only absent defaults keep it). */
    public function provide(string $id, mixed $instance): self
    {
        $clone = clone $this;
        $clone->provided[self::id($id)] = ['kind' => 'instance', 'value' => $instance];

        return $clone;
    }

    /** @param Closure(Container, array<string, mixed>): mixed $factory */
    public function provideFactory(string $id, Closure $factory, Lifetime $lifetime = Lifetime::SINGLETON): self
    {
        $clone = clone $this;
        $clone->provided[self::id($id)] = ['kind' => 'factory', 'value' => $factory, 'lifetime' => $lifetime];

        return $clone;
    }

    /**
     * Replace an entry an application provider registered. The boot fails when no provider registered it.
     * Objects a provider captured directly (instead of resolving from the container) are not affected.
     */
    public function override(string $id, mixed $instance): self
    {
        $clone = clone $this;
        $clone->overrides[self::id($id)] = ['kind' => 'instance', 'value' => $instance];

        return $clone;
    }

    /** @param Closure(Container, array<string, mixed>): mixed $factory */
    public function overrideFactory(string $id, Closure $factory, Lifetime $lifetime = Lifetime::SINGLETON): self
    {
        $clone = clone $this;
        $clone->overrides[self::id($id)] = ['kind' => 'factory', 'value' => $factory, 'lifetime' => $lifetime];

        return $clone;
    }

    /** Allow an APP_ENV other than `test`, for tests that exercise production-mode behaviour on synthetic data. */
    public function allowingNonTestEnvironment(): self
    {
        $clone = clone $this;
        $clone->allowNonTestEnvironment = true;

        return $clone;
    }

    public function boot(): TestApplication
    {
        if (!$this->allowNonTestEnvironment && $this->environment['APP_ENV'] !== 'test') {
            throw new InvalidTestConfigurationException('Test applications boot with APP_ENV=test unless allowingNonTestEnvironment() is used.');
        }

        $application = new Application(
            new ConfigRepository($this->configuration),
            new Container(),
            new Environment($this->environment),
        );

        if ($this->provided !== []) {
            $application->registerProvider(new ServiceDefinitionProvider('gouveatech.testing.provided', false, $this->provided));
        }
        $providerIds = [];
        foreach ($this->providers as $provider) {
            $application->registerProvider($provider);
            $providerIds[] = $provider->id();
        }
        foreach ($this->modules as $module) {
            $application->addModule($module);
            foreach ($module->providers() as $provider) {
                $providerIds[] = $provider->id();
            }
        }
        if ($this->overrides !== []) {
            $application->registerProvider(new ServiceDefinitionProvider(
                'gouveatech.testing.overrides',
                true,
                $this->overrides,
                array_values(array_unique($providerIds)),
            ));
        }

        $application->boot();

        return new TestApplication($application, $this->providers);
    }

    private static function id(string $id): string
    {
        if ($id === '' || trim($id) !== $id) {
            throw new InvalidTestConfigurationException('Service IDs must be non-empty strings without surrounding spaces.');
        }

        return $id;
    }
}
