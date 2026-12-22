<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Authentication;

use GouveaTech\Authentication\Contract\AuthenticatableInterface;

/**
 * An immutable, synthetic user for authentication tests. `$login` is what the user types (for example a fictitious
 * e-mail); `$identifier` is the opaque, stable ID the session stores. Changing the password or the version returns
 * a new instance, as a credential change would in a real user store.
 */
final class SyntheticUser implements AuthenticatableInterface
{
    public function __construct(
        public readonly string $identifier,
        public readonly string $login,
        #[\SensitiveParameter] private readonly string $passwordHash,
        public readonly string $context = 'default',
        public readonly string $subject = 'user',
        public readonly string $version = '1',
        public readonly bool $enabled = true,
    ) {
    }

    public function authenticationSubject(): string
    {
        return $this->subject;
    }

    public function authenticationIdentifier(): string
    {
        return $this->identifier;
    }

    public function authenticationContext(): string
    {
        return $this->context;
    }

    public function authenticationPasswordHash(): string
    {
        return $this->passwordHash;
    }

    public function authenticationVersion(): string
    {
        return $this->version;
    }

    public function authenticationEnabled(): bool
    {
        return $this->enabled;
    }

    public function withPasswordHash(#[\SensitiveParameter] string $passwordHash, ?string $version = null): self
    {
        return new self($this->identifier, $this->login, $passwordHash, $this->context, $this->subject, $version ?? $this->version, $this->enabled);
    }

    public function withVersion(string $version): self
    {
        return new self($this->identifier, $this->login, $this->passwordHash, $this->context, $this->subject, $version, $this->enabled);
    }

    public function disabled(): self
    {
        return new self($this->identifier, $this->login, $this->passwordHash, $this->context, $this->subject, $this->version, false);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['identifier' => $this->identifier, 'login' => $this->login, 'context' => $this->context, 'passwordHash' => '[redacted]'];
    }
}
