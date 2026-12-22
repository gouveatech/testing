<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp\Tests;

use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Testing\Database\DatabaseGuard;
use PHPUnit\Framework\Attributes\Group;

/** The homologation scenarios on a real PostgreSQL server, authorized by the process environment. */
#[Group('pgsql')]
final class PgsqlNotesTest extends NotesHomologationTestCase
{
    protected function databaseConfig(): ConnectionConfig
    {
        return ServerDatabase::config('pgsql', $this);
    }

    protected function guard(): DatabaseGuard
    {
        return DatabaseGuard::fromProcessEnvironment();
    }
}
