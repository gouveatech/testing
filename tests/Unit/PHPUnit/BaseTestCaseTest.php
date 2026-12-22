<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Unit\PHPUnit;

use Fiber;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Testing\Application\TestApplication;
use GouveaTech\Testing\Application\TestApplicationBuilder;
use GouveaTech\Testing\Clock\TestClock;
use GouveaTech\Testing\Exception\CleanupFailedException;
use GouveaTech\Testing\Multitenant\TenantTestScope;
use GouveaTech\Testing\PHPUnit\TestCase as ToolkitTestCase;
use GouveaTech\Testing\Session\InMemorySessionStore;
use GouveaTech\Testing\Session\TestSessions;
use GouveaTech\Testing\Tests\Support\EchoHandler;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Drives the optional base class directly: each scenario is one "test" whose teardown is called by hand, so the
 * cleanup and leak checks can be observed from outside.
 */
final class BaseTestCaseTest extends TestCase
{
    private static function harness(): ToolkitHarness
    {
        return new ToolkitHarness('testPlaceholder');
    }

    public function testCleanupRunsInReverseOrderAndStateIsFreshAfterwards(): void
    {
        $test = self::harness();
        $order = [];
        $test->exposeCleanup()->defer(static function () use (&$order): void { $order[] = 'first'; });
        $test->exposeCleanup()->defer(static function () use (&$order): void { $order[] = 'second'; });
        $clock = $test->exposeClock();
        $clock->advance(60);
        $app = $test->exposeBoot(TestApplicationBuilder::create());
        self::assertTrue($app->isRunning());

        $test->tearDownGouveaTechTesting();
        self::assertSame(['second', 'first'], $order);
        self::assertFalse($app->isRunning(), 'The application was shut down.');
        self::assertNotSame($clock, $test->exposeClock(), 'Every test gets a new clock.');
        self::assertSame(1_767_225_600, $test->exposeClock()->timestamp());
        $test->tearDownGouveaTechTesting();
    }

    public function testTheClientUsesTheTestClock(): void
    {
        $test = self::harness();
        $client = $test->exposeClient(new EchoHandler());
        self::assertSame('https://localhost/x', $client->get('/x')->json('uri'));
        $test->tearDownGouveaTechTesting();
    }

    public function testFailuresOfEveryCleanupAndCheckAreAggregated(): void
    {
        $test = self::harness();
        $ran = [];
        $test->exposeCleanup()->defer(static function () use (&$ran): void {
            $ran[] = 'cleanup a';
            throw new RuntimeException('cleanup a failed');
        }, 'close a');
        $test->exposeCleanup()->defer(static function () use (&$ran): void { $ran[] = 'cleanup b'; });
        $test->exposeVerify(static function () use (&$ran): void {
            $ran[] = 'check';
            throw new RuntimeException('leak found');
        }, 'custom leak');

        try {
            $test->tearDownGouveaTechTesting();
            self::fail('The failures were swallowed.');
        } catch (CleanupFailedException $failure) {
            self::assertSame(['cleanup b', 'cleanup a', 'check'], $ran);
            self::assertCount(2, $failure->failures());
            self::assertStringContainsString('close a', $failure->failures()[0]->getMessage());
            self::assertStringContainsString('After-test check "custom leak" failed: leak found', $failure->failures()[1]->getMessage());
        }
        $test->tearDownGouveaTechTesting();
    }

    public function testTenantContextLeakFailsTheTest(): void
    {
        $test = self::harness();
        $scope = $test->exposeTenantScope();
        $context = new TenantContext(new Tenant(TenantId::fromInteger(1001)));
        $scope->startFiber(static function () use ($scope, $context): void {
            $scope->run($context, static fn () => Fiber::suspend());
        });

        try {
            $test->tearDownGouveaTechTesting();
            self::fail('A leaked tenant context passed.');
        } catch (CleanupFailedException $failure) {
            self::assertStringContainsString('tenant context leak', $failure->failures()[0]->getMessage());
        }
        $scope->drainFibers();
    }

    public function testOpenSessionLeakFailsTheTest(): void
    {
        $test = self::harness();
        $sessions = $test->exposeSessions();
        self::assertSame($test->exposeClock(), $sessions->clock(), 'Sessions share the test clock.');
        $store = new InMemorySessionStore($sessions->storage());
        $store->start($sessions->configuration());

        try {
            $test->tearDownGouveaTechTesting();
            self::fail('An open session passed.');
        } catch (CleanupFailedException $failure) {
            self::assertStringContainsString('open test session', $failure->failures()[0]->getMessage());
        }
        $store->abort();
    }

    public function testCleanupStillRunsWhenTheTestBodyThrew(): void
    {
        $test = self::harness();
        $app = null;
        try {
            $app = $test->exposeBoot(TestApplicationBuilder::create());
            throw new RuntimeException('the test failed');
        } catch (RuntimeException) {
        }
        $test->tearDownGouveaTechTesting();
        self::assertNotNull($app);
        self::assertFalse($app->isRunning());
    }
}

/** @internal */
final class ToolkitHarness extends ToolkitTestCase
{
    public function testPlaceholder(): void
    {
        $this->expectNotToPerformAssertions();
    }

    public function exposeCleanup(): \GouveaTech\Testing\Lifecycle\CleanupStack
    {
        return $this->cleanup();
    }

    public function exposeClock(): TestClock
    {
        return $this->clock();
    }

    public function exposeBoot(TestApplicationBuilder $builder): TestApplication
    {
        return $this->bootApplication($builder);
    }

    public function exposeClient(EchoHandler $handler): \GouveaTech\Testing\Http\TestClient
    {
        return $this->client($handler);
    }

    public function exposeTenantScope(): TenantTestScope
    {
        return $this->tenantScope();
    }

    public function exposeSessions(): TestSessions
    {
        return $this->testSessions();
    }

    /** @param callable(): mixed $check */
    public function exposeVerify(callable $check, string $label): void
    {
        $this->verifyAfterTest($check, $label);
    }
}
