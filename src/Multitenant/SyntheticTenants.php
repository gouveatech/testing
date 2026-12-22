<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Multitenant;

use GouveaTech\Multitenant\InMemoryTenantRegistry;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;

/**
 * Fictitious tenants with deterministic IDs, built from the official value objects. Integer IDs start at 1001 by
 * default so they never collide with the low IDs of real seed data; text IDs are prefixed with "synthetic-".
 */
final class SyntheticTenants
{
    /** @var array<string, Tenant> */
    private array $tenants = [];

    /**
     * @param array<array-key, string> $names short labels used by the test ("acme", "globex")
     * @param list<string> $inactive labels of tenants that exist but are disabled
     */
    public function __construct(array $names, bool $integerIds = true, int $firstId = 1001, array $inactive = [])
    {
        if ($names === [] || count(array_unique($names)) !== count($names)) {
            throw new InvalidTestConfigurationException('Synthetic tenants need unique, non-empty labels.');
        }
        foreach (array_diff($inactive, $names) as $unknown) {
            throw new InvalidTestConfigurationException(sprintf('The inactive tenant "%s" is not one of the labels.', $unknown));
        }
        foreach (array_values($names) as $index => $name) {
            if (preg_match('/\A[a-z0-9][a-z0-9._-]{0,63}\z/D', $name) !== 1) {
                throw new InvalidTestConfigurationException('Synthetic tenant labels must be short lowercase identifiers.');
            }
            $id = $integerIds ? TenantId::fromInteger($firstId + $index) : TenantId::fromText('synthetic-' . $name);
            $this->tenants[$name] = new Tenant($id, !in_array($name, $inactive, true));
        }
    }

    public function tenant(string $name): Tenant
    {
        return $this->tenants[$name] ?? throw new InvalidTestConfigurationException(sprintf('Unknown synthetic tenant "%s".', $name));
    }

    public function id(string $name): TenantId
    {
        return $this->tenant($name)->id;
    }

    public function context(string $name): TenantContext
    {
        return new TenantContext($this->tenant($name));
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->tenants);
    }

    public function registry(): InMemoryTenantRegistry
    {
        return new InMemoryTenantRegistry(array_values($this->tenants));
    }

    /**
     * The tenant ID as the Authorization package expects it (requires gouveatech/authorization).
     */
    public function reference(string $name): \GouveaTech\Authorization\Context\TenantReference
    {
        return \GouveaTech\Authorization\Context\TenantReference::fromMultitenantId($this->id($name));
    }
}
