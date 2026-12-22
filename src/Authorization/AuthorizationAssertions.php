<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Authorization;

use GouveaTech\Authentication\Contract\AuthenticatableInterface;
use GouveaTech\Authentication\Identity\AuthenticatedIdentity;
use GouveaTech\Authorization\Context\AuthorizationContext;
use GouveaTech\Authorization\Context\TenantReference;
use GouveaTech\Authorization\Contract\AuthorizationManagerInterface;
use GouveaTech\Authorization\Contract\AuthorizationPolicyInterface;
use GouveaTech\Authorization\Decision\AuthorizationDecision;
use GouveaTech\Authorization\Decision\AuthorizationOutcome;
use GouveaTech\Authorization\Decision\AuthorizationVote;
use GouveaTech\Authorization\Identity\AuthorizationPrincipal;
use GouveaTech\Authorization\Permission\PermissionName;
use GouveaTech\Authorization\Request\AuthorizationRequest;
use GouveaTech\Authorization\Request\AuthorizationResource;
use PHPUnit\Framework\Assert;

/**
 * Builds official AuthorizationRequest objects and asserts the decisions of a real AuthorizationManager or the votes
 * of a single policy or voter. Nothing here decides on its own: every verdict comes from the code under test.
 */
final class AuthorizationAssertions
{
    public static function principal(AuthenticatableInterface|AuthenticatedIdentity|AuthorizationPrincipal $who): AuthorizationPrincipal
    {
        if ($who instanceof AuthorizationPrincipal) {
            return $who;
        }

        return AuthorizationPrincipal::fromAuthenticatedIdentity(
            $who instanceof AuthenticatedIdentity ? $who : AuthenticatedIdentity::fromUser($who),
        );
    }

    public static function request(
        AuthenticatableInterface|AuthenticatedIdentity|AuthorizationPrincipal $who,
        string $permission,
        ?TenantReference $tenant = null,
        ?AuthorizationResource $resource = null,
    ): AuthorizationRequest {
        return new AuthorizationRequest(self::principal($who), new PermissionName($permission), new AuthorizationContext($tenant), $resource);
    }

    public static function assertGranted(AuthorizationManagerInterface $manager, AuthorizationRequest $request): AuthorizationDecision
    {
        $decision = $manager->decide($request);
        Assert::assertSame(
            AuthorizationOutcome::GRANTED,
            $decision->outcome,
            sprintf('Expected "%s" to be granted, got %s (%s).', $request->permission->value, $decision->outcome->value, $decision->reasonCode),
        );

        return $decision;
    }

    public static function assertDenied(AuthorizationManagerInterface $manager, AuthorizationRequest $request, ?string $reasonCode = null): AuthorizationDecision
    {
        $decision = $manager->decide($request);
        Assert::assertSame(
            AuthorizationOutcome::DENIED,
            $decision->outcome,
            sprintf('Expected "%s" to be denied, got %s (%s).', $request->permission->value, $decision->outcome->value, $decision->reasonCode),
        );
        if ($reasonCode !== null) {
            Assert::assertSame($reasonCode, $decision->reasonCode, 'The denial has an unexpected reason code.');
        }

        return $decision;
    }

    public static function assertUnavailable(AuthorizationManagerInterface $manager, AuthorizationRequest $request): AuthorizationDecision
    {
        $decision = $manager->decide($request);
        Assert::assertSame(AuthorizationOutcome::UNAVAILABLE, $decision->outcome, 'Expected the decision to be unavailable (fail closed).');

        return $decision;
    }

    /** A policy or voter supports the request and votes as expected. */
    public static function assertVote(AuthorizationPolicyInterface $policy, AuthorizationRequest $request, AuthorizationVote $expected): void
    {
        Assert::assertTrue($policy->supports($request), sprintf('Policy "%s" does not support the request.', $policy->name()));
        Assert::assertSame($expected, $policy->vote($request), sprintf('Policy "%s" cast an unexpected vote.', $policy->name()));
    }

    public static function assertNotSupported(AuthorizationPolicyInterface $policy, AuthorizationRequest $request): void
    {
        Assert::assertFalse($policy->supports($request), sprintf('Policy "%s" should not support the request.', $policy->name()));
    }
}
