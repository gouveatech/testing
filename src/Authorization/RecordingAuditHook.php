<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Authorization;

use GouveaTech\Authorization\Audit\AuthorizationAuditEvent;
use GouveaTech\Authorization\Contract\AuthorizationAuditHookInterface;
use GouveaTech\Authorization\Decision\AuthorizationOutcome;

/** Records every authorization decision through the official audit hook, for assertions. */
final class RecordingAuditHook implements AuthorizationAuditHookInterface
{
    /** @var list<AuthorizationAuditEvent> */
    private array $events = [];

    public function record(AuthorizationAuditEvent $event): void
    {
        $this->events[] = $event;
    }

    /** @return list<AuthorizationAuditEvent> */
    public function events(): array
    {
        return $this->events;
    }

    /** @return list<AuthorizationAuditEvent> */
    public function denials(): array
    {
        return array_values(array_filter(
            $this->events,
            static fn (AuthorizationAuditEvent $event): bool => $event->outcome !== AuthorizationOutcome::GRANTED,
        ));
    }

    public function clear(): void
    {
        $this->events = [];
    }
}
