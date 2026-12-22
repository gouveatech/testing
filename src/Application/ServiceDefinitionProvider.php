<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Application;

use Closure;
use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Container\Definition;
use GouveaTech\Core\Container\Lifetime;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;

/**
 * @internal Registers the test's service definitions through the official container API. In "provide" mode it
 * runs before every application provider, so providers that only register a default when the entry is absent keep
 * the test's entry. In "override" mode it runs after every provider and replaces entries that must already exist,
 * so a typo in a service ID fails the boot instead of silently testing the real service.
 */
final class ServiceDefinitionProvider implements \GouveaTech\Core\Provider\ServiceProvider
{
    /**
     * @param array<string, array{kind: 'instance', value: mixed}|array{kind: 'factory', value: Closure, lifetime: Lifetime}> $definitions
     * @param list<string> $dependencies
     */
    public function __construct(
        private readonly string $providerId,
        private readonly bool $override,
        private readonly array $definitions,
        private readonly array $dependencies = [],
    ) {
    }

    public function id(): string
    {
        return $this->providerId;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return $this->dependencies;
    }

    public function register(Container $container, ConfigRepository $configuration): void
    {
        foreach ($this->definitions as $id => $definition) {
            $exists = $container->has($id);
            if ($this->override && !$exists) {
                throw new InvalidTestConfigurationException(sprintf(
                    'Cannot override "%s": no provider registered it. Use provide() for a new entry.',
                    $id,
                ));
            }
            if (!$this->override && $exists) {
                throw new InvalidTestConfigurationException(sprintf('Cannot provide "%s": it is already registered.', $id));
            }

            $built = $definition['kind'] === 'instance'
                ? Definition::instance($id, $definition['value'])
                : Definition::factory($id, $definition['value'], $definition['lifetime']);
            if ($this->override) {
                $container->replace($built);
            } elseif ($definition['kind'] === 'instance') {
                $container->instance($id, $definition['value']);
            } else {
                $container->factory($id, $definition['value'], $definition['lifetime']);
            }
        }
    }

    public function boot(Application $application): void
    {
    }

    public function shutdown(Application $application): void
    {
    }
}
