<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Authorization;

use GouveaTech\Authorization\Context\AuthorizationContext;
use GouveaTech\Authorization\Context\TenantReference;
use GouveaTech\Authorization\Contract\PermissionAssignmentProviderInterface;
use GouveaTech\Authorization\Contract\RoleAssignmentProviderInterface;
use GouveaTech\Authorization\Contract\TenantMembershipProviderInterface;
use GouveaTech\Authorization\Decision\AuthorizationVote;
use GouveaTech\Authorization\Identity\AuthorizationPrincipal;
use GouveaTech\Authorization\Permission\PermissionName;
use GouveaTech\Authorization\Role\RoleName;

/**
 * Synthetic roles, permissions and tenant memberships behind the official provider contracts. Every assignment is
 * bound to one tenant, or to "no tenant" (null): an assignment made for tenant A is never visible from tenant B or
 * from a context without tenant, so a test cannot grant cross-tenant access by accident. Principals are matched by
 * subject, identifier and context (never by credential version).
 */
final class InMemoryAuthorizationData implements RoleAssignmentProviderInterface, PermissionAssignmentProviderInterface, TenantMembershipProviderInterface
{
    /** @var array<string, list<string>> principal+tenant => role names */
    private array $roles = [];

    /** @var array<string, AuthorizationVote> principal+tenant+permission => vote */
    private array $direct = [];

    /** @var array<string, AuthorizationVote> role+tenant+permission => vote */
    private array $rolePermissions = [];

    /** @var array<string, true> principal+tenant */
    private array $memberships = [];

    public function assignRole(AuthorizationPrincipal $principal, string $role, ?TenantReference $tenant = null): self
    {
        $key = self::principalKey($principal) . self::tenantKey($tenant);
        $name = (new RoleName($role))->value;
        if (!in_array($name, $this->roles[$key] ?? [], true)) {
            $this->roles[$key][] = $name;
        }

        return $this;
    }

    public function grant(AuthorizationPrincipal $principal, string $permission, ?TenantReference $tenant = null): self
    {
        $this->direct[self::principalKey($principal) . self::tenantKey($tenant) . self::permissionKey($permission)] = AuthorizationVote::GRANT;

        return $this;
    }

    /** An explicit revocation: a DENY vote that outweighs any grant. */
    public function deny(AuthorizationPrincipal $principal, string $permission, ?TenantReference $tenant = null): self
    {
        $this->direct[self::principalKey($principal) . self::tenantKey($tenant) . self::permissionKey($permission)] = AuthorizationVote::DENY;

        return $this;
    }

    public function grantToRole(string $role, string $permission, ?TenantReference $tenant = null): self
    {
        $this->rolePermissions[(new RoleName($role))->value . "\0" . self::tenantKey($tenant) . self::permissionKey($permission)] = AuthorizationVote::GRANT;

        return $this;
    }

    public function denyToRole(string $role, string $permission, ?TenantReference $tenant = null): self
    {
        $this->rolePermissions[(new RoleName($role))->value . "\0" . self::tenantKey($tenant) . self::permissionKey($permission)] = AuthorizationVote::DENY;

        return $this;
    }

    public function addMembership(AuthorizationPrincipal $principal, TenantReference $tenant): self
    {
        $this->memberships[self::principalKey($principal) . self::tenantKey($tenant)] = true;

        return $this;
    }

    public function removeMembership(AuthorizationPrincipal $principal, TenantReference $tenant): self
    {
        unset($this->memberships[self::principalKey($principal) . self::tenantKey($tenant)]);

        return $this;
    }

    /** @return iterable<RoleName> */
    public function rolesFor(AuthorizationPrincipal $principal, AuthorizationContext $context): iterable
    {
        $roles = [];
        foreach ($this->roles[self::principalKey($principal) . self::tenantKey($context->tenant)] ?? [] as $role) {
            $roles[] = new RoleName($role);
        }

        return $roles;
    }

    /** @return iterable<AuthorizationVote> */
    public function directVotesFor(AuthorizationPrincipal $principal, PermissionName $permission, AuthorizationContext $context): iterable
    {
        $vote = $this->direct[self::principalKey($principal) . self::tenantKey($context->tenant) . "\0" . $permission->value] ?? null;

        return $vote === null ? [] : [$vote];
    }

    /** @return iterable<AuthorizationVote> */
    public function roleVotesFor(RoleName $role, AuthorizationPrincipal $principal, PermissionName $permission, AuthorizationContext $context): iterable
    {
        $vote = $this->rolePermissions[$role->value . "\0" . self::tenantKey($context->tenant) . "\0" . $permission->value] ?? null;

        return $vote === null ? [] : [$vote];
    }

    public function belongsTo(AuthorizationPrincipal $principal, TenantReference $tenant): bool
    {
        return isset($this->memberships[self::principalKey($principal) . self::tenantKey($tenant)]);
    }

    private static function principalKey(AuthorizationPrincipal $principal): string
    {
        return $principal->subject . "\0" . $principal->identifier . "\0" . $principal->context . "\0";
    }

    private static function tenantKey(?TenantReference $tenant): string
    {
        return $tenant === null ? "\0none" : "\0" . $tenant->type . ':' . $tenant->value;
    }

    private static function permissionKey(string $permission): string
    {
        return "\0" . (new PermissionName($permission))->value;
    }
}
