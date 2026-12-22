<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Authentication;

use GouveaTech\Authentication\Contract\AuthenticatableInterface;
use GouveaTech\Authentication\Contract\UserProviderInterface;
use GouveaTech\Authentication\Identity\AuthenticatedIdentity;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;

/**
 * The official UserProviderInterface over synthetic users held in memory. Lookups are scoped by context, version
 * checks are compare-and-swap, and a password replacement advances the version (which revokes existing sessions,
 * as the contract requires).
 */
final class InMemoryUserProvider implements UserProviderInterface
{
    /** @var array<string, SyntheticUser> keyed by context and identifier */
    private array $users = [];

    public function __construct(SyntheticUser ...$users)
    {
        foreach ($users as $user) {
            $this->add($user);
        }
    }

    public function add(SyntheticUser $user): void
    {
        if (isset($this->users[self::key($user->context, $user->identifier)])) {
            throw new InvalidTestConfigurationException('A synthetic user with this identifier already exists; use replace().');
        }
        foreach ($this->users as $existing) {
            if ($existing->context === $user->context && $existing->login === $user->login && $existing->identifier !== $user->identifier) {
                throw new InvalidTestConfigurationException('Two synthetic users share the same login in one context.');
            }
        }
        $this->users[self::key($user->context, $user->identifier)] = $user;
    }

    /** Replace a stored user, for example with a new version to simulate a credential change elsewhere. */
    public function replace(SyntheticUser $user): void
    {
        if (!isset($this->users[self::key($user->context, $user->identifier)])) {
            throw new InvalidTestConfigurationException('The synthetic user to replace does not exist.');
        }
        $this->users[self::key($user->context, $user->identifier)] = $user;
    }

    public function remove(string $context, string $identifier): void
    {
        unset($this->users[self::key($context, $identifier)]);
    }

    public function find(string $context, string $identifier): ?SyntheticUser
    {
        return $this->users[self::key($context, $identifier)] ?? null;
    }

    public function retrieveByCredentials(#[\SensitiveParameter] string $identifier, #[\SensitiveParameter] string $context): ?AuthenticatableInterface
    {
        foreach ($this->users as $user) {
            if ($user->context === $context && hash_equals($user->login, $identifier)) {
                return $user;
            }
        }

        return null;
    }

    public function retrieveByIdentity(#[\SensitiveParameter] AuthenticatedIdentity $identity): ?AuthenticatableInterface
    {
        $user = $this->users[self::key($identity->context, $identity->identifier)] ?? null;

        return $user !== null && $identity->matches($user) ? $user : null;
    }

    public function updatePasswordHash(
        #[\SensitiveParameter] AuthenticatableInterface $user,
        #[\SensitiveParameter] string $passwordHash,
        #[\SensitiveParameter] string $expectedVersion,
    ): bool {
        $stored = $this->users[self::key($user->authenticationContext(), $user->authenticationIdentifier())] ?? null;
        if ($stored === null || $stored->version !== $expectedVersion) {
            return false;
        }
        $this->users[self::key($stored->context, $stored->identifier)] = $stored->withPasswordHash($passwordHash);

        return true;
    }

    public function replacePassword(
        #[\SensitiveParameter] AuthenticatableInterface $user,
        #[\SensitiveParameter] string $passwordHash,
        #[\SensitiveParameter] string $expectedVersion,
    ): bool {
        $stored = $this->users[self::key($user->authenticationContext(), $user->authenticationIdentifier())] ?? null;
        if ($stored === null || $stored->version !== $expectedVersion) {
            return false;
        }
        $this->users[self::key($stored->context, $stored->identifier)] = $stored->withPasswordHash($passwordHash, bin2hex(random_bytes(8)));

        return true;
    }

    private static function key(string $context, string $identifier): string
    {
        return $context . "\0" . $identifier;
    }
}
