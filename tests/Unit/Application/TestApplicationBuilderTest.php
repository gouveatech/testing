<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Unit\Application;

use Fiber;
use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Container\DisposableInterface;
use GouveaTech\Core\Container\Lifetime;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\Core\Module\Module;
use GouveaTech\Core\Module\ModuleMetadata;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\Testing\Application\TestApplicationBuilder;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;
use GouveaTech\Testing\Exception\StateLeakException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class TestApplicationBuilderTest extends TestCase
{
    private static function builder(): TestApplicationBuilder
    {
        return TestApplicationBuilder::create()->withProvider(new GreeterProvider());
    }

    /** The exception, or any exception it wraps, has a message containing `$text`. */
    private static function assertChainContains(Throwable $failure, string $text): void
    {
        $messages = [];
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            $messages[] = $current->getMessage();
        }
        self::assertStringContainsString($text, implode(' | ', $messages));
    }

    public function testEveryBootCreatesAnIsolatedApplication(): void
    {
        $builder = self::builder();
        $first = $builder->boot();
        $second = $builder->boot();
        try {
            self::assertNotSame($first->container(), $second->container());
            $greeter = $first->container()->get('greeter');
            self::assertInstanceOf(Greeter::class, $greeter);
            $greeter->greeted[] = 'state from the first test';
            $other = $second->container()->get('greeter');
            self::assertInstanceOf(Greeter::class, $other);
            self::assertSame([], $other->greeted);
            self::assertTrue($first->isRunning());
        } finally {
            $first->shutdown();
            $second->shutdown();
        }
        self::assertFalse($first->isRunning());
        $first->shutdown();
    }

    public function testTheBuilderIsImmutable(): void
    {
        $base = TestApplicationBuilder::create();
        $extended = $base->withProvider(new GreeterProvider())->provide('extra', 1)->withConfiguration(['a' => 1])->withEnvironment(['X' => 'y']);
        self::assertNotSame($base, $extended);
        $app = $base->boot();
        try {
            self::assertFalse($app->container()->has('greeter'));
            self::assertFalse($app->container()->has('extra'));
            self::assertNull($app->application()->configuration()->get('a'));
        } finally {
            $app->shutdown();
        }
    }

    public function testEnvironmentIsExplicitAndNeverReadFromTheProcess(): void
    {
        putenv('GT_TESTING_PROCESS_ONLY=leaked');
        $_ENV['GT_TESTING_PROCESS_ONLY'] = 'leaked';
        try {
            $app = TestApplicationBuilder::create(['APP_KEY' => 'synthetic'], ['app' => ['name' => 'notes']])->withEnvironment(['EXTRA' => '1'])->boot();
            $environment = $app->application()->environment();
            self::assertSame('test', $environment->get('APP_ENV'));
            self::assertSame('synthetic', $environment->get('APP_KEY'));
            self::assertSame('1', $environment->get('EXTRA'));
            self::assertFalse($environment->has('GT_TESTING_PROCESS_ONLY'));
            self::assertSame('notes', $app->application()->configuration()->get('app.name'));
            $app->shutdown();
        } finally {
            putenv('GT_TESTING_PROCESS_ONLY');
            unset($_ENV['GT_TESTING_PROCESS_ONLY']);
        }
    }

    public function testNonTestEnvironmentsNeedAnExplicitOptIn(): void
    {
        foreach (['production', 'local', ''] as $env) {
            try {
                TestApplicationBuilder::create(['APP_ENV' => $env])->boot();
                self::fail('Booted with APP_ENV=' . $env);
            } catch (InvalidTestConfigurationException $refused) {
                self::assertStringContainsString('APP_ENV=test', $refused->getMessage());
            }
        }
        $app = TestApplicationBuilder::create(['APP_ENV' => 'production'])->allowingNonTestEnvironment()->boot();
        self::assertTrue($app->application()->environment()->isProduction());
        $app->shutdown();
    }

    public function testProvideRegistersEntriesThatProvidersKeepAsDefaults(): void
    {
        $custom = new Greeter('custom');
        $app = self::builder()->provide('greeter.default', $custom)->provideFactory('clock.label', static fn (): string => 'synthetic')->boot();
        try {
            self::assertSame($custom, $app->container()->get('greeter.default'), 'A provider that registers only absent defaults keeps the provided entry.');
            self::assertSame('synthetic', $app->container()->get('clock.label'));
        } finally {
            $app->shutdown();
        }

        try {
            self::builder()->provide('greeter', new Greeter('dup'))->boot();
            self::fail('A provided entry silently replaced a provider registration.');
        } catch (Throwable $failure) {
            self::assertChainContains($failure, 'already registered');
        }
    }

    public function testOverrideReplacesProviderEntriesAfterEveryProviderRan(): void
    {
        $double = new Greeter('double');
        $app = self::builder()->override('greeter', $double)->overrideFactory('greeting', static fn (Container $c): string => 'hi from override', Lifetime::TRANSIENT)->boot();
        try {
            self::assertSame($double, $app->container()->get('greeter'));
            self::assertSame('hi from override', $app->container()->get('greeting'));
        } finally {
            $app->shutdown();
        }

        $module = TestApplicationBuilder::create()->withModule(new GreeterModule())->override('greeter', $double)->boot();
        try {
            self::assertSame($double, $module->container()->get('greeter'), 'Module providers are overridden too.');
        } finally {
            $module->shutdown();
        }
    }

    public function testOverridingAnUnknownEntryFailsTheBoot(): void
    {
        try {
            self::builder()->override('greter', new Greeter('typo'))->boot();
            self::fail('An override of an unregistered entry was accepted.');
        } catch (Throwable $failure) {
            self::assertChainContains($failure, 'no provider registered it');
        }
    }

    public function testInvalidIdsAreRefused(): void
    {
        $this->expectException(InvalidTestConfigurationException::class);
        TestApplicationBuilder::create()->provide('', 1);
    }

    public function testScopedServicesAreDisposedAfterEachRunEvenOnFailure(): void
    {
        $app = self::builder()->boot();
        try {
            $first = $app->run(static fn (): mixed => $app->container()->get('session.data'));
            self::assertInstanceOf(ScopedResource::class, $first);
            self::assertTrue($first->closed);

            $captured = null;
            try {
                $app->run(static function () use (&$captured, $app): never {
                    $captured = $app->container()->get('session.data');
                    throw new RuntimeException('test failed');
                });
            } catch (RuntimeException) {
            }
            self::assertInstanceOf(ScopedResource::class, $captured);
            self::assertTrue($captured->closed, 'The scope closed although the operation threw.');
            self::assertNotSame($first, $captured);
            $app->assertNoActiveScopes();
        } finally {
            $app->shutdown();
        }
    }

    public function testAScopeLeakedInAFiberIsReported(): void
    {
        $app = self::builder()->boot();
        $fiber = new Fiber(static function () use ($app): void {
            $app->application()->run(WorkUnitType::FIBER, static function (): void {
                Fiber::suspend('inside scope');
            });
        });
        self::assertSame('inside scope', $fiber->start());
        try {
            $app->shutdown();
            self::fail('The leaked scope was hidden.');
        } catch (StateLeakException $leak) {
            self::assertStringContainsString('1 execution scope', $leak->getMessage());
            self::assertTrue($app->isRunning());
        }
        $fiber->resume();
        self::assertTrue($fiber->isTerminated());
        $app->assertNoActiveScopes();
        $app->shutdown();
    }

    public function testProviderLookupAndMissingHttp(): void
    {
        $app = self::builder()->boot();
        try {
            self::assertInstanceOf(GreeterProvider::class, $app->provider(GreeterProvider::class));
            $this->expectException(InvalidTestConfigurationException::class);
            $app->httpKernel();
        } finally {
            $app->shutdown();
        }
    }
}

final class Greeter
{
    /** @var list<string> */
    public array $greeted = [];

    public function __construct(public readonly string $name)
    {
    }
}

final class ScopedResource implements DisposableInterface
{
    public bool $closed = false;

    public function close(): void
    {
        $this->closed = true;
    }
}

final class GreeterProvider implements ServiceProvider
{
    public function id(): string
    {
        return 'tests.greeter';
    }

    public function dependencies(): array
    {
        return [];
    }

    public function register(Container $container, ConfigRepository $configuration): void
    {
        $container->factory('greeter', static fn (): Greeter => new Greeter('real'), Lifetime::SINGLETON);
        $container->factory('greeting', static fn (): string => 'hi', Lifetime::TRANSIENT);
        $container->factory('session.data', static fn (): ScopedResource => new ScopedResource(), Lifetime::SCOPED);
        if (!$container->has('greeter.default')) {
            $container->instance('greeter.default', new Greeter('default'));
        }
    }

    public function boot(Application $application): void
    {
    }

    public function shutdown(Application $application): void
    {
    }
}

final class GreeterModule implements Module
{
    public function metadata(): ModuleMetadata
    {
        return new ModuleMetadata('tests.greeter-module', '1.0.0');
    }

    public function configuration(): array
    {
        return [];
    }

    public function providers(): array
    {
        return [new GreeterProvider()];
    }
}

