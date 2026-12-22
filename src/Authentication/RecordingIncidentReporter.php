<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Authentication;

use GouveaTech\Authentication\Contract\AuthenticationIncidentReporterInterface;
use Throwable;

/** Records authentication incidents instead of writing them to the PHP error log, for assertions. */
final class RecordingIncidentReporter implements AuthenticationIncidentReporterInterface
{
    /** @var list<array{operation: string, type: class-string<Throwable>}> */
    private array $incidents = [];

    public function report(string $operation, #[\SensitiveParameter] Throwable $failure): void
    {
        $this->incidents[] = ['operation' => $operation, 'type' => $failure::class];
    }

    /** @return list<array{operation: string, type: class-string<Throwable>}> */
    public function incidents(): array
    {
        return $this->incidents;
    }
}
