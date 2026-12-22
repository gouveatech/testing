<?php

declare(strict_types=1);

namespace GouveaTech\Testing\PHPUnit;

use Closure;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Testing\Application\TestApplication;
use GouveaTech\Testing\Application\TestApplicationBuilder;
use GouveaTech\Testing\Clock\TestClock;
use GouveaTech\Testing\Database\DatabaseGuard;
use GouveaTech\Testing\Database\TestDatabase;
use GouveaTech\Testing\Exception\CleanupFailedException;
use GouveaTech\Testing\Http\TestClient;
use GouveaTech\Testing\Lifecycle\CleanupStack;
use GouveaTech\Testing\Multitenant\TenantTestScope;
use GouveaTech\Testing\Session\TestSessions;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Optional PHPUnit base class. Everything it hands out belongs to the current test: applications are shut down,
 * cleanup callbacks run in reverse order and leak checks (open scopes, tenant contexts, test sessions) run after
 * every test, whether it passed, failed or threw. It adds no runner and changes nothing in PHPUnit; tests that
 * prefer their own base class can use the same components directly with a CleanupStack.
 */
abstract class TestCase extends PHPUnitTestCase
{
    private ?CleanupStack $gtCleanup = null;

    private ?TestClock $gtClock = null;

    /** @var list<array{Closure(): mixed, string}> */
    private array $gtLeakChecks = [];

    /** Callbacks that run after this test, last registered first. */
    protected function cleanup(): CleanupStack
    {
        return $this->gtCleanup ??= new CleanupStack();
    }

    /** The test's controllable clock (fresh for every test). */
    protected function clock(): TestClock
    {
        return $this->gtClock ??= new TestClock();
    }

    /** Boot a fresh application for this test; it is shut down after the test, and leaked scopes fail it. */
    protected function bootApplication(TestApplicationBuilder $builder): TestApplication
    {
        $application = $builder->boot();
        $this->cleanup()->defer(static function () use ($application): void {
            $application->shutdown();
        }, 'application shutdown');

        return $application;
    }

    protected function client(RequestHandlerInterface $handler, string $baseUri = 'https://localhost'): TestClient
    {
        return new TestClient($handler, baseUri: $baseUri, clock: $this->clock());
    }

    /** Tenant contexts for this test; a context or Fiber that outlives the test fails it. */
    protected function tenantScope(): TenantTestScope
    {
        $scope = new TenantTestScope();
        $this->verifyAfterTest(static function () use ($scope): void {
            $scope->assertNoActiveContext();
        }, 'tenant context leak');

        return $scope;
    }

    /** In-memory sessions on the test clock; a session left open fails the test. */
    protected function testSessions(?SessionConfiguration $configuration = null): TestSessions
    {
        $sessions = new TestSessions($configuration ?? new SessionConfiguration(), $this->clock());
        $this->verifyAfterTest(static function () use ($sessions): void {
            $sessions->assertNoOpenSessions();
        }, 'open test session');

        return $sessions;
    }

    /** An authorized test database; the guard reads the process environment unless one is given. */
    protected function testDatabase(ConnectionConfig $config, ?DatabaseGuard $guard = null): TestDatabase
    {
        return TestDatabase::connect($config, $guard ?? DatabaseGuard::fromProcessEnvironment());
    }

    /** Register a check that runs after the cleanup stack and fails the test when it throws. */
    protected function verifyAfterTest(callable $check, string $label): void
    {
        $this->gtLeakChecks[] = [Closure::fromCallable($check), $label];
    }

    #[After]
    final public function tearDownGouveaTechTesting(): void
    {
        $cleanup = $this->gtCleanup;
        $checks = $this->gtLeakChecks;
        $this->gtCleanup = null;
        $this->gtClock = null;
        $this->gtLeakChecks = [];

        $failures = [];
        try {
            $cleanup?->run();
        } catch (CleanupFailedException $failure) {
            array_push($failures, ...$failure->failures());
        }
        foreach ($checks as [$check, $label]) {
            try {
                $check();
            } catch (Throwable $failure) {
                $failures[] = new \RuntimeException(sprintf('After-test check "%s" failed: %s', $label, $failure->getMessage()), 0, $failure);
            }
        }
        if ($failures !== []) {
            throw new CleanupFailedException($failures);
        }
    }
}
