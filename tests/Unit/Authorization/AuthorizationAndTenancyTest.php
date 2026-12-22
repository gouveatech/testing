<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Unit\Authorization;

use Fiber;
use GouveaTech\Authorization\Authorization\AuthorizationManager;
use GouveaTech\Authorization\Authorization\AuthorizationTenantMode;
use GouveaTech\Authorization\Contract\AuthorizationPolicyInterface;
use GouveaTech\Authorization\Decision\AuthorizationVote;
use GouveaTech\Authorization\Request\AuthorizationRequest;
use GouveaTech\Authorization\Request\AuthorizationResource;
use GouveaTech\Multitenant\Exception\TenantAccessDeniedException;
use GouveaTech\Multitenant\Exception\TenantDisabledException;
use GouveaTech\Multitenant\TenantAccessGuard;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Testing\Authentication\SyntheticUser;
use GouveaTech\Testing\Authorization\AuthorizationAssertions;
use GouveaTech\Testing\Authorization\InMemoryAuthorizationData;
use GouveaTech\Testing\Authorization\RecordingAuditHook;
use GouveaTech\Testing\Events\RecordingEventDispatcher;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;
use GouveaTech\Testing\Exception\StateLeakException;
use GouveaTech\Testing\Multitenant\SyntheticTenants;
use GouveaTech\Testing\Multitenant\TenantIsolationAssertions;
use GouveaTech\Testing\Multitenant\TenantTestScope;
use GouveaTech\Testing\Validation\ValidationAssertions;
use GouveaTech\Validator\Schema;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class AuthorizationAndTenancyTest extends TestCase
{
    private SyntheticTenants $tenants;
    private SyntheticUser $ana;
    private SyntheticUser $bruno;
    private InMemoryAuthorizationData $data;
    private RecordingAuditHook $audit;
    private AuthorizationManager $manager;

    protected function setUp(): void
    {
        $this->tenants = new SyntheticTenants(['acme', 'globex', 'initech'], inactive: ['initech']);
        $this->ana = new SyntheticUser('u-ana', 'ana@example.test', 'h');
        $this->bruno = new SyntheticUser('u-bruno', 'bruno@example.test', 'h');
        $this->data = new InMemoryAuthorizationData();
        $ana = AuthorizationAssertions::principal($this->ana);
        $acme = $this->tenants->reference('acme');
        $this->data->addMembership($ana, $acme)->assignRole($ana, 'editor', $acme)->grantToRole('editor', 'notes.write', $acme)->grant($ana, 'notes.read', $acme)->deny($ana, 'notes.delete', $acme);
        $this->audit = new RecordingAuditHook();
        $this->manager = new AuthorizationManager($this->data, $this->data, AuthorizationTenantMode::STRICT_MULTITENANT, $this->data, [new OwnerPolicy()], auditHook: $this->audit);
    }

    public function testDecisionsComeFromTheRealManager(): void
    {
        $acme = $this->tenants->reference('acme');
        $globex = $this->tenants->reference('globex');
        AuthorizationAssertions::assertGranted($this->manager, AuthorizationAssertions::request($this->ana, 'notes.read', $acme));
        AuthorizationAssertions::assertGranted($this->manager, AuthorizationAssertions::request($this->ana, 'notes.write', $acme));
        AuthorizationAssertions::assertDenied($this->manager, AuthorizationAssertions::request($this->ana, 'notes.delete', $acme));
        AuthorizationAssertions::assertDenied($this->manager, AuthorizationAssertions::request($this->ana, 'notes.read', $globex), 'tenant_membership_denied');
        AuthorizationAssertions::assertDenied($this->manager, AuthorizationAssertions::request($this->bruno, 'notes.read', $acme));
        AuthorizationAssertions::assertDenied($this->manager, AuthorizationAssertions::request($this->ana, 'notes.read'), null);
        self::assertNotEmpty($this->audit->denials());
        self::assertGreaterThan(count($this->audit->denials()), count($this->audit->events()));
        $this->audit->clear();
        self::assertSame([], $this->audit->events());

        $this->expectException(AssertionFailedError::class);
        AuthorizationAssertions::assertGranted($this->manager, AuthorizationAssertions::request($this->bruno, 'notes.read', $acme));
    }

    public function testAssignmentsAreBoundToOneTenant(): void
    {
        $ana = AuthorizationAssertions::principal($this->ana);
        $globex = $this->tenants->reference('globex');
        $this->data->addMembership($ana, $globex);
        AuthorizationAssertions::assertDenied($this->manager, AuthorizationAssertions::request($this->ana, 'notes.write', $globex), null);
        $this->data->removeMembership($ana, $globex);
        self::assertFalse($this->data->belongsTo($ana, $globex));

        $this->data->removeMembership($ana, $this->tenants->reference('acme'));
        AuthorizationAssertions::assertDenied($this->manager, AuthorizationAssertions::request($this->ana, 'notes.read', $this->tenants->reference('acme')), 'tenant_membership_denied');
    }

    public function testWrongExpectationsFail(): void
    {
        $request = AuthorizationAssertions::request($this->ana, 'notes.read', $this->tenants->reference('acme'));
        foreach ([
            fn () => AuthorizationAssertions::assertDenied($this->manager, $request),
            fn () => AuthorizationAssertions::assertUnavailable($this->manager, $request),
            fn () => AuthorizationAssertions::assertDenied($this->manager, AuthorizationAssertions::request($this->bruno, 'notes.read', $this->tenants->reference('acme')), 'not_the_reason'),
        ] as $wrong) {
            try {
                $wrong();
                self::fail('A wrong expectation passed.');
            } catch (AssertionFailedError $failure) {
                self::assertStringNotContainsString('A wrong expectation passed', $failure->getMessage());
            }
        }
    }

    public function testPolicyVotes(): void
    {
        $policy = new OwnerPolicy();
        $owned = AuthorizationAssertions::request($this->ana, 'notes.archive', $this->tenants->reference('acme'), new AuthorizationResource('note', '1', tenant: $this->tenants->reference('acme'), subject: (object) ['owner' => 'u-ana']));
        $foreign = AuthorizationAssertions::request($this->ana, 'notes.archive', $this->tenants->reference('acme'), new AuthorizationResource('note', '2', tenant: $this->tenants->reference('acme'), subject: (object) ['owner' => 'u-bruno']));
        AuthorizationAssertions::assertVote($policy, $owned, AuthorizationVote::GRANT);
        AuthorizationAssertions::assertVote($policy, $foreign, AuthorizationVote::DENY);
        AuthorizationAssertions::assertNotSupported($policy, AuthorizationAssertions::request($this->ana, 'notes.read'));
        AuthorizationAssertions::assertGranted($this->manager, $owned);
        AuthorizationAssertions::assertDenied($this->manager, $foreign);
    }

    public function testSyntheticTenants(): void
    {
        self::assertSame(['acme', 'globex', 'initech'], $this->tenants->names());
        self::assertSame('1001', $this->tenants->id('acme')->value());
        self::assertSame('1002', $this->tenants->id('globex')->value());
        self::assertNotNull($this->tenants->registry()->findById($this->tenants->id('initech')));
        self::assertFalse($this->tenants->tenant('initech')->isActive());
        self::assertSame('synthetic-acme', (new SyntheticTenants(['acme'], integerIds: false))->id('acme')->value());
        $this->expectException(TenantDisabledException::class);
        $this->tenants->context('initech');
    }

    public function testSyntheticTenantsRefuseAmbiguousLabels(): void
    {
        foreach ([[[]], [['a', 'a']], [['Acme']], [['a'], true, 1, ['b']]] as $arguments) {
            try {
                new SyntheticTenants(...$arguments);
                self::fail('Ambiguous tenants accepted.');
            } catch (InvalidTestConfigurationException) {
            }
        }
        $this->expectException(InvalidTestConfigurationException::class);
        $this->tenants->tenant('unknown');
    }

    public function testTenantContextIsRestoredAfterExceptionsAndNested(): void
    {
        $scope = new TenantTestScope();
        try {
            $scope->run($this->tenants->context('acme'), function () use ($scope): never {
                $scope->run($this->tenants->context('globex'), function () use ($scope): void {
                    self::assertSame('1002', $scope->current()?->tenantId()->value());
                });
                self::assertSame('1001', $scope->current()?->tenantId()->value(), 'Switching back restores the outer tenant.');
                throw new RuntimeException('failure inside tenant');
            });
        } catch (RuntimeException) {
        }
        self::assertNull($scope->current());
        $scope->assertNoActiveContext();
    }

    public function testFibersHaveIsolatedTenantContextsAndLeaksAreReported(): void
    {
        $scope = new TenantTestScope();
        $seenInFiber = [];
        $fiber = $scope->startFiber(function () use ($scope, &$seenInFiber): string {
            return $scope->run($this->tenants->context('globex'), static function () use ($scope, &$seenInFiber): string {
                $seenInFiber[] = $scope->current()?->tenantId()->value();
                Fiber::suspend('suspended inside globex');
                $seenInFiber[] = $scope->current()?->tenantId()->value();

                return 'done';
            });
        });
        self::assertTrue($fiber->isSuspended());

        $scope->run($this->tenants->context('acme'), function () use ($scope, $fiber): void {
            self::assertSame('1001', $scope->current()?->tenantId()->value(), 'The Fiber context does not leak into the caller.');
            $fiber->resume();
            self::assertSame('1001', $scope->current()->tenantId()->value(), 'Resuming the Fiber does not change the caller context.');
        });
        self::assertSame(['1002', '1002'], $seenInFiber);
        self::assertSame('done', $fiber->getReturn());
        $scope->assertNoActiveContext();

        $scope->startFiber(function () use ($scope): void {
            $scope->run($this->tenants->context('acme'), static fn () => Fiber::suspend());
        });
        try {
            $scope->assertNoActiveContext();
            self::fail('A suspended Fiber holding a tenant was not reported.');
        } catch (StateLeakException) {
        }
        $scope->drainFibers();
        $scope->assertNoActiveContext();
    }

    public function testDrainFibersReportsFailuresAfterResumingEveryFiber(): void
    {
        $scope = new TenantTestScope();
        $finished = [];
        $scope->startFiber(static function (): never {
            Fiber::suspend();
            throw new RuntimeException('fiber one failed');
        });
        $scope->startFiber(static function () use (&$finished): void {
            Fiber::suspend();
            $finished[] = 'two';
        });
        try {
            $scope->drainFibers();
            self::fail('The Fiber failure was swallowed.');
        } catch (RuntimeException $failure) {
            self::assertSame('fiber one failed', $failure->getMessage());
        }
        self::assertSame(['two'], $finished);
        $scope->assertNoActiveContext();
    }

    public function testAContextLeftOpenInTheMainLaneIsALeak(): void
    {
        $scope = new TenantTestScope();
        $fiber = new Fiber(function () use ($scope): void {
            // An untracked Fiber that keeps a context: the main lane stays clean, so only tracked Fibers are checked.
            $scope->run($this->tenants->context('acme'), static fn () => Fiber::suspend());
        });
        $fiber->start();
        $scope->assertNoActiveContext();
        $fiber->resume();
        self::assertNull($scope->current());
    }

    public function testIsolationAssertions(): void
    {
        $guard = new TenantAccessGuard();
        $acme = $this->tenants->context('acme');
        TenantIsolationAssertions::assertCrossTenantDenied(fn () => $guard->assertBelongsToTenant($acme, $this->tenants->id('globex')));
        try {
            TenantIsolationAssertions::assertCrossTenantDenied(fn () => $guard->assertBelongsToTenant($acme, $this->tenants->id('acme')));
            self::fail('An allowed access passed as denied.');
        } catch (AssertionFailedError $failure) {
            self::assertStringContainsString('was allowed', $failure->getMessage());
        }
        try {
            TenantIsolationAssertions::assertCrossTenantDenied(static fn () => throw new RuntimeException('other'));
            self::fail('The wrong exception passed as a denial.');
        } catch (AssertionFailedError $failure) {
            self::assertStringContainsString('RuntimeException', $failure->getMessage());
            self::assertStringContainsString(TenantAccessDeniedException::class, $failure->getMessage());
        }

        $id = $this->tenants->id('acme');
        TenantIsolationAssertions::assertRowsBelongTo([['tenant_id' => 1001], ['tenant_id' => '1001']], $id);
        TenantIsolationAssertions::assertRowsBelongTo([], $id);
        TenantIsolationAssertions::assertRowsBelongTo([['org' => '1001']], $id, 'org');
        foreach ([[['tenant_id' => 1002]], [['other' => 1]], [['tenant_id' => null]], [['tenant_id' => true]]] as $rows) {
            try {
                TenantIsolationAssertions::assertRowsBelongTo($rows, $id);
                self::fail('A foreign or malformed row passed.');
            } catch (AssertionFailedError) {
            }
        }
    }

    public function testRecordingEventDispatcher(): void
    {
        $delegate = new RecordingEventDispatcher();
        $events = new RecordingEventDispatcher($delegate);
        $events->assertNothingDispatched();
        $first = new stdClass();
        $first->id = 1;
        self::assertSame($first, $events->dispatch($first));
        $events->dispatch(new RuntimeException('as event'));
        $events->assertDispatched(stdClass::class);
        $events->assertDispatched(stdClass::class, static fn (stdClass $e): bool => $e->id === 1, 1);
        $events->assertNotDispatched(TenantContext::class);
        self::assertCount(2, $events->all());
        self::assertCount(2, $delegate->all(), 'Events reach the delegate.');
        self::assertSame([$first], $events->dispatched(stdClass::class));

        foreach ([
            static fn () => $events->assertDispatched(TenantContext::class),
            static fn () => $events->assertDispatched(stdClass::class, null, 2),
            static fn () => $events->assertNotDispatched(stdClass::class),
            static fn () => $events->assertNothingDispatched(),
        ] as $wrong) {
            try {
                $wrong();
                self::fail('A wrong expectation passed.');
            } catch (AssertionFailedError $failure) {
                self::assertStringNotContainsString('A wrong expectation passed', $failure->getMessage());
            }
        }
    }

    public function testValidationAssertions(): void
    {
        $schema = Schema::make(['title' => 'required|string|max:5', 'body' => 'required|string']);
        $valid = $schema->validate(['title' => 'Hi', 'body' => 'Text']);
        ValidationAssertions::assertPasses($valid);
        $invalid = $schema->validate(['title' => 'Too long title']);
        ValidationAssertions::assertFails($invalid, ['title' => 'max', 'body']);
        ValidationAssertions::assertOnlyFieldsFail($invalid, ['body', 'title']);

        foreach ([
            static fn () => ValidationAssertions::assertPasses($invalid),
            static fn () => ValidationAssertions::assertFails($valid),
            static fn () => ValidationAssertions::assertFails($invalid, ['title' => 'required']),
            static fn () => ValidationAssertions::assertFails($invalid, ['other']),
            static fn () => ValidationAssertions::assertOnlyFieldsFail($invalid, ['title']),
        ] as $wrong) {
            try {
                $wrong();
                self::fail('A wrong expectation passed.');
            } catch (AssertionFailedError $failure) {
                self::assertStringNotContainsString('A wrong expectation passed', $failure->getMessage());
            }
        }
    }
}

/** A synthetic policy: owners may archive their notes, everyone else is denied. */
final class OwnerPolicy implements AuthorizationPolicyInterface
{
    public function name(): string
    {
        return 'owner';
    }

    public function supports(AuthorizationRequest $request): bool
    {
        return $request->permission->value === 'notes.archive' && $request->resource?->subject instanceof stdClass;
    }

    public function vote(AuthorizationRequest $request): AuthorizationVote
    {
        $subject = $request->resource?->subject;

        return $subject instanceof stdClass && ($subject->owner ?? null) === $request->principal->identifier
            ? AuthorizationVote::GRANT
            : AuthorizationVote::DENY;
    }
}
