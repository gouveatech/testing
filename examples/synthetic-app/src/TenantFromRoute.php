<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp;

use GouveaTech\Authorization\Context\AuthorizationContext;
use GouveaTech\Authorization\Context\TenantReference;
use GouveaTech\Authorization\Contract\AuthorizationContextResolverInterface;
use GouveaTech\Authorization\Identity\AuthorizationPrincipal;
use GouveaTech\Http\Routing\Route;
use GouveaTech\Multitenant\TenantId;
use Psr\Http\Message\ServerRequestInterface;

/** The authorization tenant comes from the trusted route parameter, never from a header the client controls. */
final class TenantFromRoute implements AuthorizationContextResolverInterface
{
    public function resolve(ServerRequestInterface $request, AuthorizationPrincipal $principal): AuthorizationContext
    {
        $parameters = $request->getAttribute(Route::ATTRIBUTE_PARAMETERS);
        $tenant = is_array($parameters) && is_string($parameters['tenant'] ?? null) ? $parameters['tenant'] : null;

        return new AuthorizationContext($tenant === null ? null : TenantReference::fromMultitenantId(TenantId::fromNumericString($tenant)));
    }
}
