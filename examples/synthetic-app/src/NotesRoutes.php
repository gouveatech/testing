<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp;

use Closure;
use GouveaTech\Authentication\Http\AuthenticationMiddleware;
use GouveaTech\Authentication\Http\WwwAuthenticateResponder;
use GouveaTech\Authorization\Contract\AuthorizationManagerInterface;
use GouveaTech\Authorization\Http\AuthenticationAuthorizationRequestResolver;
use GouveaTech\Authorization\Http\AuthorizationMiddleware;
use GouveaTech\Authorization\Http\WwwAuthenticateResponder as AuthorizationChallenge;
use GouveaTech\Authorization\Permission\PermissionName;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Http\Routing\ControllerAction;
use GouveaTech\Http\Routing\RouteGroup;
use GouveaTech\Http\Routing\Router;
use GouveaTech\Session\Http\SessionMiddleware;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;

/** The HTTP routes: a JSON API with session login and tenant-scoped notes behind authentication and authorization. */
final class NotesRoutes
{
    public const CHALLENGE = 'Session realm="notes"';

    /** @return Closure(Router, Container, ConfigRepository): void */
    public static function configure(NotesConfiguration $configuration, AuthorizationManagerInterface $authorization): Closure
    {
        return static function (Router $router, Container $container) use ($configuration, $authorization): void {
            $responses = $container->get(ResponseFactoryInterface::class);
            $streams = $container->get(StreamFactoryInterface::class);
            if (!$responses instanceof ResponseFactoryInterface || !$streams instanceof StreamFactoryInterface) {
                throw new RuntimeException('PSR-17 factories are unavailable.');
            }

            $authenticate = new AuthenticationMiddleware(
                $container,
                $responses,
                $streams,
                $configuration->sessionConfiguration,
                new FixedAuthenticationContext(),
                new WwwAuthenticateResponder($responses, $streams, 'Session', ['realm' => 'notes']),
            );
            $resolver = new AuthenticationAuthorizationRequestResolver(new TenantFromRoute());
            $challenge = new AuthorizationChallenge($responses, $streams, self::CHALLENGE);
            $can = static fn (string $permission): AuthorizationMiddleware => new AuthorizationMiddleware(
                $authorization,
                $resolver,
                new PermissionName($permission),
                $responses,
                $streams,
                $challenge,
            );

            $router->group('', static function (RouteGroup $routes) use ($authenticate, $can): void {
                $routes->post('/session', new ControllerAction(NotesController::class, 'login'));
                $routes->delete('/session', new ControllerAction(NotesController::class, 'logout'));
                $routes->get('/me', new ControllerAction(NotesController::class, 'me'))->middleware($authenticate);
                $routes->get('/t/{tenant}/notes', new ControllerAction(NotesController::class, 'index'))
                    ->whereNumber('tenant')->middleware($authenticate, $can('notes.read'));
                $routes->post('/t/{tenant}/notes', new ControllerAction(NotesController::class, 'store'))
                    ->whereNumber('tenant')->middleware($authenticate, $can('notes.write'));
                $routes->get('/t/{tenant}/notes/{note}', new ControllerAction(NotesController::class, 'show'))
                    ->whereNumber('tenant')->whereNumber('note')->middleware($authenticate, $can('notes.read'));
                $routes->get('/boom', new ControllerAction(NotesController::class, 'boom'));
            }, [new SessionMiddleware($container)]);
        };
    }
}
