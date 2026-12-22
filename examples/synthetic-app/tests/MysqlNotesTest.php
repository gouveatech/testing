<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp\Tests;

use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Testing\Database\DatabaseGuard;
use PHPUnit\Framework\Attributes\Group;

/** The homologation scenarios on a real MySQL server, authorized by the process environment. */
#[Group('mysql')]
final class MysqlNotesTest extends NotesHomologationTestCase
{
    protected function databaseConfig(): ConnectionConfig
    {
        return ServerDatabase::config('mysql', $this);
    }

    protected function guard(): DatabaseGuard
    {
        return DatabaseGuard::fromProcessEnvironment();
    }
}
