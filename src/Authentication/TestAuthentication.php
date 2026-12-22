<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Authentication;

use GouveaTech\Authentication\Config\AuthenticationConfiguration;
use GouveaTech\Authentication\Contract\AuthenticatableInterface;
use GouveaTech\Authentication\Identity\AuthenticatedIdentity;
use GouveaTech\Testing\Http\TestClient;
use GouveaTech\Testing\Session\TestSessions;

/**
 * Identities for HTTP tests, at three explicitly different levels:
 *
 *  - simulate():  SIMULATION. Puts the identity straight into the request attribute the AuthenticationMiddleware
 *                 would set. Nothing validates it, so it only suits handler-level tests that run without that
 *                 middleware; when the middleware runs it ignores the attribute (no session cookie means
 *                 unauthenticated), so a simulation can never pass for a real login.
 *  - actingAs():  SESSION-BACKED. Creates a genuine session through the official SessionManager holding the
 *                 identity, and gives the client its cookie. The real Session and Authentication middleware run and
 *                 re-validate the identity against the user provider on every request; only the credential check
 *                 of the login form is skipped.
 *  - End to end:  the test posts real (synthetic) credentials to the application's own login route; nothing here
 *                 is involved besides the cookie jar.
 */
final class TestAuthentication
{
    public function __construct(
        private readonly TestSessions $sessions,
        private readonly string $identitySessionKey = AuthenticationConfiguration::IDENTITY_SESSION_KEY,
    ) {
    }

    public function sessions(): TestSessions
    {
        return $this->sessions;
    }

    /** SESSION-BACKED identity: real middleware, real session, credential step skipped. */
    public function actingAs(TestClient $client, AuthenticatableInterface|AuthenticatedIdentity $user): TestClient
    {
        $identity = $user instanceof AuthenticatedIdentity ? $user : AuthenticatedIdentity::fromUser($user);
        $sessionId = $this->sessions->create([$this->identitySessionKey => $identity->toSessionValue()]);

        return $this->sessions->withSession($client->withoutAttribute(AuthenticatedIdentity::REQUEST_ATTRIBUTE), $sessionId);
    }

    /** SIMULATION: request attribute only, validated by nothing; for handler-level tests without the middleware. */
    public function simulate(TestClient $client, AuthenticatableInterface|AuthenticatedIdentity $user): TestClient
    {
        $identity = $user instanceof AuthenticatedIdentity ? $user : AuthenticatedIdentity::fromUser($user);

        return $client->withAttribute(AuthenticatedIdentity::REQUEST_ATTRIBUTE, $identity);
    }

    /** A visitor: no session cookie and no simulated identity. */
    public function actingAsGuest(TestClient $client): TestClient
    {
        return $client
            ->withoutCookie($this->sessions->configuration()->name)
            ->withoutAttribute(AuthenticatedIdentity::REQUEST_ATTRIBUTE);
    }

    /** The identity stored in a test session, or null (for example after logout or expiry). */
    public function identityInSession(string $sessionId): ?AuthenticatedIdentity
    {
        return AuthenticatedIdentity::fromSessionValue($this->sessions->read($sessionId)[$this->identitySessionKey] ?? null);
    }
}
