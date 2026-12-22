<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp;

/** Dispatched after a note is committed. */
final class NoteCreated
{
    public function __construct(public readonly int $noteId, public readonly string $tenantId)
    {
    }
}
