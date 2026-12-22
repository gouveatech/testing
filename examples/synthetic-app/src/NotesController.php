<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp;

use GouveaTech\Authentication\Contract\AuthenticationServiceInterface;
use GouveaTech\Authentication\Identity\AuthenticatedIdentity;
use GouveaTech\Multitenant\Exception\TenantAccessDeniedException;
use GouveaTech\Multitenant\TenantAccessGuard;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Multitenant\TenantRegistryInterface;
use GouveaTech\Session\Contract\SessionManagerInterface;
use GouveaTech\Validator\Schema;
use JsonException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;

/** JSON endpoints of the synthetic notes application. */
final class NotesController
{
    public function __construct(
        private readonly NotesRepository $notes,
        private readonly AuthenticationServiceInterface $authentication,
        private readonly TenantRegistryInterface $tenants,
        private readonly EventDispatcherInterface $events,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
    ) {
    }

    /** @param array<string, string> $parameters */
    public function login(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        $data = $this->jsonBody($request);
        $result = Schema::make(['login' => 'required|string|max:255', 'password' => 'required|string|max:1024'])->validate($data);
        if ($result->fails()) {
            return $this->json(['errors' => $result->toArray()], 422);
        }
        $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
        if (!$session instanceof SessionManagerInterface) {
            return $this->json(['error' => 'Session unavailable.'], 503);
        }
        $login = $data['login'];
        $password = $data['password'];
        if (!is_string($login) || !is_string($password)) {
            return $this->json(['errors' => ['login' => [['rule' => 'string', 'message' => 'Invalid credentials.', 'params' => []]]]], 422);
        }
        $identity = $this->authentication->authenticate($login, $password, $session, 'default');
        if ($identity === null) {
            return $this->json(['errors' => ['login' => [['rule' => 'credentials', 'message' => 'These credentials do not match our records.', 'params' => []]]]], 422);
        }

        return $this->responses->createResponse(204);
    }

    /** @param array<string, string> $parameters */
    public function logout(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
        if ($session instanceof SessionManagerInterface) {
            $this->authentication->logout($session);
        }

        return $this->responses->createResponse(204);
    }

    /** @param array<string, string> $parameters */
    public function me(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        $identity = $request->getAttribute(AuthenticatedIdentity::REQUEST_ATTRIBUTE);
        if (!$identity instanceof AuthenticatedIdentity) {
            return $this->json(['error' => 'Unauthenticated.'], 401);
        }

        return $this->json(['data' => ['identifier' => $identity->identifier, 'subject' => $identity->subject]]);
    }

    /** @param array<string, string> $parameters */
    public function index(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        $tenant = $this->tenant($parameters);
        if ($tenant === null) {
            return $this->json(['error' => 'Not found.'], 404);
        }

        return $this->json(['data' => $this->notes->forTenant($tenant->tenantId())]);
    }

    /** @param array<string, string> $parameters */
    public function store(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        $tenant = $this->tenant($parameters);
        $identity = $request->getAttribute(AuthenticatedIdentity::REQUEST_ATTRIBUTE);
        if ($tenant === null || !$identity instanceof AuthenticatedIdentity) {
            return $this->json(['error' => 'Not found.'], 404);
        }
        $data = $this->jsonBody($request);
        $result = Schema::make(['title' => 'required|string|max:120', 'body' => 'required|string|max:5000'])->validate($data);
        if ($result->fails()) {
            return $this->json(['errors' => $result->toArray()], 422);
        }
        $valid = $result->validated();
        $title = is_string($valid['title'] ?? null) ? $valid['title'] : '';
        $body = is_string($valid['body'] ?? null) ? $valid['body'] : '';
        $tenantId = $tenant->tenantId();
        $events = $this->events;
        $note = $this->notes->create($tenantId, $identity->identifier, $title, $body, static function (int $id) use ($events, $tenantId): void {
            $events->dispatch(new NoteCreated($id, $tenantId->value()));
        });

        return $this->json(['data' => $note], 201);
    }

    /** @param array<string, string> $parameters */
    public function show(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        $tenant = $this->tenant($parameters);
        $note = $this->notes->find((int) ($parameters['note'] ?? 0));
        if ($tenant === null || $note === null || !is_int($note['tenant_id']) && !is_string($note['tenant_id'])) {
            return $this->json(['error' => 'Not found.'], 404);
        }
        try {
            (new TenantAccessGuard())->assertBelongsToTenant($tenant, TenantId::fromNumericString((string) $note['tenant_id']));
        } catch (TenantAccessDeniedException) {
            // Another tenant's record is reported exactly like a missing one, so IDs cannot be probed.
            return $this->json(['error' => 'Not found.'], 404);
        }

        return $this->json(['data' => $note]);
    }

    /** @param array<string, string> $parameters */
    public function boom(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        throw new RuntimeException('SQLSTATE[HY000] [2002] could not reach mysql://app:synthetic-secret@db.internal/notes');
    }

    /** @param array<string, string> $parameters */
    private function tenant(array $parameters): ?TenantContext
    {
        $id = $parameters['tenant'] ?? null;
        if (!is_string($id)) {
            return null;
        }
        $tenant = $this->tenants->findById(TenantId::fromNumericString($id));

        return $tenant !== null && $tenant->isActive() ? new TenantContext($tenant) : null;
    }

    /** @return array<array-key, mixed> */
    private function jsonBody(ServerRequestInterface $request): array
    {
        try {
            $data = json_decode((string) $request->getBody(), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($data) ? $data : [];
    }

    private function json(mixed $data, int $status = 200): ResponseInterface
    {
        return $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));
    }
}
