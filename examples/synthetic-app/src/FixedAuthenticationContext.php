<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp;

use GouveaTech\Authentication\Contract\AuthenticationContextResolverInterface;
use Psr\Http\Message\ServerRequestInterface;

/** One authentication context for the whole application: users are global, tenancy is an authorization matter. */
final class FixedAuthenticationContext implements AuthenticationContextResolverInterface
{
    public function resolveContext(ServerRequestInterface $request): string
    {
        return 'default';
    }
}
