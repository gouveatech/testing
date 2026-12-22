<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp\Tests;

use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Testing\Database\DatabaseGuard;
use GouveaTech\Testing\Database\TestDatabase;

/** The homologation scenarios on a disposable SQLite file in the system temporary directory. */
final class SqliteNotesTest extends NotesHomologationTestCase
{
    private ?string $path = null;

    protected function databaseConfig(): ConnectionConfig
    {
        $this->path ??= sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt_testing_notes_test_' . bin2hex(random_bytes(6)) . '.sqlite';

        return ConnectionConfig::sqlite($this->path);
    }

    protected function guard(): DatabaseGuard
    {
        // Explicit, per-test authorization of exactly this disposable file.
        return new DatabaseGuard([
            'APP_ENV' => 'test',
            'GT_TESTING_DESTRUCTIVE' => '1',
            'GT_TESTING_DATABASES' => 'sqlite://' . $this->databaseConfigPath(),
        ]);
    }

    protected function releaseDatabase(ConnectionConfig $config): void
    {
        TestDatabase::removeSqliteFile($config, $this->guard());
        self::assertFileDoesNotExist($this->databaseConfigPath(), 'The disposable SQLite file must be removed after the test.');
    }

    private function databaseConfigPath(): string
    {
        $this->databaseConfig();

        return (string) $this->path;
    }
}
