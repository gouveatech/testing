<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp;

use GouveaTech\Authentication\Config\AuthenticationConfiguration;
use GouveaTech\Authentication\Provider\AuthenticationServiceProvider;
use GouveaTech\Authorization\Authorization\AuthorizationManager;
use GouveaTech\Authorization\Authorization\AuthorizationTenantMode;
use GouveaTech\Authorization\Core\AuthorizationServiceProvider;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\Http\Provider\HttpServiceProvider;
use GouveaTech\Persistence\Provider\PersistenceServiceProvider;

/**
 * Composition root of the synthetic notes application: official providers only, in dependency order (the session
 * provider registers before HTTP so the routes can read its configuration).
 */
final class NotesApplication
{
    /** @return list<ServiceProvider> */
    public static function providers(NotesConfiguration $configuration): array
    {
        $authorization = new AuthorizationManager(
            $configuration->authorizationData,
            $configuration->authorizationData,
            AuthorizationTenantMode::STRICT_MULTITENANT,
            $configuration->authorizationData,
        );

        return [
            // First: its adapters must exist before the official providers register their defaults.
            new NotesServiceProvider($configuration),
            new PersistenceServiceProvider($configuration->connections),
            $configuration->sessionProvider,
            new AuthenticationServiceProvider(new AuthenticationConfiguration($configuration->rateLimitKey)),
            new AuthorizationServiceProvider($authorization),
            new HttpServiceProvider(NotesRoutes::configure($configuration, $authorization)),
        ];
    }
}
