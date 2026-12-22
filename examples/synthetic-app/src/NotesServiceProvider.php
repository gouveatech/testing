<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp;

use GouveaTech\Authentication\Contract\AuthenticationIncidentReporterInterface;
use GouveaTech\Authentication\Contract\AuthenticationRateLimiterInterface;
use GouveaTech\Authentication\Contract\AuthenticationServiceInterface;
use GouveaTech\Authentication\Contract\UserProviderInterface;
use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Container\Lifetime;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\Events\EventDispatcher;
use GouveaTech\Events\ListenerRegistry;
use GouveaTech\Multitenant\TenantRegistryInterface;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;

/** The application's own services: adapters for the official contracts, the repository and the controller. */
final class NotesServiceProvider implements ServiceProvider
{
    public function __construct(private readonly NotesConfiguration $configuration)
    {
    }

    public function id(): string
    {
        return 'synthetic.notes';
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [];
    }

    public function register(Container $container, ConfigRepository $configuration): void
    {
        $container->instance(UserProviderInterface::class, $this->configuration->users);
        $container->instance(AuthenticationRateLimiterInterface::class, $this->configuration->rateLimiter);
        $container->instance(AuthenticationIncidentReporterInterface::class, $this->configuration->incidents);
        $container->instance(TenantRegistryInterface::class, $this->configuration->tenants);
        $container->factory(
            EventDispatcherInterface::class,
            static fn (): EventDispatcherInterface => new EventDispatcher(new ListenerRegistry()),
            Lifetime::SINGLETON,
        );
        $container->factory(
            NotesRepository::class,
            static function (Container $container): NotesRepository {
                $registry = $container->get(ConnectionRegistry::class);
                if (!$registry instanceof ConnectionRegistry) {
                    throw new RuntimeException('The connection registry is unavailable.');
                }

                return new NotesRepository($registry);
            },
            Lifetime::SCOPED,
        );
        $container->factory(
            NotesController::class,
            static function (Container $container): NotesController {
                $repository = $container->get(NotesRepository::class);
                $authentication = $container->get(AuthenticationServiceInterface::class);
                $tenants = $container->get(TenantRegistryInterface::class);
                $events = $container->get(EventDispatcherInterface::class);
                $responses = $container->get(ResponseFactoryInterface::class);
                $streams = $container->get(StreamFactoryInterface::class);
                if (!$repository instanceof NotesRepository
                    || !$authentication instanceof AuthenticationServiceInterface
                    || !$tenants instanceof TenantRegistryInterface
                    || !$events instanceof EventDispatcherInterface
                    || !$responses instanceof ResponseFactoryInterface
                    || !$streams instanceof StreamFactoryInterface
                ) {
                    throw new RuntimeException('Notes controller dependencies are unavailable.');
                }

                return new NotesController($repository, $authentication, $tenants, $events, $responses, $streams);
            },
            Lifetime::SCOPED,
        );
    }

    public function boot(Application $application): void
    {
    }

    public function shutdown(Application $application): void
    {
    }
}
