<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp;

use GouveaTech\Authentication\Contract\AuthenticationIncidentReporterInterface;
use GouveaTech\Authentication\Contract\AuthenticationRateLimiterInterface;
use GouveaTech\Authentication\Contract\UserProviderInterface;
use GouveaTech\Authorization\Contract\PermissionAssignmentProviderInterface;
use GouveaTech\Authorization\Contract\RoleAssignmentProviderInterface;
use GouveaTech\Authorization\Contract\TenantMembershipProviderInterface;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Multitenant\TenantRegistryInterface;
use GouveaTech\Session\Config\SessionConfiguration;

/**
 * Everything the synthetic notes application needs from its environment. In production these would be the real
 * user store, rate limiter and session provider; the homologation tests pass synthetic, in-memory ones.
 */
final class NotesConfiguration
{
    /** @param array<string, ConnectionConfig> $connections */
    public function __construct(
        public readonly array $connections,
        public readonly ServiceProvider $sessionProvider,
        public readonly SessionConfiguration $sessionConfiguration,
        public readonly UserProviderInterface $users,
        public readonly AuthenticationRateLimiterInterface $rateLimiter,
        public readonly AuthenticationIncidentReporterInterface $incidents,
        public readonly RoleAssignmentProviderInterface&PermissionAssignmentProviderInterface&TenantMembershipProviderInterface $authorizationData,
        public readonly TenantRegistryInterface $tenants,
        #[\SensitiveParameter] public readonly string $rateLimitKey,
    ) {
    }
}
